<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addText( array(
	'name'  => 'qq_appid',
	'label' => 'QQ 登录APP ID',
) );
$formBuilder->addText( array(
	'name'  => 'qq_appkey',
	'label' => 'QQ 登录APP KEY',
) );
$formBuilder->addText( array(
	'name'  => 'google_appid',
	'label' => 'Google 登录APP ID',
) );
$formBuilder->addText( array(
	'name'  => 'google_appkey',
	'label' => 'Google 登录APP KEY',
) );
