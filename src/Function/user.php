<?php
declare( strict_types=1 );

use App\Option\SiteOptions;

/**
 * 用户相关的全局读取函数：头像地址与 wnd_meta 里的用户资料读写分开，
 * meta 读写归 meta.php，这里只放按用户 ID 组装的展示型数据。
 *
 * wkr_ 前缀避免与 WordPress 核心函数同名；独立服务与插件环境均可加载。
 */

/**
 * 读取用户头像 URL；对齐插件 wnd_get_avatar_url 的优先级，无 size 参数（插件里
 * 缩略图裁剪那行已注释，size 是未使用的死参数）。头像附件 ID 取 wnd_meta 的
 * avatar 子键，第三方头像取 avatar_url 子键，均无则用 wnd 配置 default_avatar_url。
 * avatar 与 avatar_url 是 elseif：附件取 URL 失败回退默认，不再读第三方 URL。
 * 默认头像取 SiteOptions 归一化的 default_avatar_url。
 *
 * @param int $userId 用户 ID。
 * @return string 头像 URL；项目无内置头像资源，配置缺失时返回空串。
 */
function wkr_get_avatar_url( int $userId ): string {
	$avatarId = (int) wkr_get_user_meta( $userId, 'avatar' );
	if ( $avatarId > 0 ) {
		$avatarUrl = wkr_get_attachment_url( $avatarId );
		if ( $avatarUrl !== '' ) {
			return $avatarUrl;
		}
	} else {
		$avatarUrl = (string) wkr_get_user_meta( $userId, 'avatar_url' );
		if ( $avatarUrl !== '' ) {
			return $avatarUrl;
		}
	}

	return SiteOptions::getDefaultAvatarUrl();
}
