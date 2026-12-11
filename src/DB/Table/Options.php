<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

use function maybe_serialize;
use function maybe_unserialize;

/**
 * WordPress options 表：站点级键值配置，option_name 唯一。
 *
 * 与 meta 表不同，一个选项名只对应一行，因此读写入口直接按 option_name 定位，
 * upsert 语义同 WP update_option。value 列同样经 maybe_serialize /
 * maybe_unserialize 往返，数组与对象写入前序列化，读出时自动还原。通用按主键
 * option_id 的行级 CRUD 沿用 Row 基类。
 */
final class Options extends Row {
	protected string $table      = 'options';
	protected string $object     = 'option';
	protected string $primaryKey = 'option_id';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'option_name' );

	/** @var array<int, string> */
	protected array $required = array( 'option_name' );

	/**
	 * 读取一个站点选项。
	 *
	 * @param string $name 选项名。
	 * @return mixed 值已经 maybe_unserialize 还原，可能是标量、数组或对象；
	 *               不存在时为 null，默认值语义由调用方用 `??` 自行处理。
	 */
	public function getValue( string $name ): mixed {
		$row = $this->find( array( 'option_name' => $name ), array( 'option_value' ) );

		return $row === null ? null : maybe_unserialize( $row['option_value'] );
	}

	/**
 * 写入站点选项：已存在则更新值，按需可一并改写 autoload；不存在则插入，
 * 同 WP update_option / add_option 的语义。
	 *
	 * @param string $name     选项名。
	 * @param mixed  $value    值；数组与对象自动序列化。
	 * @param string $autoload     插入时写入；$writeAutoload 为真时更新也写入。
	 * @param bool   $writeAutoload 更新时是否一并改写 autoload，默认保留原值。
	 * @return int 插入时为新行 option_id（大于 0）；更新时为受影响行数，值未变
	 *             时为 0，不能据此判为失败。
	 */
	public function setValue( string $name, mixed $value, string $autoload = 'yes', bool $writeAutoload = false ): int {
		$serialized = maybe_serialize( $value );

		if ( $this->exists( array( 'option_name' => $name ) ) ) {
			$updateData = array( 'option_value' => $serialized );
			if ( $writeAutoload ) {
				$updateData['autoload'] = $autoload;
			}

			return $this->update( $updateData, array( 'option_name' => $name ) );
		}

		return $this->insert(
			array(
				'option_name'  => $name,
				'option_value' => $serialized,
				'autoload'     => $autoload,
			)
		);
	}

	/**
	 * 删除一个站点选项。
	 *
	 * @param string $name 选项名。
	 * @return int 删除的行数；0 表示选项不存在。
	 */
	public function deleteByName( string $name ): int {
		return $this->delete( array( 'option_name' => $name ) );
	}
}
