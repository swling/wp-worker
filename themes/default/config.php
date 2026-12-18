<?php
declare( strict_types=1 );

/**
 * default 主题配置；顶层只放对象名，对象内部用键名说明每项配置的含义。
 *
 * taxonomies.<name>.post_types：该分类法关联哪些 post_type，归档查询按此限定类型。
 * taxonomies.<name>.label：分类法的展示用英文原文，缺省用分类法名。
 * taxonomies.<name>.hierarchical：是否层级分类；false 的表单用标签输入，缺省 false。
 * post_types.<name>.label：内容类型的展示用英文原文，缺省用类型名。
 * taxonomies.<name>.text_domain / post_types.<name>.text_domain：标签翻译
 * 所用的词表域，缺省 wkr；主题新增类型或分类法填自己的主题名，译文放主题词表。
 * post_types.<name>.url_identifier：详情 URL 的唯一标识字段，id 或 post_name。
 * post_types.<name>.url_prefix：详情 URL 的第一段；空串表示根目录单段页面 /{post_name}，
 * 此时 url_identifier 必须是 post_name。
 * post_types.<name>.writable：是否允许经写接口创建，缺省为 true。
 * URL 第一段与 taxonomy 同名时 taxonomy 优先，该类型详情页不可达，命名时避免重名。
 */
return [
	'taxonomies' => [
		'category' => [
			'hierarchical' => true,
			'post_types'   => [ 'post' ],
		],
		'post_tag' => [
			'hierarchical' => false,
			'post_types'   => [ 'post' ],
		],
		'country' => [
			'label'         => 'Country',
			'text_domain'   => 'default',
			'hierarchical'  => false,
			'post_types'    => [ 'radio' ],
		],
		'region' => [
			'label'         => 'Region',
			'text_domain'   => 'default',
			'hierarchical'  => false,
			'post_types'    => [ 'radio' ],
		],
		'genre' => [
			'label'         => 'Genre',
			'text_domain'   => 'default',
			'hierarchical'  => false,
			'post_types'    => [ 'radio' ],
		],
		'language' => [
			'label'         => 'Language',
			'text_domain'   => 'default',
			'hierarchical'  => false,
			'post_types'    => [ 'radio' ],
		],
	],
	'post_types' => [
		'page' => [
			'url_identifier' => 'post_name',
			'url_prefix'     => '',
		],
		'post' => [
			'url_identifier' => 'id',
			'url_prefix'     => 'post',
		],
		'radio' => [
			'label'          => 'Radio',
			'text_domain'    => 'default',
			'url_identifier' => 'id',
			'url_prefix'     => 'radio',
		],
	],
	'home_post_types' => [ 'radio' ],
	'per_page'        => [
		'home'    => 20,
		'archive' => 20,
	],
];
