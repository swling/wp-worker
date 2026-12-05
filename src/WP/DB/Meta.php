<?php
declare( strict_types=1 );

namespace App\WP\DB;

use App\DB\Row;

use function maybe_serialize;
use function maybe_unserialize;

/**
 * WP 元数据表基类：usermeta / postmeta 共用的 meta 语义。
 *
 * 与普通行表的区别：同一对象同一 meta_key 可有多行，value 列经 maybe_serialize /
 * maybe_unserialize 往返，数组与对象写入前序列化，读出时自动还原。通用按主键的
 * 行级 CRUD 沿用 Row 基类，本类只补 meta 的按对象读写入口。
 *
 * 子类只声明表名、主键、$object 与对象 ID 列名（usermeta 为 user_id，postmeta
 * 为 post_id）。
 */
abstract class Meta extends Row {
	// 对象 ID 列名：usermeta 为 user_id，postmeta 为 post_id。
	protected string $idColumn = '';

	/**
	 * 读取某对象的一个 meta key。
	 *
	 * @param int    $id     对象 ID（用户 ID / 文章 ID）。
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
			$row = $this->find( $where, array( 'meta_value' ) );
			return $row === null ? null : maybe_unserialize( $row['meta_value'] );
		}

		$rows = $this->select( $where, array( 'meta_value' ) );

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

		if ( ! $this->exists( $where ) ) {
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
}
