<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\Options;
use InvalidArgumentException;

/**
 * 站点配置写入服务：显式新建与更新分开裁决，另保留 Options 的 upsert 兼容入口。
 */
final class OptionService extends AbstractService {
	/**
	 * 新建选项：同名选项已存在时拒绝，避免静默覆盖。
	 *
	 * @param string $name     选项名
	 * @param mixed  $value    选项值，由 Options 表类负责序列化
	 * @param string $autoload yes 随 WP 全量加载，no 按需读取
	 * @return int 新选项 ID
	 */
	public function insert( string $name, mixed $value, string $autoload = 'yes' ): int {
		$name = $this->normalizeText( $name );
		if ( $name === '' ) {
			throw new InvalidArgumentException( 'option name is required' );
		}

		$options = new Options();
		if ( $options->exists( array( 'option_name' => $name ) ) ) {
			throw new InvalidArgumentException( 'option name already exists' );
		}

		return $options->setValue( $name, $value, $autoload );
	}

	/**
	 * 更新已存在的选项，autoload 非空时一并改写，否则保留原值。
	 *
	 * @param string  $name     选项名
	 * @param mixed   $value    选项值，由 Options 表类负责序列化
	 * @param ?string $autoload 要改写的 autoload，null 表示不修改
	 * @return int 受影响行数，值未变时可能为 0
	 */
	public function update( string $name, mixed $value, ?string $autoload = null ): int {
		$name = $this->normalizeText( $name );
		if ( $name === '' ) {
			throw new InvalidArgumentException( 'option name is required' );
		}

		$options = new Options();
		if ( ! $options->exists( array( 'option_name' => $name ) ) ) {
			throw new InvalidArgumentException( 'option not found' );
		}

		return $options->setValue( $name, $value, $autoload ?? 'yes', $autoload !== null );
	}

	/**
	 * 写入一个选项，沿用 WordPress update_option 的 upsert 语义。
	 *
	 * @param string $name     选项名
	 * @param mixed  $value    选项值，由 Options 表类负责序列化
	 * @param string $autoload 仅新建时生效
	 * @return int 插入的选项 ID 或更新影响行数
	 */
	public function setValue( string $name, mixed $value, string $autoload = 'yes' ): int {
		$name = $this->normalizeText( $name );
		if ( $name === '' ) {
			throw new InvalidArgumentException( 'option name is required' );
		}

		$autoload = $this->normalizeText( $autoload );
		if ( $autoload === '' ) {
			$autoload = 'yes';
		}

		return ( new Options() )->setValue( $name, $value, $autoload );
	}

	/**
	 * 删除一个选项。
	 *
	 * @param string $name 选项名
	 * @return int 删除的行数
	 */
	public function delete( string $name ): int {
		$options = new Options();
		$name    = $this->normalizeText( $name );
		if ( ! $options->exists( array( 'option_name' => $name ) ) ) {
			throw new InvalidArgumentException( 'option not found' );
		}

		return $options->deleteByName( $name );
	}
}
