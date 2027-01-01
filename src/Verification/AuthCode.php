<?php
declare( strict_types=1 );

namespace App\Verification;

use App\Auth\DeviceBinding;
use App\DB\Table\WndAuths;
use App\Service\ServiceException;
use App\Verification\AuthCodePolicy;
use App\Verification\EmailAuthCode;
use App\Verification\PhoneAuthCode;
use function __;

/**
 * 验证码事务基类：对齐插件 Wnd_Auth_Code。
 *
 * 一个请求级实例收口「发送 / 校验消费 / 绑定用户」全部规则与记录生命周期；
 * 投递由子类覆写 sendCode()（EmailAuthCode 调 MailGetway、PhoneAuthCode 调 SmsGetway），
 * 基类零 Getway 依赖。四种场景与绑定关系校验对齐 Wnd_Auth_Code::check_type()：
 * - register：匿名，设备未注册；
 * - reset_password：设备已注册，验码以库中绑定设备为权威；已登录时须归属当前账户；
 * - bind：已登录，提交未注册的新设备，跳过归属核对；
 * - verify：已登录，设备须归属当前账户。
 * 发送顺序对齐 Wnd_Auth_Code::send()：先落库占位再投递，投递失败恢复原记录。
 * 逐条 setter 设置上下文、不写链式，见 docs/06 第 1 条例外。
 */
abstract class AuthCode {
	/** @var array<int, string> 允许的验证场景 */
	private const SCENARIOS = array( 'register', 'reset_password', 'bind', 'verify' );

	/** @var string 设备通道，email 或 phone */
	private string $channel;

	/** @var string 归一化后的设备地址 */
	private string $device;

	/** @var string 验证场景 */
	private string $scenario = '';

	/** @var string 用户提交的验证码 */
	private string $code = '';

	/** @var int 已登录用户 ID，0 表示匿名 */
	private int $currentUserId = 0;

	/** @var bool 本次验证码是否已通过校验，未通过禁止绑定用户 */
	private bool $verified = false;

	/** @var ?array<string, mixed> 找回密码场景已定位的目标用户行，供验码阶段复用 */
	private ?array $resetTargetUser = null;

	/**
	 * 按设备通道构造对应子类，对齐插件 Wnd_Auth_Code::get_instance()。
	 * @param string $channel email 或 phone
	 * @param string $device  邮箱地址或手机号
	 * @return AuthCode 邮件或手机验证码实例
	 */
	public static function getInstance( string $channel, string $device ): AuthCode {
		$device = AuthCodePolicy::normalizeDevice( $channel, $device );
		if ( $channel === AuthCodePolicy::EMAIL ) {
			return new EmailAuthCode( $channel, $device );
		}

		return new PhoneAuthCode( $channel, $device );
	}

	/**
	 * 由已归一化的通道与设备构造实例。
	 * @param string $channel email 或 phone
	 * @param string $device  归一化后的设备地址
	 */
	public function __construct( string $channel, string $device ) {
		$this->channel = $channel;
		$this->device  = $device;
	}

	/**
	 * 设置验证场景。
	 * @param string $scenario register / reset_password / bind / verify
	 * @return void
	 */
	public function setScenario( string $scenario ): void {
		$this->scenario = $scenario;
	}

	/**
	 * 设置待校验验证码。
	 * @param string $code 用户提交的验证码
	 * @return void
	 */
	public function setCode( string $code ): void {
		$this->code = $code;
	}

	/**
	 * 设置当前登录用户 ID，用于发码与验码时核对绑定关系。
	 * @param int $userId 已登录用户 ID
	 * @return void
	 */
	public function setCurrentUserId( int $userId ): void {
		$this->currentUserId = $userId;
	}

	/**
	 * 读取当前验证场景，供子类按场景选取短信模板。
	 * @return string 验证场景
	 */
	protected function getScenario(): string {
		return $this->scenario;
	}

	/**
	 * 读取归一化后的设备地址，供子类投递与调用方写库。
	 * @return string 归一化后的邮箱或手机号
	 */
	public function getDevice(): string {
		return $this->device;
	}

	/**
	 * 读取当前设备通道。
	 * @return string email 或 phone
	 */
	protected function getChannel(): string {
		return $this->channel;
	}

