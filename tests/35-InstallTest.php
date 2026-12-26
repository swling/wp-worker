<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Config;
use App\DB\LoggedMedoo;
use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use App\DB\Table\Wpdb;
use App\Http\RequestState;
use App\Install\Installer;

/**
 * 浏览器安装：表单校验、配置生成、管理员创建与入口顺序。
 * 管理员写入用内存库真实表验证，不碰项目根目录的 config.php。
 */

/** @return array<string, string> */
function buildInstallFormValues(): array {
	return array(
		'db_host'              => '127.0.0.1',
		'db_name'              => 'cms',
		'db_user'              => 'cms_user',
		'db_password'          => 'db_secret',
		'db_port'              => '3306',
		'db_charset'           => 'utf8mb4',
		'db_prefix'            => 'wp_',
		'admin_login'          => 'admin',
		'admin_email'          => 'admin@example.com',
		'admin_password'       => 'StrongPass123!',
		'admin_password_again' => 'StrongPass123!',
	);
}

/** 创建用户表并挂好全局 $wpdb，供 UserService 写入。 */
function installUserFixture(): void {
	RequestState::reset();

	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
		)
	);
	$wpdb            = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;

	$medoo->exec( 'CREATE TABLE wp_users (
		ID INTEGER PRIMARY KEY,
		user_login TEXT,
		user_nicename TEXT DEFAULT "",
		user_email TEXT DEFAULT "",
		user_url TEXT DEFAULT "",
		user_registered TEXT DEFAULT "",
		user_pass TEXT DEFAULT "",
		display_name TEXT DEFAULT "",
		user_status INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
}

test( '安装表单校验合法输入并规整端口与字符集', static function (): void {
	$parsed = Installer::parseForm( buildInstallFormValues() );

	assertSame( array(), $parsed['errors'] );
	assertSame( 3306, $parsed['values']['db_port'] );
	assertSame( 'utf8mb4', $parsed['values']['db_charset'] );
	assertSame( 'StrongPass123!', $parsed['values']['admin_password'] );
} );

test( '安装表单拒绝缺失字段、非法邮箱与不一致密码', static function (): void {
	$parsed = Installer::parseForm( array() );

	assertTrue( isset( $parsed['errors']['db_host'] ) );
	assertTrue( isset( $parsed['errors']['db_name'] ) );
	assertTrue( isset( $parsed['errors']['admin_email'] ) );
	assertTrue( isset( $parsed['errors']['admin_password'] ) );

	$bad = buildInstallFormValues();
	$bad['db_prefix']            = 'bad-prefix';
	$bad['admin_password_again'] = 'another-password';
	$parsed                      = Installer::parseForm( $bad );

	assertTrue( isset( $parsed['errors']['db_prefix'] ) );
	assertTrue( isset( $parsed['errors']['admin_password_again'] ) );
} );

test( '生成的 config.php 是自包含副本并写入表单数据库信息', static function (): void {
	$directory = sys_get_temp_dir() . '/wkr-install-' . bin2hex( random_bytes( 6 ) );
	mkdir( $directory );
	$target = $directory . '/config.php';

	Installer::writeConfig( buildInstallFormValues(), $target );

	$source = (string) file_get_contents( $target );
	// 复制整份模板生成自包含文件：不再 require config-simple.php，运行时不依赖模板。
	assertFalse( str_contains( $source, "require __DIR__ . '/config-simple.php'" ), '生成的配置不应再依赖模板文件' );
	// db 段替换成表单字面值，app / cache 段原样保留。
	assertTrue( str_contains( $source, "'host' => '127.0.0.1'" ), 'db host 应为字面值' );
	assertTrue( str_contains( $source, "'database' => 'cms'" ), 'db 库名应为字面值' );
	assertFalse( str_contains( $source, "getenv( 'WP_DB_HOST' )" ), 'db 段不应残留 getenv 回落' );
	assertTrue( str_contains( $source, '$app' ) && str_contains( $source, '$cache' ), '应保留 app / cache 段' );

	$config = require $target;
	assertSame( 'mysql', $config['db']['type'] );
	assertSame( '127.0.0.1', $config['db']['host'] );
	assertSame( 'cms', $config['db']['database'] );
	assertSame( 'cms_user', $config['db']['username'] );
	assertSame( 'db_secret', $config['db']['password'] );
	assertSame( 3306, $config['db']['port'] );
	assertSame( 'wp_', $config['db']['prefix'] );
	assertTrue( isset( $config['app'] ) );
	assertTrue( isset( $config['cache'] ) );

	unlink( $target );
	rmdir( $directory );
} );

