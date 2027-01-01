<?php
declare( strict_types=1 );

namespace App\DB;

use App\Cache\Invalidator;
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
 * - 行缓存的全部读写与失效委托 RowObjectCache：持久化后端可用时落持久层，
 *   未配置持久化时由 ObjectCache 自身用请求内缓存兜底，本类不编写缓存处理逻辑。
 *   子类开启 $persistentRowCache 后，按主键或 $uniqueKeys 查询整行的结果由
 *   RowObjectCache 按对应键精确缓存；按对象 ID 聚合的组缓存由 Rows 子类负责；
 *   多行结果缓存由 RowObjectCache 按表代际统一处理；
 * - 写操作用 Medoo 的条件数组一次执行，不为逐行触发钩子反复查询。
 *
 * 子类只需声明 $table / $object / $primaryKey / $required，必要时覆写校验方法。
 * $object 决定钩子标签：wkr_{object}_get_data、wkr_before_{object}_insert 等；
 * 状态迁移钩子 wkr_{object}_status_changed 由 $statusColumn 声明驱动。
 * 写钩子在条件可按主键或 $uniqueKeys 定位单行时附带 $oldRow / $newRow（合并写入值，不额外查库），
 * 批量写无法定位单行时两者为 null，写后按整组清缓存兜底。
 * 无自增主键的表（如关联表）声明 $autoIncrement = false，insert 返回受影响行数；
 * $primaryKey 置空时 get() 拒绝执行，行级缓存精度由 $uniqueKeys 承担。
 *
 * 返回值约定（调用方据此判断成功与否）：
 * - 读方法命中返回行数组，未命中返回 null / 空数组；各方法注明哪些情况与失败无法区分。
 * - 写方法返回正整数表示成功（主键或受影响行数），0 表示未写入；update / delete 的 0
 *   不等于失败，MySQL 值未变时也会返回 0。
 * - 必填列缺失、参数非法抛 InvalidArgumentException；SQL 错误由 Medoo 抛 PDOException。
 *   这两类都不会被转成 0 / null，调用方无需从返回值里猜失败原因。
 */
class Row {
	/** 批量预取单条 IN 查询的 ID 上限。 */
	protected const PRIME_CHUNK_SIZE = 100;

	// 子类配置：表名不含前缀；object 用于钩子标签；required 为插入必填列。
	protected string $table        = '';
	protected string $object       = '';
	protected string $primaryKey   = 'ID';
	/** 状态列名；声明后写库时按新旧值变化发出 wkr_{object}_status_changed，空串表示不参与。 */
	protected string $statusColumn = '';

	/** 表是否有自增主键；无自增列的表（如复合主键关联表）声明 false，insert 返回受影响行数。 */
	protected bool $autoIncrement = true;

	/**
	 * 可以唯一定位一行的字段，作为行级缓存的查询入口（对齐 wnd WPDB_Row 的 object_cache_fields）。
	 * 单个字段就能定位一行时填字段名；需要多个字段联合定位时填字段名数组。
	 * 只有字段组合真正唯一、且写入后能正确清除对应缓存时才声明；
	 * 普通索引或可能对应多行的字段不能声明，否则会读到脏数据。
	 * @var array<int, string|array<int, string>>
	 */
	protected array $uniqueKeys = array();

	/**
	 * 是否启用行级精确持久缓存（对齐 wnd WPDB_Row_Cache::$object_cache_fields）。
	 * 启用后按主键与 $uniqueKeys 查询整行的结果写入 RowObjectCache，写库时按旧行与新行
	 * 算出对应的缓存键逐条删除；只有字段组合真正唯一、且写路径能正确清理的表才开启。
	 */
	protected bool $persistentRowCache = true;

	/**
	 * 是否启用多行结果缓存（select / queryByFieldIds）。
	 * 按表代际整体失效，默认开启；高频写或已有更精细缓存的表显式关闭。
	 */
	protected bool $persistentSelectCache = true;

	/** @var RowObjectCache 本表行级与多行结果缓存的读写入口 */
	private RowObjectCache $rowObjectCache;

	/** @var array<int, string> */
	protected array $required = array();

	protected LoggedMedoo $db;

