<?php
declare( strict_types=1 );

namespace App\Api;

use App\Config;
use App\DB\Database;
use App\Frontend\Theme;
use App\Http\Request;
use Throwable;

/**
 * UI 模块基类：模块即 API 类，Router 按 /api/module/{id} 路径直接定位，
 * 无需注册表、filter 或查询端点；主题模块经 extra 路径独立加载，不覆盖核心模块。
 *
 * 与 wnd-frontend 的 Wnd_Module 对齐：build() 产出结构交给 API，render() 在服务端
 * 模板里直接输出 HTML；check() 由子类做权限判断，与模块挂在菜单、弹窗还是普通页无关。
 */
abstract class ModuleApi extends BaseApi {
	/** @var array<int, string> 模块是只读 UI，只允许 GET。 */
	protected array $methods = array( 'GET' );

	/** @var string 前端渲染器类型：html 走模板挂载，form 走表单渲染。 */
	protected string $type = 'html';

	/** @var string 模块脚本的站点根路径，空表示无脚本。 */
	protected string $script = '';

	/** @var array<int, string> 模块脚本的前置依赖路径。 */
	protected array $deps = array();

	/** @var string 模块样式的站点根路径，空表示无样式。 */
	protected string $style = '';

	/**
	 * 参数校验：模块自己解释查询串，这里只做透传。
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 查询串参数
	 */
	#[\Override]
	final protected function validate( Request $request ): array {
		return $request->query();
	}

	/**
	 * 执行：权限检查后构建结构，连同资源声明一起交给前端。
	 * @param array<string, mixed> $input 查询串参数
	 * @return array<string, mixed> type / structure / assets
	 */
	#[\Override]
	final protected function execute( array $input ): array {
		$this->check( $input );

		return array(
			'type'      => $this->type,
			'structure' => $this->build( $input ),
			'assets'    => array(
				'script' => $this->script,
				'deps'   => $this->deps,
				'style'  => $this->style,
			),
		);
	}

	/**
	 * 构建模块结构：子类返回模板正文与初始化数据。
	 * @param array<string, mixed> $params 模块参数
	 * @return array{template: string, data: array<string, mixed>} 模板与数据
	 */
	abstract protected function build( array $params ): array;

	/**
	 * 权限检查：默认放行，子类按自身业务覆盖。
	 * @param array<string, mixed> $params 模块参数
	 * @return void 无返回值，鉴权失败抛 HttpException
	 */
	protected function check( array $params ): void {
	}

	/**
	 * 服务端直接渲染：普通页面模板里按类名调用，输出已翻译的 HTML。
	 * @param array<string, mixed> $params 模块参数
	 * @return string 模块模板正文
	 */
	public static function render( array $params = array() ): string {
		$module    = new static( new Database( Config::fromFile() ) );
		$structure = $module->build( $params );

		return $structure['template'] ?? '';
	}

	/**
	 * 渲染模块模板：按类名所属命名空间定位唯一模板，核心类读核心目录，主题类读主题目录。
	 *
	 * 对齐 wnd-frontend 的 Wnd_Module_Vue::get_file_path()：id 即类名，模板随类走。
	 * 主题模块与核心模块各有独立 id，定制主题展示就新建主题模块，不再做同名覆盖。
	 *
	 * @param array<string, mixed> $params 模板参数
	 * @return string 已翻译的模板正文
	 */
	final protected static function template( array $params = array() ): string {
		$class  = static::class;
		$marker = '\\Api\\Module\\';
		$offset = strpos( $class, $marker );

		if ( $offset === false ) {
			return '';
		}

		$parts   = explode( '\\', substr( $class, $offset + strlen( $marker ) ) );
		$path    = implode( '/', $parts ) . '/view.php';
		$root    = dirname( __DIR__, 2 );
		$theme   = str_starts_with( $class, 'App\\Theme\\' );
		$file    = $theme
			? $root . '/themes/' . Theme::name() . '/Api/Module/' . $path
			: $root . '/src/Api/Module/' . $path;

		if ( ! is_file( $file ) ) {
			return '';
		}

		ob_start();

		try {
			$view = $params;
			include $file;

			return (string) ob_get_clean();
		} catch ( Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
	}
}
