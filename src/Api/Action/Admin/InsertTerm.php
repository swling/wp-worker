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
 * POST /api/action/admin/insert-term
 *
 * 新建分类项：请求体 { term: { taxonomy, name, slug, parent, description } }。
 * 权限由管理员动作基类裁决；validate 校验必填字段，taxonomy 声明由 TermService 校验；
 * execute 只转交写入并把业务异常转成 400。
 */
final class InsertTerm extends ActionApiTermAdmin {
	/** @var array<string, mixed> 待创建 term 的字段，交 TermService */
	private array $data = array();

	/**
	 * 解析并校验 term 字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 400 / 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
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

		$this->data = $data;
	}

	/**
	 * 创建分类项。
	 * @return array<string, mixed> 新 term 关联行 ID
	 */
	#[\Override]
	protected function execute(): array {
		try {
			$id = ( new TermService() )->create( $this->data );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
		}

		return array( 'term_taxonomy_id' => $id );
	}
}
