<?php
declare( strict_types=1 );

/**
 * 管理面板入口：布局照搬删除前的历史外壳（顶栏 + 分组侧栏 + 移动端抽屉 + 内容挂载区），
 * 登录不再是内联表单，而是独立模块（见下），前端挂载统一走 wkr_ajax_embed(container, modulePath, params, signal)。
 *
 * 与历史版一致：
 * - PageRouter::ADMIN_PATH 一处定义面板路径，全域名共用，不套主题 header/footer。
 * - 菜单由 App\Frontend\DashboardMenu 生成：核心模块显式列在菜单类里，主题经 wkr_admin_menu 追加
 *   自己的模块项（$主题模块::getMenuItem()），再按 has_role_or_higher() 过滤可见性。
 *   每个模块的 label/group/icon/role 写在其 getMenuConfig() 里，与实现同处一地。
 * - 顶栏、抽屉、语言切换与内容区结构与样式沿用历史 dashboard.css；登录作为独立模块挂载（可弹窗复用）。
 * - 前端参数走单一 dashboard_data 对象（对齐插件 build() 的 const dashboard_data）：base / loggedIn /
 *   menus / locale / locales / route / module / query，其中 module + query 承载 GET ?module 深链入口。
 *
 * 与插件机制一致：
 * - 后端 ModuleApi 返回 {type,structure,request_url} 三元组，structure 为 HTML 字符串。
 * - 前端 wkr.js 的 wkr_ajax_embed(container, modulePath, params, signal) 请求模块端点
 *   （modulePath 为模块短路径，如 overview、extra/demo；wkr_ajax_embed 补 /api/module 段、extra/ 前置）
 *   → innerHTML 塞进容器 → 重建内联 <script> 让浏览器执行 → 模块自携 Vue 实例。
 *
 * Caddy php_server 会直接执行本文件绕过应用入口；$view 未注入时先 bootstrap 再交回 handle()。
 */
if ( ! isset( $view ) ) {
	require dirname( __DIR__ ) . '/bootstrap.php';
	\App\Application::create()->handle();

	return;
}

/**
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     adminPath: string,
 *     loggedIn: bool,
 *     route: array{path: string, type: string, params: array{segments: array<int, string>}}
 * } $view
 */

// 菜单来自面板菜单类：核心模块显式列在 App\Frontend\DashboardMenu::coreClasses()，
// 主题用既有 wkr_admin_menu 钩子追加 $主题模块::getMenuItem()（字段来自模块 getMenuConfig()，不手抄）。
// 这里不再手写菜单数组；wkr_admin_menu 追加与 has_role_or_higher 过滤都在菜单类内完成。
$menu = \App\Frontend\DashboardMenu::menu();

$jsonEncode = static function ( mixed $value ): string {
	return (string) json_encode(
		$value,
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
	);
};

$adminPath     = $view['adminPath'];
$adminPathAttr = htmlspecialchars( $adminPath, ENT_QUOTES, 'UTF-8' );

$locales = array();

