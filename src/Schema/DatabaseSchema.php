<?php
declare( strict_types=1 );

namespace App\Schema;

use App\DB\Table\Wpdb;

/**
 * 项目数据表的结构声明，是从零安装新项目的唯一来源。
 *
 * 语句原样取自两份本地文件，本次只把「表名」与「字符集」抽成占位符，列、类型、
 * 索引、默认值一律不改：
 * - WordPress 原生 12 张表：wp-admin/includes/schema.php 的 wp_get_db_schema() 单站点分支；
 * - Wnd 插件 7 张表：wnd-frontend/includes/wpdb/wnd-db.php 的 Wnd_DB::create_table()。
 *
 * 本类只声明与拼装，不查库、不执行 DDL；安装由 install.php 经 $wpdb 完成。
 * 已知原样约束：wnd_analyses 的外键固定引用 wp_posts，不随站点前缀变化；结构优化留到后续单独处理。
 */
final class DatabaseSchema {
	/** 表名占位符，安装时替换为 $wpdb 属性得到的完整表名。 */
	private const TABLE_PLACEHOLDER = '{table}';

	/** 字符集占位符，安装时替换为 $wpdb->get_charset_collate()。 */
	private const CHARSET_PLACEHOLDER = '{charset}';

	/** 属性名到建表语句的声明，键即 $wpdb 的属性名，顺序保证被引用的表先建。 */
	private const TABLES = array(
		'posts'              => self::POSTS,
		'postmeta'           => self::POSTMETA,
		'comments'           => self::COMMENTS,
		'commentmeta'        => self::COMMENTMETA,
		'links'              => self::LINKS,
		'options'            => self::OPTIONS,
		'terms'              => self::TERMS,
		'termmeta'           => self::TERMMETA,
		'term_taxonomy'      => self::TERM_TAXONOMY,
		'term_relationships' => self::TERM_RELATIONSHIPS,
		'users'              => self::USERS,
		'usermeta'           => self::USERMETA,
		'wnd_auths'          => self::WND_AUTHS,
		'wnd_terms'          => self::WND_TERMS,
		'wnd_users'          => self::WND_USERS,
		'wnd_transactions'   => self::WND_TRANSACTIONS,
		'wnd_mails'          => self::WND_MAILS,
		'wnd_analyses'       => self::WND_ANALYSES,
		'wnd_attachments'    => self::WND_ATTACHMENTS,
	);

	private const POSTS = <<<'SQL'
CREATE TABLE {table} (
	ID bigint(20) unsigned NOT NULL auto_increment,
	post_author bigint(20) unsigned NOT NULL default '0',
	post_date datetime NOT NULL default '0000-00-00 00:00:00',
	post_date_gmt datetime NOT NULL default '0000-00-00 00:00:00',
	post_content longtext NOT NULL,
	post_title text NOT NULL,
	post_excerpt text NOT NULL,
	post_status varchar(20) NOT NULL default 'publish',
	comment_status varchar(20) NOT NULL default 'open',
	ping_status varchar(20) NOT NULL default 'open',
	post_password varchar(255) NOT NULL default '',
	post_name varchar(200) NOT NULL default '',
	to_ping text NOT NULL,
	pinged text NOT NULL,
	post_modified datetime NOT NULL default '0000-00-00 00:00:00',
	post_modified_gmt datetime NOT NULL default '0000-00-00 00:00:00',
	post_content_filtered longtext NOT NULL,
	post_parent bigint(20) unsigned NOT NULL default '0',
	guid varchar(255) NOT NULL default '',
	menu_order int(11) NOT NULL default '0',
	post_type varchar(20) NOT NULL default 'post',
	post_mime_type varchar(100) NOT NULL default '',
	comment_count bigint(20) NOT NULL default '0',
	PRIMARY KEY  (ID),
	KEY post_name (post_name(191)),
	KEY type_status_date (post_type,post_status,post_date,ID),
	KEY post_parent (post_parent),
	KEY post_author (post_author),
	KEY type_status_author (post_type,post_status,post_author)
) {charset};
SQL;

	private const POSTMETA = <<<'SQL'
CREATE TABLE {table} (
	meta_id bigint(20) unsigned NOT NULL auto_increment,
	post_id bigint(20) unsigned NOT NULL default '0',
	meta_key varchar(255) default NULL,
	meta_value longtext,
	PRIMARY KEY  (meta_id),
	KEY post_id (post_id),
	KEY meta_key (meta_key(191))
) {charset};
SQL;

