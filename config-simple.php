<?php
declare( strict_types=1 );

/**
 * 配置模板：复制本文件为 config.php，并按实际环境填写。
 *
 *  - config.php 已被 .gitignore 排除，不会进入版本库。
 *  - host / database / username 为必填项，留空会在启动时报错提示。
 *  - 各项写成 getenv( '名字' ) ?: 默认值，是为了测试时临时覆盖（隔离前缀、
 *    模拟端口故障），不必改文件；生产环境直接填写本文件即可。
 */

return array(
	'db'    => array(
		'type'     => getenv( 'WP_DB_TYPE' ) ?: 'mysql',
		'host'     => getenv( 'WP_DB_HOST' ) ?: '',
		'database' => getenv( 'WP_DB_NAME' ) ?: '',
		'username' => getenv( 'WP_DB_USER' ) ?: '',
		'password' => getenv( 'WP_DB_PASSWORD' ) ?: '',
		'port'     => (int) ( getenv( 'WP_DB_PORT' ) ?: 3306 ),
		'charset'  => getenv( 'WP_DB_CHARSET' ) ?: 'utf8mb4',
		'prefix'   => getenv( 'WP_DB_PREFIX' ) ?: 'wp_',
	),
	'app'   => array(
		'debug' => filter_var( getenv( 'APP_DEBUG' ) ?: 'false', FILTER_VALIDATE_BOOLEAN ),
	),
	'redis' => array(
		'enabled'  => filter_var( getenv( 'REDIS_ENABLED' ) ?: 'false', FILTER_VALIDATE_BOOLEAN ),
		'host'     => getenv( 'REDIS_HOST' ) ?: '127.0.0.1',
		'port'     => (int) ( getenv( 'REDIS_PORT' ) ?: 6379 ),
		'password' => getenv( 'REDIS_PASSWORD' ) ?: '',
		'database' => (int) ( getenv( 'REDIS_DB' ) ?: 0 ),
		'prefix'   => getenv( 'REDIS_PREFIX' ) ?: 'wpapi:',
		'ttl'      => (int) ( getenv( 'CACHE_TTL' ) ?: 300 ),
	),
);
