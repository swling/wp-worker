<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\LoggedMedoo;
use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use stdClass;

// 旧代码直接引用 WordPress 的输出模式常量；worker 不加载 WP 核心时在这里补齐。
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'ARRAY_N' ) ) {
	define( 'ARRAY_N', 'ARRAY_N' );
}

/**
 * 基于 Medoo 的 $wpdb 兼容层。
 *
 * 只覆盖旧代码中实际用到的 wpdb 接口：prepare / CRUD / 结果读取 / 常用状态属性。
 * 数组式 CRUD 由 Medoo 的 PDO 参数绑定负责防注入；原生 SQL 路径由 prepare() 转义，Medoo 只执行已生成的 SQL。
 * 底层查询仍走 LoggedMedoo 的统一执行入口，因此断线重试策略与项目现有约定一致。
 * 不可跨请求保留的状态由 reset() 在每次请求开始时清理。
 */
final class Wpdb {
	/** WordPress 默认表名（不含前缀） */
	private const DEFAULT_TABLES = array(
		'posts'              => 'posts',
		'postmeta'           => 'postmeta',
		'users'              => 'users',
		'usermeta'           => 'usermeta',
		'comments'           => 'comments',
		'commentmeta'        => 'commentmeta',
		'terms'              => 'terms',
		'termmeta'           => 'termmeta',
		'term_taxonomy'      => 'term_taxonomy',
		'term_relationships' => 'term_relationships',
		'options'            => 'options',
		'links'              => 'links',
	);

	public string $prefix;

	public string $base_prefix;

	public string $last_error = '';

	public string $last_query = '';

	public int $insert_id = 0;

	public int $rows_affected = 0;

	public int $num_rows = 0;

	/** @var array<int, stdClass> */
	public array $last_result = array();

	/** @var array<int, array{0: string, 1: string, 2: string, 3: int}> */
	public array $queries = array();

	private readonly LoggedMedoo $medoo;

	private readonly string $charset;

	/** @var array<string, string> 旧代码动态挂载的自定义表名 */
	private array $tables = array();

	/**
	 * 初始化兼容层。
	 *
	 * @param LoggedMedoo $medoo   底层数据库连接，通常由 Database 提供。
	 * @param string      $prefix  站点表前缀。
	 * @param string      $charset 数据库字符集，用于生成建表排序规则。
	 */
	public function __construct( LoggedMedoo $medoo, string $prefix, string $charset ) {
		$this->medoo       = $medoo;
		$this->prefix      = $prefix;
		$this->base_prefix = $prefix;
		$this->charset     = $charset;
	}

	/**
	 * 暴露底层连接，供 DB 操作类复用同一条连接。
	 * @return LoggedMedoo 底层 LoggedMedoo 连接
	 */
	public function medoo(): LoggedMedoo {
		return $this->medoo;
	}

	/**
	 * 读取表名属性，支持 WordPress 默认表与旧代码动态注册的自定义表。
	 *
	 * @param string $name 属性名。
	 * @return string 完整表名；未注册的属性返回空字符串。
	 */
	public function __get( string $name ): string {
		if ( isset( $this->tables[ $name ] ) ) {
			return $this->tables[ $name ];
		}

		if ( isset( static::DEFAULT_TABLES[ $name ] ) ) {
			return $this->prefix . static::DEFAULT_TABLES[ $name ];
		}

		return '';
	}

	/**
	 * 注册自定义表名，兼容 $wpdb->wnd_xxx = ... 的旧写法。
	 *
	 * @param string $name  属性名。
	 * @param mixed  $value 完整表名，仅字符串会被记录。
	 * @return void
	 */
	public function __set( string $name, mixed $value ): void {
		if ( is_string( $value ) ) {
			$this->tables[ $name ] = $value;
		}
	}