	private const COMMENTS = <<<'SQL'
CREATE TABLE {table} (
	comment_ID bigint(20) unsigned NOT NULL auto_increment,
	comment_post_ID bigint(20) unsigned NOT NULL default '0',
	comment_author tinytext NOT NULL,
	comment_author_email varchar(100) NOT NULL default '',
	comment_author_url varchar(200) NOT NULL default '',
	comment_author_IP varchar(100) NOT NULL default '',
	comment_date datetime NOT NULL default '0000-00-00 00:00:00',
	comment_date_gmt datetime NOT NULL default '0000-00-00 00:00:00',
	comment_content text NOT NULL,
	comment_karma int(11) NOT NULL default '0',
	comment_approved varchar(20) NOT NULL default '1',
	comment_agent varchar(255) NOT NULL default '',
	comment_type varchar(20) NOT NULL default 'comment',
	comment_parent bigint(20) unsigned NOT NULL default '0',
	user_id bigint(20) unsigned NOT NULL default '0',
	PRIMARY KEY  (comment_ID),
	KEY comment_post_ID (comment_post_ID),
	KEY comment_approved_date_gmt (comment_approved,comment_date_gmt),
	KEY comment_date_gmt (comment_date_gmt),
	KEY comment_parent (comment_parent),
	KEY comment_author_email (comment_author_email(10))
) {charset};
SQL;

	private const COMMENTMETA = <<<'SQL'
CREATE TABLE {table} (
	meta_id bigint(20) unsigned NOT NULL auto_increment,
	comment_id bigint(20) unsigned NOT NULL default '0',
	meta_key varchar(255) default NULL,
	meta_value longtext,
	PRIMARY KEY  (meta_id),
	KEY comment_id (comment_id),
	KEY meta_key (meta_key(191))
) {charset};
SQL;

	private const LINKS = <<<'SQL'
CREATE TABLE {table} (
	link_id bigint(20) unsigned NOT NULL auto_increment,
	link_url varchar(255) NOT NULL default '',
	link_name varchar(255) NOT NULL default '',
	link_image varchar(255) NOT NULL default '',
	link_target varchar(25) NOT NULL default '',
	link_description varchar(255) NOT NULL default '',
	link_visible varchar(20) NOT NULL default 'Y',
	link_owner bigint(20) unsigned NOT NULL default '1',
	link_rating int(11) NOT NULL default '0',
	link_updated datetime NOT NULL default '0000-00-00 00:00:00',
	link_rel varchar(255) NOT NULL default '',
	link_notes mediumtext NOT NULL,
	link_rss varchar(255) NOT NULL default '',
	PRIMARY KEY  (link_id),
	KEY link_visible (link_visible)
) {charset};
SQL;

	private const OPTIONS = <<<'SQL'
CREATE TABLE {table} (
	option_id bigint(20) unsigned NOT NULL auto_increment,
	option_name varchar(191) NOT NULL default '',
	option_value longtext NOT NULL,
	autoload varchar(20) NOT NULL default 'yes',
	PRIMARY KEY  (option_id),
	UNIQUE KEY option_name (option_name),
	KEY autoload (autoload)
) {charset};
SQL;

	private const TERMS = <<<'SQL'
CREATE TABLE {table} (
	term_id bigint(20) unsigned NOT NULL auto_increment,
	name varchar(200) NOT NULL default '',
	slug varchar(200) NOT NULL default '',
	term_group bigint(10) NOT NULL default 0,
	PRIMARY KEY  (term_id),
	KEY slug (slug(191)),
	KEY name (name(191))
) {charset};
SQL;

	private const TERMMETA = <<<'SQL'
CREATE TABLE {table} (
	meta_id bigint(20) unsigned NOT NULL auto_increment,
	term_id bigint(20) unsigned NOT NULL default '0',
	meta_key varchar(255) default NULL,
	meta_value longtext,
	PRIMARY KEY  (meta_id),
	KEY term_id (term_id),
	KEY meta_key (meta_key(191))
) {charset};
SQL;

	private const TERM_TAXONOMY = <<<'SQL'
CREATE TABLE {table} (
	term_taxonomy_id bigint(20) unsigned NOT NULL auto_increment,
	term_id bigint(20) unsigned NOT NULL default 0,
	taxonomy varchar(32) NOT NULL default '',
	description longtext NOT NULL,
	parent bigint(20) unsigned NOT NULL default 0,
	count bigint(20) NOT NULL default 0,
	PRIMARY KEY  (term_taxonomy_id),
	UNIQUE KEY term_id_taxonomy (term_id,taxonomy),
	KEY taxonomy (taxonomy)
) {charset};
SQL;