	/**
	 * @param array<string, mixed> $options 可选表声明覆盖（table / object / primaryKey / required 等），
	 *                                       供组合 Row 的表类按子类配置注入，普通子类仍用属性声明。
	 */
	public function __construct( array $options = array() ) {
		foreach ( $options as $key => $value ) {
			if ( ! property_exists( $this, $key ) ) {
				continue;
			}
			$this->$key = $value;
		}

		global $wpdb;
		$this->db = $wpdb->medoo();

		$this->rowObjectCache = new RowObjectCache(
			$this->table,
			array(
				'row_cache'    => $this->persistentRowCache,
				'select_cache' => $this->persistentSelectCache,
				'primary_key'  => $this->primaryKey,
				'unique_keys'  => $this->uniqueKeys,
			)
		);
	}

	// ------------------------------------------------------------------
	// 读：主键 / 单条件 / 多条件，挂 get 过滤器允许外部短路。
	// ------------------------------------------------------------------

	/**
	 * 按主键查单行；开启 $persistentRowCache 时 find() 走行级精确缓存。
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
	 * 查单行。过滤器非 null 的返回值直接作为结果，不再查库（短路钩子的意义就是省查询）。
	 *
	 * 开启 $persistentRowCache 后，按主键或唯一键的查询走 RowObjectCache：底层由
	 * ObjectCache 提供持久化与未配置时的请求内兜底，写库后按对应的缓存键精确失效。
	 * 查询与缓存始终取全列，$columns 只过滤输出，不参与查询与缓存键。
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns 输出列白名单，默认取全部列。
	 * @return ?array<string, mixed> 命中为关联数组；null 表示未命中，或过滤器返回了非数组值。
	 *                                注意：Medoo 查询失败时也返回 false 并被归一为 null，
	 *                                但 PDO 抛错模式下真正的 SQL 错误会以异常中断，不会走这里。
	 */
	public function find( array $where, ?array $columns = null ): ?array {
		$filtered = apply_filters( "wkr_{$this->object}_get_data", null, $where );
		if ( $filtered !== null ) {
			return is_array( $filtered ) ? $filtered : null;
		}

		$cached = $this->rowObjectCache->getRow( $where );
		if ( $cached !== null ) {
			return static::filterColumns( $cached, $columns );
		}

		$rowData = $this->db->get( $this->table, '*', $where );
		$rowData = is_array( $rowData ) && $rowData !== array() ? $rowData : null;

		if ( $rowData !== null ) {
			$this->rowObjectCache->setRow( $where, $rowData );
		}

		return $rowData === null ? null : static::filterColumns( $rowData, $columns );
	}

	/**
	 * 查多行。where 支持 Medoo 的 ORDER / LIMIT 等控制键；声明 $persistentSelectCache 的
	 * 表走多行结果缓存（按表代际整体失效），其余表直接查库。
	 * 查询与缓存始终取全列，$columns 只过滤输出，不参与查询与缓存键。
	 * 列表接口另有 QueryApi 的 QueryCache 按依赖表代际缓存整份响应。
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns 输出列白名单，默认取全部列。
	 * @return array<int, array<string, mixed>> 命中为行数组；空数组表示未命中或查询失败，
	 *                                          两者无法从返回值区分。命中与否一律用 empty() 判断。
	 */
	public function select( array $where = array(), ?array $columns = null ): array {
		$found = false;
		$rows  = $this->rowObjectCache->getSelectRows( $where, $found );
		if ( $found ) {
			return static::filterSelectColumns( $rows, $columns );
		}

		$rows = $this->db->select( $this->table, '*', $where );
		$rows = is_array( $rows ) ? $rows : array();

		if ( $rows !== array() ) {
			$this->rowObjectCache->setSelectRows( $where, $rows );
		}

		return static::filterSelectColumns( $rows, $columns );
	}

	/**
	 * 按列白名单过滤单行输出；null 表示保留全列。
	 *
	 * @param array<string, mixed> $row 全列行数据。
	 * @param ?array<int, string> $columns 输出列白名单。
	 * @return array<string, mixed> 过滤后的行。
	 */
	private static function filterColumns( array $row, ?array $columns ): array {
		if ( $columns === null ) {
			return $row;
		}

		return array_intersect_key( $row, array_flip( $columns ) );
	}

	/**
	 * 按列白名单过滤多行输出；null 表示原样返回。
	 *
	 * @param array<int, array<string, mixed>> $rows 全列行数组。
	 * @param ?array<int, string> $columns 输出列白名单。
	 * @return array<int, array<string, mixed>> 过滤后的行数组。
	 */
	private static function filterSelectColumns( array $rows, ?array $columns ): array {
		if ( $columns === null ) {
			return $rows;
		}

		return array_map(
			static fn ( array $row ): array => static::filterColumns( $row, $columns ),
			$rows
		);
	}

