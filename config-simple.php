<?php
declare( strict_types=1 );

/**
 * 配置模板：复制本文件为 config.php，并按实际环境填写。
 *
 *  - config.php 已被 .gitignore 排除，不会进入版本库。
 *  - host / database / username 为必填项，留空会在启动时报错提示。
 *  - 生产环境建议通过环境变量注入敏感信息，不要在文件里写死密码。
 *  - 环境变量名与原有 config.php 保持一致。
 */

return array(
	'db'  => array(
		'type'     => getenv( 'WP_DB_TYPE' ) ?: 'mysql',
		'host'     => getenv( 'WP_DB_HOST' ) ?: '',
		'database' => getenv( 'WP_DB_NAME' ) ?: '',
		'username' => getenv( 'WP_DB_USER' ) ?: '',
		'password' => getenv( 'WP_DB_PASSWORD' ) ?: '',
		'port'     => (int) ( getenv( 'WP_DB_PORT' ) ?: 3306 ),
		'charset'  => getenv( 'WP_DB_CHARSET' ) ?: 'utf8mb4',
		'prefix'   => getenv( 'WP_DB_PREFIX' ) ?: 'wp_',
	),
	'app' => array(
		'debug' => filter_var( getenv( 'APP_DEBUG' ) ?: 'false', FILTER_VALIDATE_BOOLEAN ),
	),
);
