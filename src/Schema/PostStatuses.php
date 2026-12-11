<?php
declare( strict_types=1 );

namespace App\Schema;

use function __;
use function apply_filters;
use function wkr_locale;

/**
 * 项目的文章状态声明：状态名到属性对象的集中定义。
 *
 * 对齐 WordPress 的 register_post_status：每个状态带可见性与展示属性，主题可在
 * 启动期用 wkr_post_statuses 钩子覆盖内置定义或新增状态，不必改 src/ 下的代码。
 * 本类只声明与读取，不查数据库、不做权限裁决；label 在声明处按域翻译，消费者直接显示。
 * 主题新增状态时用自己域的 __() 包住标签，核心内置标签用 wkr 域，词表按域定位。
 * 属性含义如下：
 * - public：前台可见，公开查询据此放行；
 * - private / protected / internal：私有、受保护、系统内部态，供消费者判断边界；
 * - show_in_admin_all_list：面板缺省查全部时纳入；
 * - show_in_admin_status_list：面板状态筛选下拉展示；
 * - show_in_editor：编辑器状态下拉可选；
 * - writable：允许写入状态；publication：写入需要 publish_posts，public 状态自动归入发布态。
 */
final class PostStatuses {
	/**
	 * 请求级状态表缓存：locale => 归一化后的状态表。
	 * @var array<string, array<string, array<string, mixed>>>
	 */
	private static array $cache = array();

