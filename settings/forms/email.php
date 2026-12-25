<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addEmail( array(
	'name'  => 'aliyun_dm_account',
	'label' => '阿里云DM发信地址',
	'help'  => '配置后会接管默认 wp_mail 函数，且不支持附件',
	'props' => array( 'placeholder' => '阿里云邮件推送发件地址' ),
) );