foreach ( wkr_locales() as $locale ) {
	$locales[] = array(
		'value' => $locale,
		'label' => __( $locale === 'en_US' ? 'English' : 'Simplified Chinese', 'wkr' ),
	);
}
?>
<!doctype html>
<html lang="<?= htmlspecialchars( wkr_locale(), ENT_QUOTES, 'UTF-8' ) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc_html__( 'Dashboard', 'wkr' ) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.2/css/bulma.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css">
<link rel="stylesheet" href="<?= $adminPathAttr ?>/dashboard.css">
</head>
<body>
<div id="admin-app" v-cloak>
	<!--
		外壳（顶栏 + 布局 + 内容挂载区）始终渲染；未登录时把 /api/module/login 挂进同一 moduleHost。
		这样顶栏的语言切换在登录页也可用（否则用户被锁在单一语言），
		登录模块本身仍是普通 Vue 模块——同一份 HTML 也可挂进弹窗等任意容器复用。
	-->
	<header class="topbar">
		<button v-if="loggedIn && hasMenuForModule" class="button is-ghost menu-toggle" type="button" aria-label="<?= esc_attr__( 'Open menu', 'wkr' ) ?>" @click="openSidebar">
			<i class="fa-solid fa-bars" aria-hidden="true"></i>
		</button>
		<a v-if="! hasMenuForModule" class="button is-ghost" href="<?= $adminPathAttr ?>"><?= esc_html__( 'Back to dashboard', 'wkr' ) ?></a>
		<h1 class="topbar-title"><?= __( 'Dashboard', 'wkr' ) ?></h1>
		<span class="select is-small language-switch">
			<select :value="locale" aria-label="<?= esc_attr__( 'Language', 'wkr' ) ?>" @change="switchLocale( $event.target.value )">
				<option v-for="item in locales" :key="item.value" :value="item.value">{{ item.label }}</option>
			</select>
		</span>
		<?php if ( has_role_or_higher( 'admin' ) ) : ?>
		<a v-if="loggedIn" class="button is-ghost" href="<?= htmlspecialchars( \App\Frontend\PageRouter::SETTINGS_PATH, ENT_QUOTES, 'UTF-8' ) ?>"><?= esc_html__( 'System settings', 'wkr' ) ?></a>
		<?php endif; ?>
		<button v-if="loggedIn" class="button is-ghost" type="button" aria-label="<?= esc_attr__( 'Log out', 'wkr' ) ?>" title="<?= esc_attr__( 'Log out', 'wkr' ) ?>" @click="logout">
			<i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
		</button>
	</header>

	<div class="layout">
		<div v-if="sidebarOpen" class="backdrop" @click="closeSidebar"></div>

		<aside v-if="loggedIn && hasMenuForModule" class="sidebar" :class="{ 'is-open': sidebarOpen }" :aria-hidden="!sidebarOpen ? 'true' : null">
			<div class="sidebar-head">
				<span class="sidebar-title"><?= __( 'Console', 'wkr' ) ?></span>
				<button class="button is-ghost sidebar-close" type="button" aria-label="<?= esc_attr__( 'Close menu', 'wkr' ) ?>" @click="closeSidebar">
					<i class="fa-solid fa-xmark" aria-hidden="true"></i>
				</button>
			</div>
			<nav class="menu">
				<section v-for="group in groups" :key="group.name" class="menu-group">
					<p class="menu-label">{{ group.name }}</p>
					<ul class="menu-list">
						<li v-for="item in group.items" :key="item.id || item.label">
							<template v-if="item.children && item.children.length">
								<span class="menu-parent">
									<i class="fa-solid" :class="iconFor( item )" aria-hidden="true"></i>
									<span>{{ item.label }}</span>
								</span>
								<ul class="submenu">
									<li v-for="child in item.children" :key="child.id">
										<a :class="{ 'is-active': isActive( child.id ) }" @click="navigate( child )">
										<i class="fa-solid" :class="iconFor( child )" aria-hidden="true"></i>
										<span>{{ child.label }}</span>
										</a>
									</li>
								</ul>
							</template>
							<a v-else :class="{ 'is-active': isActive( item.id ) }" @click="navigate( item )">
								<i class="fa-solid" :class="iconFor( item )" aria-hidden="true"></i>
								<span>{{ item.label }}</span>
							</a>
						</li>
					</ul>
				</section>
			</nav>
		</aside>

		<main class="content">
			<div class="content-inner" :class="{ single: ! loggedIn || ! hasMenuForModule }">
				<div v-if="error" class="notification is-danger is-light">
					<p><?= __( 'Failed to load module', 'wkr' ) ?></p>
					<p class="mb-2">{{ error }}</p>
					<button class="button is-small" type="button" @click="loadCurrent"><?= __( 'Retry', 'wkr' ) ?></button>
				</div>
				<div class="module-area" :class="{ 'is-loading': loading }">
					<div ref="moduleHost" class="module-host"></div>
					<div class="module-loading" aria-hidden="true">
						<i class="fa-solid fa-circle-notch fa-spin"></i>
					</div>
				</div>
			</div>
		</main>
	</div>
</div>

<script>
// 单一面板数据对象，对齐插件 dashboard_data（build() 里 const dashboard_data = {...}）。
const dashboard_data = <?= $jsonEncode( array(
	'base'     => $adminPath,
	'loggedIn' => $view['loggedIn'],
	'menus'    => $menu,
	'locale'   => wkr_locale(),
	'locales'  => $locales,
	'route'    => $view['route'],
	'module'   => (string) ( $_GET['module'] ?? '' ),
	'query'    => $_GET,
) ) ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/vue@3.5.13/dist/vue.global.prod.js"></script>
<script src="/assets/wkr.js?v=<?= (string) (filemtime( WKR_ROOT . '/assets/wkr.js' ) ?: 0) ?>"></script>
<script src="/assets/filter.js?v=<?= (string) (filemtime( WKR_ROOT . '/assets/filter.js' ) ?: 0) ?>"></script>
<script src="/assets/post-form.js?v=<?= (string) (filemtime( WKR_ROOT . '/assets/post-form.js' ) ?: 0) ?>"></script>
<script src="<?= $adminPathAttr ?>/dashboard.js?v=<?= (string) (filemtime( WKR_ROOT . '/dashboard/dashboard.js' ) ?: 0) ?>"></script>
</body>
</html>