	/**
	 * 清空请求级状态；表名与前缀属于配置，不清空。
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->last_error    = '';
		$this->last_query    = '';
		$this->last_result   = array();
		$this->insert_id     = 0;
		$this->rows_affected = 0;
		$this->num_rows      = 0;
		$this->queries       = array();
	}

	/**
	 * 用占位符值生成安全 SQL，行为与 wpdb::prepare() 对齐。
	 *
	 * 支持 %s / %d / %f（含 %.2f）/ %i / %% / %1$s；对齐与补零标记只识别不改变输出。
	 * 参数可逐个传入，也可整体传入一个数组；%s 使用 PDO quote 转义，%i 只保留简单标识符字符。
	 *
	 * @param string|null $query   含占位符的 SQL；null 时原样返回 null。
	 * @param mixed       ...$args 占位符值，逐个传入或作为单个数组传入。
	 * @return string|null 已转义并插值的 SQL；$query 为 null 时返回 null。
	 * @throws InvalidArgumentException 参数不足、值不是标量或标识符非法时抛出。
	 */
	public function prepare( ?string $query, mixed ...$args ): ?string {
		if ( $query === null ) {
			return null;
		}

		// wpdb 会去掉简单 %s 两侧已有的引号，避免重复引号。
		$query = str_replace( array( "'%s'", '"%s"' ), '%s', $query );

		$values = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args;

		$result   = '';
		$length   = strlen( $query );
		$argIndex = 0;

		for ( $i = 0; $i < $length; ) {
			if ( $query[ $i ] !== '%' ) {
				$result .= $query[ $i++ ];
				continue;
			}

			if ( $i + 1 < $length && $query[ $i + 1 ] === '%' ) {
				$result .= '%';
				$i      += 2;
				continue;
			}

			$matched = preg_match(
				'/\A%(\d+\$)?([-+0-9\']*)(?:\.(\d+))?([sdfi])/',
				substr( $query, $i ),
				$parts
			);

			if ( $matched !== 1 ) {
				// 非占位符的 %（例如 DATE_FORMAT 的格式串）原样保留。
				$result .= '%';
				++$i;
				continue;
			}

			$position = ( isset( $parts[1] ) && $parts[1] !== '' ) ? (int) $parts[1] - 1 : $argIndex;

			if ( ! array_key_exists( $position, $values ) ) {
				throw new InvalidArgumentException( 'wpdb::prepare() 占位符参数不足。' );
			}

			$precision = ( isset( $parts[3] ) && $parts[3] !== '' ) ? (int) $parts[3] : null;
			$result   .= match ( $parts[4] ) {
				's' => $this->quoteValue( $values[ $position ] ),
				'd' => (string) (int) $values[ $position ],
				'f' => $precision === null
					? (string) (float) $values[ $position ]
					: number_format( (float) $values[ $position ], $precision, '.', '' ),
				'i' => $this->quoteIdentifier( $values[ $position ] ),
			};

			++$argIndex;
			$i += strlen( $parts[0] );
		}

		return $result;
	}

	/**
	 * 转义 LIKE 模式中的通配符。
	 *
	 * @param string $text 原始模式文本。
	 * @return string 转义后的模式文本。
	 */
	public function esc_like( string $text ): string {
		return str_replace( array( '\\', '%', '_' ), array( '\\\\', '\\%', '\\_' ), $text );
	}

	/**
	 * 生成 CREATE TABLE 使用的字符集与排序规则后缀。
	 *
	 * @return string 字符集为空时返回空字符串。
	 */
	public function get_charset_collate(): string {
		if ( $this->charset === '' ) {
			return '';
		}

		return 'DEFAULT CHARACTER SET ' . $this->charset . ' COLLATE ' . $this->charset . '_unicode_ci';
	}

	/**
	 * 执行原始 SQL，返回值规则与 wpdb::query() 一致。
	 *
	 * @param string|null $query 要执行的 SQL；null 或空串返回 false。
	 * @return int|bool DDL 成功返回 true，写操作返回受影响行数，读取返回行数，失败返回 false。
	 */
	public function query( ?string $query ): int|bool {
		if ( $query === null || trim( $query ) === '' ) {
			return false;
		}

		if ( $this->execute( $query ) === null ) {
			return false;
		}

		if ( preg_match( '/\A\s*(create|alter|truncate|drop)\b/i', $query ) === 1 ) {
			return true;
		}

		if ( preg_match( '/\A\s*(insert|delete|update|replace)\b/i', $query ) === 1 ) {
			return $this->rows_affected;
		}

		return $this->num_rows;
	}

