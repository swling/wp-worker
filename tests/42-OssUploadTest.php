<?php
declare( strict_types=1 );

use App\Cloud\Storage\ObjectStorageFactory;
use App\Config;
use App\DB\Database;
use App\DB\Table\PostMeta;
use App\DB\Table\WndAttachments;
use App\DB\Table\UserMeta;
use App\Getway\OssGetway;
use App\SiteOptions;
use App\Service\AttachmentService;
use App\Service\OssService;

/**
 * 附件体系：门面与存储驱动解耦、OSS 签名、统一上传动作与表单回填。
 */

/**
 * @param array<string, mixed> $overrides 覆盖 option 'wnd' 中的 OSS 键
 * @return Database 已建附件表并写入 OSS 配置的测试连接
 */
function ossFixture( array $overrides = array() ): Database {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 42, 'post_author' => 7, 'post_type' => 'post', 'post_status' => 'auto-draft', 'post_title' => 'Auto-draft' ) )
	);
	$medoo = $database->connection();
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, file_path TEXT, attachment_id INTEGER, mime_type TEXT, meta_key TEXT, created_at INTEGER, status INTEGER )' );

	$values = array_merge(
		array(
			'enable_oss'          => 1,
			'oss_sp'              => 'Aliyun',
			'oss_endpoint'        => 'https://test-bucket.oss-cn-shanghai.aliyuncs.com',
			'oss_base_url'        => 'https://cdn.example.com/site',
			'oss_dir'             => 'site',
			'aliyun_secretid'     => 'ak-test',
			'aliyun_secretkey'    => 'sk-test',
			'oss_endpoint_private' => 'https://private-bucket.oss-cn-shanghai.aliyuncs.com',
			'oss_direct_bucket'   => 'direct-bucket',
		),
		$overrides
	);
	$medoo->insert( 'options', array( 'option_name' => 'wnd', 'option_value' => serialize( $values ), 'autoload' => 'yes' ) );
	resetCacheState();
	SiteOptions::reset();

	// 测试直调 Router，不经过 Application::handle()，需手动装配驱动钩子；只装配一次。
	// 回调内新建实例按当前 option 判断，实例不跨用例共享配置。
	static $driverRegistered = false;
	if ( ! $driverRegistered ) {
		OssService::registerHooks();
		$driverRegistered = true;
	}

	return $database;
}

/**
 * @return array<string, mixed> 插件后台同形的 OSS 选项数组
 */
function ossOptionValues(): array {
	return array(
		'enable_oss'        => 1,
		'oss_sp'            => 'Qcloud',
		'oss_endpoint'      => 'https://direct-bucket.cos.ap-shanghai.myqcloud.com',
		'oss_base_url'      => 'https://cdn.example.com/qcloud',
		'oss_dir'           => 'site',
		'oss_direct_bucket' => 'direct-bucket, other-bucket',
		'tencent_secretid'  => 'qcloud-ak',
		'tencent_secretkey' => 'qcloud-sk',
	);
}

/**
 * 摘掉驱动的删除回调，换上 spy；返回还原闭包，用例结束前必须调用，避免污染后续用例。
 *
 * @param array<int, array<string, mixed>> $deleted spy 收集删除请求
 * @return Closure 还原函数
 */
function spyAttachmentDelete( array &$deleted ): Closure {
	remove_action( 'wkr_before_attachment_delete', array( OssService::class, 'deleteFile' ) );
	$spy = static function ( array $where ) use ( &$deleted ): void {
		// Row 删除钩子只传 where，spy 按 ID 查回完整行，保持断言口径。
		$attachment = ( new WndAttachments() )->get( (int) ( $where['ID'] ?? 0 ) );
		if ( $attachment !== null ) {
			$deleted[] = $attachment;
		}
	};
	add_action( 'wkr_before_attachment_delete', $spy, 10, 1 );

	return static function () use ( $spy ): void {
		remove_action( 'wkr_before_attachment_delete', $spy );
		add_action( 'wkr_before_attachment_delete', array( OssService::class, 'deleteFile' ), 10, 1 );
	};
}

