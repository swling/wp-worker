<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\Action\Admin\ActionApiTermAdmin;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;
use App\Service\TermService;

/**
 * POST /api/action/admin/insert-term
 *
 * 新建分类项：请求体 { term: { taxonomy, name, slug, parent, description } }。
 * parent 为父项的 term_id（WP 语义）；权限由管理员动作基类裁决，
 * taxonomy 声明与 parent 合法性由 TermService 裁决；execute 只转交写入。
 */
final class InsertTerm extends ActionApiTermAdmin {
	private string $taxonomy    = '';
	private string $name        = '';
	private string $slug        = '';
	private string $description = '';
	private int $parent         = 0;

	/**
	 * 解析并校验 term 字段，写入具名属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 400 / 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$fields = $this->getTermFields( $request );

		$this->taxonomy    = $this->getTextValue( $fields['taxonomy'] ?? null );
		$this->name        = $this->getTextValue( $fields['name'] ?? null );
		$this->slug        = $this->getTextValue( $fields['slug'] ?? null );
		$this->description = $this->getTextValue( $fields['description'] ?? null );
		$this->parent      = $this->getParentId( $request );

		$errors = array();
		if ( $this->taxonomy === '' ) {
			$errors['taxonomy'] = 'taxonomy is required';
		}
		if ( $this->name === '' ) {
			$errors['name'] = 'name is required';
		}
		if ( $errors !== array() ) {
			throw HttpException::validationError( $errors );
		}
		if ( ! Taxonomies::has( $this->taxonomy ) ) {
			throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
		}
	}

	/**
	 * 创建分类项。
	 * @return array<string, mixed> 新分类项的 term_id、term_taxonomy_id 与落库后的最终 slug
	 */
	#[\Override]
	protected function execute(): array {
		$service        = new TermService();
		$termTaxonomyId = $service->create(
			array(
				'taxonomy'    => $this->taxonomy,
				'name'        => $this->name,
				'slug'        => $this->slug,
				'parent'      => $this->parent,
				'description' => $this->description,
			)
		);

		return $service->getTerm( $termTaxonomyId );
	}
}
