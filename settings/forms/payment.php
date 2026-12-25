<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addRadio( array(
	'name'  => 'payment_sandbox',
	'label' => '沙箱调试',
	'props' => array( 'options' => array( '生产环境' => '', '沙箱调试' => 1 ) ),
) );
$formBuilder->addRadio( array(
	'name'  => 'alipay_qrcode',
	'label' => '当面付接口',
	'props' => array( 'options' => array( '常规接口' => '', '当面付接口' => 1 ) ),
) );
$formBuilder->addText( array(
	'name'  => 'alipay_appid',
	'label' => '支付宝APP ID',
) );
$formBuilder->addText( array(
	'name'  => 'alipay_root_cert_sn',
	'label' => '支付宝根证书序列号',
) );
$formBuilder->addText( array(
	'name'  => 'alipay_app_cert_sn',
	'label' => '应用公钥证书序列号',
) );
$formBuilder->addTextarea( array(
	'name'  => 'alipay_app_private_key',
	'label' => '应用私钥',
) );
$formBuilder->addTextarea( array(
	'name'  => 'alipay_public_key',
	'label' => '支付宝公钥',
) );
$formBuilder->addText( array(
	'name'   => 'wechat_mchid',
	'label'  => '商户ID',
	'props'  => array( 'placeholder' => '微信支付商户号' ),
) );
$formBuilder->addText( array(
	'name'   => 'wechat_appid',
	'label'  => '默认AppID',
	'props'  => array( 'placeholder' => '站内 web 支付对应的 AppID' ),
) );
$formBuilder->addText( array(
	'name'  => 'wechat_apikey',
	'label' => 'APIv3密钥',
) );
$formBuilder->addText( array(
	'name'  => 'wechat_apicert_sn',
	'label' => 'API证书序列号',
) );
$formBuilder->addTextarea( array(
	'name'   => 'wechat_private_key',
	'label'  => '商户私钥',
	'props'  => array( 'placeholder' => 'apiclient_key.pem 的文本' ),
) );
$formBuilder->addText( array(
	'name'   => 'paypal_clientid',
	'label'  => 'REST API Client ID',
	'props'  => array( 'placeholder' => 'PayPal Client ID' ),
) );
$formBuilder->addText( array(
	'name'   => 'paypal_secret',
	'label'  => 'REST API Secret',
	'props'  => array( 'placeholder' => 'PayPal Secret' ),
) );