test( 'OSS 对齐插件分为纯网关工厂、业务处理与动作编排三层，签名不设钩子', function (): void {
	$root             = dirname( __DIR__ );
	$service          = (string) file_get_contents( $root . '/src/Service/OssService.php' );
	$getway           = (string) file_get_contents( $root . '/src/Getway/OssGetway.php' );
	$signDirect       = (string) file_get_contents( $root . '/src/Api/Action/Oss/SignDirect.php' );
	$deleteFiles      = (string) file_get_contents( $root . '/src/Api/Action/Oss/DeleteFiles.php' );
	$objectStorage    = (string) file_get_contents( $root . '/src/Cloud/Storage/ObjectStorage.php' );
	$app              = (string) file_get_contents( $root . '/src/Application.php' );
	$attachmentFacade = (string) file_get_contents( $root . '/src/Service/AttachmentService.php' );

	// 对齐插件：只有 URL 重写与删除两条扩展点；签名是 OSS 特有动作，由动作层直接调网关。
	assertTrue( str_contains( $service, "add_filter( 'wkr_attachment_url', array( static::class, 'rewriteUrl' ), 10, 2 )" ) );
	assertTrue( str_contains( $service, "add_action( 'wkr_before_attachment_delete', array( static::class, 'deleteFile'" ) );
	assertFalse( str_contains( $service, 'wkr_attachment_sign' ) );
	assertFalse( str_contains( $getway, 'add_filter(' ) );
	assertFalse( str_contains( $getway, 'add_action(' ) );
	// URL 钩子只传 url + attachment 两参；门面已查好记录，不再多传一个不用的 attachmentId。
	assertTrue( str_contains( $attachmentFacade, "apply_filters( 'wkr_attachment_url', \$url, \$attachment )" ) );
	assertFalse( str_contains( $attachmentFacade, "apply_filters( 'wkr_attachment_url', \$url, \$attachmentId" ) );
	assertFalse( str_contains( $service, 'unset( $attachmentId )' ) );
	// URL 薄壳纯转发整条 attachment；删除钩子只给 where，薄壳按 ID 查回完整行再转业务方法。
	assertTrue( str_contains( $service, '->resolveUrl( $url, $attachment )' ) );
	assertTrue( str_contains( $service, '->deleteObject( $attachment )' ) );
	assertTrue( str_contains( $service, "( new WndAttachments() )->get( (int) ( \$where['ID'] ?? 0 ) )" ) );
	assertFalse( str_contains( $service, 'isPrivateAttachment' ) );
	assertFalse( str_contains( $service, 'new static()' ) );
	// 门面复用 Row 删除钩子，不自造 wkr_before_delete_attachment。
	assertFalse( str_contains( $attachmentFacade, 'wkr_before_delete_attachment' ) );
	// 私有判断下沉到业务方法，各自从附件记录取 meta_key。
	assertSame( 2, substr_count( $service, "(string) \$attachment['meta_key'] === 'file'" ) );
	assertTrue( str_contains( $service, 'public function resolveUrl( string $url, array $attachment ): string' ) );
	assertTrue( str_contains( $service, 'public function deleteObject( array $attachment ): void' ) );

	// 网关对齐 Wnd_Object_Storage：只做配置衔接与厂商实例创建，不含业务编排、响应字段与协议请求。
	assertTrue( str_contains( $getway, 'use App\\SiteOptions;' ) );
	assertTrue( str_contains( $getway, 'private readonly bool $ossEnabled' ) );
	assertTrue( str_contains( $getway, 'public function __construct()' ) );
	assertSame( 1, substr_count( $getway, 'SiteOptions::isOssEnabled()' ) );
	foreach ( array( 'createStorage', 'createDirectStorage', 'isEnabled', 'hasPrivateEndpoint' ) as $method ) {
		assertTrue( str_contains( $getway, 'public function ' . $method . '(' ) );
	}
	foreach ( array( 'signTicket', 'signDirectPut', 'signDirectDelete', 'deleteDirectFiles', 'buildPublicUrl', 'isDirectEndpoint', 'getDirectBuckets', 'HttpClient', 'simplexml_load_string', 'use App\\Service\\', 'WndAttachments', 'getInstance', 'refresh(', 'requestCount', 'use App\\Application' ) as $forbidden ) {
		assertFalse( str_contains( $getway, $forbidden ) );
	}

	// 业务处理对齐 Wnd_OSS_Handler：构造读 SiteOptions 到只读属性，持有网关，只管附件业务与白名单。
	assertTrue( str_contains( $service, 'use App\\Getway\\OssGetway;' ) );
	assertTrue( str_contains( $service, 'use App\\SiteOptions;' ) );
	assertTrue( str_contains( $service, 'private readonly OssGetway $getway' ) );
	assertFalse( str_contains( $service, 'ObjectStorageFactory' ) );
	assertFalse( str_contains( $service, 'HttpClient' ) );
	assertTrue( str_contains( $service, '$storage->deleteFile()' ) );
	assertFalse( str_contains( $service, '$fields[' ) );
	assertTrue( str_contains( $service, 'signTicket( string $relativePath, string $mimeType, string $md5, bool $isPrivate' ) );
	assertTrue( str_contains( $service, 'public function isDirectEndpoint( string $endpoint ): bool' ) );
	assertFalse( str_contains( $service, 'public static function signTicket' ) );
	assertTrue( str_contains( $service, 'public static function rewriteUrl' ) );
	assertTrue( str_contains( $service, 'public static function deleteFile' ) );
	assertSame( 1, substr_count( $service, '$this->signPut(' ) );

	// 临时直传签名与批量删对齐插件三个 Action：准入调 OssService，签名/多删直接调 OssGetway。
	foreach ( array( $signDirect, $deleteFiles ) as $action ) {
		assertTrue( str_contains( $action, 'new OssService()' ) );
		assertTrue( str_contains( $action, 'new OssGetway()' ) );
		assertTrue( str_contains( $action, '->createDirectStorage(' ) );
		assertFalse( str_contains( $action, 'HttpClient' ) );
	}
	assertTrue( str_contains( $signDirect, 'private int $signedUrlExpires = 1800' ) );
	assertTrue( str_contains( $signDirect, '$storage->buildSignedUrl( $this->signedUrlExpires' ) );
	assertSame( 2, substr_count( $signDirect, '$storage->buildSignedUrl( $this->signedUrlExpires' ) );
	assertTrue( str_contains( $deleteFiles, '$storage->deleteBatch( $this->objectKeys )' ) );
	foreach ( array( '<Quiet>false</Quiet>', "'delete' => ''", 'simplexml_load_string', 'count( $xml->Deleted )' ) as $protocol ) {
		assertTrue( str_contains( $objectStorage, $protocol ) );
		assertFalse( str_contains( $deleteFiles, $protocol ) );
	}
	assertTrue( str_contains( $objectStorage, 'public function deleteFile( int $timeout = 30 ): array' ) );
	assertTrue( str_contains( $objectStorage, 'public function deleteBatch( array $files, int $timeout = 30 ): int' ) );
	assertFalse( is_file( $root . '/src/Cloud/Storage/OssAttachmentDriver.php' ) );
	assertFalse( str_contains( $app, 'OssService' ) );
	assertFalse( str_contains( $app, 'OssGetway' ) );
} );

