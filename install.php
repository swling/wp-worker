<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackendFactory;
use App\Config;
use App\DB\Database;
use App\Install\Installer;
use App\Schema\DatabaseSchema;

/**
 * 浏览器安装入口：判定请求是否属于安装入口，按「前缀表是否有数据」决定是否可装，再建表、建管理员、生成 config.php。
 *
 * index.php 在站点未安装时把请求整体转交本脚本，因此本脚本负责「未安装」的全部响应：
 *   - 非安装入口路径（如 /dashboard）→ 站点尚未就绪，返回 503 纯文本，不吐表单；
 *   - 安装入口路径（/ /index.php /install.php）→ 继续下面的判断。
 * 判据统一为「本项目前缀下的表是否已有行数据」（Installer::isInstalled / tablesHaveData），而非表是否存在：
 *   - 已有数据 → 视为已装或危险：进入页返回「已安装」页；提交阶段抛错中断，绝不损坏既有表；
 *   - 无数据（表为空或不存在）→ 允许安装：只建缺失的表，已存在的空表原样跳过，绝不 DROP 或改写。
 * config.php 有无只决定何时连库判断：有则在渲染表单前查，无则在提交拿到连接后查。config.php 始终最后写入。
 */

require_once __DIR__ . '/bootstrap.php';

header( 'Content-Type: text/html; charset=utf-8' );

$root = __DIR__;

// 入口判定：只有安装入口才渲染安装流程；其它路径视为站点未就绪，返回 503（与启动失败同为纯文本）。
$requestUri = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
$path       = (string) parse_url( $requestUri, PHP_URL_PATH );
$path       = rtrim( $path, '/' );

$isInstallEntry = str_ends_with( $path, '/index.php' ) || str_ends_with( $path, '/install.php' );
if ( $path !== '' && ! $isInstallEntry ) {
	http_response_code( 503 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Site not installed. Open install.php to run the installer.', "\n";
	return;
}

// 前缀表已有数据即视为已装好：不再给表单，直接引导去面板。
if ( Installer::isInstalled( $root ) ) {
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Already installed</title></head><body>';
	echo '<h1>Already installed</h1>';
	echo '<p>This site is already installed. <a href="./dashboard">Open dashboard</a>.</p>';
	echo '<p>To reinstall, drop the tables or remove <code>config.php</code> first.</p>';
	echo '</body></html>', "\n";
	return;
}

if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'POST' ) {
	echo Installer::renderForm();
	return;
}

$parsed = Installer::parseForm( $_POST );
if ( $parsed['errors'] !== array() ) {
	http_response_code( 422 );
	echo Installer::renderForm( $parsed['errors'], $parsed['values'] );
	return;
}

$values = $parsed['values'];

try {
	$config = Config::fromArray(
		array(
			'db'    => Installer::buildDatabaseOptions( $values ),
			'cache' => array( 'enabled' => false, 'prefix' => 'wkr' ),
		)
	);

	// 写用户会触发缓存失效，先注入安装期配置，避免回退读还不存在的 config.php。
	CacheBackendFactory::configure( $config );

	$database = new Database( $config );
	$wpdb     = $database->wpdb();

	// 旧代码通过全局 $wpdb 读取表名，安装时同样挂上，保证建表与写入行为一致。
	$GLOBALS['wpdb'] = $wpdb;

	// 安全阀与逐表处理：本项目前缀下的表若已有行数据，立即中止以免损坏；否则只建缺失的表，
	// 已存在的（空）表原样跳过，绝不 DROP 或改写。
	$statements = DatabaseSchema::getStatements( $wpdb );
	$present    = (array) $wpdb->get_col( 'SHOW TABLES' );
	$existing   = DatabaseSchema::findExisting( $wpdb, $present );

	if ( Installer::tablesHaveData( $wpdb, $existing ) ) {
		throw new RuntimeException( 'Existing tables already contain data; install aborted to avoid damage.' );
	}

	$created = 0;
	foreach ( $statements as $property => $sql ) {
		if ( in_array( $property, $existing, true ) ) {
			continue;
		}
		if ( $wpdb->query( $sql ) === false ) {
			throw new RuntimeException( 'Failed to create table ' . $property . ': ' . $wpdb->last_error );
		}
		++$created;
	}

	$adminId = Installer::saveAdministrator( $values );

	// 配置最后写入：前面的任一步失败都不会留下一个指向半成品站点的 config.php。
	Installer::writeConfig( $values, $root . '/config.php' );

	if ( $created > 0 ) {
		$summary = 'Created ' . $created . ' tables and administrator #' . $adminId . '.';
	} else {
		$summary = 'Reused existing tables; administrator #' . $adminId . ' ready.';
	}

	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Installed</title></head><body>';
	echo '<h1>Installation complete</h1>';
	echo '<p>', $summary, '</p>';
	echo '<p><a href="./dashboard">Open dashboard</a></p>';
	echo '</body></html>', "\n";
} catch ( Throwable $e ) {
	http_response_code( 500 );
	echo Installer::renderForm( array( 'install_failed' => $e->getMessage() ), $values );
}
