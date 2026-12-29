<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\ModuleApiVue;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;

/**
 * 管理员分类项管理模块：GET /api/module/admin/terms。
 *
 * 对齐 wp-admin/edit-tags.php：按已声明的 taxonomy 切换，支持搜索、新建、
 * 层级父级选择、编辑与删除；列表数据走 query/admin/terms，父级选项走
 * query/admin/term-options，编辑表单经弹窗挂 admin/term-form。
 */
final class Terms extends ModuleApiVue {
	/**
	 * 菜单声明：id 由类名约定为 admin/terms，role=admin 让菜单仅管理员可见。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Terms',
			'group' => 'Manage',
			'icon'  => 'tags',
			'role'  => 'admin',
			'order' => 25,
		);
	}

	/**
	 * 鉴权：先拦匿名返 401，再按 admin 角色门槛返 403。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 下发给 terms.vue 的 module_data：分类法声明、当前筛选初值与文案。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$names      = Taxonomies::getNames();
		$taxonomies = array();
		foreach ( $names as $name ) {
			$taxonomies[] = array(
				'name'         => $name,
				'label'        => __( Taxonomies::getLabel( $name ), Taxonomies::getTextDomain( $name ) ),
				'hierarchical' => Taxonomies::isHierarchical( $name ),
			);
		}

		$selected = (string) ( $this->args['taxonomy'] ?? '' );
		if ( ! Taxonomies::has( $selected ) ) {
			$selected = $names[0] ?? '';
		}

		return array(
			'taxonomies' => $taxonomies,
			'taxonomy'   => $selected,
			'param'      => $this->buildParam( $selected ),
			'i18n'       => static::buildI18n(),
		);
	}

	/**
	 * 合并外壳传来的 hash 参数作为筛选初值，补齐当前 taxonomy 与分页缺省。
	 * @param string $selected 当前选中的 taxonomy
	 * @return array<string, mixed> 筛选初值
	 */
	private function buildParam( string $selected ): array {
		$param            = $this->args;
		$param['taxonomy'] = $selected;
		$param['paged']    = $param['paged'] ?? 1;
		$param['number']   = $param['number'] ?? 20;

		return $param;
	}

	/**
	 * 模板界面文案，服务端按当前语言翻译后下发。
	 * @return array<string, string>
	 */
	private static function buildI18n(): array {
		return array(
			'addTerm'           => __( 'Add new term', 'wkr' ),
			'name'              => __( 'Name', 'wkr' ),
			'slug'              => __( 'Slug', 'wkr' ),
			'parent'            => __( 'Parent', 'wkr' ),
			'none'              => __( 'None', 'wkr' ),
			'description'       => __( 'Description', 'wkr' ),
			'count'             => __( 'Count', 'wkr' ),
			'search'            => __( 'Search', 'wkr' ),
			'edit'              => __( 'Edit', 'wkr' ),
			'delete'            => __( 'Delete', 'wkr' ),
			'save'              => __( 'Save', 'wkr' ),
			'saving'            => __( 'Saving…', 'wkr' ),
			'cancel'            => __( 'Cancel', 'wkr' ),
			'noTerms'           => __( 'No terms found', 'wkr' ),
			'requiredFields'    => __( 'Please fill in all required fields', 'wkr' ),
			'deleteConfirm'     => __( 'Delete this term?', 'wkr' ),
			'deleteConfirmTree' => __( 'Delete this term? Its children will move up one level.', 'wkr' ),
		);
	}
}
