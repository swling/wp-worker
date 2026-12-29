<?php
declare( strict_types=1 );

namespace App\Cache;

/**
 * 缓存键与代际键的统一命名规则，查询侧与失效侧共用。
 *
 * 代际（generation）是失效机制的核心：正文键里包含表级代际值，失效时只递增代际键，
 * 正文键随之改变而不再被命中，旧正文等 TTL 到期自然回收，无需扫描删除。
 * 单条查询不走查询缓存，因此只有表级代际，没有行级代际。
 * 本类只负责拼键，不访问 Redis、不校验表名，也不做语义映射。
 */
final class GenerationKeys {
	/**
	 * 表级代际键：整表变动时递增，使该表的所有缓存失效。
	 *
	 * @param string $prefix 缓存键前缀。
	 * @param string $table  表名，不带 wp_ 前缀。
	 * @return string 前缀 + gen:table:表名。
	 */
	public static function table( string $prefix, string $table ): string {
		return $prefix . 'gen:table:' . $table;
	}

	/**
	 * 查询正文键：类名、规范化参数与代际值一起哈希。
	 *
	 * $queryArgs 与 $generations 都先 ksort，保证查询串顺序、表遍历顺序不影响键；
	 * 代际值变化后键随之变化，等价于该查询被失效。
	 *
	 * @param string               $prefix      缓存键前缀。
	 * @param string               $class       接口类名，隔离不同接口的缓存。
	 * @param array<string, mixed> $queryArgs   规范化后的查询参数。
	 * @param array<string, int>   $generations 代际键名 => 当前值。
	 * @return string 前缀 + q: + sha256(...)。
	 */
	public static function cache( string $prefix, string $class, array $queryArgs, array $generations ): string {
		ksort( $queryArgs );
		ksort( $generations );

		$payload = json_encode(
			array(
				'class' => $class,
				'args'  => $queryArgs,
				'gen'   => $generations,
			),
			JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);

		return $prefix . 'q:' . hash( 'sha256', $payload );
	}
}
