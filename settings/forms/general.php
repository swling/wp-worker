<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addNumber( array(
	'name'   => 'front_page',
	'label'  => '前端页面',
	'props'  => array( 'placeholder' => '页面 ID', 'min' => 0 ),
) );
$formBuilder->addNumber( array(
	'name'  => 'agreement',
	'label' => '用户协议页面',
	'props' => array( 'placeholder' => '页面 ID', 'min' => 0 ),
) );
$formBuilder->addUrl( array(
	'name'   => 'default_avatar_url',
	'label'  => '默认头像',
	'props'  => array( 'placeholder' => '默认用户头像地址' ),
) );
$formBuilder->addNumber( array(
	'name'   => 'max_upload_size',
	'label'  => '前端最大上传（KB）',
	'props'  => array( 'placeholder' => '默认 2048，不得大于服务器设置', 'min' => 0 ),
) );
$formBuilder->addNumber( array(
	'name'   => 'max_stick_posts',
	'label'  => '最大置顶文章数量',
	'props'  => array( 'placeholder' => '限制置顶文章数量', 'min' => 0 ),
) );

$colorOptions = array(
	'primary' => 'primary',
	'success' => 'success',
	'info'    => 'info',
	'link'    => 'link',
	'warning' => 'warning',
	'danger'  => 'danger',
	'dark'    => 'dark',
	'black'   => 'black',
	'light'   => 'light',
);
$formBuilder->addSelect( array(
	'name'  => 'primary_color',
	'label' => '主色调',
	'props' => array( 'options' => $colorOptions ),
) );
$formBuilder->addSelect( array(
	'name'  => 'second_color',
	'label' => '辅色调',
	'props' => array( 'options' => $colorOptions ),
) );

$formBuilder->addRadio( array(
	'name'  => 'disable_locale',
	'label' => '语言包',
	'props' => array( 'options' => array( '启用' => '', '禁用' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'enable_multi_language',
	'label' => '启用多语言',
	'props' => array( 'options' => array( '启用' => 1, '禁用' => '' ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'enable_admin_optimization',
	'label' => 'WP 后台优化',
	'help'  => '针对数据较多的站点，优化后台文章列表、用户列表等加载速度',
	'props' => array( 'options' => array( '启用' => 1, '禁用' => '' ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'disable_rest_nonce',
	'label' => 'Rest Nonce',
	'help'  => '采用其他身份校验或跨域操作时可能需要禁用',
	'props' => array( 'options' => array( '启用' => '', '禁用' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'enable_error_log',
	'label' => '记录插件错误日志',
	'props' => array( 'options' => array( '启用' => 1, '禁用' => '' ) ),
) );