test( '上传动作用带类型属性解析字段，不在方法间传递无结构数组', function (): void {
	$root   = dirname( __DIR__ );
	$upload = (string) file_get_contents( $root . '/src/Api/Action/Attachment/SignUpload.php' );
	$direct = (string) file_get_contents( $root . '/src/Api/Action/Oss/SignDirect.php' );

	// 请求字段解析成带类型属性，动作内部不再 array_merge 拼字段、不再读 $input['xxx']。
	// parseData() 写属性返回 void，execute() 无参读属性，不再返回空数组占位。
	foreach ( array( $upload, $direct ) as $source ) {
		assertTrue( str_contains( $source, 'private string $extension' ) );
		assertTrue( str_contains( $source, 'protected function parseData( Request $request ): void' ) );
		assertTrue( str_contains( $source, 'protected function execute(): array' ) );
		assertFalse( str_contains( $source, 'array_merge(' ) );
		assertFalse( str_contains( $source, '$input[\'' ) );
		assertFalse( str_contains( $source, 'return array();' ) );
	}

	assertFalse( is_file( $root . '/src/Api/Action/SignActionTrait.php' ) );
} );

test( '附件门面用具名参数创建记录，不接无结构 fields 数组', function (): void {
	$root    = dirname( __DIR__ );
	$service = (string) file_get_contents( $root . '/src/Service/AttachmentService.php' );
	$action  = (string) file_get_contents( $root . '/src/Api/Action/Attachment/SignUpload.php' );

	assertTrue( str_contains( $service, 'public function createAttachment( string $filePath, string $mimeType, string $metaKey, int $postParent, int $userId ): int' ) );
	assertFalse( str_contains( $service, 'array $fields' ) );
	assertTrue( str_contains( $action, 'createAttachment( $filePath, $this->mimeType, $this->metaKey, $this->postParent, $this->currentUser->id )' ) );
} );

test( '公共层按统一票据直传：读 method/upload_url/headers，前端不感知 OSS', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertTrue( str_contains( $js, 'async function wkr_upload_attachment' ) );
	assertTrue( str_contains( $js, "wkr_action( 'attachment/sign-upload'" ) );
	assertTrue( str_contains( $js, 'ticket.upload_url' ) );
	assertTrue( str_contains( $js, "method: 'PUT'" ) );
	assertTrue( str_contains( $js, "credentials: 'omit'" ) );
	assertFalse( str_contains( $js, 'wkr_upload_to_oss' ) );
	// 本次只接 OSS：上传函数体内不保留无出处的 POST/FormData 本地存储分支。
	$uploadFn = substr( $js, strpos( $js, 'async function wkr_upload_attachment' ), 1200 );
	assertFalse( str_contains( $uploadFn, 'FormData' ) );
	assertFalse( str_contains( $uploadFn, 'ticket.fields' ) );
	assertFalse( str_contains( $uploadFn, 'ticket.method' ) );
} );

test( '上传失败时清理已建附件记录，避免留下孤立附件', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertTrue( str_contains( $js, "if ( ! response.ok ) {" ) );
	assertTrue( str_contains( $js, "wkr_action( 'attachment/delete', { file_id: ticket.id } )" ) );
	assertTrue( str_contains( $js, 'cleanupError' ) );
	assertTrue( str_contains( $js, "throw new Error( 'Attachment upload failed (' + response.status + ')' )" ) );
} );

test( '公共层先算 md5 再请求签名，摘要随签名请求透传给后端', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertTrue( str_contains( $js, 'async function wkr_md5_file' ) );
	assertTrue( str_contains( $js, "typeof SparkMD5 === 'undefined'" ) );
	assertTrue( str_contains( $js, '/assets/lib/spark-md5.min.js' ) );
	assertTrue( str_contains( $js, 'new SparkMD5.ArrayBuffer()' ) );
	assertTrue( str_contains( $js, 'const chunkSize = 2097152' ) );
	assertTrue( str_contains( $js, 'const md5 = await wkr_md5_file( file );' ) );
	assertTrue( str_contains( $js, 'md5: md5,' ) );
	assertTrue( str_contains( $js, 'function wkr_load_script( src )' ) );
	assertTrue( str_contains( $js, 'function wkr_load_style( href )' ) );
} );

test( 'md5 与裁剪库已本地化，不依赖外网 CDN', function (): void {
	$root = dirname( __DIR__ );

	assertTrue( is_file( $root . '/assets/lib/spark-md5.min.js' ) );
	assertTrue( is_file( $root . '/assets/lib/cropper/cropper.min.js' ) );
	assertTrue( is_file( $root . '/assets/lib/cropper/cropper.min.css' ) );
} );

test( 'SiteOptions 按对象存储 option 键归一化并按服务商选择密钥', function (): void {
	SiteOptions::assign( ossOptionValues() );

	assertTrue( SiteOptions::isOssEnabled() );
	assertSame( 'Qcloud', SiteOptions::getOssProvider() );
	assertSame( 'https://direct-bucket.cos.ap-shanghai.myqcloud.com', SiteOptions::getOssEndpoint() );
	assertSame( 'https://cdn.example.com/qcloud', SiteOptions::getOssBaseUrl() );
	assertSame( 'site', SiteOptions::getOssDirectory() );
	assertSame( array( 'direct-bucket', 'other-bucket' ), SiteOptions::getDirectUploadBuckets() );
	assertSame( 'qcloud-ak', SiteOptions::getSecretIdFor( 'Qcloud' ) );
	assertSame( 'qcloud-sk', SiteOptions::getSecretKeyFor( 'Qcloud' ) );
	SiteOptions::reset();
} );

