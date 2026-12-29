<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\ModuleApiVue;
use App\DB\Table\Terms;
use App\DB\Table\TermTaxonomy;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;

/**
 * 分类项编辑表单模块：GET /api/module/admin/term-form?term_taxonomy_id=12。
 *
 * 供 admin/terms 列表的 Edit 按钮经 wkr_ajax_modal 弹窗加载，对齐
 * wp-admin/edit-tag-form.php 的 Name / Slug / Parent / Description 四个字段；
 * 层级分类的 parent 选项由 query/admin/term-options 带 exclude_tree 提供，
 * 提交走 action/admin/update-term，成功后广播 wkr:term-updated 供列表刷新。
 */
final class TermForm extends ModuleApiVue {
	/** @var array<string, mixed> 正在编辑的 term 数据 */
	private array $editingTerm = array();

	/**
	 * 鉴权并定位编辑目标：匿名 401、非管理员 403、缺 ID 422、目标不存在 404。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}

		$raw = trim( $request->getQueryString( 'term_taxonomy_id' ) ?? '' );
		if ( ! ctype_digit( $raw ) || (int) $raw < 1 ) {
			throw HttpException::validationError( array( 'term_taxonomy_id' => 'term_taxonomy_id is required' ) );
		}

		$relation = ( new TermTaxonomy() )->get( (int) $raw );
		if ( $relation === null ) {
			throw HttpException::notFound( 'not_found', 'Term taxonomy not found' );
		}

		$termId = (int) $relation['term_id'];
		$term   = ( new Terms() )->get( $termId );

		$this->editingTerm = array(
			'term_taxonomy_id' => (int) $raw,
			'term_id'          => $termId,
			'taxonomy'         => (string) $relation['taxonomy'],
			'name'             => (string) ( $term['name'] ?? '' ),
			'slug'             => (string) ( $term['slug'] ?? '' ),
			'parent'           => (int) $relation['parent'],
			'description'      => (string) $relation['description'],
		);
	}

	/**
	 * 下发表单初值与文案；父级选项由模板异步读取。
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$taxonomy      = (string) $this->editingTerm['taxonomy'];
		$taxonomyLabel = __( Taxonomies::getLabel( $taxonomy ), Taxonomies::getTextDomain( $taxonomy ) );

		return array(
			'term'           => $this->editingTerm,
			'taxonomy_label' => $taxonomyLabel,
			'hierarchical'   => Taxonomies::isHierarchical( $taxonomy ),
			'i18n'           => array(
				'editTerm'    => __( 'Edit term', 'wkr' ),
				'name'        => __( 'Name', 'wkr' ),
				'slug'        => __( 'Slug', 'wkr' ),
				'parent'      => __( 'Parent', 'wkr' ),
				'none'        => __( 'None', 'wkr' ),
				'description' => __( 'Description', 'wkr' ),
				'save'        => __( 'Save', 'wkr' ),
				'saving'      => __( 'Saving…', 'wkr' ),
				'cancel'      => __( 'Cancel', 'wkr' ),
			),
		);
	}
}
