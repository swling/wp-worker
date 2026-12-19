<?php
declare( strict_types=1 );

namespace App\Api;

use App\Frontend\Theme;
use App\Http\HttpException;

/**
 * Vue 模块基类：照搬插件 Wnd_Module_Vue 的语义与形态，只做本项目目录的最小适配。
 *
 * 与插件 Wnd_Module_Vue 一一对应：
 * - $type 仍是 'html'：插件里 Vue 模块并不是一种新的传输类型，前端 wnd_ajax_embed 走的就是
 *   type=html 分支，把 structure 字符串塞进容器、重建内联 <script> 让模块自携的 Vue 实例挂载。
 *   「Vue 模块」只是后端组织模板的方式，不是前端分支。
 * - build() 为 final：子类一律不在 PHP 里写 HTML，只覆盖 buildModuleData() 提供 module_data。
 *   （插件原话：.vue 其实是「披着 .vue 后缀的 HTML 文件」，仅为避免 .html 的浏览器图标难看。）
 * - 模板路径默认由类名反射推导，落在「平行的」ModuleVue 目录、以类名的 kebab 形式命名；
 *   同形模块可覆盖 getTemplateRelPath() 直接指定另一份 .vue，与插件 get_file_path() 可覆盖同形。
 *   绝不建「同名子目录 + view.php」那种在编辑器里多个 view.php 无法区分的设计：
 *     App\Api\Module\Overview            → src/Api/ModuleVue/overview.vue
 *     App\Theme\Api\Module\Demo          → themes/{当前主题}/Api/ModuleVue/demo.vue
 *     App\Theme\Api\Module\Common\Nested → themes/{当前主题}/Api/ModuleVue/common/nested.vue
 *   命名空间里 Module 之后的多级目录保留为子目录，末级类名 PascalCase 转 kebab-case。
 * - 主题目录优先于核心目录（对齐插件 get_template_directory() 先于 WND_PATH），主题可覆盖核心模板。
 *
 * 子类用法：
 *   final class Foo extends ModuleApiVue {
 *       protected function buildModuleData(): array { return ['x' => 1]; }  // 读 $this->args
 *   }
 *   // 模板 src/Api/ModuleVue/foo.vue 内含 <style>/HTML + 一个自挂载的 <script>
 *
 * hash / 筛选参数同步（照搬插件模块侧约定，外壳只负责「模块切换」，参数环由模块自持）：
 * - 带筛选/分页的模块，在 <script> 内以 { ...module_data, ...wkr_get_hash_params() } 合并出有效参数
 *   （对齐插件 form-vue 的 get_data：hash 覆盖 module_data、删掉 module 键），据此发起自己的数据查询；
 * - 用户改筛选时调 wkr_update_url_hash({ 参数 }) 写回 hash，并让模块自身 addEventListener('hashchange', 刷新)，
 *   beforeUnmount 里再 removeEventListener；
 * - 因为 hash 里 module 段没变，外壳 syncRoute 命中「模块未变」守卫直接 return、不重挂，
 *   于是「改一次筛选就整体重挂 / 自触发循环」被天然消除——这正是插件 dashboard.vue 的解法。
 * - 服务端侧无需为此加参数：外壳切换模块时会把 hash 的非 module 参数随 wkr_ajax_embed 的 query 带上，
 *   process 阶段缓存进 $this->args，buildModuleData() 直接读属性即可；模块若要初值也能从 module_data 取。
 */
abstract class ModuleApiVue extends ModuleApi {
	/** @var string 与插件同形：Vue 模块对外仍是 html，前端无需区分。 */
	protected string $type = 'html';

	/**
	 * 生成模块 HTML：先内联 module_data（来自 buildModuleData），再追加模板正文。
	 * final 锁定，子类只能通过 buildModuleData()/模板文件影响输出——与插件 Wnd_Module_Vue::build 同形。
	 *
	 * @return string 含内联 <script> 的 HTML 片段，交给前端重建脚本并挂载 Vue
	 */
	final protected function build(): string {
		$html = $this->embedData( $this->buildModuleData() );
		$html .= $this->readTemplate();

		return $html;
	}

	/**
	 * 把 data 编成内联 `<script>var module_data = {...};</script>`。
	 * 与插件 Wnd_Module_Vue::build 同一形式；本项目最小版：不做主题覆盖、不做 assets 版本号，
	 * 但把 lang 塞进 module_data 供模板按需取用。
	 *
	 * @param array<string, mixed> $data 前端初始化数据
	 * @return string 内联 script 标签
	 */
	final protected function embedData( array $data ): string {
		$data['lang'] = function_exists( 'wkr_locale' ) ? \wkr_locale() : '';
		$json         = json_encode(
			$data,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		return '<script>var module_data = ' . ( $json === false ? '{}' : $json ) . ';</script>';
	}

	/**
	 * 解析注入前端的 module_data。默认透传 $this->args（对齐插件 parse_data 的默认实现），
	 * 子类按需覆盖以只暴露必要字段。lang 由 embedData 统一注入，不在此处理。
	 *
	 * @return array<string, mixed> 前端初始化数据
	 */
	protected function buildModuleData(): array {
		return $this->args;
	}

	/**
	 * 按类名反射定位模板绝对路径：主题目录优先，其次核心目录。
	 * @return string 命中的模板绝对路径
	 */
	final protected function getTemplateFile(): string {
		$rel = $this->getTemplateRelPath();

		$root       = WKR_ROOT;
		$theme      = Theme::getName();
		$candidates = array();

		if ( $theme !== '' ) {
			$candidates[] = $root . '/themes/' . $theme . '/Api/ModuleVue/' . $rel;
		}

		$candidates[] = $root . '/src/Api/ModuleVue/' . $rel;

		foreach ( $candidates as $file ) {
			if ( is_file( $file ) ) {
				return $file;
			}
		}

		throw HttpException::internal( 'module_template_missing', 'Vue module template not found: ' . $rel );
	}

	/**
	 * 读取模板正文（HTML，含自挂载 <script>）。
	 * @return string 模板原文
	 */
	final protected function readTemplate(): string {
		$file = $this->getTemplateFile();
		$html = file_get_contents( $file );

		if ( $html === false ) {
			throw HttpException::internal( 'module_template_unreadable', 'Vue module template not readable: ' . $file );
		}

		return $html;
	}

	/**
	 * 模板相对路径（相对 ModuleVue 目录）。默认由 getModulePath() 派生，保证模板路径与路由 id 同一口径；
	 * 子类可覆盖以明确指定任意模板文件——对齐插件 Wnd_Module_Vue::get_file_path() 可覆盖的语义：
	 * 同形的多个模块复用同一份 .vue 时，直接返回那份模板的相对路径，不必复制模板或借道别的类名。
	 * @return string 形如 "overview.vue" / "common/nested.vue"
	 */
	protected function getTemplateRelPath(): string {
		return static::getModulePath() . '.vue';
	}
}