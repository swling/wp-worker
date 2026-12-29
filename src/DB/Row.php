<?php
declare( strict_types=1 );

namespace App\DB;

use App\Cache\Invalidator;
use App\Cache\ObjectCache;
use App\Cache\RowObjectCache;
use InvalidArgumentException;
use Medoo\Medoo;
use function apply_filters;
use function do_action;

/**
 * 单表 CRUD 基类：统一 Medoo 操作，并在读写前后挂 filter / action。
 *
 * 实现约定：
 * - 表名不含前缀，Medoo 按当前连接的 prefix 自动补，多域名各走自己的库；
 * - 读方法 find() / select()（含 get / getBy）有请求内读缓存：键为表名 + 条件 + 列，
 *   同一请求内相同读不再查库。失效精度分两档：主键等值的单行读只随该行变化，写库
 *   命中该主键时精确清掉（借鉴 wnd WPDB_Row_Cache::clean_row_cache）；其余条件读对
 *   全表内容敏感（改任何行、插入、删除都可能改写结果），本表任何写库都清；批量写
 *   无法定位主键时整表清空。列表查询的持久缓存仍由 QueryApi 按表代际统一处理；
 *   子类开启 $persistentRowCache 后，主键及 $uniqueKeys 声明的身份等值读另由
 *   RowObjectCache 提供行级精确持久缓存，写库时按旧行反推键逐条删除（批量写退回
 *   整组清空）；写库成功后同时清空 ObjectCache 的请求内缓存，避免 PostDataLoader
 *   等批量预取值留在同请求后续读取中；
 * - 写操作用 Medoo 的条件数组一次执行，不为逐行触发钩子反复查询。
 *
 * 子类只需声明 $table / $object / $primaryKey / $required，必要时覆写校验方法。
 * $object 决定钩子标签：wkr_{object}_get_data、wkr_before_{object}_insert 等。
 * 无自增主键的表（如关联表）声明 $autoIncrement = false，insert 返回受影响行数；
 * $primaryKey 置空时 get() / queryByFieldIds() 拒绝执行，行级缓存精度由 $uniqueKeys 承担。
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

	/** 表是否有自增主键；无自增列的表（如复合主键关联表）声明 false，insert 返回受影响行数。 */
	protected bool $autoIncrement = true;

	/**
	 * 请求内行级缓存的身份字段（对齐 wnd WPDB_Row 的 object_cache_fields，
	 * 需由子类声明）。字符串为单字段身份，字符串数组为联合身份元组；
	 * 元组内全部字段等值才构成身份。声明后该等值读升级为行级精确缓存：
	 * 结果只随携带该身份值的那一行变化，写库时按主键或写入值清理。
	 * 只有字段组合能稳定定位一行、且写入后能正确清除对应缓存时才声明；
	 * 普通索引或可对应多行的字段不能声明，否则会读到脏数据。
	 * @var array<int, string|array<int, string>>
	 */
	protected array $uniqueKeys = array();

	/**
	 * 是否启用行级精确持久缓存（对齐 wnd WPDB_Row_Cache::$object_cache_fields）。
	 * 启用后主键与 $uniqueKeys 声明的身份等值读写入 RowObjectCache，写库时按旧行反推键
	 * 逐条删除；与请求内 RequestRowCache 并存。
	 * 只有字段组合真正唯一、且写路径能正确清理的表才开启。
	 */
	protected bool $persistentRowCache = false;

	/** @var ?RowObjectCache 行级精确持久缓存；未启用时为 null */
	private ?RowObjectCache $rowObjectCache = null;

	/** @var array<int, string> */
	protected array $required = array();

	protected LoggedMedoo $db;

	public function __construct() {
		global $wpdb;
		$this->db = $wpdb->medoo();

		if ( $this->persistentRowCache ) {
			$identityFields = $this->uniqueKeys;
			if ( $this->primaryKey !== '' ) {
				array_unshift( $identityFields, $this->primaryKey );
			}
			$this->rowObjectCache = new RowObjectCache( $this->table, $identityFields );
		}
	}

	// ------------------------------------------------------------------
	// 读：主键 / 单条件 / 多条件，挂 get 过滤器允许外部短路。
	// ------------------------------------------------------------------

	/**
	 * 按主键查单行；find() 自带请求内读缓存，重复读同一行不再查库。
	 * 主键未声明的表不支持本方法。
	 *
	 * @param int $id 主键值
	 * @return ?array<string, mixed> 命中为关联数组；未命中为 null。
	 */
	public function get( int $id ): ?array {
		if ( $this->primaryKey === '' ) {
			throw new InvalidArgumentException( "Table {$this->table} has no primary key; get() is not supported" );
		}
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
	 * 查单行。过滤器非 null 的返回值直接作为结果，不再查库（也不读请求内缓存——
	 * 短路钩子的意义就是省查询，只在真正查库前有意义）。
	 *
	 * 过滤器放行后走请求内读缓存：键为表名 + 条件 + 列，同一请求内相同读不再查库；
	 * 失效精度由条目的行级身份决定（见 RequestRowCache::readIdentity）。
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

		$cacheKey = RequestRowCache::key( 'row', $where, $columns );
		$cached   = RequestRowCache::get( $this->table, $cacheKey );
		if ( $cached !== null ) {
			return $cached['result'];
		}

		// 精确持久层只缓存全列、身份等值的单行读；命中后回填请求内层。
		if ( $columns === null && $this->rowObjectCache !== null ) {
			$persistent = $this->rowObjectCache->get( $where );
			if ( $persistent !== null ) {
				$identity = RequestRowCache::readIdentity( $where, $persistent, $this->primaryKey, $this->uniqueKeys );
				RequestRowCache::set( $this->table, $cacheKey, $persistent, $identity['ids'], $identity['uniq'] );
				return $persistent;
			}
		}

		$rowData = $this->db->get( $this->table, $columns ?? '*', $where );
		$rowData = is_array( $rowData ) && $rowData !== array() ? $rowData : null;

		// 行级定位：主键等值读记 ids；声明在 $uniqueKeys 里的身份字段等值读记 uniq
		// （命中时连同结果主键记 ids，空结果只记 uniq，由同值的后续 insert 清掉）。
		// 其余条件读全表敏感，两者置 null。
		$identity = RequestRowCache::readIdentity( $where, $rowData, $this->primaryKey, $this->uniqueKeys );

		RequestRowCache::set( $this->table, $cacheKey, $rowData, $identity['ids'], $identity['uniq'] );
		if ( $columns !== null ) {
			return $rowData;
		}

		if ( $this->rowObjectCache !== null && $rowData !== null ) {
			$this->rowObjectCache->set( $where, $rowData );
		}

		return $rowData;
	}

	/**
	 * 查多行。where 支持 Medoo 的 ORDER / LIMIT 等控制键；走请求内读缓存（同 find()）。
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns
	 * @return array<int, array<string, mixed>> 命中为行数组；空数组表示未命中或查询失败，
	 *                                          两者无法从返回值区分。命中与否一律用 empty() 判断。
	 */
	public function select( array $where = array(), ?array $columns = null ): array {
		$cacheKey = RequestRowCache::key( 'list', $where, $columns );
		$cached   = RequestRowCache::get( $this->table, $cacheKey );
		if ( $cached !== null ) {
			return $cached['result'];
		}

		$rows = $this->db->select( $this->table, $columns ?? '*', $where );
		$rows = is_array( $rows ) ? $rows : array();

		// 多行结果对全表内容敏感（含未来插入的行），任何写库都要清。
		RequestRowCache::set( $this->table, $cacheKey, $rows, null, null );

		return $rows;
	}

	/**
	 * 按指定字段的 ID 数组一次查出多行，替代逐条单条件查询。
	 *
	 * 空值被过滤，ID 去重后只发一条 IN 查询；本层没有行级缓存，不做结果回填。
	 * 默认按主键倒序；options 可指定返回列与排序方向，供需要正序或收窄列的调用方复用。
	 * 主键未声明的表无法按主键排序，直接抛 InvalidArgumentException。
	 *
	 * @param string $field 字段名
	 * @param array<int, mixed> $ids ID 数组
	 * @param array<string, mixed> $options columns 列白名单（默认全部列）、order 排序方向 ASC / DESC（默认 DESC）
	 * @return array<int, array<string, mixed>> 命中的行数组；空数组表示没有有效 ID 或未命中。
	 * @throws InvalidArgumentException order 不是 ASC / DESC，或 columns 不是数组。
	 */
	public function queryByFieldIds( string $field, array $ids, array $options = array() ): array {
		if ( $this->primaryKey === '' ) {
			throw new InvalidArgumentException( "Table {$this->table} has no primary key; queryByFieldIds() default ordering is not supported" );
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids === array() ) {
			return array();
		}

		$columns = $options['columns'] ?? null;
		$order   = strtoupper( (string) ( $options['order'] ?? 'DESC' ) );

		if ( $columns !== null && ! is_array( $columns ) ) {
			throw new InvalidArgumentException( 'queryByFieldIds columns must be an array' );
		}

		if ( $order !== 'ASC' && $order !== 'DESC' ) {
			throw new InvalidArgumentException( 'queryByFieldIds order must be ASC or DESC' );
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
	 * @return int 自增表成功时返回新行主键（大于 0），无自增主键的表返回受影响行数（1）；
	 *             0 表示未插入，来源有二：过滤器改写后数据为空，或数据库执行失败（statement 为 null）。
	 *             判断成功与否一律看返回值大于 0。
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

		// 无自增主键的表拿不到 lastInsertId（恒为 0），改用受影响行数判定成功；
		// 行数不是主键，失效时传 null 走整表清空，行级精度由 $uniqueKeys 的 uniq 条目承担。
		if ( $this->autoIncrement ) {
			$id = (int) $this->db->id();
			$pk = $id > 0 ? $id : null;
		} else {
			$id = $statement->rowCount();
			$pk = null;
		}

		Invalidator::invalidate( $this->table );
		RequestRowCache::flush( $this->table, $pk, $data );
		ObjectCache::resetRuntime();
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
		$oldRow    = $this->loadOldRowForCache( $where );
		$statement = $this->db->update( $this->table, $data, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			RequestRowCache::flush( $this->table, $this->affectedRowId( $where ), $data );
			$newRow = is_array( $oldRow ) ? array_merge( $oldRow, $data ) : array();
			$this->invalidateRowObjectCache( $oldRow, $newRow, $affected );
			ObjectCache::resetRuntime();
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

		$identityWhere = $where;
		$updates       = array();
		foreach ( $data as $column => $value ) {
			$this->assertColumnName( (string) $column );
			$updates[ $column ] = Medoo::raw( '<' . $column . '> + ' . sprintf( '%.3f', (float) $value ) );
		}

		foreach ( $limits as $column => $value ) {
			$this->assertColumnName( (string) $column );
			$where[ $column . '[>=]' ] = (float) $value;
		}

		do_action( "wkr_before_{$this->object}_update", $data, $where );
		$oldRow    = $this->loadOldRowForCache( $identityWhere );
		$statement = $this->db->update( $this->table, $updates, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			// 原子加减只改数值列，不产生或消灭行，也不触碰唯一键，反查无需写入值。
			RequestRowCache::flush( $this->table, $this->affectedRowId( $where ), array() );
			$this->invalidateRowObjectCache( $oldRow, array(), $affected );
			ObjectCache::resetRuntime();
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
		$oldRow    = $this->loadOldRowForCache( $where );
		$statement = $this->db->delete( $this->table, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			RequestRowCache::flush( $this->table, $this->affectedRowId( $where ), array() );
			$this->invalidateRowObjectCache( $oldRow, array(), $affected );
			ObjectCache::resetRuntime();
			do_action( "wkr_after_{$this->object}_deleted", $where, $affected );
		}
		return $affected;
	}

	/**
	 * 写条件推断受影响行主键：委托 RequestRowCache，判定逻辑属于缓存条目身份。
	 * @param array<string, mixed> $where 写条件
	 * @return ?int 受影响行主键；null 表示无法定位
	 */
	private function affectedRowId( array $where ): ?int {
		return RequestRowCache::affectedRowId( $where, $this->primaryKey );
	}

	/**
	 * 写前读取受影响行的旧值，供精确持久缓存反推身份键。
	 * 先复用请求内整行读缓存，未命中才查库；只有写条件能定位单行时才取旧行，
	 * 批量写返回 null 交由写后整组清空兜底。同请求内写库均经 Row 并失效请求内层，
	 * 因此缓存的旧行与库一致。
	 * @param array<string, mixed> $where 写条件
	 * @return ?array<string, mixed> 旧行；未启用精确层、无法定位单行或未命中返回 null
	 */
	private function loadOldRowForCache( array $where ): ?array {
		if ( $this->rowObjectCache === null || ! $this->rowObjectCache->matchesIdentity( $where ) ) {
			return null;
		}

		$cacheKey = RequestRowCache::key( 'row', $where, null );
		$cached   = RequestRowCache::get( $this->table, $cacheKey );
		if ( $cached !== null ) {
			$oldRow = $cached['result'];
			return is_array( $oldRow ) && $oldRow !== array() ? $oldRow : null;
		}

		$oldRow = $this->db->get( $this->table, '*', $where );
		return is_array( $oldRow ) && $oldRow !== array() ? $oldRow : null;
	}

	/**
	 * 精确持久缓存的写后失效：能定位旧行时按身份逐键删除，否则整组清空兜底。
	 * @param ?array<string, mixed> $oldRow 写前读到的旧行
	 * @param array<string, mixed> $newRow 合并写入值后的新行；无新行时为空数组
	 * @param int $affected 受影响行数
	 * @return void 无返回值
	 */
	private function invalidateRowObjectCache( ?array $oldRow, array $newRow, int $affected ): void {
		if ( $this->rowObjectCache === null || $affected <= 0 ) {
			return;
		}

		if ( $oldRow === null ) {
			$this->rowObjectCache->flush();
			return;
		}

		$this->rowObjectCache->deleteIdentityKeys( $oldRow, $newRow );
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
				throw new InvalidArgumentException( "Missing required column: {$column}" );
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
			throw new InvalidArgumentException( "Invalid column name: {$column}" );
		}
	}
}