	private const TERM_RELATIONSHIPS = <<<'SQL'
CREATE TABLE {table} (
	object_id bigint(20) unsigned NOT NULL default 0,
	term_taxonomy_id bigint(20) unsigned NOT NULL default 0,
	term_order int(11) NOT NULL default 0,
	PRIMARY KEY  (object_id,term_taxonomy_id),
	KEY term_taxonomy_id (term_taxonomy_id)
) {charset};
SQL;

	private const USERS = <<<'SQL'
CREATE TABLE {table} (
	ID bigint(20) unsigned NOT NULL auto_increment,
	user_login varchar(60) NOT NULL default '',
	user_pass varchar(255) NOT NULL default '',
	user_nicename varchar(50) NOT NULL default '',
	user_email varchar(100) NOT NULL default '',
	user_url varchar(100) NOT NULL default '',
	user_registered datetime NOT NULL default '0000-00-00 00:00:00',
	user_activation_key varchar(255) NOT NULL default '',
	user_status int(11) NOT NULL default '0',
	display_name varchar(250) NOT NULL default '',
	PRIMARY KEY  (ID),
	KEY user_login_key (user_login),
	KEY user_nicename (user_nicename),
	KEY user_email (user_email)
) {charset};
SQL;

	private const USERMETA = <<<'SQL'
CREATE TABLE {table} (
	umeta_id bigint(20) unsigned NOT NULL auto_increment,
	user_id bigint(20) unsigned NOT NULL default '0',
	meta_key varchar(255) default NULL,
	meta_value longtext,
	PRIMARY KEY  (umeta_id),
	KEY user_id (user_id),
	KEY meta_key (meta_key(191))
) {charset};
SQL;

	private const WND_AUTHS = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	ID bigint(20) NOT NULL auto_increment,
	user_id bigint(20) NOT NULL,
	identifier varchar(100) NOT NULL,
	type varchar(32) NOT NULL,
	credential varchar(64) NOT NULL,
	time bigint(20) NOT NULL,
	PRIMARY KEY (ID),
	KEY user_id(user_id),
	UNIQUE KEY identifier(identifier,type)
	) {charset};
SQL;

	private const WND_TERMS = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	ID bigint(20) NOT NULL auto_increment,
	cat_id bigint(20) NOT NULL,
	tag_id bigint(20) NOT NULL,
	tag_taxonomy varchar(32) NOT NULL,
	count bigint(20) NOT NULL,
	PRIMARY KEY (ID),
	UNIQUE KEY cat_tag(cat_id,tag_id)
	) {charset};
SQL;

	private const WND_USERS = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	ID bigint(20) NOT NULL auto_increment,
	user_id bigint(20) NOT NULL,
	balance decimal(10, 2) NOT NULL,
	expense decimal(10, 2) NOT NULL,
	last_login bigint(20) NOT NULL,
	login_count bigint(20) NOT NULL,
	last_recall bigint(20) NOT NULL,
	client_ip varchar(100) NOT NULL,
	PRIMARY KEY (ID),
	UNIQUE KEY user_id(user_id),
	KEY last_login(last_login),
	KEY login_count(login_count),
	KEY last_recall(last_recall)
	) {charset};
SQL;

	private const WND_TRANSACTIONS = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	ID bigint(20) NOT NULL auto_increment,
	object_id bigint(20) NOT NULL,
	user_id bigint(20) NOT NULL,
	type varchar(32) NOT NULL,
	total_amount decimal(10, 2) NOT NULL,
	payment_gateway varchar(32) NOT NULL,
	status varchar(16) NOT NULL,
	subject varchar(100) NOT NULL,
	slug varchar(100) NOT NULL,
	time bigint(20) NOT NULL,
	props json NOT NULL,
	PRIMARY KEY (ID),
	UNIQUE KEY slug(slug),
	KEY user_id(user_id),
	KEY object_uts(object_id, user_id, type, status),
	KEY time(time)
	) {charset};
