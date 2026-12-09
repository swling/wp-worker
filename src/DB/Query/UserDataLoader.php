<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\UserMeta;
use App\DB\Table\Wpdb;
use LogicException;

/**
 * users 结果集的 usermeta 批量预取与公开 meta 附加。
 *
 * meta 的批量预取、请求内缓存与白名单收窄统一交给 MetaDataLoader；本类只负责
 * 按查询参数决定是否预取、以及给结果行挂上公开 meta。terms 不属于 user，无对应链路。
 */
final class UserDataLoader {
	private readonly MetaDataLoader $metaLoader;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，先校验再交给 Row 复用。
	 */
	public function __construct() {
		global $wpdb;

		if ( ! $wpdb instanceof Wpdb ) {
			throw new LogicException( 'UserDataLoader 需要 $GLOBALS[\'wpdb\'] 已初始化为 Wpdb 实例' );
		}

		$this->metaLoader = new MetaDataLoader( new UserMeta(), array(
			'field'       => 'user_id',
			'cache_group' => 'wkr_user_meta',
			'filter'      => 'wkr_users_public_meta',
		) );
	}

	/**
	 * 按查询参数与结果行批量预取 usermeta；缓存开关关闭时跳过。
	 *
	 * @param array<int, array<string, mixed>> $rows 结果钩子改写后的最终行。
	 * @param array<string, mixed>             $args 已合并默认值的查询参数。
	 * @return void 无返回值。
	 */
	public function prime( array $rows, array $args ): void {
		if ( empty( $args['cache_results'] ) || empty( $args['update_user_meta_cache'] ) ) {
			return;
		}

		$ids = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );

			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		if ( $ids !== array() ) {
			$this->metaLoader->prime( $ids );
		}
	}

	/**
	 * 给结果行挂上公开 meta，供接口直接输出。
	 *
	 * 默认开关下 prime() 已把数据放进请求内 store，这里只读内存；若调用方关闭了
	 * 预热开关，读取会按 user 单查并回填，输出契约不随缓存开关变化。
	 * 已存在的 meta 键会被覆盖，避免调用方误认为命中了旧数据。
	 *
	 * @param array<int, array<string, mixed>> $rows 查询结果行。
	 * @return array<int, array<string, mixed>> 附加了 meta 的结果行。
	 */
	public function attach( array $rows ): array {
		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$id = (int) ( $row['ID'] ?? 0 );
			if ( $id < 1 ) {
				continue;
			}

			$row['meta'] = $this->metaLoader->meta( $id );
		}
		unset( $row );

		return $rows;
	}
}
