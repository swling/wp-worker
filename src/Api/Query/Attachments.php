<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\DB\Query\AttachmentsQuery;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\ContentSchema;
use App\Service\AttachmentService;

use function get_current_user_id;
use function is_manager;
use function is_user_logged_in;

/**
 * GET /api/query/attachments
 *
 * 附件列表：对齐插件 Wnd\Query\Wnd_Attachments 的查询串与返回形态（results / number）。
 * 查询范围按角色收窄：普通用户恒为当前用户，即使请求带 user_id 也不放大；
 * 管理者（编辑或超级管理员）可传 user_id 查指定用户，缺省 any 查全部。
 * 管理身份统一走 is_manager()，与附件删除动作同口径。
 *
 * 列表不进查询缓存：私有附件的 URL 是签名链接，缓存会让签名过期后仍下发旧链接。
 */
final class Attachments extends QueryApi {
	/** 单页上限，防止一次拉全表。 */
	private const MAX_PER_PAGE = 100;

	/** 当前用户是否为管理者：checkAccess 判定一次，parseData 只读。 */
	protected bool $isManager = false;

	/**
	 * 匿名不能查附件列表；同时判定管理身份，供 parseData 收窄 user_id。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}

		$this->isManager = is_manager();
	}

	/**
	 * 解析筛选参数并把作者范围收窄到当前用户（管理员除外）。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$type   = (string) $request->getQueryString( 'type', 'any' );
		$status = (string) $request->getQueryString( 'status', 'any' );
		$userId = (string) $request->getQueryString( 'user_id', 'any' );
		$paged  = (string) $request->getQueryString( 'paged', '1' );
		$number = $request->getQueryString( 'number' );

		if ( $type !== 'any' && ! array_key_exists( $type, AttachmentsQuery::MIME_PREFIXES ) ) {
			throw HttpException::badRequest( 'invalid_attachment_type', 'Invalid attachment type' );
		}

		if ( $status !== 'any' && ! ctype_digit( $status ) ) {
			throw HttpException::badRequest( 'invalid_attachment_status', 'Invalid attachment status' );
		}

		if ( ! ctype_digit( $paged ) || (int) $paged < 1 ) {
			throw HttpException::badRequest( 'invalid_paged', 'paged must be a positive integer' );
		}

		if ( $number === null ) {
			$perPage = min( ContentSchema::getArchivePerPage(), static::MAX_PER_PAGE );
		} else {
			if ( ! ctype_digit( $number ) ) {
				throw HttpException::badRequest( 'invalid_number', 'number must be a positive integer' );
			}
			$perPage = (int) $number;
		}

		if ( $perPage < 1 || $perPage > static::MAX_PER_PAGE ) {
			throw HttpException::badRequest( 'invalid_number', 'number must be between 1 and 100' );
		}

		// 普通用户传的 user_id 在后端一律覆盖为当前用户 ID，查库按此收窄，查不到他人附件。
		if ( ! $this->isManager ) {
			$userId = (string) get_current_user_id();
		} elseif ( $userId !== 'any' && ! ctype_digit( $userId ) ) {
			throw HttpException::badRequest( 'invalid_user_id', 'user_id must be a positive integer or any' );
		}

		$this->queryArgs = array(
			'type'     => $type,
			'status'   => $status,
			'user_id'  => $userId,
			'page'     => (int) $paged,
			'per_page' => $perPage,
		);
	}

	/**
	 * 取回一页附件原始行（多取一条判翻页），逐行补可访问 URL。
	 * 查询走 AttachmentsQuery，本层只组装展示字段，不直接操作表。
	 *
	 * @return array<string, mixed> results / number，与插件查询同形
	 */
	#[\Override]
	protected function query(): array {
		$perPage = (int) $this->queryArgs['per_page'];

		$rows = ( new AttachmentsQuery() )->select(
			(string) $this->queryArgs['type'],
			(string) $this->queryArgs['status'],
			(string) $this->queryArgs['user_id'],
			(int) $this->queryArgs['page'],
			$perPage
		);
		$hasMore = count( $rows ) > $perPage;

		if ( $hasMore ) {
			array_pop( $rows );
		}

		$results = array();
		foreach ( $rows as $row ) {
			$row['url'] = AttachmentService::buildAttachmentUrl( $row );
			$results[]  = $row;
		}

		return array(
			'results' => $results,
			'number'  => count( $results ),
		);
	}
}
