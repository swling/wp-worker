<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addRadio( array(
	'name'  => 'convert_webp',
	'label' => '转 webp',
	'help'  => '将上传图片转换为 webp 格式',
	'props' => array( 'options' => array( '启用' => 1, '禁用' => -1 ) ),
) );
$formBuilder->addNumber( array(
	'name'   => 'webp_quality',
	'label'  => 'webp 质量',
	'props'  => array( 'placeholder' => '0-100', 'min' => 0 ),
) );
