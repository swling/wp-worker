<?php
declare( strict_types=1 );

namespace App\Setting;

use App\Form\FormBuilder;

/**
 * 系统设置表单装配：收口提交契约与配置回填，各组声明文件只负责声明字段。
 */
final class SettingForm {
	/**
	 * 创建设置表单生成器：统一提交接口、payload 分区与标签宽度。
	 * @param string $group 设置分组键
	 * @return FormBuilder 已装配通用属性的生成器
	 */
	public static function createBuilder( string $group ): FormBuilder {
		$builder = new FormBuilder( 'settings-form-' . $group );
		$builder->setAction( 'admin/update-config' );
		$builder->setPayloadRoot( 'config' );
		$builder->setSubmit( __( 'Save', 'wkr' ) );
		$builder->setSavedMessage( __( 'Saved', 'wkr' ) );
		$builder->setLabelWidth( '12rem' );

		return $builder;
	}

	/**
	 * 按字段名回填配置值；单选与下拉按声明选项对齐类型，避免严格比较时选中态落空。
	 * @param array<string, mixed> $structure FormBuilder 导出的结构数组
	 * @param array<string, mixed> $config 当前配置数组
	 * @return array<string, mixed> 回填值后的结构数组
	 */
	public static function fillValues( array $structure, array $config ): array {
		foreach ( $structure['fields'] as &$field ) {
			$name = (string) ( $field['name'] ?? '' );
			if ( $name === '' || ! array_key_exists( $name, $config ) ) {
				continue;
			}

			$value   = $config[ $name ];
			$options = $field['props']['options'] ?? array();
			if ( is_array( $options ) && ( $field['type'] === 'radio' || $field['type'] === 'select' ) ) {
				$value = static::matchOptionValue( $value, $options );
			}
			$field['value'] = $value;
		}
		unset( $field );

		return $structure;
	}

	/**
	 * 在选项中找字符串同形的值，保留选项声明本身的类型。
	 * @param mixed $value 配置中的值
	 * @param array<string, mixed> $options 选项字典
	 * @return mixed 归一化后的选中值
	 */
	private static function matchOptionValue( mixed $value, array $options ): mixed {
		foreach ( $options as $optionValue ) {
			if ( (string) $optionValue === (string) $value ) {
				return $optionValue;
			}
		}

		return $value;
	}
}
