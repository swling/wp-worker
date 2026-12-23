<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\Action\Admin\ActionApiTermAdmin;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\TermService;
use InvalidArgumentException;

/**
 * POST /api/action/admin/delete-term
 *
 * 删除分类项：请求体 { term: { term_taxonomy_id } }。
 * 权限由管理员动作基类裁决，目标存在性由 TermService 写入时裁决；execute 只转交清理。
 */
final class DeleteTerm extends ActionApiTermAdmin {
	/** @var int 目标 term 关联行 ID */
	private int $id = 0;

	/**
	 * 解析并校验 term ID，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，ID 非法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$id = $this->getTermTaxonomyId( $this->getTermFields( $request ) );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'term' => 'term.term_taxonomy_id is required' ) );
		}

		$this->id = $id;
	}

	/**
	 * 删除分类项。
	 * @return array<string, mixed> term 关联行 ID
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new TermService() )->delete( $this->id );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'term_not_found', 'Term taxonomy not found' );
		}

		return array( 'term_taxonomy_id' => $this->id );
	}
}
