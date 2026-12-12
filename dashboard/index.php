<?php
declare( strict_types=1 );

// Caddy 的 php_server 会把面板目录索引直接执行本文件，绕过应用入口；
// 此时没有 $view，转入单次请求处理，仍由 PageRouter 重新渲染本模板。
if ( ! isset( $view ) ) {
	require dirname( __DIR__ ) . '/bootstrap.php';
	\App\Application::create()->handle();

	return;
}

/**
 * 统一管理面板入口：全域名共用，不随主题切换。
 *
 * 只做架构布局：菜单由本文件声明，模块按 id 由公共 WKR_MODULES 挂载到内容区；
 * 前端 app.js 负责路由与模块挂载，外壳不预加载模块脚本。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     adminPath: string,
 *     loggedIn: bool,
 *     route: array{path: string, type: string, params: array{segments: array<int, string>}},
 *     heading?: string
 * } $view
 */

// 菜单属于面板外壳，与模块机制解耦；id 对应 App\Api\Module\{Id} 类。
// 核心菜单在此声明，主题用 wkr_admin_menu filter 追加自己的模块入口。
// role 是最低角色门槛：user 所有登录用户，editor 编辑及以上，admin 仅管理员。
// 过滤在 filter 之后，主题追加的项同样受约束。
$menu = array(
	array(
		'id'    => 'overview',
		'label' => __( 'Overview', 'wkr' ),
		'group' => __( 'Manage', 'wkr' ),
		'icon'  => 'gauge-high',
		'role'  => 'user',
	),
	array(
		'id'    => 'posts',
		'label' => __( 'Posts', 'wkr' ),
		'group' => __( 'Manage', 'wkr' ),
		'icon'  => 'file-lines',
		'role'  => 'user',
	),
	array(
		'id'    => 'post-editor',
		'label' => __( 'Write', 'wkr' ),
		'group' => __( 'Manage', 'wkr' ),
		'icon'  => 'pen-to-square',
		'role'  => 'user',
	),
	array(
		'id'    => 'permissions',
		'label' => __( 'Permissions', 'wkr' ),
		'group' => __( 'Test', 'wkr' ),
		'icon'  => 'key',
		'role'  => 'user',
	),
);

$menu = (array) apply_filters( 'wkr_admin_menu', $menu );
$menu = array_values(
	array_filter(
		$menu,
		static function ( array $item ): bool {
			return has_role_or_higher( $item['role'] ?? 'user' );
		}
	)
);

$jsonEncode = static function ( mixed $value ): string {
	return (string) json_encode(
		$value,
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
	);
};

// 面板目录只由 PageRouter::ADMIN_PATH 定义，模块资源地址由注册表给出。
$adminPath     = $view['adminPath'];
$adminPathAttr = htmlspecialchars( $adminPath, ENT_QUOTES, 'UTF-8' );

// 类型筛选直接取当前主题声明的 post_type；主题未声明时回落到 post / page。
$types = \App\Schema\PostTypes::getNames();

if ( $types === array() ) {
	$types = array( 'post', 'page' );
}

// 列表每页条数默认 20，主题可用 wkr_admin_per_page filter 定制。
$perPage = max( 1, (int) apply_filters( 'wkr_admin_per_page', 20 ) );

