<?php
declare( strict_types=1 );

namespace App\Api\Action\Term;

use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;
use App\Service\TermService;
use InvalidArgumentException;

/**
 * POST /api/action/term/insert
 *
 * 新建分类项：请求体 { term: { taxonomy, name, slug, parent, description } }。
 * 权限由管理员动作基类裁决；validate 校验必填字段，taxonomy 声明由 TermService 校验；
 * execute 只转交写入并把业务异常转成 400。
 */
final class Insert extends TermAdminActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$fields   = $this->getTermFields( $request );
		$taxonomy = $this->getTextField( $fields, 'taxonomy' );
		$name     = $this->getTextField( $fields, 'name' );

		if ( $taxonomy === '' || $name === '' ) {
			$errors = array();
			if ( $taxonomy === '' ) {
				$errors['taxonomy'] = 'taxonomy is required';
			}
			if ( $name === '' ) {
				$errors['name'] = 'name is required';
			}

			throw HttpException::validationError( $errors );
		}
		if ( ! Taxonomies::has( $taxonomy ) ) {
			throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
		}

		$data = array(
			'taxonomy'    => $taxonomy,
			'name'        => $name,
			'slug'        => $this->getTextField( $fields, 'slug' ),
			'description' => $this->getTextField( $fields, 'description' ),
			'parent'      => 0,
		);
		if ( isset( $fields['parent'] ) && is_numeric( $fields['parent'] ) ) {
			$data['parent'] = (int) $fields['parent'];
		}

		return array( 'data' => $data );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		try {
			$id = ( new TermService() )->create( (array) $input['data'] );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
		}

		return array( 'term_taxonomy_id' => $id );
	}
}
