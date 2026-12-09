<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\Options;
use InvalidArgumentException;

/**
 * 站点配置写入服务：选项名唯一，写入沿用 Options 的 upsert 语义。
 */
final class OptionService extends AbstractService {
	/**
	 * 写入一个选项。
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
		return ( new Options() )->deleteByName( $this->normalizeText( $name ) );
	}
}
