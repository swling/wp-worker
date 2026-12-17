<?php
declare( strict_types=1 );

namespace App\Api;

use App\Http\Request;

/**
 * UI 模块基类：照搬插件 Wnd_Module 的语义与形态，只做本项目 API 栈的最小适配。
 *
 * 与插件对齐：
 * - $type 决定渲染方式（html / form）；非空即可实例化。
 * - get_structure() 返回 {type, structure, request_url} 三元组；
 *   html 模块 structure 为字符串，非 html 模块 structure 为数组。
 * - 鉴权沿用框架钩子 BaseApi::checkAccess( Request )（见下），本类不再另设 check()。
 * - abstract structure()：非 HTML 模块必须实现，HTML 模块直接返回空数组。
 * - abstract build()：HTML 模块必须实现，非 HTML 模块可返回空串。
 * - render()：前端模板里常规输出 HTML 的入口（主题/页面模板直接调用拿一段 HTML），与走 HTTP 的 API 挂载并列。
 *
 * 静态 / 实例的分工（按实际需要，非一刀切）：
 * - 请求链路方法 build / structure / parseData / 模板读取一律「实例方法」：
 *   参数在 validate 阶段缓存到 $this->args，子类直接读属性，不再层层传参。
 * - 鉴权复用框架钩子 BaseApi::checkAccess( Request )（handle 在 validate 之前调用，
 *   且已先把 $this->currentUser 填好），本类不再自定义 check()，避免与既有入口重复。
 * - 仅菜单相关的 menuConfig / slug / menuItem 保持「静态」：拼菜单发生在网页渲染路径，
 *   那里既无 Database 也无 Request，而 BaseApi 构造需要 Database——不应为取个标签去实例化。
 *
 * 本项目最小适配：
 * - 走 App\Http\Request 而非 $_GET：query 参数与传入 args 合并，args 优先。
 * - 继承 App\Api\BaseApi，Router 已支持 /api/module/{id} 自动加载，无需再搬 parse_class。
 * - 命名空间 App\Api\Module\{Pascal} 对应 src/Api/Module/{Pascal}.php。
 *
 * 本类是「HTML 模块」基类（对应插件 Wnd_Module_Html）：子类在 build() 里直接拼 HTML 字符串。
 * 「Vue 模块」请继承 ModuleVueApi（对应插件 Wnd_Module_Vue）：不在 PHP 里写 HTML，
 * 只覆盖 parse_data()，模板从平行的 ModuleVue 目录按类名读取——绝不建同名 view.php 子目录。
 */
abstract class ModuleApi extends BaseApi {
	/** @var array<int, string> 模块是只读 UI，只允许 GET。 */
	protected array $methods = array( 'GET' );

	/** @var string 渲染器类型：html / form；由具体模块覆盖。 */
	protected string $type = 'html';

	/** @var array<string, mixed> 请求级合并后的参数，供 build / structure 消费。 */
	protected array $args = array();

	/**
	 * 非 HTML 模块结构输出：返回前端消费的数组。HTML 模块直接返回空数组。读 $this->args。
	 * @return array<mixed> 结构数据
	 */
	abstract protected function structure(): array;

	/**
	 * HTML 模块字符串输出：返回可直接塞入容器的 HTML 片段（含内联 `<script>` 初始化数据）。
	 * 非 HTML 模块可返回空串。读 $this->args。
	 * @return string HTML 片段
	 */
	abstract protected function build(): string;

	/**
	 * 输出模块结构，形状与插件 Wnd_Module::get_structure 一致：type / structure / request_url。
	 * @return array{type: string, structure: string|array<mixed>, request_url: string}
	 */
	public function getStructure(): array {
		return array(
			'type'        => $this->type,
			'structure'   => $this->type === 'html' ? $this->build() : $this->structure(),
			'request_url' => $this->requestUrl(),
		);
	}

	/**
	 * 前端模板的常规 HTML 输出入口：给定参数直接走 build()，返回可塞进页面的 HTML 字符串。
	 * 这是与「走 HTTP 的 API 挂载」并列的另一种使用方式——主题/页面模板在渲染时直接调用本方法内联输出，
	 * 而非通过 Router 分发。此路径没有 Request，不经过 handle 的 checkAccess 鉴权；
	 * 谁能看到这段输出由调用它的模板决定。
	 *
	 * @param array<string, mixed> $args 传入参数
	 * @param array<string, mixed> $query 请求级 query（会被 args 覆盖同名键）
	 * @param bool $force 忽略 query，只用 args
	 * @return string HTML 片段
	 */
	public function render( array $args = array(), array $query = array(), bool $force = false ): string {
		$this->args = $force ? $args : array_merge( $query, $args );

		return $this->build();
	}

	/**
	 * 校验阶段：把请求 query 缓存到 $this->args，供 build / structure / parseData 直接读属性。
	 * 鉴权不在此处——由框架钩子 BaseApi::checkAccess 在 handle 中先于 validate 完成；
	 * execute 只做「构造 structure 三元组」一件事。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 已缓存参数
	 */
	#[\Override]
	final protected function validate( Request $request ): array {
		$this->args = $request->query();

		return $this->args;
	}

