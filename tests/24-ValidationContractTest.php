<?php
declare( strict_types=1 );

use App\Http\HttpException;
use App\Http\Response;

/**
 * 捕获 JSON 响应正文，send() 的 header 调用在 CLI 下会告警，临时屏蔽。
 *
 * @return array<string, mixed> 解码后的响应信封
 */
function validationResponseBody( Response $response ): array {
	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = ob_get_clean();
	error_reporting( $level );

	$decoded = json_decode( (string) $body, true );

	return is_array( $decoded ) ? $decoded : array();
}

test( 'validationError 产出 422 与 validation_failed 并保留字段消息', function (): void {
	$e = HttpException::validationError(
		array( 'post_title' => 'Title is required', 'post_type' => 'Invalid post type' ),
		'Content validation failed'
	);

	assertSame( 422, $e->status );
	assertSame( 'validation_failed', $e->errorCode );
	assertSame( 'Content validation failed', $e->getMessage() );
	assertSame( array( 'post_title' => 'Title is required', 'post_type' => 'Invalid post type' ), $e->errors );
	assertSame( array(), $e->headers );
} );

test( 'validationError 缺省给出通用提示且字段错误可为空表', function (): void {
	$e = HttpException::validationError( array() );

	assertSame( 422, $e->status );
	assertSame( 'validation_failed', $e->errorCode );
	assertSame( 'Data validation failed', $e->getMessage() );
	assertSame( array(), $e->errors );
} );

test( 'validationError 经 toResponse 输出 error.errors 且 data 仍为 null', function (): void {
	$response = HttpException::validationError(
		array( 'post_title' => 'Title is required' ),
		'Content validation failed'
	)->toResponse();
	assertSame( 422, $response->getStatus() );

	$body = validationResponseBody( $response );

	assertSame( 422, $body['status'] );
	assertSame( null, $body['data'] );
	assertSame( 'Content validation failed', $body['msg'] );
	assertSame( 'validation_failed', $body['error']['code'] );
	assertSame( 'Content validation failed', $body['error']['message'] );
	assertSame( array( 'post_title' => 'Title is required' ), $body['error']['errors'] );
} );

test( 'error 响应不带字段错误时形状与既有约定一致', function (): void {
	$body = validationResponseBody( Response::error( 'not_found', 'Resource not found', 404 ) );

	assertSame( 404, $body['status'] );
	assertSame( null, $body['data'] );
	assertSame( array( 'code' => 'not_found', 'message' => 'Resource not found' ), $body['error'] );
	assertFalse( array_key_exists( 'errors', $body['error'] ) );
} );

test( 'toResponse 对无字段错误的异常不输出 errors 键', function (): void {
	$body = validationResponseBody( HttpException::notFound( 'post_not_found', 'Post not found' )->toResponse() );

	assertSame( 404, $body['status'] );
	assertSame( 'post_not_found', $body['error']['code'] );
	assertFalse( array_key_exists( 'errors', $body['error'] ) );
} );