// 语言选项来自公共层可用列表，标签经 __() 译成当前语言。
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
<title><?= esc_html__( 'Admin', 'wkr' ) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.2/css/bulma.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css">
<link rel="stylesheet" href="<?= $adminPathAttr ?>/app.css">
</head>
<body>
<div id="admin-app" v-cloak>
	<section v-if="!loggedIn" class="login-screen">
		<form class="box login-box" @submit.prevent="submitLogin">
			<h1 class="title is-4"><?= esc_html__( 'Admin', 'wkr' ) ?></h1>
			<div class="field">
				<label class="label"><?= esc_html__( 'Username', 'wkr' ) ?></label>
				<div class="control">
					<input class="input" type="text" v-model.trim="loginForm.username" autocomplete="username" required>
				</div>
			</div>
			<div class="field">
				<label class="label"><?= esc_html__( 'Password', 'wkr' ) ?></label>
				<div class="control">
					<input class="input" type="password" v-model="loginForm.password" autocomplete="current-password" required>
				</div>
			</div>
			<p v-if="loginError" class="help is-danger">{{ loginError }}</p>
			<button class="button is-primary" type="submit" :disabled="loginBusy">
				<?= esc_html__( 'Log in', 'wkr' ) ?>
			</button>
		</form>
	</section>

	<template v-else>
	<header class="topbar">
		<button class="button is-ghost menu-toggle" type="button" aria-label="<?= esc_attr__( 'Open menu', 'wkr' ) ?>" @click="openSidebar">
			<i class="fa-solid fa-bars" aria-hidden="true"></i>
		</button>
		<h1 class="topbar-title"><?= __( 'Admin', 'wkr' ) ?></h1>
		<span class="select is-small language-switch">
			<select :value="locale" aria-label="<?= esc_attr__( 'Language', 'wkr' ) ?>" @change="switchLocale( $event.target.value )">
				<option v-for="item in locales" :key="item.value" :value="item.value">{{ item.label }}</option>
			</select>
		</span>
		<?php if ( has_role_or_higher( 'admin' ) ) : ?>
		<a class="button is-ghost" href="<?= htmlspecialchars( \App\Frontend\PageRouter::SETTINGS_PATH, ENT_QUOTES, 'UTF-8' ) ?>"><?= esc_html__( 'System settings', 'wkr' ) ?></a>
		<?php endif; ?>
		<button v-if="loggedIn" class="button is-ghost" type="button" aria-label="<?= esc_attr__( 'Log out', 'wkr' ) ?>" title="<?= esc_attr__( 'Log out', 'wkr' ) ?>" @click="logout">
			<i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
		</button>
	</header>

	<div class="layout">
		<div v-if="sidebarOpen" class="backdrop" @click="closeSidebar"></div>

		<aside class="sidebar" :class="{ 'is-open': sidebarOpen }" :aria-hidden="!sidebarOpen ? 'true' : null">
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
										<a :class="{ 'is-active': isActive( child.id ) }" :href="hrefFor( child.id )" @click="closeSidebar">
										<i class="fa-solid" :class="iconFor( child )" aria-hidden="true"></i>
										<span>{{ child.label }}</span>
										</a>
									</li>
								</ul>
							</template>
							<a v-else :class="{ 'is-active': isActive( item.id ) }" :href="hrefFor( item.id )" @click="closeSidebar">
								<i class="fa-solid" :class="iconFor( item )" aria-hidden="true"></i>
								<span>{{ item.label }}</span>
							</a>
						</li>
					</ul>
				</section>
			</nav>
		</aside>

		<main class="content">
			<div class="content-inner box">
				<div v-show="loading" class="notice"><?= __( 'Loading module…', 'wkr' ) ?></div>
				<div v-if="error" class="notification is-danger is-light">
					<p><?= __( 'Failed to load module', 'wkr' ) ?></p>
					<p class="mb-2">{{ error }}</p>
					<button class="button is-small" type="button" @click="loadCurrent"><?= __( 'Retry', 'wkr' ) ?></button>
				</div>
				<div ref="moduleHost"></div>
				<p><?= htmlspecialchars( $view['heading'] ?? '', ENT_QUOTES, 'UTF-8' ) ?></p>
			</div>
		</main>
	</div>
	</template>
</div>

<script>
window.WKR_ADMIN_BASE = <?= $jsonEncode( $adminPath ) ?>;
window.WKR_ADMIN_LOGGED_IN = <?= $jsonEncode( $view['loggedIn'] ) ?>;
window.WKR_ADMIN_MENU = <?= $jsonEncode( $menu ) ?>;
window.WKR_ADMIN_LOCALE = <?= $jsonEncode( wkr_locale() ) ?>;
window.WKR_ADMIN_LOCALES = <?= $jsonEncode( $locales ) ?>;
window.WKR_ADMIN_ROUTE = <?= $jsonEncode( $view['route'] ) ?>;
window.WKR_ADMIN_TYPES = <?= $jsonEncode( $types ) ?>;
window.WKR_ADMIN_PER_PAGE = <?= $jsonEncode( $perPage ) ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/vue@3.5.13/dist/vue.global.prod.js"></script>
<script src="/assets/wkr.js?v=<?= (string) filemtime( dirname( __DIR__ ) . '/assets/wkr.js' ) ?>"></script>
<script src="<?= $adminPathAttr ?>/app.js"></script>
</body>
</html>
