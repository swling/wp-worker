<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addRadio( array(
	'name'  => 'enable_oss',
	'label' => '对象存储',
	'props' => array( 'options' => array( '禁用' => '', '启用' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'oss_local_storage',
	'label' => '本地文件',
	'help'  => '浏览器直传需设置节点允许跨域',
	'props' => array( 'options' => array( '删除' => '', '保留' => 1, '前端直传' => -1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'oss_sp',
	'label' => '服务商',
	'props' => array( 'options' => array( '腾讯云' => 'Qcloud', '阿里云' => 'Aliyun' ) ),
) );
$formBuilder->addUrl( array(
	'name'   => 'oss_endpoint',
	'label'  => '节点',
	'props'  => array( 'placeholder' => '对象存储节点完整 URL（不要忘了 https:// ）' ),
) );
$formBuilder->addText( array(
	'name'   => 'oss_dir',
	'label'  => '节点目录',
	'props'  => array( 'placeholder' => '本应用在指定存储节点的子目录（留空为根目录）' ),
) );
$formBuilder->addUrl( array(
	'name'   => 'oss_base_url',
	'label'  => '节点 URL',
	'props'  => array( 'placeholder' => '节点外网 URL（不要忘了 https:// ）' ),
) );
$formBuilder->addUrl( array(
	'name'   => 'oss_endpoint_private',
	'label'  => '私有节点',
	'props'  => array( 'placeholder' => '私有存储节点完整 URL' ),
) );
$formBuilder->addUrl( array(
	'name'   => 'oss_base_url_private',
	'label'  => '私有节点 URL',
	'props'  => array( 'placeholder' => '私有节点外网 URL' ),
) );
$formBuilder->addText( array(
	'name'   => 'oss_sign_expires',
	'label'  => '私有链接过期',
	'props'  => array( 'placeholder' => '单位：秒，留空默认 600' ),
) );
$formBuilder->addText( array(
	'name'   => 'oss_direct_bucket',
	'label'  => '临时 Bucket',
	'props'  => array( 'placeholder' => '对象储存节点 bucket 名称，用英文逗号区隔多个' ),
) );
