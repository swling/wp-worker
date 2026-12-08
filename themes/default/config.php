<?php
declare( strict_types=1 );

/**
 * default 主题配置；目前只有路由声明，后续主题级配置继续加在这里。
 *
 * routes.taxonomies 的值是该分类关联的 post_type，可以一个也可以多个，归档查询按此限定类型。
 * routes.post_types 的值决定该类型详情 URL 的标识形态，id 与 post_name 不能同时开放。
 * routes.segments 把 post_type 映射到 URL 第一段，缺省用类型名；空串表示根目录单段页面，
 * 形如 /{post_name}，此时标识形态必须是 post_name。例如 'post' => 'archives' 会得到 /archives/{id}。
 * URL 第一段与 taxonomy 同名时 taxonomy 优先，该类型的详情页不可达，命名时避免重名。
 * routes.home_post_types 配置首页取哪些文章类型，routes.per_page 配置首页与分类列表的文章数。
 */
return array(
	'routes' => array(
		'taxonomies' => array(
			'category' => array( 'post', 'radio' ),
			'post_tag' => array( 'post' ),
			'country'  => array( 'radio' ),
			'region'   => array( 'radio' ),
			'genre'    => array( 'radio' ),
			'language' => array( 'radio' ),
		),
		'post_types' => array(
			'page'  => 'post_name',
			'post'  => 'id',
			'radio' => 'id',
		),
		'segments' => array(
			'page' => '',
		),
		'home_post_types' => 'radio',
		'per_page'        => array(
			'home'    => 10,
			'archive' => 10,
		),
	),
);