SQL;

	private const WND_MAILS = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	`ID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`sender` BIGINT UNSIGNED NOT NULL,
	`receiver` BIGINT UNSIGNED NOT NULL,
	`subject` VARCHAR(255) NOT NULL,
	`content` TEXT NOT NULL,
	`sent_at` bigint(20) NOT NULL,
	`read_at` bigint(20) NOT NULL,
	`status` ENUM('unread', 'read', 'deleted') DEFAULT 'unread',
	PRIMARY KEY (`ID`),
	INDEX `receiver` (`receiver`),
	INDEX `sender` (`sender`)
	) {charset};
SQL;

	private const WND_ANALYSES = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	`ID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`post_id` BIGINT(20) UNSIGNED NOT NULL,
	`today_views` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	`week_views` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	`month_views` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	`total_views` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	`favorites_count` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	`rating_score` FLOAT NOT NULL DEFAULT 0,
	`rating_count` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	`last_viewed_date` DATE NOT NULL DEFAULT '1970-01-01',
	PRIMARY KEY (`ID`),
	UNIQUE INDEX `post_id` (`post_id`),
	INDEX `today_views` (`today_views`),
	INDEX `week_views` (`week_views`),
	INDEX `month_views` (`month_views`),
	INDEX `total_views` (`total_views`),
	INDEX `favorites_count` (`favorites_count`),
	INDEX `rating_score` (`rating_score`),
	INDEX `last_viewed_date` (`last_viewed_date`),
	FOREIGN KEY (`post_id`) REFERENCES `wp_posts`(`ID`) ON DELETE CASCADE
	) {charset};
SQL;

	private const WND_ATTACHMENTS = <<<'SQL'
CREATE TABLE IF NOT EXISTS {table} (
	`ID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`post_id` BIGINT(20) UNSIGNED NOT NULL,
	`user_id` BIGINT(20) UNSIGNED NOT NULL,
	`file_path` TEXT NOT NULL,
	`attachment_id` BIGINT(20) UNSIGNED NOT NULL,
	`mime_type` VARCHAR(100) NOT NULL,
	`meta_key` VARCHAR(100) NOT NULL,
	`created_at` bigint(20) NOT NULL,
	status TINYINT(1) DEFAULT 1,
	PRIMARY KEY (`ID`),
	KEY post_id (`post_id`),
	KEY user_id (`user_id`),
	KEY attachment_id (`attachment_id`)
	) {charset};
SQL;

	/**
	 * 全部属性名，顺序即建表顺序。
	 * @return array<int, string> $wpdb 属性名列表
	 */
	public static function getProperties(): array {
		return array_keys( static::TABLES );
	}

	/**
	 * 把自定义表注册到 $wpdb，使旧代码可用 $wpdb->wnd_xxx 取到完整表名。
	 * 原生表已在 Wpdb 内置映射中，这里只补尚未注册的属性。
	 * @param Wpdb $wpdb 当前连接的 $wpdb 兼容实例
	 * @return void 无返回值
	 */
	public static function register( Wpdb $wpdb ): void {
		foreach ( static::getProperties() as $property ) {
			if ( $wpdb->{$property} === '' ) {
				$wpdb->{$property} = $wpdb->prefix . $property;
			}
		}
	}

	/**
	 * 生成可直接执行的建表语句，表名按前缀、字符集按连接配置替换。
	 * @param Wpdb $wpdb 当前连接的 $wpdb 兼容实例
	 * @return array<string, string> 属性名到完整 CREATE TABLE 语句
	 */
	public static function getStatements( Wpdb $wpdb ): array {
		static::register( $wpdb );

		$charset = $wpdb->get_charset_collate();
		$result  = array();

		foreach ( static::TABLES as $property => $statement ) {
			$result[ $property ] = strtr(
				$statement,
				array(
					static::TABLE_PLACEHOLDER    => $wpdb->{$property},
					static::CHARSET_PLACEHOLDER => $charset,
				)
			);
		}

		return $result;
	}

	/**
	 * 从当前已存在的表名中挑出属于本项目声明的表，供安装前判断是否中断。
	 * SHOW TABLES 返回带前缀的完整表名，因此按 $wpdb 属性取完整表名比对。
	 * @param Wpdb $wpdb 当前连接的 $wpdb 兼容实例
	 * @param array<int, string> $presentTables 数据库已存在的完整表名
	 * @return array<int, string> 已存在的属性名
	 */
	public static function findExisting( Wpdb $wpdb, array $presentTables ): array {
		static::register( $wpdb );

		$result = array();

		foreach ( static::getProperties() as $property ) {
			if ( in_array( $wpdb->{$property}, $presentTables, true ) ) {
				$result[] = $property;
			}
		}

		return $result;
	}
}