test( '对象存储工厂拒绝未知服务商与空密钥', function (): void {
	assertThrows( InvalidArgumentException::class, static fn () => ObjectStorageFactory::create( 'Unknown', 'https://x.oss-cn-shanghai.aliyuncs.com', 'ak', 'sk' ) );
	assertThrows( InvalidArgumentException::class, static fn () => ObjectStorageFactory::create( 'Aliyun', 'https://x.oss-cn-shanghai.aliyuncs.com', '', 'sk' ) );
} );

test( '阿里云 V4 签名产出完整授权头并把十六进制 md5 转 base64', function (): void {
	$storage = ObjectStorageFactory::create( 'Aliyun', 'https://test-bucket.oss-cn-shanghai.aliyuncs.com', 'ak-test', 'sk-test' );
	$storage->setObjectPath( 'site/2026/12/19/oss-1.png' );
	$headers = $storage->generateHeaders( 'PUT', array( 'Content-Type' => 'image/png', 'Content-MD5' => str_repeat( '0', 32 ) ) );

	assertSame( 'test-bucket.oss-cn-shanghai.aliyuncs.com', $headers['host'] );
	assertSame( 'image/png', $headers['content-type'] );
	assertSame( base64_encode( str_repeat( "\0", 16 ) ), $headers['content-md5'] );
	assertSame( 'UNSIGNED-PAYLOAD', $headers['x-oss-content-sha256'] );
	assertSame( 1, preg_match( '#^OSS4-HMAC-SHA256 Credential=ak-test/\d{8}/cn-shanghai/oss/aliyun_v4_request,AdditionalHeaders=host,Signature=[0-9a-f]{64}$#', $headers['authorization'] ) );
	assertSame( 'https://test-bucket.oss-cn-shanghai.aliyuncs.com/site/2026/12/19/oss-1.png', $storage->getFileUri() );
} );

test( '腾讯云签名包含 q-sign 字段与 40 位签名', function (): void {
	$storage = ObjectStorageFactory::create( 'Qcloud', 'https://test-bucket.cos.ap-shanghai.myqcloud.com', 'qcloud-ak', 'qcloud-sk' );
	$storage->setObjectPath( 'site/file.zip' );
	$headers = $storage->generateHeaders( 'PUT', array( 'Content-Type' => 'application/zip' ) );
	$auth = $headers['authorization'];

	assertTrue( str_contains( $auth, 'q-sign-algorithm=sha1' ) );
	assertTrue( str_contains( $auth, 'q-ak=qcloud-ak' ) );
	assertTrue( str_contains( $auth, 'q-header-list=content-type' ) );
	assertSame( 1, preg_match( '/q-signature=([0-9a-f]{40})/', $auth ) );
} );

test( '腾讯云签名链接带查询参数时用 & 拼接 sign，只有一个问号', function (): void {
	$storage = ObjectStorageFactory::create( 'Qcloud', 'https://direct-bucket.cos.ap-shanghai.myqcloud.com', 'qcloud-ak', 'qcloud-sk' );
	$storage->setObjectPath( 'site/a.png' );
	$url = $storage->buildSignedUrl( 1800, array( 'x-oss-process' => 'image/resize,w_100' ) );

	assertSame( 1, preg_match( '#^https://direct-bucket\.cos\.ap-shanghai\.myqcloud\.com/site/a\.png\?x-oss-process=image/resize,w_100&sign=#', $url ) );
	assertSame( 1, substr_count( $url, '?' ) );
} );

test( '私有节点签名链接带有效期与签名参数', function (): void {
	$storage = ObjectStorageFactory::create( 'Aliyun', 'https://private-bucket.oss-cn-shanghai.aliyuncs.com', 'ak-test', 'sk-test' );
	$storage->setObjectPath( 'site/file.pdf' );
	$url = $storage->buildSignedUrl( 600 );

	assertTrue( str_contains( $url, 'x-oss-expires=600' ) );
	assertTrue( str_contains( $url, 'x-oss-signature=' ) );
	assertTrue( str_contains( $url, 'x-oss-signature-version=OSS4-HMAC-SHA256' ) );
} );

test( 'sign-ticket 只签票据不写记录，method/url/headers 供前端直接消费', function (): void {
	ossFixture( ossOptionValues() );
	$ticket = ( new OssService() )->signTicket( '2026/12/19/wkr-7.png', 'image/png', '', false );

	assertSame( 'PUT', $ticket['method'] );
	assertTrue( str_starts_with( $ticket['upload_url'], 'https://direct-bucket.cos.ap-shanghai.myqcloud.com/site/' ) );
	assertTrue( str_starts_with( $ticket['url'], 'https://cdn.example.com/qcloud/' ) );
	assertSame( '', $ticket['signed_url'] );
	assertTrue( isset( $ticket['headers']['authorization'] ) );
} );

