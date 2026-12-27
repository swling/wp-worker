<?php
declare( strict_types=1 );

use App\Application;
use App\Form\FormBuilder;
use App\Frontend\PageRouter;

/**
 * Caddy php_server 可能直接执行本文件绕过应用入口；$view 未注入时转入单次请求处理，
 * 仍由 PageRouter 重新渲染本模板。
 */
if ( ! isset( $view ) ) {
	require dirname( __DIR__ ) . '/bootstrap.php';

	// 未安装时交给安装脚本统一响应（非安装入口返回 503），避免装配期抛致命错误。
	if ( ! is_file( dirname( __DIR__ ) . '/config.php' ) ) {
		require dirname( __DIR__ ) . '/install.php';

		return;
	}

	Application::create()->handle();

	return;
}

/**
 * 独立系统设置入口：左侧菜单由 GET group 切换，右侧按结构渲染对应表单。
 * 菜单写在本文件的 $groups 里，字段声明在 forms/{group}.php，配置初值就地回填。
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

// 分组与声明文件：未知分组回落首个分组，缺失声明文件回落 general。
$group = (string) $view['route']['params']['group'];

if ( ! isset( $groups[ $group ] ) ) {
	$group = array_key_first( $groups );
}

$formFile = WKR_ROOT . $settingsPath . '/forms/' . $group . '.php';

if ( ! is_file( $formFile ) ) {
	$formFile = WKR_ROOT . $settingsPath . '/forms/general.php';
}

// 提交契约：所有分组共用 admin/update-config，按 config 分区提交。
$formBuilder = new FormBuilder( 'settings-form-' . $group );
$formBuilder->setAction( 'admin/update-config' );
$formBuilder->setPayloadRoot( 'config' );
$formBuilder->setSubmit( __( 'Save', 'wkr' ) );
$formBuilder->setSavedMessage( __( 'Saved', 'wkr' ) );
$formBuilder->setLabelWidth( '12rem' );

// 声明文件只向生成器追加字段，再由生成器导出完整结构。
require $formFile;

$formStructure = $formBuilder->getStructure();

// 按字段名回填当前配置；单选与下拉对齐声明选项的值类型，避免严格比较时选中态落空。
$configValues = wkr_get_config();

foreach ( $formStructure['fields'] as &$field ) {
	$name = (string) ( $field['name'] ?? '' );
	if ( $name === '' || ! array_key_exists( $name, $configValues ) ) {
		continue;
	}

	$value    = $configValues[ $name ];
	$options  = $field['props']['options'] ?? array();
	$isChoice = $field['type'] === 'radio' || $field['type'] === 'select';

	if ( is_array( $options ) && $isChoice ) {
		foreach ( $options as $optionValue ) {
			if ( (string) $optionValue === (string) $value ) {
				$value = $optionValue;
				break;
			}
		}
	}

	$field['value'] = $value;
}
unset( $field );

// 下发设置页的单一数据对象，转义字符兼顾内联脚本安全。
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
		<a class="button is-ghost" href="<?= home_url( PageRouter::ADMIN_PATH ) ?>"><?= esc_html__( 'Back to dashboard', 'wkr' ) ?></a>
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
// 单一设置数据对象，以 const 全局常量内联下发，不挂 window。
const settings_data = <?= $jsonEncode( array( 'group' => $group, 'savedText' => __( 'Saved', 'wkr' ), 'locale' => wkr_locale(), 'dashboardPath' => home_url( PageRouter::ADMIN_PATH ), 'form' => $formStructure ) ) ?>;
</script>
</body>
</html>
