<?php
declare( strict_types=1 );

namespace App\Theme\Api\Module;

use App\Api\ModuleApiVue;
use App\Frontend\Theme;

/**
 * 主题新增模块示例：路径 extra 段决定主题来源，继承核心 ModuleApiVue。
 *
 * 与核心模块同形：本类不写 HTML，只给 module_data；模板落在主题的平行目录
 * themes/default/Api/ModuleVue/demo.vue（distinct 文件名，非同名 view.php 子目录）。
 * 模板里的表单提交走同主题的 action /api/extra/action/demo。
 */
final class Demo extends ModuleApiVue {
	/**
	 * 菜单声明：主题模块，getMenuItem() 会给模块路径（demo）加 extra/ 前缀 → id extra/demo。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Theme demo',
			'group' => 'Test',
			'icon'  => 'puzzle-piece',
			'order' => 10,
		);
	}

	/**
	 * 下发给 demo.vue 的初始数据与文案。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'source' => 'theme-module',
			'theme'  => Theme::getName(),
			'i18n'   => array(
				'title'   => __( 'Theme module', 'default' ),
				'intro'   => __( 'Send data to an action defined in the current theme.', 'default' ),
				'message' => __( 'Message', 'default' ),
				'send'    => __( 'Send to theme action', 'default' ),
			),
		);
	}
}
