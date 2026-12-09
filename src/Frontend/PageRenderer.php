<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Http\Response;
use Throwable;

/**
 * 页面模板渲染：把变量注入模板并捕获输出，作为 HTML 原始正文返回。
 *
 * 模板只负责展示，不构造 JSON 信封；请求统计由 Response::withMeta() 走响应头输出。
 */
final class PageRenderer {
	/**
	 * 渲染单个模板；文件缺失时返回简易 404 正文与 404 状态，模板抛异常继续冒泡给 Application 兜底。
	 * 模板只拿一个 $view 数组，变量结构由模板顶部的 PHPDoc 声明，不铺到当前作用域。
	 *
	 * @param string $file 模板文件绝对路径
	 * @param array<string, mixed> $vars 模板变量，模板内以 $view 读取
	 * @param int $status HTTP 状态码
	 * @return Response HTML 响应
	 */
	public static function render( string $file, array $vars, int $status = 200 ): Response {
		if ( ! is_file( $file ) ) {
			return Response::raw( '<h1>404</h1>', 'text/html; charset=utf-8', 404 );
		}

		return Response::raw( static::capture( $file, $vars ), 'text/html; charset=utf-8', $status );
	}

	/**
	 * 渲染主题页面，自动带上当前主题的 header.php / footer.php。
	 * 两个公共文件缺失时跳过；页面模板本身缺失时按 render() 输出简易 404 正文与 404 状态。
	 *
	 * @param string $file 页面模板绝对路径
	 * @param array<string, mixed> $vars 模板变量，公共文件也拿到同一个 $view
	 * @param int $status HTTP 状态码
	 * @return Response HTML 响应
	 */
	public static function renderTheme( string $file, array $vars, int $status = 200 ): Response {
		if ( ! is_file( $file ) ) {
			return static::render( $file, $vars, 404 );
		}

		$root   = Theme::getRootPath();
		$header = $root . '/header.php';
		$footer = $root . '/footer.php';
		$body   = '';

		if ( is_file( $header ) ) {
			$body .= static::capture( $header, $vars );
		}

		$body .= static::capture( $file, $vars );

		if ( is_file( $footer ) ) {
			$body .= static::capture( $footer, $vars );
		}

		return Response::raw( $body, 'text/html; charset=utf-8', $status );
	}

	/**
	 * 在独立缓冲区里引入模板，返回正文；异常时清掉缓冲区再抛给上层。
	 *
	 * @param string $file 模板文件绝对路径
	 * @param array<string, mixed> $vars 模板变量，模板内以 $view 读取
	 * @return string 模板输出正文
	 */
	private static function capture( string $file, array $vars ): string {
		ob_start();

		try {
			$view = $vars;
			include $file;

			return (string) ob_get_clean();
		} catch ( Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
	}
}