test( 'attachment/sign-upload 签发票据、登记附件并把附件 ID 写入文章 meta', function (): void {
	$database = ossFixture();
	$body     = postAction(
		$database,
		'/api/action/attachment/sign-upload',
		7,
		array( 'extension' => 'png', 'mime_type' => 'image/png', 'post_parent' => 42, 'meta_key' => '_thumbnail_id' )
	);

	assertSame( 200, $body['status'] );
	$data = $body['data'];
	assertTrue( $data['id'] > 0 );
	assertSame( 'PUT', $data['method'] );
	assertTrue( str_starts_with( $data['upload_url'], 'https://test-bucket.oss-cn-shanghai.aliyuncs.com/site/' ) );
	assertTrue( str_starts_with( $data['url'], 'https://cdn.example.com/site/' ) );
	assertSame( '', $data['signed_url'] );
	assertTrue( isset( $data['headers']['authorization'] ) );
	assertSame( $data['id'], (int) ( new PostMeta() )->getWndMeta( 42, '_thumbnail_id' ) );
	assertSame( 'image/png', $database->connection()->get( 'wnd_attachments', 'mime_type', array( 'ID' => $data['id'] ) ) );
} );

test( '无存储驱动时签名动作返回 400，不写附件记录', function (): void {
	$database = ossFixture( array( 'enable_oss' => 0 ) );
	$body     = postAction(
		$database,
		'/api/action/attachment/sign-upload',
		7,
		array( 'extension' => 'png', 'mime_type' => 'image/png', 'post_parent' => 42, 'meta_key' => '_thumbnail_id' )
	);

	assertSame( 400, $body['status'] );
	assertSame( 0, count( $database->connection()->select( 'wnd_attachments', 'ID' ) ) );
} );

test( '重复上传同一 meta 会清掉旧附件记录并触发删除钩子', function (): void {
	$database = ossFixture();
	$deleted  = array();
	$restore  = spyAttachmentDelete( $deleted );
	$fields   = array( 'extension' => 'png', 'mime_type' => 'image/png', 'post_parent' => 42, 'meta_key' => 'file' );

	try {
		$first  = postAction( $database, '/api/action/attachment/sign-upload', 7, $fields );
		$second = postAction( $database, '/api/action/attachment/sign-upload', 7, $fields );
	} finally {
		$restore();
	}

	assertSame( 200, $first['status'] );
	assertSame( 200, $second['status'] );
	assertTrue( $first['data']['id'] !== $second['data']['id'] );
	assertSame( $second['data']['id'], (int) ( new PostMeta() )->getWndMeta( 42, 'file' ) );

	// 旧附件在替换 meta 前经门面触发一次删除钩子，闭包拿到完整旧附件行。
	assertSame( 1, count( $deleted ) );
	assertSame( $first['data']['id'], (int) $deleted[0]['ID'] );
	assertSame( 'file', $deleted[0]['meta_key'] );
	assertSame( 1, count( $database->connection()->select( 'wnd_attachments', 'ID' ) ) );
} );

test( '删除钩子回调失败不影响新附件写入', function (): void {
	$database = ossFixture();
	$fields   = array( 'extension' => 'png', 'mime_type' => 'image/png', 'post_parent' => 42, 'meta_key' => '_thumbnail_id' );
	postAction( $database, '/api/action/attachment/sign-upload', 7, $fields );

	remove_action( 'wkr_before_attachment_delete', array( OssService::class, 'deleteFile' ) );
	$failing = static function (): void {
		throw new RuntimeException( 'delete failed' );
	};
	add_action( 'wkr_before_attachment_delete', $failing, 10, 1 );

	try {
		$result = postAction( $database, '/api/action/attachment/sign-upload', 7, $fields );
	} finally {
		remove_action( 'wkr_before_attachment_delete', $failing );
		add_action( 'wkr_before_attachment_delete', array( OssService::class, 'deleteFile' ), 10, 1 );
	}

	assertSame( 200, $result['status'] );
	assertSame( 1, count( $database->connection()->select( 'wnd_attachments', 'ID' ) ) );
	assertSame( $result['data']['id'], (int) ( new PostMeta() )->getWndMeta( 42, '_thumbnail_id' ) );
} );

test( 'attachment/sign-upload 匿名 401、缺扩展名 422、私有节点返回签名链接', function (): void {
	$database = ossFixture();
	$fields   = array( 'extension' => 'png', 'mime_type' => 'image/png', 'post_parent' => 42, 'meta_key' => 'file' );
	$anonymous = postAction( $database, '/api/action/attachment/sign-upload', null, $fields );
	assertSame( 401, $anonymous['status'] );

	$invalid = postAction( $database, '/api/action/attachment/sign-upload', 7, array( 'mime_type' => 'image/png', 'meta_key' => 'file' ) );
	assertSame( 422, $invalid['status'] );

	$private = postAction( $database, '/api/action/attachment/sign-upload', 7, array_merge( $fields, array( 'is_private' => true ) ) );
	assertSame( 200, $private['status'] );
	assertTrue( str_starts_with( $private['data']['upload_url'], 'https://private-bucket.oss-cn-shanghai.aliyuncs.com/' ) );
	assertTrue( str_contains( $private['data']['signed_url'], 'x-oss-signature=' ) );
} );

