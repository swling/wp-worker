<?php
declare( strict_types=1 );

namespace App\DB;

use App\Cache\Invalidator;
use InvalidArgumentException;
use Medoo\Medoo;
use function apply_filters;
use function do_action;

/**
 * 单表 CRUD 基类：统一 Medoo 操作，并在读写前后挂 filter / action。
 *
 * 实现约定：
 * - 表名不含前缀，Medoo 按当前连接的 prefix 自动补，多域名各走自己的库；
 * - 不做行级缓存，读缓存由 QueryApi 按表代际统一处理，主键单条查询直接查库；
 * - 写操作用 Medoo 的条件数组一次执行，不为逐行触发钩子反复查询。
 *
 * 子类只需声明 $table / $object / $primaryKey / $required，必要时覆写校验方法。
 * $object 决定钩子标签：wkr_{object}_get_data、wkr_before_{object}_insert 等。
 *
 * 返回值约定（调用方据此判断成功与否）：
 * - 读方法命中返回行数组，未命中返回 null / 空数组；各方法注明哪些情况与失败无法区分。
 * - 写方法返回正整数表示成功（主键或受影响行数），0 表示未写入；update / delete 的 0
 *   不等于失败，MySQL 值未变时也会返回 0。
 * - 必填列缺失、参数非法抛 InvalidArgumentException；SQL 错误由 Medoo 抛 PDOException。
 *   这两类都不会被转成 0 / null，调用方无需从返回值里猜失败原因。
 */
abstract class Row {
	// 子类配置：表名不含前缀；object 用于钩子标签；required 为插入必填列。
	protected string $table      = '';
	protected string $object     = '';
	protected string $primaryKey = 'ID';

	/** @var array<int, string> */
	protected array $required = array();

	protected LoggedMedoo $db;

	public function __construct() {
		global $wpdb;
		$this->db = $wpdb->medoo();
	}

	// ------------------------------------------------------------------
	// 读：主键 / 单条件 / 多条件，挂 get 过滤器允许外部短路。
	// ------------------------------------------------------------------

	/**
	 * 按主键查单行。
	 *
	 * @param int $id 主键值
	 * @return ?array<string, mixed> 命中为关联数组；未命中为 null。
	 */
	public function get( int $id ): ?array {
		return $this->find( array( $this->primaryKey => $id ) );
	}

	/**
	 * 按单条件查单行。
	 *
	 * @param string $column 列名
	 * @param mixed $value 列值
	 * @return ?array<string, mixed> 命中为关联数组；未命中为 null。
	 */
	public function getBy( string $column, mixed $value ): ?array {
		return $this->find( array( $column => $value ) );
	}

	/**
	 * 查单行。过滤器非 null 的返回值直接作为结果，不再查库。
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns 默认取全部列。
	 * @return ?array<string, mixed> 命中为关联数组；null 表示未命中，或过滤器返回了非数组值。
	 *                                注意：Medoo 查询失败时也返回 false 并被归一为 null，
	 *                                但 PDO 抛错模式下真正的 SQL 错误会以异常中断，不会走这里。
	 */
	public function find( array $where, ?array $columns = null ): ?array {
		$filtered = apply_filters( "wkr_{$this->object}_get_data", null, $where );
		if ( $filtered !== null ) {
			return is_array( $filtered ) ? $filtered : null;
		}

		$row = $this->db->get( $this->table, $columns ?? '*', $where );
		return is_array( $row ) && $row !== array() ? $row : null;
	}

	/**
	 * 查多行。where 支持 Medoo 的 ORDER / LIMIT 等控制键。
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns
	 * @return array<int, array<string, mixed>> 命中为行数组；空数组表示未命中或查询失败，
	 *                                          两者无法从返回值区分。命中与否一律用 empty() 判断。
	 */
	public function select( array $where = array(), ?array $columns = null ): array {
		$rows = $this->db->select( $this->table, $columns ?? '*', $where );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * 按指定字段的 ID 数组一次查出多行，替代逐条单条件查询。
	 *
	 * 空值被过滤，ID 去重后只发一条 IN 查询；本层没有行级缓存，不做结果回填。
	 * 默认按主键倒序；options 可指定返回列与排序方向，供需要正序或收窄列的调用方复用。
	 *
	 * @param string $field 字段名
	 * @param array<int, mixed> $ids ID 数组
	 * @param array<string, mixed> $options columns 列白名单（默认全部列）、order 排序方向 ASC / DESC（默认 DESC）
	 * @return array<int, array<string, mixed>> 命中的行数组；空数组表示没有有效 ID 或未命中。
	 * @throws InvalidArgumentException order 不是 ASC / DESC，或 columns 不是数组。
	 */
	public function queryByFieldIds( string $field, array $ids, array $options = array() ): array {
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids === array() ) {
			return array();
		}

		$columns = $options['columns'] ?? null;
		$order   = strtoupper( (string) ( $options['order'] ?? 'DESC' ) );

		if ( $columns !== null && ! is_array( $columns ) ) {
			throw new InvalidArgumentException( 'queryByFieldIds 的 columns 必须是数组' );
		}

		if ( $order !== 'ASC' && $order !== 'DESC' ) {
			throw new InvalidArgumentException( 'queryByFieldIds 的 order 只能是 ASC 或 DESC' );
		}

		return $this->select(
			array(
				$field  => $ids,
				'ORDER' => array( $this->primaryKey => $order ),
			),
			$columns
		);
	}

