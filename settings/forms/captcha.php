<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addRadio( array(
	'name'  => 'captcha_service',
	'label' => '验证码服务',
	'props' => array( 'options' => array( '关闭' => '', '腾讯云' => 'Qcloud' ) ),
) );
$formBuilder->addText( array(
	'name'  => 'captcha_appid',
	'label' => 'AppID / SiteKey',
) );
$formBuilder->addText( array(
	'name'  => 'captcha_appkey',
	'label' => 'AppKey / SiteSecret',
) );