test( '临时节点白名单校验在 action 层，Service 只提供准入判断', function (): void {
	$database = ossFixture( ossOptionValues() );
	$provider = 'Qcloud';
	$endpoint = 'https://direct-bucket.cos.ap-shanghai.myqcloud.com';

	$allowed = postAction( $database, '/api/action/oss/sign-direct', null, array(
		'method'    => 'PUT',
		'provider'  => $provider,
		'endpoint'  => $endpoint,
		'extension' => 'png',
		'mime_type' => 'image/png',
	) );
	assertSame( 200, $allowed['status'] );
	assertTrue( str_starts_with( $allowed['data']['put_url'], 'https://direct-bucket.cos.ap-shanghai.myqcloud.com/' ) );
	assertTrue( str_contains( $allowed['data']['signed_url'], 'sign=' ) );
	assertTrue( isset( $allowed['data']['headers']['authorization'] ) );

	// 白名单判断发生在 action：非白名单节点在 checkAccess() 阶段返回 400。
	$denied = postAction( $database, '/api/action/oss/sign-direct', null, array(
		'method'    => 'PUT',
		'provider'  => $provider,
		'endpoint'  => 'https://other-site.cos.ap-shanghai.myqcloud.com',
		'extension' => 'png',
		'mime_type' => 'image/png',
	) );
	assertSame( 400, $denied['status'] );

	$service = (string) file_get_contents( dirname( __DIR__ ) . '/src/Service/OssService.php' );
	assertTrue( str_contains( $service, 'public function isDirectEndpoint( string $endpoint ): bool' ) );
	assertTrue( str_contains( $service, '$this->directUploadBuckets' ) );
	assertFalse( str_contains( $service, 'function checkAccess' ) );

	$signDirect  = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Action/Oss/SignDirect.php' );
	$deleteFiles = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Action/Oss/DeleteFiles.php' );
	foreach ( array( $signDirect, $deleteFiles ) as $action ) {
		// 准入判断在 checkAccess()，从请求读取而非用 validate() 里尚未解析的属性。
		assertTrue( str_contains( $action, 'protected function checkAccess( Request $request ): void' ) );
		assertTrue( str_contains( $action, "( new OssService() )->isDirectEndpoint( \$endpoint )" ) );
		assertTrue( str_contains( $action, "getBody( 'endpoint', '' )" ) );
	}
} );

test( '临时节点签名的 query 只接受标量，非标量返回 422 而不是 500', function (): void {
	$database = ossFixture();
	$body     = postAction(
		$database,
		'/api/action/oss/sign-direct',
		null,
		array(
			'method'    => 'PUT',
			'provider'  => 'Aliyun',
			'endpoint'  => 'https://direct-bucket.oss-cn-shanghai.aliyuncs.com',
			'extension' => 'png',
			'mime_type' => 'image/png',
			'query'     => array( 'x-oss-process' => array( 'resize' => 'w_100' ) ),
		)
	);

	assertSame( 422, $body['status'] );
} );

test( '未开启 OSS 时临时节点签名直接拒绝', function (): void {
	ossFixture( array( 'enable_oss' => 0 ) );
	assertThrows(
		InvalidArgumentException::class,
		static fn () => ( new OssGetway() )->createDirectStorage( 'Qcloud', 'https://direct-bucket.cos.ap-shanghai.myqcloud.com' )
	);
} );

