<?php
declare( strict_types=1 );

namespace App\Api;

/**
 * 表单模块基类：对齐插件 Wnd_Module_Form（$type = 'form'）。
 *
 * 与 Vue 模块的分工：
 * - 表单模块对外 type=form，structure 是「表单结构数组」而非 HTML 字符串或模板；
 *   前端 wkr_ajax_embed 收到 type=form 后调 wkr_render_form 纯 JS 渲染，不经过任何 .vue 模板。
 * - 因此表单模块既不需要 form.vue 空壳模板，也无需内联 module_data —— 结构数组本身就是数据。
 * - 复杂表单（如 post 编辑、登录）仍走 ModuleApiVue 手写 .vue，不受本类影响。
 *
 * 子类用法：
 *   final class FooForm extends ModuleApiForm {
 *       protected function buildFormStructure(): array { ... }  // 用 FormBuilder 声明，读 $this->args
 *   }
 *
 * 与插件的对应：
 * - 插件 Wnd_Module_Form::structure() 返回 configure_form()->get_structure()；
 *   本类 getStructure() 转交子类的 buildFormStructure()，同样把「声明表单」与「输出结构」分离。
 * - build() 是 ModuleApi 的抽象方法，form 模块不走 HTML 分支，故返回空串（对齐插件可输出空值）。
 */
abstract class ModuleApiForm extends ModuleApi {
	/** @var string 表单模块对外类型，前端按此分发到 wkr_render_form。 */
	protected string $type = 'form';

	/**
	 * 非 HTML 模块不产生 HTML：process 在 type=form 时不调用本方法，返回空串仅满足父类契约。
	 * @return string 固定空串
	 */
	final protected function build(): string {
		return '';
	}

	/**
	 * 结构输出转交子类的表单声明。
	 * @return array<string, mixed> 表单结构数组
	 */
	#[\Override]
	final protected function getStructure(): array {
		return $this->buildFormStructure();
	}

	/**
	 * 由子类用 FormBuilder 声明表单结构，读 $this->args 取初值。
	 * @return array<string, mixed> 表单结构数组
	 */
	abstract protected function buildFormStructure(): array;
}