test( '安装流程用 administrator 角色创建超级管理员', static function (): void {
	installUserFixture();

	$values  = Installer::parseForm( buildInstallFormValues() )['values'];
	$adminId = Installer::saveAdministrator( $values );
	$againId = Installer::saveAdministrator( $values );

	$user = ( new Users() )->get( $adminId );
	assertSame( $adminId, $againId );
	assertSame( 'admin', $user['user_login'] ?? '' );
	assertSame( 'admin@example.com', $user['user_email'] ?? '' );
	assertTrue( Auth::verifyPassword( 'StrongPass123!', (string) ( $user['user_pass'] ?? '' ) ) );
	assertSame( array( 'administrator' => true ), ( new UserMeta() )->getValue( $adminId, 'wp_capabilities' ) );
} );

test( 'tablesHaveData 按行数据判定：空表可装、任一表有行即须停', static function (): void {
	installUserFixture(); // 建空白的 wp_users / wp_usermeta
	$wpdb = $GLOBALS['wpdb'];

	// 表都在但没有行 → 不算已装，可继续安装。
	assertFalse( Installer::tablesHaveData( $wpdb, array( 'users', 'usermeta' ) ), '空表不应判为已装' );

	// 任一表出现行数据 → 视为已装/危险，安装须中止以免损坏既有数据。
	$wpdb->query( 'INSERT INTO wp_users (ID, user_login, user_pass) VALUES (1, "admin", "x")' );
	assertTrue( Installer::tablesHaveData( $wpdb, array( 'users', 'usermeta' ) ), '有数据应判为已装' );
	// 只看仍为空的表 → 依然未装。
	assertFalse( Installer::tablesHaveData( $wpdb, array( 'usermeta' ) ), '仅空表时不应判为已装' );
} );

