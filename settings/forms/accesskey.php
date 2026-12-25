<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addText( array(
	'name'  => 'tencent_secretid',
	'label' => '腾讯云 Secret ID',
) );
$formBuilder->addText( array(
	'name'  => 'tencent_secretkey',
	'label' => '腾讯云 Secret Key',
) );
$formBuilder->addText( array(
	'name'  => 'aliyun_secretid',
	'label' => '阿里云 AccessKey ID',
) );
$formBuilder->addText( array(
	'name'  => 'aliyun_secretkey',
	'label' => '阿里云 AccessKey Secret',
) );
$formBuilder->addText( array(
	'name'  => 'baidu_secretid',
	'label' => '百度云 AccessKey',
) );
$formBuilder->addText( array(
	'name'  => 'baidu_secretkey',
	'label' => '百度云 SecretKey',
) );
