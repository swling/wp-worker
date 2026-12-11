<?php
declare( strict_types=1 );

/**
 * 安装页模板：由 Installer::renderForm() 引入，输出两步安装表单。
 *
 * 两步是纯前端体验——单个 <form>、一次提交：JS 控制「数据库」「管理员」两组字段
 * 分步显示。两步共用同一条页脚动作栏（左 Back、右主按钮），主按钮位置与样式始终一致：
 * 第一步为「Next」（前端原生校验拦下空值/非法值再切步），第二步为「Install」提交。
 * 服务端流程不变，仍一次收到全部字段并整体校验，全部成功后才写 config.php。
 *
 * 安装期尚未生成 config.php，提示语保持英文原文，不经 __() 翻译。
 * 字段用 Bulma 官方横向写法（field is-horizontal + field-label is-normal）；
 * 步骤条用 Bulma tag（当前步 is-primary、已完成 is-success），颜色随主题、不自造色值。
 * 输出统一用 $esc 转义，回显已填值时防止 XSS。
 *
 * @var array<string, string> $errors 按字段归类的错误
 * @var array<string, string|int> $values 表单值（已合并默认值）
 * @var array<int, string> $charsets 可选数据库字符集
 * @var string $action 表单提交地址
 */

$esc = static fn( string $value ): string => htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );

// 服务端回传错误时，若管理员字段有问题则直接停在第二步，让用户立刻看到红字。
$adminKeys = array( 'admin_login', 'admin_email', 'admin_password', 'admin_password_again' );
$openStep  = array_intersect( array_keys( $errors ), $adminKeys ) === array() ? 1 : 2;
$isStep2   = $openStep === 2;
?>
<!doctype html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Install</title>
	<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.2/css/bulma.min.css">
	<style>
		.section { padding-top: 1.5rem; padding-bottom: 1rem; }
		.install-wrap { max-width: 640px; margin: 0 auto; }
		.install-steps { display: flex; align-items: center; gap: .6rem; margin: .5rem 0 1.25rem; }
		.install-steps .step-line { flex: 1; height: 2px; }
		.install-actions { display: flex; align-items: center; gap: .5rem; margin-top: 1.25rem; }
		.install-actions .grow { flex: 1; }
	</style>
</head>
<body>
<section class="section">
	<div class="container install-wrap">
		<h1 class="title is-3">Install CMS</h1>
		<p class="subtitle is-6">Create the database and administrator account before first use.</p>

		<div class="install-steps">
			<span class="tag is-large <?= $isStep2 ? 'is-success' : 'is-primary' ?>" id="dot-1">1&nbsp;·&nbsp;Database</span>
			<span class="step-line has-background-grey-light" aria-hidden="true"></span>
			<span class="tag is-large <?= $isStep2 ? 'is-primary' : '' ?>" id="dot-2">2&nbsp;·&nbsp;Administrator</span>
		</div>

<?php if ( $errors !== array() ) : ?>
		<div class="notification is-danger is-light">
			<ul>
<?php foreach ( $errors as $message ) : ?>
				<li><?= $esc( $message ) ?></li>
<?php endforeach; ?>
			</ul>
		</div>
<?php endif; ?>

		<form id="install-form" method="post" action="<?= $esc( $action ) ?>">
			<div class="box<?= $isStep2 ? ' is-hidden' : '' ?>" id="step-1">
				<h2 class="title is-5">Database</h2>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_host">Host</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="db_host" name="db_host" type="text" required
								value="<?= $esc( (string) $values['db_host'] ) ?>">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_name">Name</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="db_name" name="db_name" type="text" required
								value="<?= $esc( (string) $values['db_name'] ) ?>">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_user">User</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="db_user" name="db_user" type="text" required
								value="<?= $esc( (string) $values['db_user'] ) ?>">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_password">Password</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="db_password" name="db_password" type="password">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_port">Port</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="db_port" name="db_port" type="number" required
								value="<?= $esc( (string) $values['db_port'] ) ?>">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_charset">Charset</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<div class="select is-fullwidth">
								<select id="db_charset" name="db_charset">
<?php foreach ( $charsets as $charset ) : ?>
									<option value="<?= $esc( $charset ) ?>"<?= $charset === (string) $values['db_charset'] ? ' selected' : '' ?>><?= $esc( $charset ) ?></option>
