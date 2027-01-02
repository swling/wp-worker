<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\Action\Admin\ActionApiTermAdmin;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;
use App\Service\TermService;

/**
 * POST /api/action/admin/update-term
 *
 * 更新分类项：请求体 { term: { term_taxonomy_id, name, slug, taxonomy, parent, description } }。
 * parent 为父项的 term_id（WP 语义）；权限由管理员动作基类裁决，
 * 目标存在性与父级合法性由 TermService 裁决；未带字段保持原值。
 * taxonomy 随表单原样回传，与现值不同时由 TermService 拒绝，不能经更新迁移。
 */
final class UpdateTerm extends ActionApiTermAdmin {
	private int $id              = 0;
	private ?string $taxonomy    = null;
	private ?string $name        = null;
	private ?string $slug        = null;
	private ?int $parent         = null;
	private ?string $description = null;

	/**
	 * 解析并校验 term 字段，写入具名属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 400 / 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->id = $this->getTermTaxonomyId( $request );
		if ( $this->id <= 0 ) {
			throw HttpException::validationError( array( 'term' => 'term.term_taxonomy_id is required' ) );
		}

		$fields   = $this->getTermFields( $request );
		$hasField = false;

		if ( array_key_exists( 'taxonomy', $fields ) ) {
			$taxonomy = $this->getTextValue( $fields['taxonomy'] );
			if ( $taxonomy === '' ) {
				throw HttpException::validationError( array( 'taxonomy' => 'taxonomy cannot be empty' ) );
			}
			if ( ! Taxonomies::has( $taxonomy ) ) {
				throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
			}
			$this->taxonomy = $taxonomy;
			$hasField       = true;
		}

		if ( array_key_exists( 'name', $fields ) ) {
			$name = $this->getTextValue( $fields['name'] );
			if ( $name === '' ) {
				throw HttpException::validationError( array( 'name' => 'name cannot be empty' ) );
			}
			$this->name = $name;
			$hasField   = true;
		}

		if ( array_key_exists( 'slug', $fields ) ) {
			$slug = $this->getTextValue( $fields['slug'] );
			if ( $slug === '' ) {
				throw HttpException::validationError( array( 'slug' => 'slug cannot be empty' ) );
			}
			$this->slug = $slug;
			$hasField   = true;
		}

		if ( array_key_exists( 'parent', $fields ) ) {
			$this->parent = $this->getParentId( $request );
			$hasField     = true;
		}

		if ( array_key_exists( 'description', $fields ) ) {
			$this->description = $this->getTextValue( $fields['description'] );
			$hasField          = true;
		}

		if ( ! $hasField ) {
			throw HttpException::validationError( array( 'term' => 'At least one term field is required' ) );
		}
	}

	/**
	 * 更新分类项。
	 * @return array<string, mixed> 分类项的 term_id、term_taxonomy_id 与更新后的最终 slug
	 */
	#[\Override]
	protected function execute(): array {
		$data = array();
		if ( $this->taxonomy !== null ) {
			$data['taxonomy'] = $this->taxonomy;
		}
		if ( $this->name !== null ) {
			$data['name'] = $this->name;
		}
		if ( $this->slug !== null ) {
			$data['slug'] = $this->slug;
		}
		if ( $this->parent !== null ) {
			$data['parent'] = $this->parent;
		}
		if ( $this->description !== null ) {
			$data['description'] = $this->description;
		}

		$service = new TermService();
		$service->update( $this->id, $data );

		return $service->getTerm( $this->id );
	}
}
