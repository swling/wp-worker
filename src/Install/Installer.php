<?php
declare( strict_types=1 );

namespace App\Install;

use App\Config;
use App\DB\Database;
use App\DB\Table\Users;
use App\DB\Table\Wpdb;
use App\Schema\DatabaseSchema;
use App\Service\UserService;
use RuntimeException;
use Throwable;

/**
 * 浏览器安装的表单、校验、配置文件生成与超级管理员创建。
 *
 * 是否已安装以「本项目前缀下的表是否有行数据」为准（见 tablesHaveData），而非表是否存在：
 * 空表（无行）不算已装，可继续/重装；有数据即视为已装、须停止以免损坏。config.php 只决定何时能连库判断。
 * 本类只处理安装输入、判定与文件生成，DDL 由 install.php 经 $wpdb 执行。
 */
final class Installer {
	/** @var array<int, string> 允许写入建表语句的字符集 */
	private const DB_CHARSETS = array( 'utf8mb4', 'utf8' );

	/**
	 * 判断站点是否已安装：config.php 存在，且其库中本项目前缀的表已含行数据。
	 *
	 * 空表或表缺失都算未装好（返回 false），以便进入/继续安装；连不上库或配置非法同样返回 false。
	 *
	 * @param string $root 项目根目录
	 * @return bool 已有数据即已安装，返回 true
	 */
	public static function isInstalled( string $root ): bool {
		if ( ! is_file( rtrim( $root, '/' ) . '/config.php' ) ) {
			return false;
		}

		try {
			$wpdb     = ( new Database( Config::fromFile() ) )->wpdb();
			$present  = (array) $wpdb->get_col( 'SHOW TABLES' );
			$existing = DatabaseSchema::findExisting( $wpdb, $present );

			return static::tablesHaveData( $wpdb, $existing );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * 给定属性名列表中，只要有一张本项目表含行数据即返回 true；用于安装前的安全判断。
	 *
	 * 表名取 $wpdb->{$property}（已由 DatabaseSchema 注册为 前缀+属性），均为本项目自有名，反引号包裹。
	 *
	 * @param Wpdb                $wpdb     当前连接的 $wpdb 实例
	 * @param array<int, string>  $properties 待检查的属性名（通常来自 DatabaseSchema::findExisting）
	 * @return bool 任一表有行数据返回 true
	 */
	public static function tablesHaveData( Wpdb $wpdb, array $properties ): bool {
		foreach ( $properties as $property ) {
			$table = (string) $wpdb->{$property};

			// 用 EXISTS 判有无行，命中即停，避免 COUNT(*) 在大表上全表扫描。
			if ( $table !== '' && (int) $wpdb->get_var( 'SELECT EXISTS(SELECT 1 FROM `' . $table . '`)' ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 校验并规整安装表单。
	 *
	 * @param array<string, mixed> $post 表单提交值
	 * @return array{values: array<string, string|int>, errors: array<string, string>} 规整后的值与按字段归类的错误
	 */
	public static function parseForm( array $post ): array {
		$values = array(
			'db_host'              => static::readTextField( $post, 'db_host' ),
			'db_name'              => static::readTextField( $post, 'db_name' ),
			'db_user'              => static::readTextField( $post, 'db_user' ),
			'db_password'          => static::readRawField( $post, 'db_password' ),
			'db_port'              => static::readTextField( $post, 'db_port' ),
			'db_charset'           => static::readTextField( $post, 'db_charset' ),
			'db_prefix'            => static::readTextField( $post, 'db_prefix' ),
			'admin_login'          => static::readTextField( $post, 'admin_login' ),
			'admin_email'          => static::readTextField( $post, 'admin_email' ),
			'admin_password'       => static::readRawField( $post, 'admin_password' ),
			'admin_password_again' => static::readRawField( $post, 'admin_password_again' ),
		);

		$errors = array();

		if ( $values['db_host'] === '' || preg_match( '/\s/', $values['db_host'] ) === 1 ) {
			$errors['db_host'] = 'Database host is required and cannot contain spaces.';
		}
		if ( preg_match( '/\A[A-Za-z0-9_$]{1,64}\z/', $values['db_name'] ) !== 1 ) {
			$errors['db_name'] = 'Database name must be 1 to 64 letters, digits, underscores or dollar signs.';
		}
		if ( $values['db_user'] === '' || preg_match( '/\s/', $values['db_user'] ) === 1 ) {
			$errors['db_user'] = 'Database user is required and cannot contain spaces.';
		}
		if ( static::hasControl( $values['db_password'] ) ) {
			$errors['db_password'] = 'Database password cannot contain control characters.';
		}

		$portText = $values['db_port'];
		$port     = $portText === '' ? 3306 : (int) $portText;

		if ( $portText !== '' && ! ctype_digit( $portText ) ) {
			$errors['db_port'] = 'Database port must be an integer.';
		} elseif ( $port < 1 || $port > 65535 ) {
			$errors['db_port'] = 'Database port must be between 1 and 65535.';
		}
		$values['db_port'] = $port;

		if ( ! in_array( $values['db_charset'], static::DB_CHARSETS, true ) ) {
			$errors['db_charset'] = 'Unsupported database charset.';
		}
		if ( preg_match( '/\A[A-Za-z0-9_]{0,32}\z/', $values['db_prefix'] ) !== 1 ) {
			$errors['db_prefix'] = 'Table prefix can only contain letters, digits and underscores.';
		}
		if ( $values['db_prefix'] !== 'wp_' ) {
			$errors['db_prefix'] = 'Table prefix must be wp_; the bundled schema references wp_posts.';
		}
		if ( preg_match( '/\A[A-Za-z0-9_.-]{1,60}\z/', $values['admin_login'] ) !== 1 ) {
			$errors['admin_login'] = 'Administrator login must be 1 to 60 letters, digits, dots, dashes or underscores.';
		}
		if ( filter_var( $values['admin_email'], FILTER_VALIDATE_EMAIL ) === false ) {
			$errors['admin_email'] = 'A valid administrator email is required.';
		}
		if ( strlen( $values['admin_password'] ) < 8 || static::hasControl( $values['admin_password'] ) ) {
			$errors['admin_password'] = 'Administrator password must be at least 8 characters.';
		}
		if ( $values['admin_password'] !== $values['admin_password_again'] ) {
			$errors['admin_password_again'] = 'Password confirmation does not match.';
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * 把表单值整理成 Config 需要的 db 配置段。
	 *
	 * @param array<string, string|int> $values parseForm() 返回的值
	 * @return array<string, string|int> 数据库连接参数
	 */
	public static function buildDatabaseOptions( array $values ): array {
		return array(
			'type'     => 'mysql',
			'host'     => (string) $values['db_host'],
			'database' => (string) $values['db_name'],
			'username' => (string) $values['db_user'],
			'password' => (string) $values['db_password'],
			'port'     => (int) $values['db_port'],
			'charset'  => (string) $values['db_charset'],
			'prefix'   => (string) $values['db_prefix'],
		);
	}

	/**
	 * 写入配置文件：复制 config-simple.php 为自包含副本，只把 $db 段替换成表单实际值，
	 * app / cache 段连同注释与默认值原样保留。建表与管理员创建都成功后才调用。
	 *
	 * @param array<string, string|int> $values parseForm() 返回的值
	 * @param string                    $target 目标文件路径
	 * @return void 无返回值，读取模板或写入失败抛 RuntimeException
	 */
	public static function writeConfig( array $values, string $target ): void {
		$configSample = file_get_contents( dirname( __DIR__, 2 ) . '/config-simple.php' );

		if ( ! is_string( $configSample ) ) {
			throw new RuntimeException( 'Missing config-simple.php template for install.' );
		}

		// 用显式换行序列切分，绝不用 /\R/（无 /u 时 0x85 会被当作 NEL 换行，切断多字节汉字）。
		$lines = preg_split( '/\r\n|\r|\n/', $configSample );
		$start = null;
		$end   = null;

		// 定位模板里的 $db = array( ... ); 段：起始行声明数组，结束行是行首单独的 );。
		foreach ( $lines as $index => $line ) {
			if ( $start === null ) {
				if ( preg_match( '/^\s*\$db\s*=\s*array\s*\(/', $line ) === 1 ) {
					$start = $index;
				}
				continue;
			}
			if ( preg_match( '/^\s*\)\s*;\s*$/', $line ) === 1 ) {
				$end = $index;
				break;
			}
		}

		if ( $start === null || $end === null ) {
			throw new RuntimeException( 'Failed to locate the $db section in config-simple.php.' );
		}

		$block = array(
			'// Database section is filled by install.php from the submitted form values.',
			'$db    = array(',
		);
		foreach ( static::buildDatabaseOptions( $values ) as $key => $value ) {
			$block[] = "\t'" . $key . "' => " . var_export( $value, true ) . ',';
		}
		$block[] = ');';

		$lines   = array_merge( array_slice( $lines, 0, $start ), $block, array_slice( $lines, $end + 1 ) );
		$written = file_put_contents( $target, implode( "\n", $lines ), LOCK_EX );

		if ( $written === false ) {
			throw new RuntimeException( 'Failed to write config.php.' );
		}
	}

	/**
	 * 保存管理员：登录名不存在时按表单创建，重跑安装时沿用已有账号补齐角色与凭据。
	 *
	 * @param array<string, string|int> $values parseForm() 返回的值
	 * @return int 管理员 ID
	 */
	public static function saveAdministrator( array $values ): int {
		$login   = (string) $values['admin_login'];
		$users   = new Users();
		$row     = $users->getByLogin( $login );
		$service = new UserService();

		if ( $row === null ) {
			return $service->create(
				array(
					'user_login'   => $login,
					'user_email'   => (string) $values['admin_email'],
					'password'     => (string) $values['admin_password'],
					'display_name' => $login,
					'role'         => 'administrator',
				)
			);
		}

		$service->update(
			(int) $row['ID'],
			array(
				'user_email' => (string) $values['admin_email'],
				'password'   => (string) $values['admin_password'],
				'role'       => 'administrator',
			)
		);

		return (int) $row['ID'];
	}

	/**
	 * 渲染安装页：整理表单值与提交地址后，引入 view.php 模板返回完整 HTML。
	 *
	 * @param array<string, string> $errors 按字段归类的错误
	 * @param array<string, string|int> $values 已提交的值
	 * @return string 完整 HTML 页面
	 */
	public static function renderForm( array $errors = array(), array $values = array() ): string {
		$values = array_merge(
			array(
				'db_host'     => 'localhost',
				'db_name'     => '',
				'db_user'     => '',
				'db_port'     => 3306,
				'db_charset'  => 'utf8mb4',
				'db_prefix'   => 'wp_',
				'admin_login' => '',
				'admin_email' => '',
			),
			$values
		);

		$action   = (string) ( $_SERVER['SCRIPT_NAME'] ?? 'install.php' );
		$charsets = static::DB_CHARSETS;

		ob_start();

		try {
			include __DIR__ . '/view.php';

			return (string) ob_get_clean();
		} catch ( Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
	}

	/**
	 * 读取去空白的文本字段。
	 *
	 * @param array<string, mixed> $post 表单值
	 * @param string $key 字段名
	 * @return string 规整后的文本
	 */
	private static function readTextField( array $post, string $key ): string {
		$value = $post[ $key ] ?? '';

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * 读取保留原样的字段，密码不去掉首尾空格。
	 *
	 * @param array<string, mixed> $post 表单值
	 * @param string $key 字段名
	 * @return string 原始文本
	 */
	private static function readRawField( array $post, string $key ): string {
		$value = $post[ $key ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 判断字符串是否含控制字符。
	 *
	 * @param string $value 待检查文本
	 * @return bool 含控制字符返回 true
	 */
	private static function hasControl( string $value ): bool {
		return preg_match( '/[\x00-\x1F\x7F]/', $value ) === 1;
	}
}
