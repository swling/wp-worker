<?php
declare( strict_types=1 );

/**
 * 测试用 Redis pipeline 假实现，把批量写落到共享存储。
 */
class FakeRedisPipeline {
	/** @var array<int, bool> */
	private array $results = array();

	public function set( string $key, mixed $value, mixed $options = null ): static {
		Redis::guard( 'set' );
		Redis::$store[ $key ] = (string) $value;
		$this->results[]      = true;

		return $this;
	}

	/**
	 * @return array<int, bool>
	 */
	public function exec(): array {
		Redis::guard( 'exec' );

		return $this->results;
	}
}

/**
 * 测试用 Redis 假实现。
 * 数据放在静态属性里，多个假连接共享同一份存储，模拟同一个 Redis 实例。
 */
class Redis {
	public const OPT_READ_TIMEOUT = 1;

	/** @var array<string, string> */
	public static array $store = array();

	/** @var array<int, string> */
	public static array $calls = array();

	public static ?string $failMethod = null;

	public static bool $connectFail = false;

	public static function reset(): void {
		static::$store       = array();
		static::$calls       = array();
		static::$failMethod  = null;
		static::$connectFail = false;
	}

	public static function failWhen( string $method ): void {
		static::$failMethod = $method;
	}

	public static function guard( string $method ): void {
		static::$calls[] = $method;

		if ( static::$failMethod === $method ) {
			throw new RedisException( $method . ' 模拟失败' );
		}
	}

	public function connect( string $host, int $port, float $timeout = 0 ): bool {
		static::$calls[] = 'connect';
		return ! static::$connectFail;
	}

	public function setOption( int $option, mixed $value ): bool {
		static::$calls[] = 'setOption';
		return true;
	}

	public function auth( string $password ): bool {
		static::$calls[] = 'auth';
		return true;
	}

	public function select( int $database ): bool {
		static::$calls[] = 'select';
		return true;
	}

	public function close(): bool {
		static::$calls[] = 'close';
		return true;
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<int, string|false>
	 */
	public function mGet( array $keys ): array {
		static::guard( 'mGet' );

		$values = array();

		foreach ( $keys as $key ) {
			$values[] = static::$store[ $key ] ?? false;
		}

		return $values;
	}

	public function get( string $key ): string|false {
		static::guard( 'get' );
		return static::$store[ $key ] ?? false;
	}

	public function setex( string $key, int $ttl, string $value ): bool {
		static::guard( 'setex' );
		static::$store[ $key ] = $value;
		return true;
	}

	public function expire( string $key, int $ttl ): bool {
		static::guard( 'expire' );
		return array_key_exists( $key, static::$store );
	}

	public function ping(): bool {
		static::guard( 'ping' );
		return true;
	}

	public function set( string $key, mixed $value, mixed $options = null ): bool {
		static::guard( 'set' );
		static::$store[ $key ] = (string) $value;
		return true;
	}

	public function pipeline(): FakeRedisPipeline {
		static::$calls[] = 'pipeline';

		return new FakeRedisPipeline();
	}

	public function incr( string $key ): int {
		static::guard( 'incr' );

		$value                = (int) ( static::$store[ $key ] ?? 0 ) + 1;
		static::$store[ $key ] = (string) $value;

		return $value;
	}

	public function incrBy( string $key, int $value ): int {
		static::guard( 'incrBy' );

		$value                = (int) ( static::$store[ $key ] ?? 0 ) + $value;
		static::$store[ $key ] = (string) $value;

		return $value;
	}

	public function decrBy( string $key, int $value ): int {
		return static::incrBy( $key, -$value );
	}

	public function del( string|array $key ): int {
		static::guard( 'del' );

		$keys    = is_array( $key ) ? $key : array( $key );
		$deleted = 0;

		foreach ( $keys as $name ) {
			if ( array_key_exists( $name, static::$store ) ) {
				unset( static::$store[ $name ] );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * @param ?int $iterator
	 * @return array<int, string>|false
	 */
	public function scan( ?int &$iterator, string $pattern, int $count = 0 ): array|false {
		static::guard( 'scan' );
		$iterator = 0;

		$prefix  = rtrim( $pattern, '*' );
		$matched = array();
		foreach ( array_keys( static::$store ) as $key ) {
			if ( str_starts_with( $key, $prefix ) ) {
				$matched[] = $key;
			}
		}

		return $matched;
	}
}
