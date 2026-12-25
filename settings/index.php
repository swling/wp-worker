<?php
declare( strict_types=1 );

use App\Setting\SettingForm;

// Caddy 的 php_server 会把设置目录索引直接执行本文件，绕过应用入口；
// 此时没有 $view，转入单次请求处理，仍由 PageRouter 重新渲染本模板。
if ( ! isset( $view ) ) {
	require dirname( __DIR__ ) . '/bootstrap.php';
	\App\Application::create()->handle();

	return;
}

/**
 * 独立系统设置入口：左侧菜单由 GET group 切换，右侧按结构渲染对应表单。
 * 菜单写在本文件的 $groups 里，字段声明在 forms/{group}.php，配置初值由 SettingForm::fillValues() 回填。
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
	'general'      => __( 'General', 'wkr' ),
	'accesskey'    => __( 'API Keys', 'wkr' ),
	'transaction'  => __( 'Orders', 'wkr' ),
	'payment'      => __( 'Payments', 'wkr' ),
	'sms'          => __( 'SMS', 'wkr' ),
	'captcha'      => __( 'Captcha', 'wkr' ),
	'social_login' => __( 'Social Login', 'wkr' ),
	'oss'          => __( 'Storage', 'wkr' ),
	'cdn'          => __( 'CDN', 'wkr' ),
	'app'          => __( 'App', 'wkr' ),
	'email'        => __( 'Mail', 'wkr' ),
	'affiliate'    => __( 'Affiliate', 'wkr' ),
	'optimize'     => __( 'Optimization', 'wkr' ),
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

$formFile = WKR_ROOT . $settingsPath . '/forms/' . $group . '.php';

if ( ! is_file( $formFile ) ) {
	$formFile = WKR_ROOT . $settingsPath . '/forms/general.php';
}

$formBuilder = SettingForm::createBuilder( $group );

require $formFile;

$formStructure = SettingForm::fillValues( $formBuilder->getStructure(), wkr_get_config() );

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
<?php wkr_head( $view ); ?>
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
		<a class="button is-ghost" href="<?= home_url( \App\Frontend\PageRouter::ADMIN_PATH ) ?>"><?= esc_html__( 'Back to dashboard', 'wkr' ) ?></a>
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
						href="<?= home_url( $settingsPath ) . '?group=' . $groupKey ?>"><i class="fa-solid <?= $groupIcons[ $groupKey ] ?>" aria-hidden="true"></i><?= $groupLabel ?></a>
				</li>
				<?php endforeach; ?>
			</ul>
			</nav>
		</aside>
		<main class="content settings-content settings-form" id="settings-form"></main>
	</div>
</div>
<script>
// 单一设置数据对象，风格与面板 dashboard_data 统一（const xxx_data 全局，不挂 window）。
const settings_data = <?= $jsonEncode( array( 'group' => $group, 'savedText' => __( 'Saved', 'wkr' ), 'locale' => wkr_locale(), 'dashboardPath' => home_url( \App\Frontend\PageRouter::ADMIN_PATH ), 'form' => $formStructure ) ) ?>;
</script>
</body>
</html>