<?php endforeach; ?>
								</select>
							</div>
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="db_prefix">Prefix</label></div>
					<div class="field-body">
						<div class="field">
							<div class="control">
								<input class="input" id="db_prefix" name="db_prefix" type="text" required readonly
									value="<?= $esc( (string) $values['db_prefix'] ) ?>">
							</div>
							<p class="help">Fixed to wp_; the schema references wp_posts.</p>
						</div>
					</div>
				</div>
			</div>

			<div class="box<?= $isStep2 ? '' : ' is-hidden' ?>" id="step-2">
				<h2 class="title is-5">Administrator</h2>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="admin_login">Login</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="admin_login" name="admin_login" type="text" required
								value="<?= $esc( (string) $values['admin_login'] ) ?>">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="admin_email">Email</label></div>
					<div class="field-body">
						<div class="field"><div class="control">
							<input class="input" id="admin_email" name="admin_email" type="email" required
								value="<?= $esc( (string) $values['admin_email'] ) ?>">
						</div></div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="admin_password">Password</label></div>
					<div class="field-body">
						<div class="field">
							<div class="control">
								<input class="input" id="admin_password" name="admin_password" type="password" required>
							</div>
							<p class="help">At least 8 characters.</p>
						</div>
					</div>
				</div>

				<div class="field is-horizontal">
					<div class="field-label is-normal"><label class="label" for="admin_password_again">Confirm</label></div>
					<div class="field-body">
						<div class="field">
							<div class="control">
								<input class="input" id="admin_password_again" name="admin_password_again" type="password" required>
							</div>
							<p class="help" id="password-match-help"></p>
						</div>
					</div>
				</div>
			</div>

			<div class="install-actions">
				<button class="button" type="button" id="to-step-1"<?= $isStep2 ? '' : ' disabled' ?>>Back</button>
				<span class="grow"></span>
				<button class="button is-primary<?= $isStep2 ? ' is-hidden' : '' ?>" type="button" id="to-step-2">Next</button>
				<button class="button is-primary<?= $isStep2 ? '' : ' is-hidden' ?>" type="submit" id="install-btn">Install</button>
			</div>
		</form>

		<script>
			document.addEventListener( 'DOMContentLoaded', function () {
				var form = document.getElementById( 'install-form' );
				var step1 = document.getElementById( 'step-1' );
				var step2 = document.getElementById( 'step-2' );
				var dot1 = document.getElementById( 'dot-1' );
				var dot2 = document.getElementById( 'dot-2' );
				var back = document.getElementById( 'to-step-1' );
				var next = document.getElementById( 'to-step-2' );
				var install = document.getElementById( 'install-btn' );
				var password = form.querySelector( '[name="admin_password"]' );
				var confirmPassword = form.querySelector( '[name="admin_password_again"]' );
				var hint = document.getElementById( 'password-match-help' );

				function showStep( step ) {
					step1.classList.toggle( 'is-hidden', step !== 1 );
					step2.classList.toggle( 'is-hidden', step !== 2 );
					back.disabled = step === 1;
					next.classList.toggle( 'is-hidden', step !== 1 );
					install.classList.toggle( 'is-hidden', step !== 2 );
					dot1.classList.remove( 'is-primary', 'is-success' );
					dot2.classList.remove( 'is-primary', 'is-success' );
					dot1.classList.add( step === 1 ? 'is-primary' : 'is-success' );
					dot2.classList.toggle( 'is-primary', step === 2 );
				}

				function stepIsValid( panel ) {
					var valid = true;
					panel.querySelectorAll( 'input' ).forEach( function ( input ) {
						if ( ! valid ) {
							return;
						}
						if ( ! input.checkValidity() ) {
							input.reportValidity();
							valid = false;
						}
					} );

					return valid;
				}

				next.addEventListener( 'click', function () {
					if ( stepIsValid( step1 ) ) {
						showStep( 2 );
					}
				} );

				back.addEventListener( 'click', function () {
					showStep( 1 );
				} );

				function syncPasswordHint() {
					var mismatch = confirmPassword.value !== '' && password.value !== confirmPassword.value;
					hint.textContent = mismatch ? 'Passwords do not match.' : '';
					hint.classList.toggle( 'is-danger', mismatch );
				}

				password.addEventListener( 'input', syncPasswordHint );
				confirmPassword.addEventListener( 'input', syncPasswordHint );

				form.addEventListener( 'submit', function () {
					if ( ! stepIsValid( step2 ) ) {
						showStep( 2 );
						return;
					}
					install.disabled = true;
					install.classList.add( 'is-loading' );
				} );
			} );
		</script>
	</div>
</section>
</body>
</html>
