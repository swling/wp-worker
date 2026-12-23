<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\Action\Admin\ActionApiTermAdmin;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;
use App\Service\TermService;
use InvalidArgumentException;

/**
 * POST /api/action/admin/update-term
 *
 * 更新分类项：请求体 { term: { term_taxonomy_id, name, slug, taxonomy, parent, description } }。
 * 权限由管理员动作基类裁决，目标存在性由 TermService 写入时裁决；未带字段保持原值。
 */
final class UpdateTerm extends ActionApiTermAdmin {
	/** @var int 目标 term 关联行 ID */
	private int $id = 0;

	/** @var array<string, mixed> 待更新字段，交 TermService */
	private array $data = array();

	/**
	 * 解析并校验 term 字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 400 / 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$fields = $this->getTermFields( $request );
		$id     = $this->getTermTaxonomyId( $fields );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'term' => 'term.term_taxonomy_id is required' ) );
		}

		$this->id = $id;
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

		$this->data = $data;
	}

	/**
	 * 更新分类项。
	 * @return array<string, mixed> term 关联行 ID
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new TermService() )->update( $this->id, $this->data );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'term_not_found', 'Term taxonomy not found' );
		}

		return array( 'term_taxonomy_id' => $this->id );
	}
}