	/**
	 * 按准入、绑定、频率与复用窗口生成验证码，先落库占位再经子类投递，失败恢复原记录。
	 * @return void 任一环节失败抛 ServiceException
	 */
	public function send(): void {
		$this->checkScenario();
		AuthCodePolicy::checkChannelAllowed( $this->scenario, $this->channel );
		$this->checkScenarioIdentity();

		$previous = $this->loadCodeRecord();
		$code     = $this->resolveCode( $previous, time() );
		$this->saveCode( $code, $previous );

		try {
			$this->sendCode( $code );
		} catch ( ServiceException $e ) {
			$this->restoreCode( $previous, $code );
			throw $e;
		}
	}

	/**
	 * 校验验证码并消费：找回密码以库中绑定设备为权威验码身份，注册校验设备未绑定。
	 * @return void 校验失败抛 ServiceException
	 */
	public function verify(): void {
		$this->checkScenario();
		AuthCodePolicy::checkChannelAllowed( $this->scenario, $this->channel );
		if ( $this->code === '' ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'auth_code' => __( 'Verification code is required', 'wkr' ) ) );
		}
		$this->checkScenarioIdentity();

		$device = $this->resolveVerificationDevice();
		$record = $this->loadActiveCodeRecord( $device );
		if ( ! hash_equals( (string) $record['credential'], $this->code ) ) {
			throw new ServiceException( 'auth_code_invalid', __( 'Verification code is incorrect', 'wkr' ) );
		}
		$this->clearCode( $device, (string) $record['credential'] );
		$this->verified = true;
	}

	/**
	 * 将已验证的设备绑定到指定用户，对齐插件 Wnd_Auth_Code::bind_user()。
	 * 注册建号后把验证记录归属到新用户；更换绑定设备走 DeviceBinding::bind()。
	 * @param int $userId 新用户 ID
	 * @return void 未通过 verify() 或写入失败抛 ServiceException
	 */
	public function bindUser( int $userId ): void {
		if ( $this->scenario !== 'register' ) {
			throw new ServiceException( 'auth_code_invalid', __( 'Verification code is not for registration', 'wkr' ) );
		}
		if ( ! $this->verified ) {
			throw new ServiceException( 'auth_code_invalid', __( 'Verification code is not verified', 'wkr' ) );
		}
		( new WndAuths() )->update(
			array( 'user_id' => $userId ),
			array(
				'type'       => $this->channel,
				'identifier' => $this->device,
			)
		);
	}

	/**
	 * 投递验证码到当前设备，由邮件 / 手机子类实现。
	 * @param string $code 本次验证码
	 * @return void 未配置或投递失败抛 ServiceException
	 */
	abstract protected function sendCode( string $code ): void;

	/**
	 * 校验场景枚举是否受支持。
	 * @return void 不支持抛 422
	 */
	private function checkScenario(): void {
		if ( ! in_array( $this->scenario, self::SCENARIOS, true ) ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'type' => __( 'Unsupported verification scenario', 'wkr' ) ) );
		}
	}

	/**
	 * 按场景校验设备与账号的绑定关系，对齐插件 Wnd_Auth_Code::check_type()；
	 * 仅 bind 场景跳过当前账户归属核对。
	 * @return void 不合法抛 ServiceException
	 */
	private function checkScenarioIdentity(): void {
		if ( $this->scenario === 'register' ) {
			$this->checkRegisterIdentity();
			return;
		}
		if ( $this->scenario === 'bind' ) {
			$this->checkBindIdentity();
			return;
		}
		if ( $this->scenario === 'verify' ) {
			$this->checkCurrentUserDevice();
			return;
		}

		$this->checkResetPasswordIdentity();
	}

	/**
	 * 注册场景只允许匿名，且设备不得已注册。
	 * @return void 不合法抛 ServiceException
	 */
	private function checkRegisterIdentity(): void {
		if ( $this->currentUserId > 0 ) {
			throw new ServiceException( 'already_logged_in', __( 'Already logged in', 'wkr' ), 403 );
		}
		$this->checkUnboundDevice();
	}

	/**
	 * 绑定场景要求登录，且新设备不得已被注册。
	 * 对齐插件 Wnd_Auth_Code::check_type()：bind 跳过当前账户归属核对。
	 * @return void 不合法抛 ServiceException
	 */
	private function checkBindIdentity(): void {
		$this->requireLogin();
		$this->checkUnboundDevice();
	}

	/**
	 * 找回密码场景要求设备已绑定有效用户；已登录时还须归属当前账户。
	 * @return void 不合法抛 ServiceException
	 */
	private function checkResetPasswordIdentity(): void {
		$this->findResetPasswordUser();
		if ( $this->currentUserId > 0 ) {
			$this->checkCurrentUserDevice();
		}
	}

	/**
	 * 定位找回密码的目标用户并缓存，避免发码准入与权威设备核对重复查库。
	 * @return array<string, mixed> 目标用户行
	 */
	private function findResetPasswordUser(): array {
		if ( $this->resetTargetUser !== null ) {
			return $this->resetTargetUser;
		}
		$user = DeviceBinding::findUserByDevice( $this->channel, $this->device );
		if ( $user === null ) {
			throw new ServiceException( 'user_not_found', __( 'Account not found', 'wkr' ) );
		}
		$this->resetTargetUser = $user;

		return $user;
	}

	/**
	 * 校验设备未被任何账号绑定。
	 * @return void 已绑定抛 ServiceException
	 */
	private function checkUnboundDevice(): void {
		$this->rejectBoundDevice( DeviceBinding::findUserByDevice( $this->channel, $this->device ) );
	}

	/**
	 * 确定验码所依据的权威设备：找回密码取库中该账号绑定值，其余取归一化请求设备。
	 * 对齐插件 Wnd_Reset_Password 的权威身份口径，杜绝跨账号改密。
	 * @return string 权威验码设备地址
	 */
	private function resolveVerificationDevice(): string {
		if ( $this->scenario !== 'reset_password' ) {
			return $this->device;
		}

		$user      = $this->findResetPasswordUser();
		$authority = DeviceBinding::getBoundDevice( (int) $user['ID'], $this->channel );
		if ( $authority !== $this->device ) {
			throw new ServiceException( 'account_not_bound', __( 'Account is not bound to this device', 'wkr' ) );
		}

		return $authority;
	}

	/**
	 * 拒绝已注册设备用于注册或绑定新设备。
	 * 邮箱占用与 UserService::validateEmail() 保持同一 422、字段错误与文案口径，避免同一错误码在两条路径返回不同状态。
	 * @param ?array<string, mixed> $user 设备已绑定用户行
	 * @return void 已绑定抛 422 ServiceException
	 */
	private function rejectBoundDevice( ?array $user ): void {
		if ( $user === null ) {
			return;
		}
		$isEmail   = $this->channel === AuthCodePolicy::EMAIL;
		$errorCode = $isEmail ? 'user_email_exists' : 'phone_registered';
		$message   = $isEmail ? __( 'User email already exists', 'wkr' ) : __( 'Device is already registered', 'wkr' );
		$field     = $isEmail ? 'user_email' : 'phone';
		throw new ServiceException( $errorCode, $message, 422, array( $field => $message ) );
	}

	/**
	 * 要求当前请求处于登录态。
	 * @return void 匿名抛 401
	 */
	private function requireLogin(): void {
		if ( $this->currentUserId <= 0 ) {
			throw new ServiceException( 'unauthorized', __( 'Login required', 'wkr' ), 401 );
		}
	}

	/**
	 * 核对设备与当前账户的绑定关系，对齐 Wnd_Auth_Code::check_type() 的归属核查。
	 * @return void 设备未绑定或不属于当前账户时抛 ServiceException
	 */
	private function checkCurrentUserDevice(): void {
		$this->requireLogin();
		$bound = DeviceBinding::getBoundDevice( $this->currentUserId, $this->channel );
		if ( $bound !== $this->device ) {
			throw new ServiceException( 'device_not_bound', __( 'Device does not match current account', 'wkr' ) );
		}
	}

	/**
	 * 读取当前设备的历史验证码记录。
	 * @return ?array<string, mixed> 记录数组，未命中返回 null
	 */
	private function loadCodeRecord(): ?array {
		return ( new WndAuths() )->find( array( 'type' => $this->channel, 'identifier' => $this->device ) );
	}

	/**
	 * 读取指定权威设备未过期且未消费的验证码记录。
	 * @param string $device 权威验码设备
	 * @return array<string, mixed> 验证码记录
	 */
	private function loadActiveCodeRecord( string $device ): array {
		$record = ( new WndAuths() )->find( array( 'type' => $this->channel, 'identifier' => $device ) );
		if ( ! is_array( $record ) || (string) ( $record['credential'] ?? '' ) === '' ) {
			throw new ServiceException( 'auth_code_missing', __( 'Request a verification code first', 'wkr' ) );
		}
		if ( time() - (int) ( $record['time'] ?? 0 ) > AuthCodePolicy::getCodeValidTime( $this->channel ) ) {
			throw new ServiceException( 'auth_code_expired', __( 'Verification code has expired', 'wkr' ) );
		}

		return $record;
	}

	/**
	 * 按发送间隔与复用窗口确定本次验证码。
	 * @param ?array<string, mixed> $record   历史验证码记录
	 * @param int                   $sendTime 本次发送时间戳
	 * @return string 本次使用的验证码
	 */
	private function resolveCode( ?array $record, int $sendTime ): string {
		if ( $record === null ) {
			return $this->generateCode();
		}

		$elapsed = $sendTime - (int) ( $record['time'] ?? 0 );
		if ( $elapsed < AuthCodePolicy::getVerificationInterval() ) {
			throw new ServiceException( 'too_frequent', __( 'Please wait before requesting another code', 'wkr' ) );
		}
		$existingCode = (string) ( $record['credential'] ?? '' );
		if ( $elapsed < AuthCodePolicy::getReuseTime() && $existingCode !== '' ) {
			return $existingCode;
		}

		return $this->generateCode();
	}

	/**
	 * 投递前写入或更新验证码记录，落库失败则不投递。
	 * @param string                $code   本次投递的验证码
	 * @param ?array<string, mixed> $record 投递前的历史记录，null 表示首次发码
	 * @return void 写库失败抛 ServiceException
	 */
	private function saveCode( string $code, ?array $record ): void {
		$user     = DeviceBinding::findUserByDevice( $this->channel, $this->device );
		$userId   = $user === null ? 0 : (int) $user['ID'];
		$authData = array(
			'user_id'    => $userId,
			'identifier' => $this->device,
			'type'       => $this->channel,
			'credential' => $code,
			'time'       => time(),
		);
		$auths    = new WndAuths();
		if ( is_array( $record ) ) {
			$auths->update( $authData, array( 'ID' => (int) $record['ID'] ) );
			return;
		}

		if ( $auths->insert( $authData ) <= 0 ) {
			throw new ServiceException( 'db_write_failed', __( 'Failed to save verification code', 'wkr' ) );
		}
	}

	/**
	 * 投递失败时恢复投递前的验证码记录，失败不留有效新码、复用旧码不失效。
	 * @param ?array<string, mixed> $previous 投递前的历史记录，null 表示首次发码
	 * @param string                $code     本次未投递成功的验证码
	 * @return void
	 */
	private function restoreCode( ?array $previous, string $code ): void {
		$auths = new WndAuths();
		if ( $previous === null ) {
			$auths->delete(
				array(
					'type'       => $this->channel,
					'identifier' => $this->device,
					'credential' => $code,
				)
			);
			return;
		}

		$auths->update(
			array(
				'user_id'    => (int) $previous['user_id'],
				'credential' => (string) $previous['credential'],
				'time'       => (int) $previous['time'],
			),
			array( 'ID' => (int) $previous['ID'] )
		);
	}

	/**
	 * 校验通过后以验证码为条件原子消费，避免并发请求重复使用同一验证码。
	 * @param string $device 权威验码设备
	 * @param string $code   已匹配的验证码
	 * @return void 消费失败抛 ServiceException
	 */
	private function clearCode( string $device, string $code ): void {
		$affected = ( new WndAuths() )->update(
			array( 'credential' => '' ),
			array(
				'type'       => $this->channel,
				'identifier' => $device,
				'credential' => $code,
			)
		);
		if ( $affected <= 0 ) {
			throw new ServiceException( 'auth_code_invalid', __( 'Verification code is incorrect', 'wkr' ) );
		}
	}

	/**
	 * 生成 6 位数字验证码，与插件 wnd_random_code(6) 同形状。
	 * @return string 6 位数字验证码
	 */
	private function generateCode(): string {
		return str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
	}
}
