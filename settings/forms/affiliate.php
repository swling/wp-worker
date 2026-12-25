<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addNumber( array(
	'name'   => 'reg_commission',
	'label'  => '推广注册佣金',
	'props'  => array( 'placeholder' => '推广链接成功注册后所得佣金', 'min' => 0 ),
) );
$formBuilder->addNumber( array(
	'name'   => 'reg_bonus',
	'label'  => '新用户激励',
	'props'  => array( 'placeholder' => '新注册用户奖励金额', 'min' => 0 ),
) );
