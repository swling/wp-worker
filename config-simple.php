<?php
declare( strict_types=1 );

/**
 * 配置模板：复制本文件为 config.php，并按实际环境填写。
 *
 *  - config.php 已被 .gitignore 排除，不会进入版本库。
 *  - host / database / username 为必填项，留空会在启动时报错提示。
 *  - 各项写成 getenv( '名字' ) ?: 默认值，是为了测试时临时覆盖（隔离前缀、
 *    模拟端口故障），不必改文件；生产环境直接填写本文件即可。
 *
 * 多域名适配与 wp-config.php 同一思路：配置文件自身读取 HTTP_HOST，按域名
 * 覆盖 db / app / redis；框架代码不感知域名。未登记域名与 CLI（无 HTTP_HOST，
 * 包括 Invalidator 的独立进程）使用 return 的默认配置。
 *
 * 缓存隔离是自动的：Redis 缓存键前缀 = 配置的 namespace + 数据库标识派生的盐，
 * 域名绑不同数据库即自动隔离，无需按域名手工设置 redis.prefix。
 * Redis 连接按连接参数各持一条常驻连接，域名指向不同 Redis 服务器/库编号
 * 时交替请求只切换连接，不重复建连。
 */

$db    = array(
	'type'     => getenv( 'WP_DB_TYPE' ) ?: 'mysql',
	'host'     => getenv( 'WP_DB_HOST' ) ?: '',
	'database' => getenv( 'WP_DB_NAME' ) ?: '',
	'username' => getenv( 'WP_DB_USER' ) ?: '',
	'password' => getenv( 'WP_DB_PASSWORD' ) ?: '',
	'port'     => (int) ( getenv( 'WP_DB_PORT' ) ?: 3306 ),
	'charset'  => getenv( 'WP_DB_CHARSET' ) ?: 'utf8mb4',
	'prefix'   => getenv( 'WP_DB_PREFIX' ) ?: 'wp_',
);
$app   = array(
	'debug'              => filter_var( getenv( 'APP_DEBUG' ) ?: 'false', FILTER_VALIDATE_BOOLEAN ),
	// 纯 API 站点：开启后请求路径不再带 /api 前缀，例如 /query/post?id=1。
	'api_only'           => false,
	// 令牌有效期与续签阈值（秒）：API 请求携带有效令牌且剩余不足阈值时自动续期，
	// 新令牌经响应头 X-Renewed-Token 返回，前端替换本地保存的令牌即可。
	'token_ttl'          => (int) ( getenv( 'TOKEN_TTL' ) ?: ( 3600 * 24 * 30 ) ),
	'token_renew_before' => (int) ( getenv( 'TOKEN_RENEW_BEFORE' ) ?: ( 3600 * 24 * 7 ) ),
);
$redis = array(
	'enabled'  => filter_var( getenv( 'REDIS_ENABLED' ) ?: 'false', FILTER_VALIDATE_BOOLEAN ),
	'host'     => getenv( 'REDIS_HOST' ) ?: '127.0.0.1',
	'port'     => (int) ( getenv( 'REDIS_PORT' ) ?: 6379 ),
	'password' => getenv( 'REDIS_PASSWORD' ) ?: '',
	'database' => (int) ( getenv( 'REDIS_DB' ) ?: 0 ),
	'prefix'   => getenv( 'REDIS_PREFIX' ) ?: 'wpapi:',
	'ttl'      => (int) ( getenv( 'CACHE_TTL' ) ?: 300 ),
);

// 按域名覆盖：域名统一小写、去掉端口后精确匹配。需要时取消注释并按实际域名修改。
// 缓存随数据库自动隔离，无需改 redis.prefix。
// $host = strtolower( $_SERVER['HTTP_HOST'] ?? '' );
//
// if ( $host === 'blog.example.com' ) {
// 	$db['database'] = 'blog_db';
// 	$db['prefix']   = 'wpb_';
// }

return array(
	'db'    => $db,
	'app'   => $app,
	'redis' => $redis,
);