test( '安装表单渲染包含全部字段并转义错误提示', static function (): void {
	$savedScript = $_SERVER['SCRIPT_NAME'] ?? null;
	$_SERVER['SCRIPT_NAME'] = '/install.php';

	$html = Installer::renderForm( array( 'db_host' => '<bad>' ), array( 'db_name' => 'a"b' ) );
	// 管理员字段报错时应停在第二步。
	$htmlAdmin = Installer::renderForm( array( 'admin_password' => 'bad' ) );

	if ( $savedScript === null ) {
		unset( $_SERVER['SCRIPT_NAME'] );
	} else {
		$_SERVER['SCRIPT_NAME'] = $savedScript;
	}

	assertTrue( str_contains( $html, 'action="/install.php"' ) );
	assertTrue( str_contains( $html, 'name="db_host"' ) );
	assertTrue( str_contains( $html, 'name="db_prefix"' ) );
	assertTrue( str_contains( $html, 'name="admin_login"' ) );
	assertTrue( str_contains( $html, 'name="admin_email"' ) );
	assertTrue( str_contains( $html, 'name="admin_password"' ) );
	assertTrue( str_contains( $html, '&lt;bad&gt;' ) );
	assertTrue( str_contains( $html, 'value="a&quot;b"' ) );
	assertTrue( str_contains( $html, '/assets/css/bulma.min.css' ) );
	assertTrue( str_contains( $html, 'class="box"' ) );
	// 两步向导：单表单，数据库/管理员两组字段分步显示，由前端切换。
	assertTrue( str_contains( $html, 'id="step-1"' ) && str_contains( $html, 'id="step-2"' ), '应有两步面板' );
	// 统一页脚：唯一提交按钮；Next 与 Install 同为 is-primary；Back 始终在左。
	assertTrue( substr_count( $html, 'type="submit"' ) === 1, '应只有一个提交按钮' );
	assertTrue( str_contains( $html, 'class="button is-primary" type="button" id="to-step-2"' ), 'Next 应为主按钮样式' );
	assertTrue( str_contains( $html, 'type="submit" id="install-btn">' ), 'Install 提交按钮应存在' );
	// 第一步：Back 置灰不可点，Install 隐藏，只露 Next。
	assertTrue( str_contains( $html, 'id="to-step-1" disabled' ), '第一步 Back 应禁用' );
	assertTrue( str_contains( $html, 'class="button is-primary is-hidden" type="submit" id="install-btn">' ), '第一步应隐藏 Install' );
	// 管理员报错停在第二步：Back 可用、Install 露出、Next 隐藏。
	assertTrue( str_contains( $htmlAdmin, 'class="button is-primary is-hidden" type="button" id="to-step-2"' ), '第二步应隐藏 Next' );
	assertTrue( str_contains( $htmlAdmin, 'class="button is-primary" type="submit" id="install-btn">' ), '第二步 Install 不应隐藏' );
	assertFalse( str_contains( $htmlAdmin, 'id="to-step-1" disabled' ), '第二步 Back 应可用' );
	// 数据库报错时停在第一步，第二步隐藏。
	assertTrue( str_contains( $html, 'class="box is-hidden" id="step-2"' ), '数据库报错应隐藏第二步' );
	// 管理员报错时停在第二步，第一步隐藏。
	assertTrue( str_contains( $htmlAdmin, 'class="box is-hidden" id="step-1"' ), '管理员报错应隐藏第一步' );
	// 字段用 Bulma 横向布局（label 与输入并排）压低整页高度。
	assertTrue( str_contains( $html, 'field is-horizontal' ), '字段应横向排布避免过高' );
	assertTrue( str_contains( $html, 'id="password-match-help"' ) );
	assertTrue( str_contains( $html, 'Passwords do not match.' ) );
	assertTrue( str_contains( $html, 'readonly' ) );
} );

test( '安装入口顺序：先判入口与已装、有数据中断、只建缺失、配置最后写', static function (): void {
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/install.php' );

	// 前置两道门（入口 503、已装判定）都在渲染表单之前。
	$entryGate  = strpos( $source, "str_ends_with( \$path, '/install.php' )" );
	$notFound   = strpos( $source, 'http_response_code( 503 )' );
	$installed  = strpos( $source, 'Installer::isInstalled' );
	$formRender = strpos( $source, 'Installer::renderForm()' );
	assertTrue( $entryGate !== false, '应有入口路径判定' );
	assertTrue( $notFound !== false, '非入口应 503' );
	assertTrue( $entryGate < $notFound, '入口判定应在 503 之前' );
	assertTrue( $installed !== false, '应有已安装判定' );
	assertTrue( $formRender !== false, '应渲染安装表单' );
	assertTrue( $installed < $formRender, '已装好应在给表单前拦下' );
	assertTrue( str_contains( $source, 'Already installed' ), '已装好应给已安装页' );

	// 进入安装后：连库 → 查表 → 按数据判据 → 只建缺失表 → 建管理员 → 最后写 config。
	$databaseOpen = strpos( $source, 'new Database' );
	$tablesCheck  = strpos( $source, 'SHOW TABLES' );
	$dataGuard    = strpos( $source, 'Installer::tablesHaveData' );
	$createSkip   = strpos( $source, 'in_array( $property, $existing' );
	$adminCreated = strpos( $source, 'Installer::saveAdministrator' );
	$configWritten = strpos( $source, 'Installer::writeConfig' );
	assertTrue( $databaseOpen !== false, '应连接数据库' );
	assertTrue( $tablesCheck !== false, '应查询表清单' );
	assertTrue( $databaseOpen < $tablesCheck, '先连库再查表' );
	assertTrue( $dataGuard !== false, '应按行数据判定' );
	assertTrue( $tablesCheck < $dataGuard, '查表后按行数据判据' );
	assertTrue( $createSkip !== false, '应跳过已存在表' );
	assertTrue( $dataGuard < $createSkip, '判无数据后只建缺失表' );
	assertTrue( $adminCreated < $configWritten, '配置最后写入' );

	// 不再有 config 裸拦截 / 409 早退。
	assertFalse( str_contains( $source, 'Installer::configExists' ), '不应再用 config.php 拦截' );
	assertFalse( str_contains( $source, 'http_response_code( 409 )' ), '不应再有 409 早退' );
	assertTrue( str_contains( $source, 'Installer::renderForm' ) );
} );

