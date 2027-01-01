<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\Wpdb;
use InvalidArgumentException;

/**
 * users 表自身字段的查询条件。
 *
 * 参数名沿用 WP_User_Query 的写法，只处理 users 表列；不读取 user_pass 等敏感列。
 * build() 返回已转义的 SQL 片段，由 UsersQuery 统一拼进 WHERE。
 */
final class UsersFieldQuery {
	/** @var array<int, string> */
	private const STRING_COLUMNS = array( 'user_login', 'user_nicename', 'user_email', 'display_name' );

	/** @var array<int, string> */
	private const SEARCH_COLUMNS = array( 'user_login', 'user_email', 'display_name' );

	private readonly Wpdb $wpdb;

	/**
	 * @param Wpdb $wpdb 当前域名的 $wpdb 兼容实例，负责表名与值转义
	 */
	public function __construct( Wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * 根据 users 字段参数生成条件片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array<int, string> 已转义的条件片段；空数组表示没有字段条件
	 */
	public function build( array $args ): array {
		$where = array();

		if ( isset( $args['p'] ) ) {
			$where[] = $this->intCondition( 'ID', $args['p'] );
		}

		if ( isset( $args['include'] ) ) {
			$where[] = $this->inCondition( 'ID', $args['include'], '%d' );
		}

		if ( isset( $args['exclude'] ) ) {
			$excluded = $args['exclude'];

			if ( ! is_array( $excluded ) ) {
				throw new InvalidArgumentException( 'exclude 必须是数组' );
			}

			if ( $excluded !== array() ) {
				$where[] = 'NOT ( ' . $this->inCondition( 'ID', $excluded, '%d' ) . ' )';
			}
		}

		foreach ( static::STRING_COLUMNS as $column ) {
			if ( isset( $args[ $column ] ) ) {
				$where[] = $this->stringCondition( $column, $args[ $column ] );
			}
		}

		if ( isset( $args['user_status'] ) ) {
			$where[] = $this->intCondition( 'user_status', $args['user_status'] );
		}

		$search = $args['s'] ?? '';

		if ( $search !== '' ) {
			$where[] = $this->searchCondition( (string) $search );
		}

		return $where;
	}

	/**
	 * 整数列条件：标量按等值比较，数组按 IN 比较。
	 *
	 * @param string $column users 表列名
	 * @param mixed  $value  整数或整数数组
	 * @return string 已转义的条件片段
	 */
	private function intCondition( string $column, mixed $value ): string {
		if ( is_array( $value ) ) {
			return $this->inCondition( $column, $value, '%d' );
		}

		if ( ! is_numeric( $value ) ) {
			throw new InvalidArgumentException( "{$column} 必须是整数或整数数组" );
		}

		$sql = $this->wpdb->users . '.' . $column . ' = %d';

		return $this->wpdb->prepare( $sql, (int) $value ) ?? '';
	}

	/**
	 * 字符串列条件：标量按等值比较，数组按 IN 比较。
	 *
	 * @param string $column users 表列名
	 * @param mixed  $value  字符串或字符串数组
	 * @return string 已转义的条件片段
	 */
	private function stringCondition( string $column, mixed $value ): string {
		if ( is_array( $value ) ) {
			return $this->inCondition( $column, $value, '%s' );
		}

		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( "{$column} 必须是字符串或字符串数组" );
		}

		$sql = $this->wpdb->users . '.' . $column . ' = %s';

		return $this->wpdb->prepare( $sql, $value ) ?? '';
	}

	/**
	 * IN 条件；空数组按 WP_User_Query 语义返回恒假条件。
	 *
	 * @param string            $column      users 表列名
	 * @param array<int, mixed> $values      候选值
	 * @param string            $placeholder %d 或 %s
	 * @return string 已转义的条件片段
	 */
	private function inCondition( string $column, array $values, string $placeholder ): string {
		if ( $values === array() ) {
			return '1 = 0';
		}

		$normalized = array_values( $values );

		foreach ( $normalized as $value ) {
			if ( ! is_scalar( $value ) ) {
				throw new InvalidArgumentException( "{$column} 的候选值必须是标量" );
			}
		}

		if ( $placeholder === '%d' ) {
			$normalized = array_map( 'intval', $normalized );
		}

		$holders = implode( ', ', array_fill( 0, count( $normalized ), $placeholder ) );
		$sql     = $this->wpdb->users . '.' . $column . ' IN (' . $holders . ')';

		return $this->wpdb->prepare( $sql, $normalized ) ?? '';
	}

	/**
	 * 登录名、邮箱、显示名模糊匹配，先转义 LIKE 通配符再交给 prepare。
	 *
	 * @param string $text 搜索词
	 * @return string 已转义的条件片段
	 */
	private function searchCondition( string $text ): string {
		$table = $this->wpdb->users;
		$like  = '%' . $this->wpdb->esc_like( $text ) . '%';
		$parts = array();

		foreach ( static::SEARCH_COLUMNS as $column ) {
			$parts[] = $table . '.' . $column . ' LIKE %s ESCAPE %s';
		}

		// ESCAPE 字符也走占位符，由 PDO 按驱动转义：MySQL 得 '\\'，SQLite 得 '\'。
		$sql    = '( ' . implode( ' OR ', $parts ) . ' )';
		$values = array();

		foreach ( static::SEARCH_COLUMNS as $column ) {
			$values[] = $like;
			$values[] = '\\';
		}

		return $this->wpdb->prepare( $sql, $values ) ?? '';
	}
}
