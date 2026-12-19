<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\WndAttachments;

/**
 * 附件列表查询：把筛选、分页与 MIME 前缀区间收口在 DB 层，API 只传参数、不直接操作表。
 *
 * 与插件 Wnd\Query\Wnd_Attachments 同口径：数据表无 type 列，按 mime_type 前缀区间筛；
 * 多取一条供调用方判翻页。附件表没有 meta / date 体系，故不套 AbstractQuery 的编排，
 * 直接经 WndAttachments 表类执行查询（业务查询一律走表类）。
 */
final class AttachmentsQuery {
	/** 类型筛选到 MIME 前缀的映射，与插件一致；API 层据此校验 type。 */
	public const MIME_PREFIXES = array(
		'image' => 'image/',
		'video' => 'video/',
		'audio' => 'audio/',
		'file'  => 'application/',
	);

	/**
	 * 取一页附件原始行（可能多一条，由调用方判翻页）。
	 *
	 * @param string $type    类型筛选：any 或 MIME_PREFIXES 的键
	 * @param string $status  状态筛选：any 或数字字符串
	 * @param string $userId  作者筛选：any 或数字字符串
	 * @param int    $page    页码，从 1 起
	 * @param int    $perPage 单页条数
	 * @return array<int, array<string, mixed>> 原始附件行
	 */
	public function select( string $type, string $status, string $userId, int $page, int $perPage ): array {
		$where = array(
			'ORDER' => array( 'ID' => 'DESC' ),
			'LIMIT' => array( ( $page - 1 ) * $perPage, $perPage + 1 ),
		);

		if ( $userId !== 'any' ) {
			$where['user_id'] = (int) $userId;
		}

		if ( $status !== 'any' ) {
			$where['status'] = (int) $status;
		}

		if ( $type !== 'any' ) {
			// 与插件同款区间：'/' 的 ASCII 小于 '0'，前缀为 image/* 均落在 [image/, image0) 内。
			$prefix                 = static::MIME_PREFIXES[ $type ];
			$where['mime_type[>=]'] = $prefix;
			$where['mime_type[<]']  = substr( $prefix, 0, -1 ) . '0';
		}

		return ( new WndAttachments() )->select( $where );
	}
}
