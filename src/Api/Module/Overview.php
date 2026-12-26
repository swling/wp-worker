<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\ModuleApiVue;
use App\Frontend\Theme;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 普通用户概览模块：GET /api/module/overview。
 *
 * 形态照搬插件的 Vue 模块——本类不在 PHP 里拼 HTML，只声明权限与 module_data，
 * 模板放平行的 src/Api/ModuleVue/overview.vue（含自挂载的 <script>，前端重建脚本即挂载）。
 * 站点信息由本类下发（theme / php），健康探测由前端复用 query/health；
 * 最近注册用户属管理员视图，见 App\Api\Module\Admin\Overview（复用 query/users）。
 */
class Overview extends ModuleApiVue {
	/**
	 * 菜单声明：id 由类名约定为 overview（Router 拼 /api/module/overview），此处只声明显示属性。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Overview',
			'group' => 'Manage',
			'icon'  => 'gauge-high',
			'order' => 10,
		);
	}

	/**
	 * 鉴权：复用框架钩子 checkAccess，要求已登录；未登录抛 401。
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}

	/**
	 * 下发给前端 overview.vue 的 module_data；host 由前端从 location 取，不在这里塞。
	 * 模板经 file_get_contents 原样读取、不跑 PHP，所以可见文案通过 i18n 映射服务端翻译后下发，
	 * 与插件 mail-box / attachments 用 module_data.i18n 的做法一致。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'site' => array(
				'theme' => Theme::getName(),
				'php'   => PHP_VERSION,
			),
			'i18n' => static::buildI18n(),
		);
	}

	/**
	 * 站点信息与健康探测区块的界面文案，管理员概览在此之上追加最近用户词条。
	 * @return array<string, string>
	 */
	protected static function buildI18n(): array {
		return array(
			'loading'   => __( 'Loading…', 'wkr' ),
			'site'      => __( 'Site', 'wkr' ),
			'host'      => __( 'Host', 'wkr' ),
			'theme'     => __( 'Theme', 'wkr' ),
			'health'    => __( 'Health', 'wkr' ),
			'database'  => __( 'Database', 'wkr' ),
			'cache'     => __( 'Cache', 'wkr' ),
			'status'    => __( 'Status', 'wkr' ),
			'requests'  => __( 'Requests', 'wkr' ),
		);
	}
}