	/**
	 * 获取查询结果，输出格式由 WordPress 常量控制。
	 *
	 * @param string|null $query  要执行的 SQL；null 表示复用最近一次查询的结果。
	 * @param mixed       $output OBJECT / ARRAY_A / ARRAY_N，未知值按 OBJECT 处理。
	 * @return array<int, stdClass|array<int, mixed>> 结果行；查询失败返回空数组。
	 */
	public function get_results( ?string $query = null, mixed $output = OBJECT ): array {
		if ( $query !== null && $this->execute( $query ) === null ) {
			return array();
		}

		return $this->formatRows( $this->last_result, $output );
	}

	/**
	 * 获取结果集中的单行。
	 *
	 * @param string|null $query  要执行的 SQL；null 表示复用最近一次查询的结果。
	 * @param mixed       $output OBJECT / ARRAY_A / ARRAY_N，未知值按 OBJECT 处理。
	 * @param int         $y      行下标。
	 * @return stdClass|array<int, mixed>|null 指定行不存在时返回 null。
	 */
	public function get_row( ?string $query = null, mixed $output = OBJECT, int $y = 0 ): stdClass|array|null {
		$rows = $this->get_results( $query, $output );

		return $rows[ $y ] ?? null;
	}

	/**
	 * 获取结果集中指定列的所有值。
	 *
	 * @param string|null $query 要执行的 SQL；null 表示复用最近一次查询的结果。
	 * @param int         $x     列下标。
	 * @return array<int, mixed> 列值列表。
	 */
	public function get_col( ?string $query = null, int $x = 0 ): array {
		$rows = $this->get_results( $query, ARRAY_N );

		return array_map(
			static fn ( array $row ): mixed => $row[ $x ] ?? null,
			$rows
		);
	}

	/**
	 * 获取结果集中指定单元格的值。
	 *
	 * @param string|null $query 要执行的 SQL；null 表示复用最近一次查询的结果。
	 * @param int         $x     列下标。
	 * @param int         $y     行下标。
	 * @return mixed 单元格不存在时返回 null。
	 */
	public function get_var( ?string $query = null, int $x = 0, int $y = 0 ): mixed {
		$rows = $this->get_results( $query, ARRAY_N );

		return $rows[ $y ][ $x ] ?? null;
	}

	/**
	 * 插入一行，数据由 Medoo 绑定为 PDO 参数。
	 *
	 * @param string               $table  完整表名，可与 $wpdb->posts 等属性拼接使用。
	 * @param array<string, mixed> $data   字段名到值的映射，空数组返回 false。
	 * @param mixed                $format 仅为兼容旧签名，不参与类型转换。
	 * @return int|false 受影响行数，失败返回 false。
	 */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		if ( $data === array() ) {
			return false;
		}

		$statement = $this->runMedoo(
			fn (): ?PDOStatement => $this->medoo->insert( $this->tableName( $table ), $data )
		);