test( '附件路径只到日期，临时节点路径在 action 层带小时生成', function (): void {
	$attachmentPath = AttachmentService::generateFilePath( 'png', 7 );
	assertSame( 1, preg_match( '#^\d{4}/\d{2}/\d{2}/wkr-[^/]+_7\.png$#', $attachmentPath ) );

	$database = ossFixture();
	$body     = postAction(
		$database,
		'/api/action/oss/sign-direct',
		null,
		array(
			'method'    => 'PUT',
			'provider'  => 'Aliyun',
			'endpoint'  => 'https://direct-bucket.oss-cn-shanghai.aliyuncs.com',
			'extension' => 'png',
			'mime_type' => 'image/png',
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( 1, preg_match( '#^\d{4}/\d{2}/\d{2}/\d{2}/oss-[^/]+_0\.png$#', $body['data']['object_path'] ) );
} );

test( 'post/edit 经 URL 钩子回填附件 URL：公开拼 base_url，私有签临时链接', function (): void {
	$database = ossFixture( array( 'oss_endpoint_private' => 'https://private-bucket.oss-cn-shanghai.aliyuncs.com' ) );
	$attachments = new AttachmentService();
	$attachments->createAttachment( '2026/12/19/a.png', 'image/png', '_thumbnail_id', 42, 0 );
	$privateId = $attachments->createAttachment( '2026/12/19/b.pdf', 'application/pdf', 'file', 42, 0 );

	$data = queryAction( $database, '/api/query/post/edit', 7, array( 'id' => 42 ) );
	assertSame( 200, $data['status'] );
	assertSame( $privateId, (int) $data['data']['file_id'] );
	assertTrue( str_contains( $data['data']['thumbnail'], 'https://cdn.example.com/site/' ) );
	assertTrue( str_contains( $data['data']['file_url'], 'x-oss-signature=' ) );
} );

test( '附件归属写进 wnd_meta 子键，不再是独立 postmeta 行', function (): void {
	ossFixture();
	$attachments = new AttachmentService();
	$thumbnailId = $attachments->createAttachment( '2026/12/19/cover.png', 'image/png', '_thumbnail_id', 42, 0 );

	assertSame( $thumbnailId, (int) ( new PostMeta() )->getWndMeta( 42, '_thumbnail_id' ) );
	assertSame( null, ( new PostMeta() )->getValue( 42, '_thumbnail_id' ) );

	// 替换同键附件时旧值从 wnd_meta 子键读出，清理走的也是 wnd_meta。
	$newId = $attachments->createAttachment( '2026/12/19/cover2.png', 'image/png', '_thumbnail_id', 42, 0 );
	assertSame( $newId, (int) ( new PostMeta() )->getWndMeta( 42, '_thumbnail_id' ) );
} );

test( '门面 url 无驱动时返回相对路径，完全不感知 OSS', function (): void {
	ossFixture( array( 'enable_oss' => 0 ) );
	$id = ( new AttachmentService() )->createAttachment( '2026/12/19/wkr-7.png', 'image/png', 'avatar', 0, 7 );

	assertSame( '/2026/12/19/wkr-7.png', ( new AttachmentService() )->getAttachmentUrl( $id ) );
} );

test( 'attachment/delete 删除附件记录、清归属 meta 并触发远端删除钩子', function (): void {
	$database = ossFixture();
	$deleted  = array();
	$restore  = spyAttachmentDelete( $deleted );

	try {
		$upload = postAction(
			$database,
			'/api/action/attachment/sign-upload',
			7,
			array( 'extension' => 'pdf', 'mime_type' => 'application/pdf', 'post_parent' => 42, 'meta_key' => 'file' )
		);
		$id = (int) $upload['data']['id'];
		assertSame( $id, (int) ( new PostMeta() )->getWndMeta( 42, 'file' ) );

		$result = postAction( $database, '/api/action/attachment/delete', 7, array( 'file_id' => $id ) );
	} finally {
		$restore();
	}

	assertSame( 200, $result['status'] );
	assertSame( $id, (int) $result['data']['ID'] );
	assertSame( 0, count( $database->connection()->select( 'wnd_attachments', 'ID', array( 'ID' => $id ) ) ) );
	assertSame( null, ( new PostMeta() )->getWndMeta( 42, 'file' ) );
	assertSame( 1, count( $deleted ) );
	assertSame( $id, (int) $deleted[0]['ID'] );
} );

test( 'attachment/delete 权限：匿名 401、他人附件 403、管理者（编辑/管理员）可删、缺 ID 422', function (): void {
	$database = ossFixture();
	$medoo    = $database->connection();
	$medoo->insert( 'wnd_attachments', array(
		'post_id'   => 42,
		'user_id'   => 7,
		'file_path' => '2026/12/19/wkr-1.pdf',
		'mime_type' => 'application/pdf',
		'meta_key'  => 'file',
	) );
	$fileId = (int) $medoo->id();
	$medoo->insert( 'wnd_attachments', array(
		'post_id'   => 42,
		'user_id'   => 7,
		'file_path' => '2026/12/19/wkr-2.pdf',
		'mime_type' => 'application/pdf',
		'meta_key'  => 'file',
	) );
	$editorFileId = (int) $medoo->id();
	foreach ( array( 8, 9, 10 ) as $userId ) {
		$medoo->insert( 'users', array( 'ID' => $userId ) );
	}
	$medoo->insert( 'usermeta', array( 'user_id' => 8, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'author' => true ) ) ) );
	$medoo->insert( 'usermeta', array( 'user_id' => 9, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'administrator' => true ) ) ) );
	$medoo->insert( 'usermeta', array( 'user_id' => 10, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'editor' => true ) ) ) );

	$anonymous = postAction( $database, '/api/action/attachment/delete', null, array( 'file_id' => $fileId ) );
	assertSame( 401, $anonymous['status'] );

	$missing = postAction( $database, '/api/action/attachment/delete', 7, array() );
	assertSame( 422, $missing['status'] );

	$deleted = array();
	$restore = spyAttachmentDelete( $deleted );
	try {
		$denied = postAction( $database, '/api/action/attachment/delete', 8, array( 'file_id' => $fileId ) );
		assertSame( 403, $denied['status'] );

		$admin = postAction( $database, '/api/action/attachment/delete', 9, array( 'file_id' => $fileId ) );
		$editor = postAction( $database, '/api/action/attachment/delete', 10, array( 'file_id' => $editorFileId ) );
	} finally {
		$restore();
	}

	assertSame( 200, $admin['status'] );
	assertSame( 200, $editor['status'] );
	assertSame( 0, count( $medoo->select( 'wnd_attachments', 'ID', array( 'ID' => $fileId ) ) ) );
	assertSame( 0, count( $medoo->select( 'wnd_attachments', 'ID', array( 'ID' => $editorFileId ) ) ) );
} );

test( 'user 归属附件的删除会清 user meta，正文图片无 meta 时不误删', function (): void {
	$database = ossFixture();
	$medoo    = $database->connection();
	$medoo->insert( 'usermeta', array( 'user_id' => 7, 'meta_key' => 'avatar', 'meta_value' => '11' ) );
	$medoo->insert( 'wnd_attachments', array(
		'post_id'   => 0,
		'user_id'   => 7,
		'file_path' => '2026/12/19/wkr-2.png',
		'mime_type' => 'image/png',
		'meta_key'  => 'avatar',
	) );
	$avatarId = (int) $medoo->id();

	$deleted = array();
	$restore = spyAttachmentDelete( $deleted );
	try {
		$result = postAction( $database, '/api/action/attachment/delete', 7, array( 'file_id' => $avatarId ) );
	} finally {
		$restore();
	}

	assertSame( 200, $result['status'] );
	assertSame( null, ( new UserMeta() )->getWndMeta( 7, 'avatar' ) );

	// 正文图片：post_parent>0 且 meta_key 为空，删除时不应触碰任何 meta。
	$medoo->insert( 'wnd_attachments', array(
		'post_id'   => 42,
		'user_id'   => 7,
		'file_path' => '2026/12/19/wkr-3.png',
		'mime_type' => 'image/png',
		'meta_key'  => '',
	) );
	$imageId = (int) $medoo->id();
	$result  = postAction( $database, '/api/action/attachment/delete', 7, array( 'file_id' => $imageId ) );
	assertSame( 200, $result['status'] );
	assertSame( 0, count( $medoo->select( 'wnd_attachments', 'ID', array( 'ID' => $imageId ) ) ) );
} );

