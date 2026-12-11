<?php
declare( strict_types=1 );

namespace App\Api\Action\Term;

use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;
use App\Service\TermService;
use InvalidArgumentException;

/**
 * POST /api/action/term/update
 *
 * 更新分类项：请求体 { term: { term_taxonomy_id, name, slug, taxonomy, parent, description } }。
 * 权限由管理员动作基类裁决，目标存在性由 TermService 写入时裁决；未带字段保持原值。
 */
final class Update extends TermAdminActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$fields = $this->getTermFields( $request );
		$id     = $this->getTermTaxonomyId( $fields );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'term' => 'term.term_taxonomy_id is required' ) );
		}

		$data = array();

		if ( array_key_exists( 'taxonomy', $fields ) ) {
			$taxonomy = $this->getTextField( $fields, 'taxonomy' );
			if ( $taxonomy === '' ) {
				throw HttpException::validationError( array( 'taxonomy' => 'taxonomy cannot be empty' ) );
			}
			if ( ! Taxonomies::has( $taxonomy ) ) {
				throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
			}
			$data['taxonomy'] = $taxonomy;
		}

		if ( array_key_exists( 'name', $fields ) ) {
			$name = $this->getTextField( $fields, 'name' );
			if ( $name === '' ) {
				throw HttpException::validationError( array( 'name' => 'name cannot be empty' ) );
			}
			$data['name'] = $name;
		}

		if ( array_key_exists( 'slug', $fields ) ) {
			$slug = $this->getTextField( $fields, 'slug' );
			if ( $slug === '' ) {
				throw HttpException::validationError( array( 'slug' => 'slug cannot be empty' ) );
			}
			$data['slug'] = $slug;
		}

		if ( array_key_exists( 'parent', $fields ) ) {
			$data['parent'] = is_numeric( $fields['parent'] ) ? (int) $fields['parent'] : 0;
		}
		if ( array_key_exists( 'description', $fields ) ) {
			$data['description'] = $this->getTextField( $fields, 'description' );
		}

		if ( $data === array() ) {
			throw HttpException::validationError( array( 'term' => 'At least one term field is required' ) );
		}

		return array( 'id' => $id, 'data' => $data );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id = (int) $input['id'];
		try {
			( new TermService() )->update( $id, (array) $input['data'] );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'term_not_found', 'Term taxonomy not found' );
		}

		return array( 'term_taxonomy_id' => $id );
	}
}
