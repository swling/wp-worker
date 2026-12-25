<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addRadio( array(
	'name'  => 'disable_email_reg',
	'label' => '禁止邮箱注册',
	'props' => array( 'options' => array( '允许邮箱注册' => '', '强制手机注册' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'disable_user_login',
	'label' => '禁止用户名登录',
	'props' => array( 'options' => array( '开启用户名登录' => '', '禁止用户名登录' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'enable_sms',
	'label' => '启用短信',
	'props' => array( 'options' => array( '禁用' => '', '启用' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'sms_sp',
	'label' => '短信服务商',
	'props' => array( 'options' => array( '腾讯云' => 'Qcloud', '阿里云' => 'Aliyun' ) ),
) );
$formBuilder->addNumber( array(
	'name'   => 'min_verification_interval',
	'label'  => '验证码间隔',
	'props'  => array( 'placeholder' => '验证码发送间隔，单位：秒', 'min' => 0 ),
) );
$formBuilder->addText( array(
	'name'  => 'sms_appid',
	'label' => '短信 AppID',
) );
$formBuilder->addText( array(
	'name'  => 'sms_sign',
	'label' => '短信签名',
) );
$formBuilder->addText( array(
	'name'  => 'sms_template_r',
	'label' => '注册短信模板 ID',
) );
$formBuilder->addText( array(
	'name'  => 'sms_template_v',
	'label' => '验证码短信模板 ID',
) );