	/**
	 * 统计匹配行数。
	 *
	 * @param array<string, mixed> $where
	 * @return int 匹配行数；0 也可能是查询失败（Medoo 返回 null 被归一为 0），无法从返回值区分。
	 */
	public function count( array $where = array() ): int {
		return $this->db->count( $this->table, $where ) ?? 0;
	}

	/**
	 * 是否存在至少一行匹配。
	 *
	 * @param array<string, mixed> $where
	 * @return bool true 为存在；false 为不存在或查询失败（Medoo 失败时返回 false），两者无法区分。
	 */
	public function exists( array $where ): bool {
		return $this->db->has( $this->table, $where );
	}

	// ------------------------------------------------------------------
	// 写：先过 filter，再触发 before / after action。
	// ------------------------------------------------------------------

	/**
	 * 插入一行并返回主键。
	 *
	 * @param array<string, mixed> $data
	 * @return int 成功为新行主键（大于 0）；0 表示未插入，来源有二：过滤器改写后数据为空，
	 *             或数据库执行失败（statement 为 null）。判断成功与否一律看返回值大于 0。
	 * @throws InvalidArgumentException 必填列缺失。
	 */
	public function insert( array $data ): int {
		$data = apply_filters( "wkr_{$this->object}_insert_data", $data );
		if ( ! is_array( $data ) || $data === array() ) {
			return 0;
		}

		$this->assertRequired( $data );
		do_action( "wkr_before_{$this->object}_insert", $data );
		$statement = $this->db->insert( $this->table, $data );
		if ( $statement === null ) {
			return 0;
		}

		$id = (int) $this->db->id();
		Invalidator::invalidate( $this->table );
		do_action( "wkr_after_{$this->object}_inserted", $id, $data );
		return $id;
	}

	/**
	 * 按条件更新，返回受影响行数。where 为空时拒绝执行，避免误改全表。
	 *
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 * @return int 实际改动的行数。0 表示没有行被改动，来源包括条件未命中、MySQL 值未变、
	 *             过滤器改写后数据为空、where 为空；执行失败（statement 为 null）也返回 0。
	 *             因此 0 不能判为失败，是否执行成功需另查数据确认。
	 */
	public function update( array $data, array $where ): int {
		$data = apply_filters( "wkr_{$this->object}_update_data", $data, $where );
		if ( ! is_array( $data ) || $data === array() || $where === array() ) {
			return 0;
		}

		do_action( "wkr_before_{$this->object}_update", $data, $where );
		$statement = $this->db->update( $this->table, $data, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			do_action( "wkr_after_{$this->object}_updated", $where, $data, $affected );
		}
		return $affected;
	}

	/**
	 * 对多个字段做原子加减，limits 中的下限条件参与 SQL 一起执行。
	 *
	 * @param array<string, mixed> $where 更新条件
	 * @param array<string, float> $data 列名到增量的映射
	 * @param array<string, float> $limits 列名到下限的映射，数据库保证检查与扣减原子化
	 * @return int 受影响行数；0 表示条件未命中或下限不满足
	 * @throws InvalidArgumentException 列名不合法。
	 */
	public function incMultiple( array $where, array $data, array $limits = array() ): int {
		if ( $where === array() || $data === array() ) {
			return 0;
		}

		$updates = array();
		foreach ( $data as $column => $value ) {
			$this->assertColumnName( (string) $column );
			$updates[ $column ] = Medoo::raw( '<' . $column . '> + ' . sprintf( '%.3f', (float) $value ) );
		}

		foreach ( $limits as $column => $value ) {
			$this->assertColumnName( (string) $column );
			$where[ $column . '[>=]' ] = (float) $value;
		}

		do_action( "wkr_before_{$this->object}_update", $data, $where );
		$statement = $this->db->update( $this->table, $updates, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			do_action( "wkr_after_{$this->object}_updated", $where, $data, $affected );
		}
		return $affected;
	}

	/**
	 * 按条件删除，返回受影响行数。where 为空时拒绝执行，避免误删全表。
	 *
	 * 批量删除只触发一次 after action；需要在钩子中拿到每一行的场景请由子类覆盖。
	 *
	 * @param array<string, mixed> $where
	 * @return int 实际删除的行数；0 表示没有行被删除（条件未命中、where 为空），执行失败
	 *             （statement 为 null）同样返回 0，无法从返回值区分，需要另查数据确认。
	 */
	public function delete( array $where ): int {
		if ( $where === array() ) {
			return 0;
		}

		do_action( "wkr_before_{$this->object}_delete", $where );
		$statement = $this->db->delete( $this->table, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			do_action( "wkr_after_{$this->object}_deleted", $where, $affected );
		}
		return $affected;
	}

	// ------------------------------------------------------------------
	// 校验扩展点。
	// ------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $data
	 * @return void 无返回值，缺少必填列时抛 InvalidArgumentException
	 */
	protected function assertRequired( array $data ): void {
		foreach ( $this->required as $column ) {
			if ( ! isset( $data[ $column ] ) ) {
				throw new InvalidArgumentException( "缺少必填字段：{$column}" );
			}
		}
	}

	/**
	 * 原 SQL 拼接里的列名在这里校验，避免把外部输入拼进算术表达式。
	 *
	 * @param string $column 列名
	 * @return bool 是否为简单列名
	 */
	private function isColumnName( string $column ): bool {
		return preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $column ) === 1;
	}

	/**
	 * @param string $column 列名
	 * @return void 列名不合法时抛 InvalidArgumentException
	 * @throws InvalidArgumentException 列名不是简单标识符。
	 */
	private function assertColumnName( string $column ): void {
		if ( ! $this->isColumnName( $column ) ) {
			throw new InvalidArgumentException( "非法列名：{$column}" );
		}
	}
}
