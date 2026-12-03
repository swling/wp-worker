<?php
declare( strict_types=1 );

namespace App\Api;

/**
 * 动作类 API 基类：写操作，POST。
 *
 * 与 wnd-frontend 的 action API 对应，具体写入逻辑由子类的 execute() 实现。
 */
abstract class ActionApi extends BaseApi {
	/** @var array<int, string> */
	protected array $methods = array( 'POST' );
}
