<?php
declare( strict_types=1 );

namespace App\Api\Endpoint\Social;

use App\Auth\Social\Jwks;
use App\Auth\Social\Verifier;
use App\Http\HttpException;
use Exception;

/**
 * POST /api/endpoint/social/google
 *
 * 前端拿 Google ID Token 换取本站令牌；clientId 随请求传入并校验 aud。
 */
final class Google extends SocialTokenApi {
	protected string $provider = 'google';

	/**
	 * @return string 第三方用户唯一标识
	 */
	#[\Override]
	protected function getOpenId(): string {
		$idToken  = $this->request->getBody( 'idToken' );
		$clientId = $this->request->getBody( 'clientId' );

		if ( ! $idToken ) {
			throw HttpException::badRequest( 'invalid_social_input', 'idToken 参数缺失' );
		}
		if ( ! $clientId ) {
			throw HttpException::badRequest( 'invalid_social_input', 'clientId 参数缺失' );
		}

		$jwks     = new Jwks( 'https://www.googleapis.com/oauth2/v3/certs' );
		$verifier = new Verifier(
			$jwks,
			array( 'accounts.google.com', 'https://accounts.google.com' ),
			$clientId
		);

		try {
			$claims = $verifier->verify( $idToken );
		} catch ( Exception $e ) {
			throw HttpException::unauthorized( 'invalid_id_token', 'Google 令牌校验失败' );
		}

		$openId = (string) ( $claims['sub'] ?? '' );
		if ( $openId === '' ) {
			throw HttpException::unauthorized( 'invalid_id_token', 'Google 令牌缺少用户标识' );
		}

		$this->displayName = (string) ( $claims['name'] ?? '' );
		$this->avatarUrl   = (string) ( $claims['picture'] ?? '' );
		$this->email       = (string) ( $claims['email'] ?? '' );

		return $openId;
	}
}
