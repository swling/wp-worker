<?php
declare( strict_types=1 );

namespace App\Api\Endpoint\Social;

use App\Api\EndpointApi;
use App\Auth\Token;
use App\Http\Request;
use App\Auth\SocialLogin;

/**
 * 站外应用签发令牌节点基类，对应 wnd-frontend 的 Wnd_Issue_Token_Abstract。
 *
 * 用第三方 openID 在本站注册或登录，签发并返回本站令牌。
 *
 * 扩展方式沿用 Wnd_Issue_Token_Abstract：数据字段全部是基类声明的具名属性，
 * 子类覆盖 $provider、只实现 getOpenId() 并在其中填充拿到的资料。
 * 字段留空即"未提供"，不需要猜数组键名，也不必翻基类以外的代码。
 */
abstract class SocialTokenApi extends EndpointApi {
	/** @var array<int, string> */
	protected array $methods = array( 'POST' );

	protected string $contentType = 'json';

	// 登录入口同样面临伪造令牌的刷接口风险，阈值写在接口自身。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	// 第三方类型标识，子类覆盖为 google 等；对应 Wnd 的 $app_type。
	protected string $provider = '';

	// 第三方用户资料，子类按需填充；空值即未提供，基类按此组装登录参数。
	protected string $openId      = '';
	protected string $displayName = '';
	protected string $avatarUrl   = '';
	protected string $email       = '';

	// 当前请求，validate() 保存，供子类的 getOpenId() 读取凭据。
	protected Request $request;

	/**
	 * 验签并返回 openID，拿到的用户资料写入本类属性。
	 *
	 * @return string 第三方用户唯一标识
	 */
	abstract protected function getOpenId(): string;

	/**
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 本类不传数据给 execute()，字段已在属性中
	 */
	#[\Override]
	final protected function validate( Request $request ): array {
		$this->request = $request;

		return array();
	}

	/**
	 * 签发令牌并输出 JSON 正文，形态与账号登录一致。
	 *
	 * @param array<string, mixed> $input 未使用，数据来自基类属性
	 * @return string JSON 格式的响应正文
	 */
	#[\Override]
	final protected function execute( array $input ): string {
		$this->openId = $this->getOpenId();
		$userId       = SocialLogin::login(
			$this->provider,
			array(
				'open_id'      => $this->openId,
				'display_name' => $this->displayName,
				'avatar_url'   => $this->avatarUrl,
				'email'        => $this->email,
			)
		);

		return json_encode(
			array(
				'status' => 200,
				'data'   => array( 'token' => Token::signToken( $userId ) ),
				'msg'    => 'success',
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
	}
}