test( '主入口保持原结构，未安装转交下沉到请求处理器以保证 worker 启动', static function (): void {
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/index.php' );

	assertTrue( str_contains( $source, "require __DIR__ . '/bootstrap.php'" ) );
	// 保留原作者的变量名：处理器仍叫 $handler；启动失败提示按约定用英文。
	assertTrue( str_contains( $source, '$handler = static function' ), '不应重命名处理器变量' );
	assertTrue( str_contains( $source, 'Application failed to start:' ), '启动失败提示应为英文' );
	// 未安装时本次请求转交 install.php（它自判入口 / 已装 / 提交），且转交在请求处理器内。
	assertTrue( str_contains( $source, "require __DIR__ . '/install.php'" ) );
	$handlerPos = strpos( $source, '$handler = static function' );
	$installPos = strpos( $source, "require __DIR__ . '/install.php'" );
	$createPos  = strpos( $source, 'Application::create(' );
	$loopPos    = strpos( $source, 'while ( frankenphp_handle_request' );
	assertTrue( $handlerPos !== false && $installPos !== false && $createPos !== false && $loopPos !== false );
	assertTrue( $handlerPos < $installPos, '未安装转交必须在请求处理器内，不能发生在 worker 启动期' );
	assertTrue( $installPos < $createPos, '未安装应在装配应用前就交给安装脚本' );
	assertTrue( $createPos < $loopPos, '应用装配先于循环，且只装配一次' );
	assertSame( 1, substr_count( $source, 'Application::create(' ), '应用装配应仍为单点' );
	// worker 启动时必须无条件进入 frankenphp_handle_request()，不能有顶层 return / exit。
	$startup = substr( $source, (int) strpos( $source, '$isWorker =' ), $handlerPos - (int) strpos( $source, '$isWorker =' ) );
	assertFalse( str_contains( $startup, 'return;' ), 'worker 启动期不得提前 return，否则无法到达 frankenphp_handle_request()' );
	assertFalse( str_contains( $source, 'exit(' ), 'worker 入口不应以 exit 提前终止' );
	// worker 判定与循环仍在主入口内（未再新造运行类）。
	assertTrue( str_contains( $source, 'FRANKENPHP_WORKER' ) );
	assertTrue( str_contains( $source, 'frankenphp_handle_request' ) );
	assertFalse( str_contains( $source, 'Runner' ), '不应引入额外的运行类文件' );
	// 安装的路径判定与 503 属于安装脚本职责，不出现在主入口。
	assertFalse( str_contains( $source, 'str_ends_with' ), '主入口不应做安装路径判定' );
	assertFalse( str_contains( $source, 'http_response_code( 503 )' ), '主入口不应有 503 分支' );
} );

test( '目录索引的直连守卫在未安装时交给安装脚本而非抛致命错误', static function (): void {
	foreach ( array( 'dashboard/index.php', 'settings/index.php' ) as $relative ) {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/' . $relative );
		$guard   = strpos( $source, 'if ( ! isset( $view ) )' );
		$config  = strpos( $source, "'/config.php'" );
		$install = strpos( $source, "'/install.php'" );
		$create  = strpos( $source, 'Application::create(' );

		assertTrue( $guard !== false && $config !== false && $install !== false && $create !== false, $relative . ' 应有自举守卫与未安装转交' );
		assertTrue( $guard < $config && $config < $install && $install < $create, $relative . ' 应先判 config.php 再交安装脚本' );
	}
} );
