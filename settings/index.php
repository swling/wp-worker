<?php
declare( strict_types=1 );

// Caddy 的 php_server 会把设置目录索引直接执行本文件，绕过应用入口；
// 此时没有 $view，转入单次请求处理，仍由 PageRouter 重新渲染本模板。
if ( ! isset( $view ) ) {
	require dirname( __DIR__ ) . '/bootstrap.php';
	\App\Application::create()->handle();

	return;
}

/**
 * 独立系统设置入口：左侧菜单由 GET group 切换，右侧加载对应 Vue 表单。
 * 菜单写在本文件的 $groups 里，字段默认值在 settings.js，表单模板在 forms/{group}.php。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     settingsPath: string,
 *     route: array{path: string, type: string, params: array{group: string}}
 * } $view
 */

$settingsPath = $view['settingsPath'];

$locales = array();

foreach ( wkr_locales() as $locale ) {
	$locales[] = array(
		'value' => $locale,
		'label' => __( $locale === 'en_US' ? 'English' : 'Simplified Chinese', 'wkr' ),
	);
}

$groups = array(
	'general'      => '常规设置',
	'accesskey'    => '云平台 Access Key',
	'transaction'  => '支付及订单设置',
	'payment'      => '支付接口配置',
	'sms'          => '短信配置',
	'captcha'      => '验证码配置',
	'social_login' => '社交登录',
	'oss'          => '对象存储',
	'cdn'          => 'CDN 配置',
	'app'          => 'App 配置',
	'email'        => 'Email 配置',
	'affiliate'    => '营销推广',
	'optimize'     => '优化选项',
);
$groupIcons = array(
	'general'      => 'fa-gear',
	'accesskey'    => 'fa-key',
	'transaction'  => 'fa-receipt',
	'payment'      => 'fa-credit-card',
	'sms'          => 'fa-message',
	'captcha'      => 'fa-shield-halved',
	'social_login' => 'fa-right-to-bracket',
	'oss'          => 'fa-cloud-arrow-up',
	'cdn'          => 'fa-globe',
	'app'          => 'fa-mobile-screen',
	'email'        => 'fa-envelope',
	'affiliate'    => 'fa-bullhorn',
	'optimize'     => 'fa-gauge-high',
);
$group        = (string) $view['route']['params']['group'];

if ( ! isset( $groups[ $group ] ) ) {
	$group = array_key_first( $groups );
}

$formFile = dirname( __DIR__ ) . $settingsPath . '/forms/' . $group . '.php';

if ( ! is_file( $formFile ) ) {
	$formFile = dirname( __DIR__ ) . $settingsPath . '/forms/general.php';
}

$jsonEncode = static function ( mixed $value ): string {
	return (string) json_encode(
		$value,
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
	);
};
?>
<!doctype html>
<html lang="<?= htmlspecialchars( wkr_locale(), ENT_QUOTES, 'UTF-8' ) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc_html__( 'System settings', 'wkr' ) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.2/css/bulma.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css">
<link rel="stylesheet" href="<?= htmlspecialchars( $settingsPath, ENT_QUOTES, 'UTF-8' ) ?>/settings.css">
</head>
<body>
<div id="settings-app">
	<header class="topbar">
		<h1 class="topbar-title"><?= esc_html__( 'System settings', 'wkr' ) ?></h1>
		<span class="select is-small language-switch">
			<select id="settings-locale" aria-label="<?= esc_attr__( 'Language', 'wkr' ) ?>">
				<?php foreach ( $locales as $localeItem ) : ?>
				<option value="<?= htmlspecialchars( $localeItem['value'], ENT_QUOTES, 'UTF-8' ) ?>" <?= $localeItem['value'] === wkr_locale() ? 'selected' : '' ?>><?= htmlspecialchars( $localeItem['label'], ENT_QUOTES, 'UTF-8' ) ?></option>
				<?php endforeach; ?>
			</select>
		</span>
		<a class="button is-ghost" href="<?= htmlspecialchars( \App\Frontend\PageRouter::ADMIN_PATH, ENT_QUOTES, 'UTF-8' ) ?>"><?= esc_html__( 'Back to dashboard', 'wkr' ) ?></a>
		<button class="button is-ghost" type="button" aria-label="<?= esc_attr__( 'Log out', 'wkr' ) ?>" title="<?= esc_attr__( 'Log out', 'wkr' ) ?>" id="settings-logout">
			<i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
		</button>
	</header>
	<div class="layout">
		<aside class="sidebar">
			<nav class="menu">
			<p class="menu-label"><?= esc_html__( 'Settings', 'wkr' ) ?></p>
			<ul class="menu-list">
				<?php foreach ( $groups as $groupKey => $groupLabel ) : ?>
				<li>
					<a class="<?= $groupKey === $group ? 'is-active' : '' ?>"
						href="<?= htmlspecialchars( $settingsPath . '?group=' . $groupKey, ENT_QUOTES, 'UTF-8' ) ?>"><i class="fa-solid <?= $groupIcons[ $groupKey ] ?>" aria-hidden="true"></i><?= $groupLabel ?></a>
				</li>
				<?php endforeach; ?>
			</ul>
			</nav>
		</aside>
		<main class="content settings-content" id="settings-form">
			<?php include $formFile; ?>
		</main>
	</div>
</div>
<script>
// 单一设置数据对象，风格与面板 dashboard_data 统一（const xxx_data 全局，不挂 window）。
const settings_data = <?= $jsonEncode( array( 'group' => $group, 'optionName' => 'wnd', 'savedText' => __( 'Saved', 'wkr' ), 'locale' => wkr_locale(), 'dashboardPath' => \App\Frontend\PageRouter::ADMIN_PATH ) ) ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/vue@3.5.13/dist/vue.global.prod.js"></script>
<script src="/assets/wkr.js?v=<?= (string) filemtime( dirname( __DIR__ ) . '/assets/wkr.js' ) ?>"></script>
<script src="<?= htmlspecialchars( $settingsPath, ENT_QUOTES, 'UTF-8' ) ?>/settings.js"></script>
</body>
</html>
