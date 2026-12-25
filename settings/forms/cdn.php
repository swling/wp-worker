<?php
declare( strict_types=1 );

if ( ! isset( $formBuilder ) ) {
	return;
}

$formBuilder->addRadio( array(
	'name'  => 'enable_cdn',
	'label' => '启用 CDN',
	'props' => array( 'options' => array( '禁用' => '', '启用' => 1 ) ),
) );
$formBuilder->addUrl( array(
	'name'   => 'cdn_url',
	'label'  => 'CDN URL',
	'props'  => array( 'placeholder' => '对象存储节点完整 URL（不要忘了 https:// ）' ),
) );
