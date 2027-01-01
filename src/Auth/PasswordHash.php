<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Service\ServiceException;
use function __;

/**
 * 密码哈希与校验：统一首尾空白口径，预哈希后 bcrypt 防 72 字节截断。
 * 对齐 WordPress wp_hash_password / wp_check_password 的流程细节，
 * 独立项目只接受本格式，不兼容 phpass 或普通 bcrypt 存量哈希。
 */
final class PasswordHash {
	/** @var int 参与哈希的密码最大字节数，对齐 WordPress */
	public const MAX_PASSWORD_BYTES = 4096;

	/** @var string 预哈希格式前缀，验密时据此识别并拒绝其它哈希格式 */
	private const PREFIX = '$wp';

	/** @var string HMAC 域分隔密钥，与 WordPress 一致 */
	private const HMAC_KEY = 'wp-sha384';

	/**
	 * 归一化密码明文：写入、长度校验与验密共用同一首尾空白口径，避免入口之间 trim 不一致。
	 *
	 * @param string $password 表单或登录请求提交的明文密码，去首尾空白后参与所有密码运算
	 * @return string 供哈希、长度校验与二次确认比较使用的密码明文
	 */
	public static function normalizePassword( string $password ): string {
		return trim( $password );
	}

	/**
	 * 计算写入 users.user_pass 的哈希：SHA-384/HMAC 预哈希后 bcrypt，避免 72 字节静默截断。
	 *
	 * @param string $password 明文密码，内部归一化并限制字节数，防止超长输入写入不可登录的哈希
	 * @return string 供 users.user_pass 落库的带前缀哈希，超长抛 422
	 * @throws ServiceException 归一化后密码超过 4096 字节时抛出
	 */
	public static function hashPassword( string $password ): string {
		$password = static::normalizePassword( $password );
		if ( strlen( $password ) > static::MAX_PASSWORD_BYTES ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'password' => __( 'Password is too long', 'wkr' ) ) );
		}
		$derived = base64_encode( hash_hmac( 'sha384', $password, static::HMAC_KEY, true ) );

		return static::PREFIX . password_hash( $derived, PASSWORD_BCRYPT );
	}

	/**
	 * 校验明文密码与存储哈希：只接受本类生成的预哈希格式。
	 *
	 * @param string $password 登录或改密时提交的明文密码，按写入口径归一化后验密
	 * @param string $hash users.user_pass 中的存储哈希，空哈希或旧格式直接判不匹配
	 * @return bool 凭据匹配返回 true，供登录与改密放行；超长、空值或格式不匹配返回 false
	 */
	public static function verifyPassword( string $password, string $hash ): bool {
		$password = static::normalizePassword( $password );
		if ( strlen( $password ) > static::MAX_PASSWORD_BYTES || ! str_starts_with( $hash, static::PREFIX . '$' ) ) {
			return false;
		}
		$derived = base64_encode( hash_hmac( 'sha384', $password, static::HMAC_KEY, true ) );

		return password_verify( $derived, substr( $hash, strlen( static::PREFIX ) ) );
	}
}