	/**
	 * 执行：直接返回 getStructure 三元组；BaseApi::respond 会把 data 塞进 {status,data,msg} 信封。
	 * @param array<string, mixed> $input 校验阶段已合并的参数（这里从 $this->args 读，忽略形参）
	 * @return array{type: string, structure: string|array<mixed>, request_url: string}
	 */
	#[\Override]
	final protected function execute( array $input ): mixed {
		return $this->getStructure();
	}

	/**
	 * 请求 URL：对齐插件 wnd_get_current_url。本项目 Request 提供当前 URI；
	 * 未走 HTTP 上下文时回落 "/"，保证 build 内引用不会崩。
	 * @return string 当前请求 URL
	 */
	protected function requestUrl(): string {
		$uri = $_SERVER['REQUEST_URI'] ?? '/';

		return is_string( $uri ) ? $uri : '/';
	}

	/**
	 * 把 data 编成内联 `<script>var module_data = {...};</script>`。
	 * 与插件 Wnd_Module_Vue::build 同一形式；本项目最小版：不做主题覆盖、不做 assets 版本号，
	 * 但把 lang 塞进 module_data 供模板按需取用。
	 *
	 * @param array<string, mixed> $data 前端初始化数据
	 * @return string 内联 script 标签
	 */
	final protected function embedData( array $data ): string {
		$data['lang'] = function_exists( 'wkr_locale' ) ? \wkr_locale() : '';
		$json         = json_encode(
			$data,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		return '<script>var module_data = ' . ( $json === false ? '{}' : $json ) . ';</script>';
	}

	/**
	 * 面板菜单声明：这个模块进菜单时要用的呈现/归属属性（id / label / group / icon / role / domain / order），
	 * 与模块实现同处一地，不再散落到 dashboard/index.php 的手写数组里。子类按需覆盖，
	 * 省略的键由 menuItem() 按约定补默认（id/label 回落 slug、role 默认 user、order 默认 50）。
	 *
	 * 注意：这里只描述「菜单里怎么显示」，与鉴权是两套独立尺——role 仅控制可见性，
	 * 不驱动 checkAccess()；想让某模块更严就覆盖它的 checkAccess()，不是把二者联动。
	 * order 是同组内的显式排序键（升序），避免依赖清单/追加顺序；相等时按注册先后稳定排。
	 *
	 * @return array{
	 *     id?: string, label?: string, group?: string, icon?: string,
	 *     role?: string, domain?: string, order?: int
	 * } 键均可省略，由 menuItem() 按约定补默认值
	 */
	public static function menuConfig(): array {
		return array();
	}

	/**
	 * 由类名推导模块短路径 id，口径与 Router 的 path→class 完全镜像（同一 kebab 规则）：
	 *   App\Api\Module\Overview            → overview            （核心，Router 拼 /api/module/overview）
 *   App\Theme\Api\Module\Common\Nested → common/nested       （主题，Router 拼 /api/extra/module/common/nested）
 * menuItem() 会给主题 id 再加 extra/ 前缀，故此处只产出命名空间 Module\ 之后的相对段。
	 *
	 * @return string 相对模块 id
	 */
	public static function slug(): string {
		$class  = static::class;
		$marker = '\\Api\\Module\\';
		$offset = strpos( $class, $marker );

		if ( $offset === false ) {
			return strtolower( strrchr( $class, '\\' ) !== false ? substr( strrchr( $class, '\\' ), 1 ) : $class );
		}

		$segments = array();

		foreach ( explode( '\\', substr( $class, $offset + strlen( $marker ) ) ) as $segment ) {
			$kebab      = preg_replace( '/(?<!^)[A-Z]/', '-$0', $segment ) ?? $segment;
			$segments[] = strtolower( str_replace( '_', '-', $kebab ) );
		}

		return implode( '/', $segments );
	}

	/**
	 * 由 menuConfig() + slug() 归一出面板菜单项 {id,label,group,icon,role,order}：主题类自动加 extra/ 前缀
	 * （对齐 Router 的 /api/extra/module/...）。菜单只需 $menu[] = 模块::menuItem()，
	 * label/group/icon/role/order 全部来自模块自身的 menuConfig()，不在菜单声明处二次手抄。
	 *
	 * @return array{id: string, label: string, group: string, icon: string, role: string, order: int}
	 */
	public static function menuItem(): array {
		$config = static::menuConfig();
		$theme  = strncmp( static::class, 'App\\Theme\\', 10 ) === 0;
		$domain = $config['domain'] ?? 'wkr';

		return array(
			'id'    => ( $theme ? 'extra/' : '' ) . ( $config['id'] ?? static::slug() ),
			'label' => __( $config['label'] ?? static::slug(), $domain ),
			'group' => __( $config['group'] ?? '', $domain ),
			'icon'  => $config['icon'] ?? '',
			'role'  => $config['role'] ?? 'user',
			'order' => (int) ( $config['order'] ?? 50 ),
		);
	}
}
