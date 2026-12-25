<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addNumber( array(
	'name'   => 'commission_rate',
	'label'  => '作者佣金设置',
	'props'  => array( 'placeholder' => '0.00 ~ 1.00', 'min' => 0 ),
) );
$formBuilder->addRadio( array(
	'name'  => 'enable_anon_order',
	'label' => '匿名支付订单',
	'props' => array( 'options' => array( '禁用' => '', '启用' => 1 ) ),
) );
