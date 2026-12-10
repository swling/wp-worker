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

	/** @var array<int, string> 模块脚本的前置依赖路径；脚本与样式按模块目录约定，不在这里声明。 */
	protected array $deps = array();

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
			'assets'    => $this->assets(),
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
	 * 模块目录：按类名所属命名空间定位，核心类在 src/Api/Module，主题类在 themes/{主题}/Api/Module。
	 * 模板、脚本、样式都放这里，固定文件名 view.php / script.js / style.css；
	 * 返回绝对路径与站点根路径，类名不含 Api\Module 段时均为空串。
	 *
	 * @return array{file: string, url: string} 模块目录的绝对路径与站点根路径
	 */
	final protected static function directory(): array {
		$class  = static::class;
		$marker = '\\Api\\Module\\';
		$offset = strpos( $class, $marker );

		if ( $offset === false ) {
			return array( 'file' => '', 'url' => '' );
		}

		$parts = explode( '\\', substr( $class, $offset + strlen( $marker ) ) );
		$path  = implode( '/', $parts );
		$theme = str_starts_with( $class, 'App\\Theme\\' );
		$base  = $theme
			? 'themes/' . Theme::getName() . '/Api/Module/'
			: 'src/Api/Module/';

		return array(
			'file' => dirname( __DIR__, 2 ) . '/' . $base . $path,
			'url'  => '/' . $base . $path,
		);
	}

	/**
	 * 前端资源：script.js / style.css 按目录约定，文件存在才下发地址；deps 由子类按需声明。
	 *
	 * 全部资源 URL 追加 ?v=<文件 mtime>：模板经接口实时下发、脚本被浏览器缓存，
	 * 不带版本号时模板与脚本会出现新旧不一致（模板引用了旧脚本没有的方法）。
	 * @return array<string, mixed> script / deps / style
	 */
	private function assets(): array {
		$dir = static::directory();

		if ( $dir['file'] === '' ) {
			return array( 'script' => '', 'deps' => $this->versionedDeps(), 'style' => '' );
		}

		$script = is_file( $dir['file'] . '/script.js' )
			? $dir['url'] . '/script.js' . $this->assetVersion( $dir['file'] . '/script.js' )
			: '';
		$style  = is_file( $dir['file'] . '/style.css' )
			? $dir['url'] . '/style.css' . $this->assetVersion( $dir['file'] . '/style.css' )
			: '';

		return array(
			'script' => $script,
			'deps'   => $this->versionedDeps(),
			'style'  => $style,
		);
	}

	/**
	 * 给 deps 声明的共享资源 URL 追加版本参数；相对站点根路径，文件存在才处理。
	 * @return array<int, string> 带版本参数的依赖 URL 列表
	 */
	private function versionedDeps(): array {
		$root = dirname( __DIR__, 2 );

		return array_map(
			function ( string $url ) use ( $root ): string {
				$file = $root . $url;

				return is_file( $file ) ? $url . $this->assetVersion( $file ) : $url;
			},
			$this->deps
		);
	}

	/**
	 * 资源版本参数：文件修改时间戳，文件变更后 URL 随之变化破开浏览器缓存。
	 * @param string $file 资源文件绝对路径
	 * @return string 形如 ?v=1700000000 的查询串；取不到 mtime 返回空串
	 */
	private function assetVersion( string $file ): string {
		$mtime = filemtime( $file );

		return $mtime !== false ? '?v=' . (string) $mtime : '';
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
	final protected static function renderTemplate( array $params = array() ): string {
		$dir  = static::directory();

		if ( $dir['file'] === '' ) {
			return '';
		}

		$file = $dir['file'] . '/view.php';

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
