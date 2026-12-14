<?php
/**
 * default 主题公共页脚，所有前端页面共用。
 *
 * 耗时、SQL 明细与 $view 变量只在 debug 下取：REQUEST_TIME_FLOAT 由 PHP 在请求开始写入，
 * 查询日志由 $GLOBALS['wpdb'] 的连接记录，变量来自渲染器传入的同一个 $view。框架不参与展示。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array<string, mixed>}
 * } $view
 */
$debug        = \App\Config::fromFile()->debug;
$duration     = round( ( microtime( true ) - ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) ) * 1000, 3 );
$memoryMb     = round( memory_get_usage() / 1048576, 2 );
$phpFileCount = count( get_included_files() );
$queries      = $debug && isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb']->medoo()->loggedQueries() : array();
$format       = static function ( mixed $value ): string {
	if ( $value === null ) {
		return 'null';
	}
	if ( is_bool( $value ) ) {
		return $value ? 'true' : 'false';
	}
	if ( is_scalar( $value ) ) {
		return (string) $value;
	}

	return print_r( $value, true );
};
?>
</div>
</section>
</main>
<footer class="footer">
<div class="content has-text-centered">
<p><?= htmlspecialchars( $view['theme'], ENT_QUOTES, 'UTF-8' ) ?> · <?= __( 'Common footer', 'default' ) ?></p>
<p><?= __( 'Time: ', 'default' ) ?><?= sprintf( '%.3f', $duration ) ?> ms</p>
<p><?= __( 'Memory: ', 'default' ) ?><?= sprintf( '%.2f', $memoryMb ) ?> M · <?= __( 'PHP files: ', 'default' ) ?><?= $phpFileCount ?></p>
</div>
<?php if ( $debug ) : ?>
<style>
.wkr-sql { width: 100%; border-collapse: collapse; table-layout: fixed; }
.wkr-sql th, .wkr-sql td { padding: 4px 8px; border-bottom: 1px solid #ddd; text-align: left; vertical-align: top; }
.wkr-sql th:first-child, .wkr-sql td:first-child { width: 3em; text-align: center; color: #999; }
.wkr-sql th:last-child, .wkr-sql td:last-child { width: 7em; background: #f7f7f7; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.wkr-sql code { word-break: break-all; }
.wkr-view th:nth-child(2), .wkr-view td:nth-child(2) { width: 10em; }
.wkr-view th:last-child, .wkr-view td:last-child { width: auto; background: transparent; text-align: left; white-space: normal; }
.wkr-view td code { white-space: pre-wrap; }
</style>
<details>
<summary><?= str_replace( '{n}', (string) count( $queries ), _n( 'SQL {n} query', 'SQL {n} queries', count( $queries ), 'default' ) ) ?></summary>
<table class="wkr-sql">
<thead>
<tr><th>#</th><th><?= __( 'Query', 'default' ) ?></th><th><?= __( 'Time', 'default' ) ?></th></tr>
</thead>
<tbody>
<?php foreach ( $queries as $index => $query ) : ?>
	<tr>
		<td><?= $index + 1 ?></td>
		<td><code><?= htmlspecialchars( $query['sql'], ENT_QUOTES, 'UTF-8' ) ?></code></td>
		<td><?= sprintf( '%.3f', $query['duration'] ) ?> ms</td>
	</tr>
<?php endforeach; ?>
</tbody>
</table>
</details>
<details>
<summary><?= str_replace( '{n}', (string) count( $view ), __( 'View variables: {n} items', 'default' ) ) ?></summary>
<table class="wkr-sql wkr-view">
<thead>
<tr><th>#</th><th><?= __( 'Variable', 'default' ) ?></th><th><?= __( 'Value', 'default' ) ?></th></tr>
</thead>
<tbody>
<?php $index = 0; foreach ( $view as $key => $value ) : ?>
	<tr>
		<td><?= ++$index ?></td>
		<td><code><?= htmlspecialchars( (string) $key, ENT_QUOTES, 'UTF-8' ) ?></code></td>
		<td><code><?= htmlspecialchars( $format( $value ), ENT_QUOTES, 'UTF-8' ) ?></code></td>
	</tr>
<?php endforeach; ?>
</tbody>
</table>
</details>
<?php endif; ?>
</footer>
</body>
</html>
