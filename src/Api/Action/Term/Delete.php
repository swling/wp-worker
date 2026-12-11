<?php
declare( strict_types=1 );

namespace App\Api\Action\Term;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\TermService;
use InvalidArgumentException;

/**
 * POST /api/action/term/delete
 *
 * 删除分类项：请求体 { term: { term_taxonomy_id } }。
 * 权限由管理员动作基类裁决，目标存在性由 TermService 写入时裁决；execute 只转交清理。
 */
final class Delete extends TermAdminActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$id = $this->getTermTaxonomyId( $this->getTermFields( $request ) );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'term' => 'term.term_taxonomy_id is required' ) );
		}

		return array( 'id' => $id );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id = (int) $input['id'];
		try {
			( new TermService() )->delete( $id );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'term_not_found', 'Term taxonomy not found' );
		}

		return array( 'term_taxonomy_id' => $id );
	}
}
