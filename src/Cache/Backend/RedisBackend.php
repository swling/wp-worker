<?php
declare( strict_types=1 );

namespace App\Cache\Backend;

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\RedisConnection;
use Redis;
use RedisException;

/**
 * 基于 Redis 的持久化缓存后端。
 *
 * 连接由 RedisConnection 持有，与 QueryCache 共用一条；读写异常在此丢弃连接并
 * 转换成 CacheBackendException，各调用方按自身语义降级，不感知 Redis 类型。
 * 日志由调用方按场景记录，避免一次故障在后端与调用方各记一条。
 * 键名与值编码由各调用方负责，本类只存取原始字符串。
 */
final class RedisBackend implements CacheBackend {
	/**
	 * 读取一个原始值。
	 *
	 * @param string $name 完整缓存键。
	 * @return string|false 原始值；未命中为 false。
	 */
	public function get( string $name ): string|false {
		$redis = $this->connection();

		try {
			$payload = $redis->get( $name );
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}

		return is_string( $payload ) ? $payload : false;
	}

	/**
	 * 一次读取多个原始值。
	 *
	 * @param array<int, string> $names 完整缓存键列表。
	 * @return array<string, string|false> 完整缓存键 => 原始值或 false。
	 */
	public function getMultiple( array $names ): array {
		$redis = $this->connection();

		try {
			$values = $redis->mGet( $names );
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}

		if ( ! is_array( $values ) ) {
			$values = array();
		}

		$result = array();

		foreach ( $names as $index => $name ) {
			$payload         = $values[ $index ] ?? false;
			$result[ $name ] = is_string( $payload ) ? $payload : false;
		}

		return $result;
	}

	/**
	 * 写入一个原始值。
	 *
	 * @param string  $name      完整缓存键。
	 * @param string  $payload   编码后的值。
	 * @param int     $expire    过期秒数；0 表示永不过期。
	 * @param ?string $condition 写入条件：nx / xx / null。
	 * @return bool 是否写入成功。
	 */
	public function set( string $name, string $payload, int $expire, ?string $condition ): bool {
		$redis   = $this->connection();
		$options = array();

		if ( $condition !== null ) {
			$options[] = $condition;
		}

		if ( $expire > 0 ) {
			$options['ex'] = $expire;
		}

		try {
			if ( $options === array() ) {
				return (bool) $redis->set( $name, $payload );
			}

			return (bool) $redis->set( $name, $payload, $options );
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}
	}

	/**
	 * 用 pipeline 一次提交多个写入，避免逐条 SET 往返。
	 *
	 * @param array<string, string> $items  完整缓存键 => 编码后的值。
	 * @param int                   $expire 过期秒数；0 表示永不过期。
	 * @return bool 是否写入成功。
	 */
	public function setMultiple( array $items, int $expire ): bool {
		if ( $items === array() ) {
			return true;
		}

		$redis   = $this->connection();
		$options = $expire > 0 ? array( 'ex' => $expire ) : array();

		try {
			$pipeline = $redis->pipeline();
			if ( $pipeline === false ) {
				throw new CacheBackendException( 'Redis pipeline unavailable' );
			}

			foreach ( $items as $name => $payload ) {
				if ( $options === array() ) {
					$pipeline->set( $name, $payload );
				} else {
					$pipeline->set( $name, $payload, $options );
				}
			}

			$results = $pipeline->exec();
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}

		return is_array( $results ) && ! in_array( false, $results, true );
	}

	/**
	 * 删除一个缓存键。
	 *
	 * @param string $name 完整缓存键。
	 * @return bool 是否删除了已存在的键。
	 */
	public function delete( string $name ): bool {
		$redis = $this->connection();

		try {
			return $redis->del( $name ) > 0;
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}
	}

	/**
	 * 增减整数值。
	 *
	 * @param string $name      完整缓存键。
	 * @param int    $offset    增减量。
	 * @param bool   $decrement 是否递减。
	 * @return int|false 变化后的值；失败返回 false。
	 */
	public function change( string $name, int $offset, bool $decrement ): int|false {
		$redis = $this->connection();

		try {
			return $decrement ? $redis->decrBy( $name, $offset ) : $redis->incrBy( $name, $offset );
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}
	}

	/**
	 * 设置已有键的过期时间。
	 *
	 * @param string $name 完整缓存键。
	 * @param int    $ttl  过期秒数。
	 * @return bool 是否设置成功。
	 */
	public function expire( string $name, int $ttl ): bool {
		$redis = $this->connection();

		try {
			return (bool) $redis->expire( $name, $ttl );
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}
	}

	/**
	 * 按前缀 SCAN 并批量删除，避免 FLUSHDB 误伤同一库里的其它数据。
	 *
	 * @param string $prefix 键前缀。
	 * @return bool 是否完成删除。
	 */
	public function flushByPrefix( string $prefix ): bool {
		$redis    = $this->connection();
		$iterator = null;

		try {
			do {
				$keys = $redis->scan( $iterator, $prefix . '*', 100 );

				if ( $keys === false ) {
					return false;
				}

				if ( $keys !== array() ) {
					$redis->del( $keys );
				}
			} while ( $iterator !== 0 && $iterator !== false && $iterator !== null );

			return true;
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}
	}

	/**
	 * 探测 Redis 连接是否可用。
	 *
	 * @return bool 可用返回 true。
	 */
	public function ping(): bool {
		$redis = $this->connection();

		try {
			return (bool) $redis->ping();
		} catch ( RedisException $e ) {
			throw $this->failure( $e );
		}
	}

	/**
	 * 取得当前请求的共享连接；未启用或建连失败时视为后端不可用。
	 *
	 * @return Redis 可用连接。
	 */
	private function connection(): Redis {
		$redis = RedisConnection::get();

		if ( $redis === null ) {
			throw new CacheBackendException( 'Redis connection unavailable' );
		}

		return $redis;
	}

	/**
	 * 读写失败：丢弃当前连接并转换成后端异常，日志由调用方记录。
	 *
	 * @param RedisException $e 原始异常。
	 * @return CacheBackendException 供调用方降级的异常。
	 */
	private function failure( RedisException $e ): CacheBackendException {
		RedisConnection::drop();

		return new CacheBackendException( $e->getMessage(), 0, $e );
	}
}
