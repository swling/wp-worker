<?php
declare( strict_types=1 );

namespace App\DB;

use App\Cache\ObjectCache;
use App\DB\Row;

/**
 * 同一张表中共享一个身份属性的多行数据基类（对齐 wnd WPDB_Rows）。
 *
 * 典型情形是 wp_post_meta（共同属性 post_id）、wp_user_meta（共同属性 user_id）：
 * 一个身份下有多行数据，由 Loader 聚合成整组缓存（键为身份值，组名为业务缓存组），
 * 写入时按身份字段精确删除对应组键，无法定位时整组清空兜底。
 *
 * 与插件一样采用组合而非继承：本类持有 $row 处理单行 CRUD 与行级精确缓存，自身只负责
 * 组缓存的声明与写后失效；行操作经 $row 调用，写后由本类的 insert / update / delete 包装
 * 清理组键，子类无需重复写失效规则。
 *
 * 继承本类的表（如 Meta）写库必须经本类的 insert / update / delete（含子类业务方法），
 * 不得直接调用 $row 的写方法，否则组键不会失效；$row 只供读取。
 */
abstract class Rows {
	/** 按对象 ID 组织的缓存组名，由子类覆写声明。 */
	public const CACHE_GROUP = '';

	/** 单行操作实例（对齐 WPDB_Rows::$wpdb_row），只供读，写须经本类包装。 */
	public readonly Row $row;

	/** 单行表配置，由子类声明，构造时统一注入 Row。 */
	protected string $table      = '';
	protected string $object     = '';
	protected string $primaryKey = 'ID';

	/** @var array<int, string> */
	protected array $required = array();

	/** 行级精确缓存与多行结果缓存开关，构造时注入组合的 Row。 */
	protected bool $persistentRowCache    = true;
	protected bool $persistentSelectCache = true;

	/** 共同属性列名（对齐 WPDB_Rows::$object_id_column），如 post_id / user_id。 */
	protected string $idColumn = '';

	/**
	 * 行级精确缓存的身份字段（主键之外的唯一键），由需要行级缓存的子类声明。
	 * @var array<int, string|array<int, string>>
	 */
	protected array $uniqueKeys = array();

	public function __construct() {
		$this->instanceRow();
	}

	/**
	 * 共同属性列名，供 MetaDataLoader 等组缓存消费方读取。
	 *
	 * @return string 身份列名；未声明时为空字符串。
	 */
	public function getIdColumn(): string {
		return $this->idColumn;
	}

	/**
	 * 按身份字段组织的 Loader 组缓存名，供 MetaDataLoader 读取。
	 *
	 * @return string 缓存组名；未声明时为空字符串。
	 */
	public function getObjectCacheGroup(): string {
		return static::CACHE_GROUP;
	}

	/**
	 * 按子类声明生成单行操作实例（对齐 WPDB_Rows::instance_wpdb_row()）。
	 *
	 * @return void 无返回值。
	 */
	protected function instanceRow(): void {
		$this->row = new Row(
			array(
				'table'                 => $this->table,
				'object'                => $this->object,
				'primaryKey'            => $this->primaryKey,
				'required'              => $this->required,
				'uniqueKeys'            => $this->uniqueKeys,
				'persistentRowCache'    => $this->persistentRowCache,
				'persistentSelectCache' => $this->persistentSelectCache,
			)
		);
	}

	/**
	 * 插入一行后按身份字段失效组缓存。
	 *
	 * @param array<string, mixed> $data 插入数据。
	 * @return int 新行主键或受影响行数；0 表示未写入。
	 */
	public function insert( array $data ): int {
		$id = $this->row->insert( $data );
		if ( $id > 0 ) {
			$this->cleanGroupCache( $this->getIdentityIds( $data ) );
		}
		return $id;
	}

