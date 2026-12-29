<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Api\Module\Admin\Attachments as AdminAttachments;
use App\Api\Module\Admin\Overview as AdminOverview;
use App\Api\Module\Admin\Posts as AdminPosts;
use App\Api\Module\Admin\Terms as AdminTerms;
use App\Api\Module\Admin\Users;
use App\Api\Module\Attachments as PersonalAttachments;
use App\Api\Module\Overview;
use App\Api\Module\Permissions;
use App\Api\Module\Posts;
use App\Api\Module\User\AccountForm;
use App\Api\Module\User\ProfileForm;

/**
 * 面板菜单：把「有哪些核心模块进菜单」收敛成一份显式清单，替掉散落在
 * dashboard/index.php 里手写的菜单数组。加/减一个核心模块 = 改 coreClasses() 一行
 * + 写类（含 getMenuConfig()）+ 写模板，不再动外壳；模块的菜单声明与实现同处一地。
 *
 * 菜单组装流程：
 * 1. coreClasses() 逐个用 $class::getMenuItem()（读各自 getMenuConfig()）归一为成品项。
 * 2. apply_filters('wkr_admin_menu')：主题/部署往菜单里加自己的模块项——
 *    $menu[] = 主题模块::getMenuItem()（字段仍来自模块 getMenuConfig()，不手抄），也可直接改/删任意项。
 * 3. 按各项 order 升序稳定排序，再按 has_role_or_higher( role ) 过滤可见性（order 下发前剥离）。
 *
 * 可见性 role 只决定菜单显隐，与各模块 checkAccess() 的鉴权解耦（详见 \App\Api\ModuleApi::getMenuConfig）。
 */
final class DashboardMenu {
	/**
	 * 核心面板模块显式清单。加/减核心模块只改这里。
	 * @return array<int, class-string<\App\Api\ModuleApi>>
	 */
	public static function coreClasses(): array {
		return array(
			Overview::class,
			AdminOverview::class,
			Posts::class,
			AdminPosts::class,
			PersonalAttachments::class,
			AdminAttachments::class,
			AdminTerms::class,
			Users::class,
			Permissions::class,
			ProfileForm::class,
			AccountForm::class,
		);
	}

	/**
	 * 组装、排序并过滤面板菜单，返回可直接塞进 dashboard_data.menus 的数组。
	 * 先按各模块 getMenuConfig 的 order 升序稳定排序（相等保持注册先后），再按 role 过滤可见性；
	 * 内部排序键 order 在返回前剥离，下发 JSON 仍为 {id,label,group,icon,role}。
	 * @return array<int, array{id: string, label: string, group: string, icon: string, role: string}>
	 */
	public static function menu(): array {
		$items = array();

		foreach ( static::coreClasses() as $class ) {
			$items[] = $class::getMenuItem();
		}

		$items = (array) apply_filters( 'wkr_admin_menu', $items );

		// 显式 order 排序：附原索引作次键，保证 order 相等时仍是注册先后（不依赖排序稳定性）。
		$indexed = array();
		foreach ( $items as $index => $item ) {
			$indexed[] = array( 'order' => (int) ( $item['order'] ?? 50 ), 'index' => $index, 'item' => $item );
		}
		usort(
			$indexed,
			static function ( array $a, array $b ): int {
				return $a['order'] <=> $b['order'] ?: $a['index'] <=> $b['index'];
			}
		);

		$menus = array();
		foreach ( $indexed as $row ) {
			if ( ! has_role_or_higher( $row['item']['role'] ?? 'user' ) ) {
				continue;
			}
			unset( $row['item']['order'] );
			$menus[] = $row['item'];
		}

		return $menus;
	}
}