	/**
	 * 内置状态定义，主题声明在其上覆盖与拓展。
	 * @return array<string, array<string, mixed>> 状态名到属性
	 */
	private static function builtin(): array {
		return array(
			'publish'    => array(
				'label'                     => __( 'Published', 'wkr' ),
				'public'                    => true,
				'private'                   => false,
				'protected'                 => false,
				'internal'                  => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_editor'            => true,
				'writable'                  => true,
				'publication'               => true,
			),
			'future'     => array(
				'label'                     => __( 'Scheduled', 'wkr' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => true,
				'internal'                  => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => false,
				'show_in_editor'            => false,
				'writable'                  => true,
				'publication'               => true,
			),
			'private'    => array(
				'label'                     => __( 'Private', 'wkr' ),
				'public'                    => false,
				'private'                   => true,
				'protected'                 => false,
				'internal'                  => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => false,
				'show_in_editor'            => false,
				'writable'                  => true,
				'publication'               => false,
			),
			'pending'    => array(
				'label'                     => __( 'Pending review', 'wkr' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => true,
				'internal'                  => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_editor'            => true,
				'writable'                  => true,
				'publication'               => false,
			),
			'draft'      => array(
				'label'                     => __( 'Draft', 'wkr' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => true,
				'internal'                  => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_editor'            => true,
				'writable'                  => true,
				'publication'               => false,
			),
			'auto-draft' => array(
				'label'                     => __( 'Auto-draft', 'wkr' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => false,
				'internal'                  => true,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_editor'            => false,
				'writable'                  => false,
				'publication'               => false,
			),
			'trash'      => array(
				'label'                     => __( 'Trash', 'wkr' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => false,
				'internal'                  => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => false,
				'show_in_editor'            => false,
				'writable'                  => false,
				'publication'               => false,
			),
			'inherit'    => array(
				'label'                     => __( 'Inherit', 'wkr' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => false,
				'internal'                  => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => false,
				'show_in_editor'            => false,
				'writable'                  => false,
				'publication'               => false,
			),
		);
	}

	/**
	 * 取全部状态定义：内置基线经 wkr_post_statuses 钩子过滤，主题可覆盖或新增。
	 * 结果按 locale 缓存，同一请求内复用，避免权限判定反复重建状态表与重复翻译 label。
	 * @return array<string, array<string, mixed>> 状态名到归一化属性
	 */
	public static function getAll(): array {
		$locale = wkr_locale();

		if ( isset( static::$cache[ $locale ] ) ) {
			return static::$cache[ $locale ];
		}

		$declared = apply_filters( 'wkr_post_statuses', static::builtin() );
		if ( ! is_array( $declared ) ) {
			$declared = static::builtin();
		}

		$result = array();

		foreach ( $declared as $name => $attributes ) {
			if ( ! is_string( $name ) || $name === '' || ! is_array( $attributes ) ) {
				continue;
			}

			$result[ $name ] = static::normalize( $attributes );
		}

		static::$cache[ $locale ] = $result;

		return $result;
	}

	/**
	 * 清空状态缓存，供每请求入口与测试切换钩子后调用。
	 * @return void
	 */
	public static function reset(): void {
		static::$cache = array();
	}

	/**
	 * 取单个状态定义。
	 * @param string $name 状态名
	 * @return array<string, mixed> 归一化属性；未声明返回空数组
	 */
	public static function get( string $name ): array {
		return static::getAll()[ $name ] ?? array();
	}

	/**
	 * 判断状态是否已声明。
	 * @param string $name 状态名
	 * @return bool 已声明返回 true
	 */
	public static function has( string $name ): bool {
		return isset( static::getAll()[ $name ] );
	}

	/**
	 * 取状态显示名，声明时已按域翻译。
	 * @param string $name 状态名
	 * @return string 显示名；未声明返回空串
	 */
	public static function getLabel( string $name ): string {
		return (string) ( static::get( $name )['label'] ?? '' );
	}

	/**
	 * 按布尔属性取状态名列表，保持声明顺序。
	 * @param string $attribute 属性名
	 * @return array<int, string> 命中的状态名
	 */
	private static function namesBy( string $attribute ): array {
		$names = array();

		foreach ( static::getAll() as $name => $attributes ) {
			if ( ! empty( $attributes[ $attribute ] ) ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/** @return array<int, string> 公开可查的状态名 */
	public static function getPublicNames(): array {
		return static::namesBy( 'public' );
	}

	/** @return array<int, string> 面板缺省查全部时纳入的状态名 */
	public static function getAdminNames(): array {
		return static::namesBy( 'show_in_admin_all_list' );
	}

	/** @return array<int, string> 面板筛选下拉的状态名 */
	public static function getFilterNames(): array {
		return static::namesBy( 'show_in_admin_status_list' );
	}

	/** @return array<int, string> 编辑器下拉的状态名 */
	public static function getEditorNames(): array {
		return static::namesBy( 'show_in_editor' );
	}

	/**
	 * 取编辑器下拉的状态名到显示名，供模板渲染；显示名已翻译，消费方直接输出。
	 * @return array<string, string> 状态名到显示名
	 */
	public static function getEditorOptions(): array {
		$options = array();

		foreach ( static::getEditorNames() as $name ) {
			$options[ $name ] = static::getLabel( $name );
		}

		return $options;
	}

	/** @return array<int, string> 允许写入的状态名 */
	public static function getWritableNames(): array {
		return static::namesBy( 'writable' );
	}

	/** @return array<int, string> 需要 publish_posts 的发布态状态名 */
	public static function getPublicationNames(): array {
		return static::namesBy( 'publication' );
	}

	/**
	 * 归一化属性：补齐缺省值、把标量转成布尔，未知键丢弃。
	 * @param array<string, mixed> $attributes 声明的属性
	 * @return array<string, mixed> 归一化属性
	 */
	private static function normalize( array $attributes ): array {
		$defaults = array(
			'label'                     => '',
			'public'                    => false,
			'private'                   => false,
			'protected'                 => false,
			'internal'                  => false,
			'show_in_admin_all_list'    => false,
			'show_in_admin_status_list' => false,
			'show_in_editor'            => false,
			'writable'                  => false,
			'publication'               => false,
		);

		$result = array();

		foreach ( $defaults as $key => $default ) {
			$result[ $key ] = $key === 'label'
				? (string) ( $attributes[ $key ] ?? $default )
				: (bool) ( $attributes[ $key ] ?? $default );
		}

		// 公开状态必须是发布态，否则无 publish_posts 的用户可写入公开内容绕过审核。
		if ( $result['public'] ) {
			$result['publication'] = true;
		}

		return $result;
	}
}