	/**
	 * 按条件更新后按身份字段失效组缓存；条件与数据都定位不到身份时写前反查旧行。
	 *
	 * @param array<string, mixed> $data 更新数据。
	 * @param array<string, mixed> $where 更新条件。
	 * @return int 受影响行数；0 表示未改动行。
	 */
	public function update( array $data, array $where ): int {
		$ids = array_merge( $this->getIdentityIds( $where ), $this->getIdentityIds( $data ) );
		if ( $ids === array() && $this->usesGroupCache() ) {
			$ids = $this->resolveObjectIds( $where );
		}

		$affected = $this->row->update( $data, $where );
		if ( $affected > 0 ) {
			$this->cleanGroupCache( $ids );
		}
		return $affected;
	}

	/**
	 * 按条件删除后按身份字段失效组缓存；条件定位不到身份时写前反查旧行。
	 *
	 * @param array<string, mixed> $where 删除条件。
	 * @return int 受影响行数；0 表示未删除行。
	 */
	public function delete( array $where ): int {
		$ids = $this->getIdentityIds( $where );
		if ( $ids === array() && $this->usesGroupCache() ) {
			$ids = $this->resolveObjectIds( $where );
		}

		$affected = $this->row->delete( $where );
		if ( $affected > 0 ) {
			$this->cleanGroupCache( $ids );
		}
		return $affected;
	}

	/**
	 * 是否启用了按身份字段组织的组缓存。
	 *
	 * @return bool 启用返回 true。
	 */
	private function usesGroupCache(): bool {
		return static::CACHE_GROUP !== '' && $this->idColumn !== '';
	}

	/**
	 * 把身份字段值归一化为去重的对象 ID 列表；无法提取时返回空数组。
	 *
	 * @param mixed $value 身份字段值，标量或数组。
	 * @return array<int, int> 对象 ID 列表；任一元素非标量或输入为空时返回空数组。
	 */
	private function normalizeIds( mixed $value ): array {
		if ( is_scalar( $value ) ) {
			return array( (int) $value );
		}

		if ( ! is_array( $value ) || $value === array() ) {
			return array();
		}

		$ids = array();
		foreach ( $value as $id ) {
			if ( ! is_scalar( $id ) ) {
				return array();
			}
			$ids[] = (int) $id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * 从写入数据或条件中直接提取身份值；无法提取时返回空数组。
	 *
	 * @param array<string, mixed> $criteria 写入数据或写条件。
	 * @return array<int, int> 对象 ID 列表。
	 */
	private function getIdentityIds( array $criteria ): array {
		if ( ! $this->usesGroupCache() ) {
			return array();
		}

		return $this->normalizeIds( $criteria[ $this->idColumn ] ?? null );
	}

	/**
	 * 按主键等非身份条件写前反查旧行，取回涉及的对象 ID；走 Row::select 的多行结果缓存。
	 *
	 * @param array<string, mixed> $where 写条件。
	 * @return array<int, int> 对象 ID 列表；查不到或值异常时返回空数组。
	 */
	private function resolveObjectIds( array $where ): array {
		if ( $where === array() ) {
			return array();
		}

		$rows = $this->row->select( $where, array( $this->idColumn ) );
		$ids  = array();
		foreach ( $rows as $row ) {
			$parsed = $this->normalizeIds( $row[ $this->idColumn ] ?? null );
			if ( $parsed === array() ) {
				return array();
			}
			$ids = array_merge( $ids, $parsed );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * 按涉及的对象 ID 精确删除组键，定位不到或身份值无效时整组清空兜底。
	 *
	 * @param array<int, int> $ids 对象 ID 列表。
	 * @return void 无返回值。
	 */
	private function cleanGroupCache( array $ids ): void {
		if ( ! $this->usesGroupCache() ) {
			return;
		}

		if ( $ids === array() ) {
			ObjectCache::flushGroup( static::CACHE_GROUP );
			return;
		}

		foreach ( $ids as $id ) {
			if ( $id <= 0 ) {
				ObjectCache::flushGroup( static::CACHE_GROUP );
				return;
			}
			ObjectCache::delete( $id, static::CACHE_GROUP );
		}
	}
}
