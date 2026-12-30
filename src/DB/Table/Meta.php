<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Rows;

use function maybe_serialize;
use function maybe_unserialize;

/**
 * WP 元数据表基类：usermeta / postmeta / commentmeta / termmeta 共用的 meta 语义。
 *
 * 与普通行表的区别：同一对象同一 meta_key 可有多行，value 列经 maybe_serialize /
 * maybe_unserialize 往返，数组与对象写入前序列化，读出时自动还原。通用按主键的
 * 行级 CRUD 由 Rows 组合的 Row 实例承担，本类只补 meta 的按对象读写入口。
 *
 * 子类只声明表名、主键、$object、对象 ID 列名（usermeta 为 user_id，postmeta
 * 为 post_id，commentmeta 为 comment_id，termmeta 为 term_id）与 CACHE_GROUP；
 * Rows 构造时统一组合 Row，并直接用 CACHE_GROUP 与 idColumn 声明组缓存失效。
 * wnd-frontend 在四类对象上的 wnd_meta 都用关联数组存放多组数据，写入子键的
 * setWndMeta() 也在这里统一实现；写库成功后由 Rows 按对象 ID 失效
 * MetaDataLoader 的缓存组键。
 */
abstract class Meta extends Rows {
	/** 同一对象同一 meta_key 可有多行，行身份不唯一，不启用行级精确缓存。 */
	protected bool $persistentRowCache = false;

	/**
	 * 读取某对象的一个 meta key。
	 *
	 * @param int    $id     对象 ID（user / post / comment / term ID）。
	 * @param string $key    meta 键名。
	 * @param bool   $single true 返回第一行的值，未命中为 null；false 返回该键
	 *                       全部行的值组成的数组，可能为空数组。
	 * @return mixed 值已经 maybe_unserialize 还原，可能是标量、数组或对象；
	 *               仅 $single 为 true 且未命中时为 null。
	 */
	public function getValue( int $id, string $key, bool $single = true ): mixed {
		$where = array(
			$this->idColumn => $id,
			'meta_key'      => $key,
		);

		if ( $single ) {
			$row = $this->row->find( $where, array( 'meta_value' ) );
			return $row === null ? null : maybe_unserialize( $row['meta_value'] );
		}

		$rows = $this->row->select( $where, array( 'meta_value' ) );

		return array_map(
			static fn ( array $row ): mixed => maybe_unserialize( $row['meta_value'] ),
			$rows
		);
	}

	/**
	 * 写入 meta：该键已有行则全部更新为同一个值，没有则插入一行，同 WP
	 * update_*_meta 的 upsert 语义。
	 *
	 * @param int    $id    对象 ID。
	 * @param string $key   meta 键名。
	 * @param mixed  $value 值；数组与对象自动序列化。
	 * @return int 插入时为新行 meta 主键（大于 0）；更新时为受影响行数，值未变
	 *             时为 0，不能据此判为失败。
	 */
	public function setValue( int $id, string $key, mixed $value ): int {
		$where = array(
			$this->idColumn => $id,
			'meta_key'      => $key,
		);

		if ( ! $this->row->exists( $where ) ) {
			return $this->insert(
				array(
					$this->idColumn => $id,
					'meta_key'      => $key,
					'meta_value'    => maybe_serialize( $value ),
				)
			);
		}

		return $this->update( array( 'meta_value' => maybe_serialize( $value ) ), $where );
	}

	/**
	 * 删除某对象一个 meta key 的全部行。
	 *
	 * @param int    $id  对象 ID。
	 * @param string $key meta 键名。
	 * @return int 删除的行数；0 表示没有匹配行。
	 */
	public function deleteValue( int $id, string $key ): int {
		return $this->delete(
			array(
				$this->idColumn => $id,
				'meta_key'      => $key,
			)
		);
	}

	/**
	 * 读取 wnd_meta 数组中的一组数据（四类对象通用）。
	 *
	 * wnd_meta 行不存在或值不是数组时按空处理，子键不存在返回 null；需要 wnd
	 * 插件的空串默认值语义时用 `?? ''`。要读整组数组仍用
	 * getValue( $objectId, 'wnd_meta' )。
	 *
	 * @param int    $objectId 对象 ID（user / post / comment / term ID）。
	 * @param string $key      wnd_meta 数组内的子键。
	 * @return mixed 子键对应的值（已经序列化还原），不存在时为 null。
	 */
	public function getWndMeta( int $objectId, string $key ): mixed {
		$wndMeta = $this->getValue( $objectId, 'wnd_meta' );

		return is_array( $wndMeta ) ? ( $wndMeta[ $key ] ?? null ) : null;
	}

	/**
	 * 删除 wnd_meta 数组中的一组数据（四类对象通用）。
	 *
	 * 子键不存在时不写库。删掉最后一个子键后数组为空，会删除整个 wnd_meta 行，
	 * 与 wnd-frontend 的 delete_wnd_meta 行为一致，不留空数组行。
	 *
	 * @param int    $objectId 对象 ID（user / post / comment / term ID）。
	 * @param string $key      wnd_meta 数组内的子键。
	 * @return int 成功时为受影响行数；子键不存在、wnd_meta 值不是数组时为 0。
	 */
	public function deleteWndMeta( int $objectId, string $key ): int {
		$wndMeta = $this->getValue( $objectId, 'wnd_meta' );
		if ( ! is_array( $wndMeta ) ) {
			return 0;
		}
		if ( ! array_key_exists( $key, $wndMeta ) ) {
			return 0;
		}

		unset( $wndMeta[ $key ] );

		if ( $wndMeta === array() ) {
			return $this->deleteValue( $objectId, 'wnd_meta' );
		}

		return $this->setValue( $objectId, 'wnd_meta', $wndMeta );
	}

	/**
	 * 写入 wnd_meta 数组中的一组数据（四类对象通用）。
	 *
	 * wnd_meta 是 wnd-frontend 的特殊 meta：单个 meta 行的值是一个关联数组，
	 * 按子键存放多组数据（user 侧如 avatar_url / locale，post 侧如 file / sku）。
	 * 本方法读取现有数组、合并指定子键后写回，保留同一数组里的其他数据；新值与
	 * 旧值相同时不写库。
	 *
	 * @param int    $objectId 对象 ID（user / post / comment / term ID）。
	 * @param string $key      wnd_meta 数组内的子键。
	 * @param mixed  $value    值；数组与对象由 setValue() 负责序列化。
	 * @return int 新写入时为 meta 主键；值未变时为 0。
	 */
	public function setWndMeta( int $objectId, string $key, mixed $value ): int {
		$wndMeta = $this->getValue( $objectId, 'wnd_meta' );
		$wndMeta = is_array( $wndMeta ) ? $wndMeta : array();

		if ( ( $wndMeta[ $key ] ?? null ) === $value ) {
			return 0;
		}

		$wndMeta[ $key ] = $value;

		return $this->setValue( $objectId, 'wnd_meta', $wndMeta );
	}
}
