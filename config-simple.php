<?php
declare( strict_types=1 );

/**
 * 配置模板：复制本文件为 config.php，并按实际环境填写。
 *
 *  - config.php 已被 .gitignore 排除，不会进入版本库。
 *  - host / database / username 为必填项，留空会在启动时报错提示。
 *  - 各项写成 getenv( '名字' ) ?: 默认值，是为了测试时临时覆盖（隔离前缀等），
 *    不必改文件；生产环境直接填写本文件即可。
 *
 * 多域名适配与 wp-config.php 同一思路：配置文件自身读取 HTTP_HOST，按域名
 * 覆盖 db / app / cache；框架代码不感知域名。未登记域名与 CLI（无 HTTP_HOST，
 * 包括 Invalidator 的独立进程）使用 return 的默认配置。
 *
 * 缓存隔离是自动的：缓存键前缀 = 配置的 prefix + 数据库标识派生的盐，
 * 域名绑不同数据库即自动隔离，无需按域名手工设置 cache.prefix。
 * Redis 连接参数默认写在 RedisConnection 类内；指向非默认 Redis 时在
 * default-hooks.php 用 wkr_redis_connection_params 钩子覆盖。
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
	// 前端所有 URL 的根基，如 https://example.com；留空则按当前请求的 HTTP_HOST 推导。
	'home_url'           => getenv( 'HOME_URL' ) ?: '',
	// 令牌有效期与续签阈值（秒）：剩余有效期不足阈值时自动续签并写 cookie，
	// 阈值必须小于有效期，否则每次请求都会续签、每次响应都会写 Set-Cookie。
	'token_ttl'          => (int) ( getenv( 'TOKEN_TTL' ) ?: ( 3600 * 24 * 30 ) ),
	'token_renew_before' => (int) ( getenv( 'TOKEN_RENEW_BEFORE' ) ?: ( 3600 * 24 * 7 ) ),
	// 令牌签名密钥：填 32 字节随机串（php -r 'echo bin2hex(random_bytes(32));'），留空则回退由数据库密码派生。
	'token_secret'       => getenv( 'TOKEN_SECRET' ) ?: '',
);
$cache = array(
	'enabled' => filter_var( getenv( 'CACHE_ENABLED' ) ?: 'false', FILTER_VALIDATE_BOOLEAN ),
	'prefix'  => getenv( 'CACHE_PREFIX' ) ?: 'wkr:',
	'ttl'     => getenv( 'CACHE_TTL' ) !== false ? (int) getenv( 'CACHE_TTL' ) : 300,
);

// 按域名覆盖：域名统一小写、去掉端口后精确匹配。需要时取消注释并按实际域名修改。
// 缓存随数据库自动隔离，无需改 cache.prefix。
// $host = strtolower( $_SERVER['HTTP_HOST'] ?? '' );
//
// if ( $host === 'blog.example.com' ) {
// 	$db['database'] = 'blog_db';
// 	$db['prefix']   = 'wpb_';
// }

return array(
	'db'    => $db,
	'app'   => $app,
	'cache' => $cache,
);
