<?php
declare( strict_types=1 );

use App\DB\Table\Options;

/**
 * WordPress option 读写函数兼容层：与 WP 核心同名函数的独立服务版本。
 *
 * 仅在独立服务中使用：与 WordPress 核心同时加载会产生同名函数冲突。
 * 四个入口都是 Options 表类的薄封装，值的序列化往返由表类按 WP 语义处理，
 * 调用方与主题代码按 WP 的函数名与返回值约定使用。
 */

/**
 * 读取一个站点选项。
 *
 * @param string $option  选项名。
 * @param mixed  $default 选项不存在时的返回值，默认 false（与 WP 一致）。
 * @return mixed 选项值；不存在时为 $default。
 */
function get_option( string $option, mixed $default = false ): mixed {
	$option = trim( $option );
	if ( $option === '' ) {
		return $default;
	}

	$value = ( new Options() )->getValue( $option );

	return $value === null ? $default : $value;
}

/**
 * 更新或新增一个站点选项。
 *
 * @param string      $option   选项名。
 * @param mixed       $value    新值。
 * @param ?string     $autoload 缓存标记；null 表示保留原值，传值则一并写入。
 * @return bool 值或 autoload 发生变化返回 true，均未变化返回 false。
 */
function update_option( string $option, mixed $value, ?string $autoload = null ): bool {
	$option = trim( $option );
	if ( $option === '' ) {
		return false;
	}

	$writeAutoload = $autoload !== null;

	return ( new Options() )->setValue( $option, $value, $autoload ?? 'yes', $writeAutoload ) > 0;
}

/**
 * 仅在选项不存在时新增一个站点选项。
 *
 * @param string  $option   选项名。
 * @param mixed   $value    初始值，默认空串。
 * @param ?string $autoload 缓存标记，默认 yes。
 * @return bool 新增成功返回 true；选项已存在或名字为空返回 false。
 */
function add_option( string $option, mixed $value = '', ?string $autoload = null ): bool {
	$option = trim( $option );
	if ( $option === '' ) {
		return false;
	}

	$options = new Options();
	if ( $options->exists( array( 'option_name' => $option ) ) ) {
		return false;
	}

	return $options->setValue( $option, $value, $autoload ?? 'yes', true ) > 0;
}

/**
 * 删除一个站点选项。
 *
 * @param string $option 选项名。
 * @return bool 删除成功返回 true；选项不存在或名字为空返回 false。
 */
function delete_option( string $option ): bool {
	$option = trim( $option );
	if ( $option === '' ) {
		return false;
	}

	return ( new Options() )->deleteByName( $option ) > 0;
}
