<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * WordPress posts 表。
 *
 * 文章列表的条件与分页由 QueryApi 校验后传入 select()；本类只声明表配置，
 * 不在这里拼业务条件，避免把接口参数校验混进数据访问层。
 */
final class Posts extends Row {
	protected string $table        = 'posts';
	protected string $object       = 'post';
	protected string $primaryKey   = 'ID';
	protected string $statusColumn = 'post_status';

	/** 同类型内 post_name 唯一，与主键一起作为行级缓存的身份入口。 */
	protected array $uniqueKeys = array( array( 'post_type', 'post_name' ) );

	/** 高频写且列表走 QueryCache，不叠按表代际失效的多行结果缓存。 */
	protected bool $persistentSelectCache = false;
}