test( 'oss/delete-files 校验：files 必须是非空数组、URL 合法、节点须在白名单', function (): void {
	$database = ossFixture();
	$endpoint = 'https://direct-bucket.oss-cn-shanghai.aliyuncs.com';

	$empty = postAction( $database, '/api/action/oss/delete-files', null, array( 'provider' => 'Aliyun', 'endpoint' => $endpoint, 'files' => array() ) );
	assertSame( 422, $empty['status'] );

	$notArray = postAction( $database, '/api/action/oss/delete-files', null, array( 'provider' => 'Aliyun', 'endpoint' => $endpoint, 'files' => 'a.png' ) );
	assertSame( 422, $notArray['status'] );

	$traversal = postAction( $database, '/api/action/oss/delete-files', null, array( 'provider' => 'Aliyun', 'endpoint' => $endpoint, 'files' => array( $endpoint . '/../secret.png' ) ) );
	assertSame( 422, $traversal['status'] );

	$nonDirect = postAction( $database, '/api/action/oss/delete-files', null, array( 'provider' => 'Aliyun', 'endpoint' => 'https://evil.oss-cn-shanghai.aliyuncs.com', 'files' => array( $endpoint . '/a.png' ) ) );
	assertSame( 400, $nonDirect['status'] );
} );

test( '批量删除协议下沉到 ObjectStorage，Action 只做参数解析与结果返回', function (): void {
	$root    = dirname( __DIR__ );
	$action  = (string) file_get_contents( $root . '/src/Api/Action/Oss/DeleteFiles.php' );
	$storage = (string) file_get_contents( $root . '/src/Cloud/Storage/ObjectStorage.php' );

	assertTrue( str_contains( $action, "files' => 'files must be a non-empty array'" ) );
	assertTrue( str_contains( $action, '->createDirectStorage(' ) );
	assertTrue( str_contains( $action, 'return $storage->deleteBatch( $this->objectKeys );' ) );
	assertTrue( str_contains( $storage, 'public function deleteBatch( array $files, int $timeout = 30 ): int' ) );
	assertTrue( str_contains( $storage, '<Quiet>false</Quiet>' ) );
	assertTrue( str_contains( $storage, "'delete' => ''" ) );
	assertTrue( str_contains( $storage, 'simplexml_load_string' ) );
	assertTrue( str_contains( $storage, 'count( $xml->Deleted )' ) );
} );

test( '防孤立：post_parent 与 user_id 同时为空时拒绝创建附件', function (): void {
	$attachments = new AttachmentService();

	assertThrows(
		InvalidArgumentException::class,
		static fn () => $attachments->createAttachment( 'a.png', 'image/png', 'avatar', 0, 0 )
	);
} );

test( '正文内图片：归属文章且 meta_key 为空时允许上传，不写 meta', function (): void {
	$database = ossFixture();
	$body     = postAction(
		$database,
		'/api/action/attachment/sign-upload',
		7,
		array( 'extension' => 'png', 'mime_type' => 'image/png', 'post_parent' => 42 )
	);

	assertSame( 200, $body['status'] );
	$id = $body['data']['id'];
	assertSame( 42, (int) $database->connection()->get( 'wnd_attachments', 'post_id', array( 'ID' => $id ) ) );
	assertSame( '', (string) $database->connection()->get( 'wnd_attachments', 'meta_key', array( 'ID' => $id ) ) );
	assertSame( array(), $database->connection()->select( 'postmeta', 'meta_id', array( 'post_id' => 42 ) ) );
} );

test( '防孤立：归属用户但 meta_key 为空时拒绝，action 返回 400', function (): void {
	$database = ossFixture();
	$body     = postAction(
		$database,
		'/api/action/attachment/sign-upload',
		7,
		array( 'extension' => 'png', 'mime_type' => 'image/png' )
	);

	assertSame( 400, $body['status'] );
	assertSame( 0, count( $database->connection()->select( 'wnd_attachments', 'ID' ) ) );
} );

test( '缺 post_parent 时归属用户：写 user meta，附件记录带 user_id 且 post_id 为零', function (): void {
	$database = ossFixture();
	$body     = postAction(
		$database,
		'/api/action/attachment/sign-upload',
		7,
		array( 'extension' => 'png', 'mime_type' => 'image/png', 'meta_key' => 'avatar' )
	);

	assertSame( 200, $body['status'] );
	$id = $body['data']['id'];
	assertSame( $id, (int) ( new UserMeta() )->getWndMeta( 7, 'avatar' ) );
	assertSame( 7, (int) $database->connection()->get( 'wnd_attachments', 'user_id', array( 'ID' => $id ) ) );
	assertSame( 0, (int) $database->connection()->get( 'wnd_attachments', 'post_id', array( 'ID' => $id ) ) );
} );

test( '用户归属重复上传头像会触发删除钩子并清掉旧记录', function (): void {
	$database = ossFixture();
	$deleted  = array();
	$restore  = spyAttachmentDelete( $deleted );
	$fields   = array( 'extension' => 'png', 'mime_type' => 'image/png', 'meta_key' => 'avatar' );

	try {
		$first  = postAction( $database, '/api/action/attachment/sign-upload', 7, $fields );
		$second = postAction( $database, '/api/action/attachment/sign-upload', 7, $fields );
	} finally {
		$restore();
	}

	assertTrue( $first['data']['id'] !== $second['data']['id'] );
	assertSame( $second['data']['id'], (int) ( new UserMeta() )->getWndMeta( 7, 'avatar' ) );
	assertSame( 1, count( $deleted ) );
	assertSame( 1, count( $database->connection()->select( 'wnd_attachments', 'ID' ) ) );
} );
