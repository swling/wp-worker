<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addTextarea( array(
	'name'  => 'wechat_app',
	'label' => '微信密匙对',
	'props' => array( 'placeholder' => '按 Json 数组格式填写，如 {"Appid1":"secret1"}' ),
) );
