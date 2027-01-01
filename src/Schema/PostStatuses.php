<?php
declare( strict_types=1 );

namespace App\Schema;

use function apply_filters;

/**
 * 项目的文章状态声明：状态名到属性对象的集中定义。
 *
 * 对齐 WordPress 的 register_post_status：每个状态带可见性与展示属性，主题可在
 * 启动期用 wkr_post_statuses 钩子覆盖内置定义或新增状态，不必改 src/ 下的代码。
 * 本类只声明与读取，不查数据库、不做权限裁决；label 存英文原文、text_domain
 * 存词表域，展示层按两者调 __() 翻译。声明不含译文，因此状态表按主题构建一次即可，
 * 进程级复用。内置状态用 wkr 域，主题新增状态可指定自己的主题名作域。
 * 属性含义如下：
 * - label：标签英文原文，展示方按 text_domain 调 __() 翻译；
 * - text_domain：翻译词表域，内置状态为 wkr，主题新增状态可用自己的域名；
 * - public：前台可见，公开查询据此放行；
 * - private：预留属性，私有态，当前无消费方；
 * - protected：预留属性，受保护态，当前无消费方；
 * - internal：预留属性，系统内部态，当前无消费方；
 * - show_in_admin_all_list：面板缺省「全部」查询纳入；
 * - show_in_admin_status_list：面板状态筛选下拉展示；
 * - show_in_editor：编辑器状态下拉可选；
 * - writable：允许作为写入目标状态；
 * - publication：发布态，写入需 publish_posts，public 为真时自动归入发布态。
 */
final class PostStatuses {
	/**
	 * 进程级状态表缓存：归一化后的状态表，构建一次复用至 worker 结束。
	 * label 存英文原文、不含译文，故无需按请求或语言清理。
	 * @var array<string, array<string, mixed>>
	 */
	private static array $cache = array();

	/**
	 * 内置状态定义，主题声明在其上覆盖与拓展。
	 * @return array<string, array<string, mixed>> 状态名到属性
	 */
	private static function getBuiltin(): array {
		return array(
			'publish'    => array(
				'label'                     => 'Published',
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
				'label'                     => 'Scheduled',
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
				'label'                     => 'Private',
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
				'label'                     => 'Pending review',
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
				'label'                     => 'Draft',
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
			'wnd-closed'      => array(
				'label'                     => 'Closed',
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
				'label'                     => 'Auto-draft',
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
				'label'                     => 'Trash',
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
				'label'                     => 'Inherit',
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
	 * 声明只含英文原文，进程内构建一次复用，权限判定不再重复重建状态表。
	 * @return array<string, array<string, mixed>> 状态名到归一化属性
	 */
	public static function getAll(): array {
		if ( static::$cache !== array() ) {
			return static::$cache;
		}

		$declared = apply_filters( 'wkr_post_statuses', static::getBuiltin() );
		if ( ! is_array( $declared ) ) {
			$declared = static::getBuiltin();
		}

		$result = array();

		foreach ( $declared as $name => $attributes ) {
			if ( ! is_string( $name ) || $name === '' || ! is_array( $attributes ) ) {
				continue;
			}

			$result[ $name ] = static::normalize( $attributes );
		}

		static::$cache = $result;

		return $result;
	}

	/**
	 * 清空状态缓存，供测试切换钩子后调用；声明为进程级，请求入口不再清理。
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
	 * 取状态标签原文，展示方按 text_domain 调 __() 翻译。
	 * @param string $name 状态名
	 * @return string 英文原文；未声明返回空串
	 */
	public static function getLabel( string $name ): string {
		return (string) ( static::get( $name )['label'] ?? '' );
	}

	/**
	 * 取状态标签的词表域，内置为 wkr，主题新增可指定自己的域名。
	 * @param string $name 状态名
	 * @return string 词表域；未声明返回空串
	 */
	public static function getTextDomain( string $name ): string {
		return (string) ( static::get( $name )['text_domain'] ?? '' );
	}

	/**
	 * 按布尔属性取状态名列表，保持声明顺序。
	 * @param string $attribute 属性名
	 * @return array<int, string> 命中的状态名
	 */
	private static function filterNamesBy( string $attribute ): array {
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
		return static::filterNamesBy( 'public' );
	}

	/** @return array<int, string> 面板缺省查全部时纳入的状态名 */
	public static function getAdminNames(): array {
		return static::filterNamesBy( 'show_in_admin_all_list' );
	}

	/** @return array<int, string> 面板筛选下拉的状态名 */
	public static function getFilterNames(): array {
		return static::filterNamesBy( 'show_in_admin_status_list' );
	}

	/** @return array<int, string> 编辑器下拉的状态名 */
	public static function getEditorNames(): array {
		return static::filterNamesBy( 'show_in_editor' );
	}

	/**
	 * 取编辑器下拉的状态名到标签原文，供展示方按域翻译后再输出。
	 * @return array<string, string> 状态名到英文原文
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
		return static::filterNamesBy( 'writable' );
	}

	/**
	 * 判断状态能否作为写入目标，供 post/insert 与 post/update-status 校验请求状态。
	 * @param string $name 待校验状态名
	 * @return bool 已声明且 writable 为真返回 true；内部态与未声明状态返回 false
	 */
	public static function isWritable( string $name ): bool {
		return ! empty( static::get( $name )['writable'] );
	}

	/** @return array<int, string> 需要 publish_posts 的发布态状态名 */
	public static function getPublicationNames(): array {
		return static::filterNamesBy( 'publication' );
	}

	/**
	 * 归一化属性：补齐缺省值、把标量转成布尔，未知键丢弃。
	 * @param array<string, mixed> $attributes 声明的属性
	 * @return array<string, mixed> 归一化属性
	 */
	private static function normalize( array $attributes ): array {
		$defaults = array(
			'label'                     => '',
			'text_domain'               => 'wkr',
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

		$result     = array();
		$stringKeys = array( 'label', 'text_domain' );

		foreach ( $defaults as $key => $default ) {
			if ( in_array( $key, $stringKeys, true ) ) {
				$value          = (string) ( $attributes[ $key ] ?? $default );
				$result[ $key ] = $value === '' ? $default : $value;
				continue;
			}

			$result[ $key ] = (bool) ( $attributes[ $key ] ?? $default );
		}

		// 公开状态必须是发布态，否则无 publish_posts 的用户可写入公开内容绕过审核。
		if ( $result['public'] ) {
			$result['publication'] = true;
		}

		return $result;
	}
}