		return $statement === null ? false : $this->rows_affected;
	}

	/**
	 * 更新记录，数据与条件由 Medoo 绑定为 PDO 参数。
	 *
	 * @param string               $table        完整表名。
	 * @param array<string, mixed> $data         字段名到新值的映射，空数组返回 false。
	 * @param array<string, mixed> $where        字段名到条件值的映射，空数组返回 false，避免全表更新。
	 * @param mixed                $format       仅为兼容旧签名，不参与类型转换。
	 * @param mixed                $where_format 仅为兼容旧签名，不参与类型转换。
	 * @return int|false 受影响行数，失败返回 false。
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
		if ( $data === array() || $where === array() ) {
			return false;
		}

		$statement = $this->runMedoo(
			fn (): ?PDOStatement => $this->medoo->update( $this->tableName( $table ), $data, $where )
		);

		return $statement === null ? false : $this->rows_affected;
	}

	/**
	 * 删除记录，条件由 Medoo 绑定为 PDO 参数。
	 *
	 * @param string               $table        完整表名。
	 * @param array<string, mixed> $where        字段名到条件值的映射，空数组返回 false，避免全表删除。
	 * @param mixed                $where_format 仅为兼容旧签名，不参与类型转换。
	 * @return int|false 受影响行数，失败返回 false。
	 */
	public function delete( string $table, array $where, mixed $where_format = null ): int|false {
		if ( $where === array() ) {
			return false;
		}

		$statement = $this->runMedoo(
			fn (): ?PDOStatement => $this->medoo->delete( $this->tableName( $table ), $where )
		);

		return $statement === null ? false : $this->rows_affected;
	}

	/**
	 * 执行 REPLACE INTO；Medoo 的 replace() 是字符串替换，因此这里自行拼装。
	 *
	 * @param string               $table  完整表名，未带前缀时自动补当前前缀。
	 * @param array<string, mixed> $data   字段名到值的映射，空数组返回 false。
	 * @param mixed                $format 仅为兼容旧签名，不参与类型转换。
	 * @return int|false 受影响行数，失败返回 false。
	 */
	public function replace( string $table, array $data, mixed $format = null ): int|false {
		if ( $data === array() ) {
			return false;
		}

		$table = trim( $table );

		if ( $this->prefix !== '' && ! str_starts_with( $table, $this->prefix ) ) {
			$table = $this->prefix . $table;
		}

		$columns = array();
		$values  = array();

		foreach ( $data as $column => $value ) {
			$columns[] = '`' . str_replace( '`', '``', (string) $column ) . '`';
			$values[]  = $this->quoteValue( $value );
		}

		$sql = 'REPLACE INTO ' . $this->quoteTable( $table )
			. ' (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $values ) . ')';

		return $this->query( $sql ) === false ? false : $this->rows_affected;
	}

	/**
	 * 执行原始 SQL 并整理结果状态。
	 *
	 * @param string $sql 已生成的 SQL。
	 * @return PDOStatement|null 执行成功返回语句对象，失败返回 null 并记录 last_error。
	 */
	private function execute( string $sql ): ?PDOStatement {
		$this->clearQueryState();
		$this->last_query = $sql;

		try {
			$statement = $this->medoo->exec( $sql );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			$this->refreshQueries();

			return null;
		}

		return $this->finalize( $statement );
	}

	/**
	 * 执行 Medoo 查询构造器生成的语句，并把生成好的 SQL 记入 last_query。
	 *
	 * @param Closure $action 返回 PDOStatement|null 的查询闭包。
	 * @return PDOStatement|null 执行成功返回语句对象，失败返回 null 并记录 last_error。
	 */
	private function runMedoo( Closure $action ): ?PDOStatement {
		$this->clearQueryState();

		try {
			$statement = $action();
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			$this->last_query = $this->medoo->last() ?? '';
			$this->refreshQueries();

			return null;
		}

		$this->last_query = $this->medoo->last() ?? '';

		return $this->finalize( $statement );
	}

	/**
	 * 从 PDOStatement 提取受影响行数、自增 ID 与查询结果。
	 *
	 * @param PDOStatement|null $statement 已执行的语句对象，失败时为 null。
	 * @return PDOStatement|null 原样返回语句对象，失败时返回 null。
	 */
	private function finalize( ?PDOStatement $statement ): ?PDOStatement {
		$this->refreshQueries();

		if ( $statement === null ) {
			$error = $this->medoo->error;

			$this->last_error = is_string( $error ) && $error !== ''
				? $error
				: ( $this->last_error !== '' ? $this->last_error : '数据库查询失败' );

			return null;
		}

		$this->rows_affected = $statement->rowCount();

		if ( preg_match( '/\A\s*(insert|replace)\b/i', $this->last_query ) === 1 && $this->medoo->pdo instanceof PDO ) {
			$this->insert_id = (int) $this->medoo->pdo->lastInsertId();
		}

		if ( $statement->columnCount() > 0 ) {
			$rows             = $statement->fetchAll( PDO::FETCH_OBJ );
			$this->last_result = is_array( $rows ) ? $rows : array();
			$this->num_rows    = count( $this->last_result );
		}

		return $statement;
	}

	/**
	 * 清空单次查询的状态，但保留本请求累计的 queries。
	 *
	 * @return void
	 */
	private function clearQueryState(): void {
		$this->last_error    = '';
		$this->last_result   = array();
		$this->insert_id     = 0;
		$this->rows_affected = 0;
		$this->num_rows      = 0;
	}

	/**
	 * 把 Medoo 日志转换成旧代码熟悉的 $wpdb->queries 结构。
	 *
	 * @return void
	 */
	private function refreshQueries(): void {
		$this->queries = array_map(
			static fn ( array $log ): array => array( $log[0], $log[1], '', 0 ),
			$this->medoo->log()
		);
	}

	/**
	 * 按 WordPress 输出模式转换查询结果。
	 *
	 * @param array<int, stdClass> $rows   原始结果行。
	 * @param mixed                $output OBJECT / ARRAY_A / ARRAY_N，未知值按 OBJECT 处理。
	 * @return array<int, stdClass|array<int, mixed>> 转换后的结果行。
	 */
	private function formatRows( array $rows, mixed $output ): array {
		if ( $output === ARRAY_A ) {
			return array_map( static fn ( stdClass $row ): array => (array) $row, $rows );
		}

		if ( $output === ARRAY_N ) {
			return array_map( static fn ( stdClass $row ): array => array_values( (array) $row ), $rows );
		}

		return array_values( $rows );
	}

	/**
	 * 去掉 Medoo 配置中已有的表前缀，避免重复加前缀。
	 *
	 * @param string $table 旧代码传入的完整表名。
	 * @return string Medoo 查询构造器使用的表名。
	 */
	private function tableName( string $table ): string {
		$table = trim( $table );

		if ( $this->prefix !== '' && str_starts_with( $table, $this->prefix ) ) {
			return substr( $table, strlen( $this->prefix ) );
		}

		return $table;
	}

	/**
	 * 按点号分段给表名加反引号，用于 REPLACE INTO 原始 SQL。
	 *
	 * @param string $table 完整表名。
	 * @return string 引用后的表名。
	 */
	private function quoteTable( string $table ): string {
		$parts = explode( '.', $table );

		return implode(
			'.',
			array_map( static fn ( string $part ): string => '`' . str_replace( '`', '``', $part ) . '`', $parts )
		);
	}

	/**
	 * 把 %s 的值转义为 SQL 字面量。
	 *
	 * @param mixed $value 标量值；null 转为空串，bool 转为 1/0。
	 * @return string 带引号的 SQL 字面量。
	 * @throws InvalidArgumentException 值不是标量或数据库连接未初始化时抛出。
	 */
	private function quoteValue( mixed $value ): string {
		if ( $value === null ) {
			return "''";
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		if ( ! is_scalar( $value ) ) {
			throw new InvalidArgumentException( '字符串占位符只接受标量值。' );
		}

		if ( ! $this->medoo->pdo instanceof PDO ) {
			throw new InvalidArgumentException( '数据库连接尚未初始化，无法转义字符串。' );
		}

		return (string) $this->medoo->pdo->quote( (string) $value );
	}

	/**
	 * 把 %i 的值转义为反引号标识符。
	 *
	 * @param mixed $value 表名或列名，可用点号分隔。
	 * @return string 引用后的标识符。
	 * @throws InvalidArgumentException 标识符清理后为空时抛出。
	 */
	private function quoteIdentifier( mixed $value ): string {
		$parts = explode( '.', (string) $value );
		$quoted = array();

		foreach ( $parts as $part ) {
			$clean = preg_replace( '/[^A-Za-z0-9_$]/', '', $part ) ?? '';

			if ( $clean === '' ) {
				throw new InvalidArgumentException( '非法 SQL 标识符。' );
			}

			$quoted[] = '`' . $clean . '`';
		}

		return implode( '.', $quoted );
	}
}
