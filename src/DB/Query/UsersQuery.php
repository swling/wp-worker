<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Loader\UserDataLoader;
use App\DB\Table\Wpdb;

/**
 * users 查询编排类：参考 WP_User_Query 精简而来。
 *
 * 只保留 users 专属部分：默认参数、users 字段条件、绑定、钩子名与输出列白名单。
 * 分页、SQL 拼装、排序、meta_query / date_query 由 AbstractQuery 统一处理。
 * 输出列在 selectColumns() 收窄，避免 user_pass / user_activation_key 等敏感列外泄。
 *
 * 扩展点：
 * - wkr_users_pre_query：执行前过滤查询参数，返回数组作为最终参数；
 * - wkr_users_clauses：过滤 array( join, where, groupby, orderby, limit )；
 * - wkr_users_request：过滤最终 SQL 全文；
 * - wkr_users_results：过滤结果行，供调用方按 ID 批量预热自定义统计。
 * clauses / request / results 的回调第二个参数是最终查询参数，需 acceptedArgs=2。
 */
final class UsersQuery extends AbstractQuery {
	/** @var array<string, mixed> */
	protected const DEFAULT_ARGS = array(
		'update_user_meta_cache' => true,
		'order'                  => 'DESC',
		'posts_per_page'         => 10,
		'paged'                  => 1,
		'offset'                 => null,
	);

	/** @var array<int, string> */
	private const ORDER_COLUMNS = array(
		'ID',
		'user_login',
		'user_nicename',
		'user_email',
		'user_registered',
		'display_name',
	);

	private const DATE_COLUMNS = array( 'user_registered' );

	/** @var array<int, string> */
	private const OUTPUT_COLUMNS = array(
		'ID',
		'user_login',
		'user_nicename',
		'user_email',
		'user_url',
		'user_registered',
		'user_status',
		'display_name',
	);

	private readonly UsersFieldQuery $fields;

	private readonly UserDataLoader $loader;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，与 Row 的取连接方式一致。
	 */
	public function __construct() {
		parent::__construct();

		$this->fields = new UsersFieldQuery( $this->wpdb );
		$this->loader = new UserDataLoader();
	}

	/**
	 * 结果钩子之后按缓存开关预取 usermeta；参数已由基类规整。
	 *
	 * @param array<int, array<string, mixed>> $rows 经过 results 钩子的结果行
	 * @return array<int, array<string, mixed>> 最终返回的结果行
	 */
	#[\Override]
	protected function afterQuery( array $rows ): array {
		$this->loader->prime( $rows, $this->args );

		return $rows;
	}

	/**
	 * 给已经查出的结果行挂上 meta，供接口输出。
	 *
	 * 与 query() 分开，保留查询类返回原始 users 行的语义；调用方决定是否附带关联数据。
	 *
	 * @param array<int, array<string, mixed>> $rows query() 的返回行。
	 * @return array<int, array<string, mixed>> 附加 meta 的结果行。
	 */
	public function attachMeta( array $rows ): array {
		return $this->loader->attach( $rows );
	}

	/**
	 * 输出列收窄到白名单，排除敏感列。
	 *
	 * @return string SELECT 与 FROM 之间的列表达式
	 */
	#[\Override]
	protected function selectColumns(): string {
		$table   = $this->bindings->table;
		$columns = array_map( static fn ( string $column ): string => $table . '.' . $column, static::OUTPUT_COLUMNS );

		return implode( ', ', $columns );
	}

	/**
	 * users 表名、主键、meta 外键与字段白名单。
	 *
	 * @param Wpdb $wpdb 当前域名的 $wpdb 兼容实例
	 * @return QueryBindings 查询绑定
	 */
	#[\Override]
	protected function makeBindings( Wpdb $wpdb ): QueryBindings {
		return new QueryBindings( array(
			'table'        => $wpdb->users,
			'primaryKey'   => 'ID',
			'metaTable'    => $wpdb->usermeta,
			'foreignKey'   => 'user_id',
			'orderColumns' => static::ORDER_COLUMNS,
			'dateColumns'  => static::DATE_COLUMNS,
		) );
	}

	/**
	 * users 查询的参数与 SQL 过滤器标签。
	 *
	 * @return array{pre_query: string, clauses: string, request: string, results: string} 四个钩子名
	 */
	#[\Override]
	protected function hooks(): array {
		return array(
			'pre_query' => 'wkr_users_pre_query',
			'clauses'   => 'wkr_users_clauses',
			'request'   => 'wkr_users_request',
			'results'   => 'wkr_users_results',
		);
	}

	/**
	 * 收集 users 字段与公共的 meta_query / date_query 条件。
	 *
	 * @return array<int, string> 已转义的条件片段
	 */
	#[\Override]
	protected function where(): array {
		return array_merge( $this->fields->build( $this->args ), $this->commonWhere() );
	}

	/**
	 * 统计排序：按约定把排序名换成统计列或计数表达式，并按需补 JOIN。
	 *
	 * login_count / last_login 直接对应 wnd_users 的列名，用表名限定即可；
	 * post_count 没有对应列，用按作者计数的子表达式排序，不需要别名。
	 *
	 * @return array{join: string, where: string, groupby: string} 附加的 SQL 片段
	 */
	#[\Override]
	protected function objectClauses(): array {
		$extra   = array( 'join' => '', 'where' => '', 'groupby' => '' );
		$orderby = (string) ( $this->args['orderby'] ?? '' );

		if ( $orderby === 'post_count' ) {
			$this->args['orderby'] = '( SELECT COUNT(*) FROM ' . $this->wpdb->posts . ' WHERE post_author = ' . $this->wpdb->users . '.ID )';

			return $extra;
		}

		if ( $orderby !== 'login_count' && $orderby !== 'last_login' ) {
			return $extra;
		}

		$statTable             = $this->wpdb->prefix . 'wnd_users';
		$this->args['orderby'] = $statTable . '.' . $orderby;
		$extra['join']         = 'LEFT JOIN ' . $statTable . ' ON ' . $statTable . '.user_id = ' . $this->wpdb->users . '.ID';

		return $extra;
	}
}
