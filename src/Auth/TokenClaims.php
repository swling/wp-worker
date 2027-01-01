<?php
declare( strict_types=1 );

namespace App\Auth;

/**
 * 已验签令牌的解析结果，以具名属性代替载荷数组，避免调用方索引令牌字段。
 */
final class TokenClaims {
	public readonly int    $userId;
	public readonly int    $expiry;
	public readonly string $version;

	/**
	 * @param int    $userId  令牌所属用户 ID，供鉴权定位用户
	 * @param int    $expiry  过期时间戳，供续签判断剩余有效期
	 * @param string $version 会话代际，供密码变更后判定旧令牌是否失效
	 */
	public function __construct( int $userId, int $expiry, string $version ) {
		$this->userId  = $userId;
		$this->expiry  = $expiry;
		$this->version = $version;
	}

	/**
	 * 判断令牌代际是否与给定值一致。
	 * @param string $version 对比的目标代际，由调用方从用户身份存储读取
	 * @return bool 一致返回 true
	 */
	public function matchesVersion( string $version ): bool {
		return $this->version === $version;
	}
}