	/**
	 * 按指定字段的 ID 数组一次查出多行，替代逐条单条件查询。
	 *
	 * 空值被过滤，ID 去重后只发一条 IN 查询；底层走 select()，复用多行结果缓存。
	 * 不附带排序：需要顺序的调用方改用 select() 自行声明 ORDER。
	 *
	 * @param string $field 构造 IN 条件的列名
	 * @param array<int, mixed> $ids 待查 ID，去重并过滤空值后进入 IN 条件
	 * @param ?array<int, string> $columns 输出列白名单，null 表示保留全列。
	 * @return array<int, array<string, mixed>> 命中的行数组，供调用方按字段批量取行；空数组表示没有有效 ID 或未命中。
	 */
	public function queryByFieldIds( string $field, array $ids, ?array $columns = null ): array {
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids === array() ) {
			return array();
		}

		return $this->select( array( $field => $ids ), $columns );
	}

	/**
	 * 按字段批量预取并填充行级精确缓存；后续单条身份读直接命中，不再查库。
	 *
	 * 先按身份批量读已缓存的行，只查未命中的 ID；只写行级缓存、不写 select 多行结果缓存，
	 * 避免预取批次不同造成冗余写入。空结果不缓存，与行级缓存口径一致。
	 *
	 * @param string $field 字段名。
	 * @param array<int, mixed> $ids ID 数组。
	 * @return void 无返回值。
	 */
	public function primeRowsByIds( string $field, array $ids ): void {
		if ( ! $this->persistentRowCache ) {
			return;
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids === array() ) {
			return;
		}

		$hitIds = array();
		foreach ( $this->rowObjectCache->getRowsByIdentity( $field, $ids ) as $row ) {
			if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ) {
				$hitIds[ (string) $row[ $field ] ] = true;
			}
		}

		$missing = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $hitIds[ (string) $id ] ) ) {
				$missing[] = $id;
			}
		}

		if ( $missing === array() ) {
			return;
		}

		foreach ( array_chunk( $missing, static::PRIME_CHUNK_SIZE ) as $chunk ) {
			$rows = $this->db->select( $this->table, '*', array( $field => $chunk ) );
			if ( ! is_array( $rows ) ) {
				continue;
			}

			$this->rowObjectCache->setRowsByIdentity( $rows );
		}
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

		// 无自增主键的表拿不到 lastInsertId（恒为 0），改用受影响行数判定成功。
		$id = $this->autoIncrement ? (int) $this->db->id() : $statement->rowCount();

		Invalidator::incrementTableGeneration( $this->table );
		// 新建的写前状态恒为 null；状态列未声明或本次未写该列时由 notifyStatusChange() 跳过。
		$this->notifyStatusChange( $id, null, $data );
		do_action( "wkr_after_{$this->object}_inserted", $id, $data );
		return $id;
	}

	/**
	 * 按条件更新，返回受影响行数。where 为空时拒绝执行，避免误改全表。
	 *
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where 身份定位条件，参与旧行读取、缓存精确失效与钩子参数
	 * @param array<string, mixed> $guard 额外的原子守卫条件，只并入 SQL 的 WHERE，不参与身份判定
	 * @return int 实际改动的行数。0 表示没有行被改动，来源包括条件未命中、MySQL 值未变、
	 *             过滤器改写后数据为空、where 为空；执行失败（statement 为 null）也返回 0。
	 *             因此 0 不能判为失败，是否执行成功需另查数据确认。
	 */
	public function update( array $data, array $where, array $guard = array() ): int {
		$data = apply_filters( "wkr_{$this->object}_update_data", $data, $where );
		if ( ! is_array( $data ) || $data === array() || $where === array() ) {
			return 0;
		}

		// 先读旧行再触发 before，让钩子与缓存失效共用同一份写前快照，不额外查库。
		$oldRow = $this->rowObjectCache->loadOldRow(
			$where,
			fn () => $this->db->get( $this->table, '*', $where )
		);
		$newRow = static::mergeRow( $oldRow, $data );

		do_action( "wkr_before_{$this->object}_update", $data, $where, $oldRow );
		// $guard 只参与 SQL 的原子条件比对，不并入身份条件，避免行级精确缓存退化为整组 flush。
		$sqlWhere  = $guard === array() ? $where : array_merge( $where, $guard );
		$statement = $this->db->update( $this->table, $data, $sqlWhere );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::incrementTableGeneration( $this->table );
			$this->rowObjectCache->cleanAfterWrite( $oldRow, $data, $affected );
			$rowId = $newRow === null ? 0 : (int) ( $newRow[ $this->primaryKey ] ?? 0 );
			$this->notifyStatusChange( $rowId, $oldRow, $newRow );
			do_action( "wkr_after_{$this->object}_updated", $where, $data, $affected, $oldRow, $newRow );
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

		// 先读旧行再触发 before，让钩子与缓存失效共用同一份写前快照，不额外查库。
		$oldRow = $this->rowObjectCache->loadOldRow(
			$identityWhere,
			fn () => $this->db->get( $this->table, '*', $identityWhere )
		);

		do_action( "wkr_before_{$this->object}_update", $data, $where, $oldRow );
		$statement = $this->db->update( $this->table, $updates, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::incrementTableGeneration( $this->table );
			// 原子加减只改数值列，不产生或消灭行，也不触碰唯一键，反查无需写入值。
			$this->rowObjectCache->cleanAfterWrite( $oldRow, array(), $affected );
			// $data 是增量而非列值，无法合并出写后整行，故 $newRow 传 null。
			do_action( "wkr_after_{$this->object}_updated", $where, $data, $affected, $oldRow, null );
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

		// 先读旧行再触发 before，让钩子与缓存失效共用同一份写前快照，不额外查库。
		$oldRow = $this->rowObjectCache->loadOldRow(
			$where,
			fn () => $this->db->get( $this->table, '*', $where )
		);
		do_action( "wkr_before_{$this->object}_delete", $where, $oldRow );
		$statement = $this->db->delete( $this->table, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::incrementTableGeneration( $this->table );
			$this->rowObjectCache->cleanAfterWrite( $oldRow, array(), $affected );
			do_action( "wkr_after_{$this->object}_deleted", $where, $affected, $oldRow );
		}
		return $affected;
	}

	// ------------------------------------------------------------------
	// 写钩子载荷。
	// ------------------------------------------------------------------

	/**
	 * 合并写前旧行与本次写入值，得到写后整行供钩子消费，不额外查库。
	 *
	 * @param ?array<string, mixed> $oldRow 写前整行；无法定位单行时为 null。
	 * @param array<string, mixed> $data 本次写入的列值。
	 * @return ?array<string, mixed> 合并后的写后整行；$oldRow 为 null 时返回 null。
	 */
	private static function mergeRow( ?array $oldRow, array $data ): ?array {
		return $oldRow === null ? null : array_merge( $oldRow, $data );
	}

	/**
	 * 取行的状态列值并归一为字符串，供状态迁移比较使用。
	 *
	 * @param ?array<string, mixed> $row 行数据。
	 * @param string $column 状态列名。
	 * @return ?string 状态值；缺列或值为 null 时返回 null。
	 */
	private static function statusValue( ?array $row, string $column ): ?string {
		if ( $row === null ) {
			return null;
		}
		if ( ! array_key_exists( $column, $row ) || $row[ $column ] === null ) {
			return null;
		}

		return (string) $row[ $column ];
	}

	/**
	 * 写库成功后按声明的状态列发出迁移通知，让订阅方据旧态与新态编排后续流程。
	 * 状态列未声明、无法定位单行或新旧值相同时不触发。
	 *
	 * @param int $id 写中行的主键；无主键的表或未定位到主键时为 0。
	 * @param ?array<string, mixed> $oldRow 写前整行；insert 时为 null。
	 * @param ?array<string, mixed> $newRow 合并写入值后的整行；insert 时为写入数据，批量写为 null。
	 * @return void 无返回值。
	 */
	private function notifyStatusChange( int $id, ?array $oldRow, ?array $newRow ): void {
		if ( $this->statusColumn === '' || $newRow === null ) {
			return;
		}

		$oldStatus = static::statusValue( $oldRow, $this->statusColumn );
		$newStatus = static::statusValue( $newRow, $this->statusColumn );
		if ( $oldStatus === $newStatus ) {
			return;
		}

		do_action( "wkr_{$this->object}_status_changed", $id, $oldStatus, $newStatus, $oldRow, $newRow );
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
