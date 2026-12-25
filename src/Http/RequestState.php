<?php
declare( strict_types=1 );

namespace App\Http;

use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\DB\RequestRowCache;
use App\Frontend\AssetUrl;
use App\Frontend\SiteUrl;
use App\Logging\Logger;
use App\SiteOptions;
use function wkr_locale_reset;

/**
 * 请求级缓存的集中清理入口。
 *
 * worker 常驻模式下每请求开头调一次 reset()，清掉所有不依赖请求上下文的
 * 内存态，避免上一请求的数据串进本请求。清理时点放在配置读取与建连之前，
 * 这些内存态的本次内容全部由本请求产生。
 *
 * 本类收口的请求级状态：
 * - 语言解析结果（wkr_locale_cache），由 wkr_locale_reset() 清；
 * - 查询统计（QueryCache::$meta），由 resetStats() 清；
 * - 运行时对象缓存（ObjectCache::$runtime），由 resetRuntime() 清；
 * - 请求行缓存（RequestRowCache::$entries），由 reset() 清；
 * - 站点配置（SiteOptions 静态配置数组），由 SiteOptions::reset() 复位，按需首次读取时重新加载；
 * - 站点根网址（SiteUrl）与静态资源 CDN 配置（AssetUrl 请求级静态状态），由 Application
 *   每请求按配置注入，此处分别 reset() 复位，避免 worker 串请求；
 * - 日志上下文（Logger::$context），由 resetContext() 清，避免 setRequest() 之前触发错误时带上上一请求的客户端信息。
 *
 * 不收在此处的请求级状态（清理依赖请求上下文，留在各自装配步骤）：
 * - 当前用户（Auth::$current）与令牌标记（Token 的续签、签发、cookie 状态），
 *   由 Auth::configure() / Token::configure() 在注入配置时一并重置；
 * - SQL 日志由 Database::resetLog() 在取得连接后清。
 *
 * 进程级状态不按请求清，由 configure() 注入或启动期锁定：
 * - 内容模型配置（ContentSchema::$configCache）与状态表（PostStatuses::$cache），
 *   两者的 label 只存英文原文、不含随语言变化的译文；词表（wkr_strings 的 static）；
 * - Redis 连接与后端（RedisConnection、CacheBackendFactory）、数据库连接；
 * - 钩子表（Registry）、请求计数（Application）。
 */
final class RequestState {
	/**
	 * 清空所有无请求上下文依赖的请求级缓存。
	 * @return void 无返回值
	 */
	public static function reset(): void {
		wkr_locale_reset();
		QueryCache::resetStats();
		ObjectCache::resetRuntime();
		RequestRowCache::reset();
		SiteOptions::reset();
		SiteUrl::reset();
		AssetUrl::reset();
		Logger::resetContext();
	}
}
