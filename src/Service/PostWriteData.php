<?php
declare( strict_types=1 );

namespace App\Service;

use App\Service\ServiceException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use function __;

/**
 * 文章写入数据：post 核心列、独立 meta、wnd_meta 与 term 分区的强类型载体。
 *
 * 替代过去在动作层与 Service 之间传递的扁平混合数组。列名与分区键在此各自成为
 * 带类型的 readonly 属性，构造时按白名单校验，拼错键立即抛 InvalidArgumentException，
 * 不再静默丢弃。Service 只读属性，不再从数组里按字符串键取值。
 *
 * 语义约定：未提供的字段为 null，Service 跳过该列或分区。分区为 null 表示未提交、保持不动；
 * meta 对应独立 meta 行、wnd_meta 对应 wnd_meta 数组子键，两者均增量写入，空数组同样不改、
 * 键值为 null 表示删除该键或子键；terms / term_ids 整组替换，空数组表示清空关联。
 * 构造时 text 列去空白、整数列强转，与旧 normalizePostData 一致。
 */
final class PostWriteData {
	/** 允许写入的 post 核心列。 */
	private const POST_COLUMNS = array(
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_content',
		'post_title',
		'post_excerpt',
		'post_status',
		'post_password',
		'post_name',
		'post_modified',
		'post_modified_gmt',
		'post_parent',
		'menu_order',
		'post_type',
		'post_mime_type',
	);

	/** 整数列：构造时强转。 */
	private const INTEGER_COLUMNS = array( 'post_author', 'post_parent', 'menu_order' );

	/** 日期列：写入前须为合法的 Y-m-d H:i:s 公历时间。 */
	private const DATE_COLUMNS = array( 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt' );

	/** 分区键：null 表示未提交；meta / wnd_meta 空数组不改，terms / term_ids 空数组清空。 */
	private const PARTITION_KEYS = array( 'meta', 'wnd_meta', 'terms', 'term_ids' );

	/** 外部键到类属性的映射，避免拼错键时静默丢弃。 */
	private const FIELD_PROPERTIES = array(
		'post_author'       => 'postAuthor',
		'post_date'         => 'postDate',
		'post_date_gmt'     => 'postDateGmt',
		'post_content'      => 'postContent',
		'post_title'        => 'postTitle',
		'post_excerpt'      => 'postExcerpt',
		'post_status'       => 'postStatus',
		'post_password'     => 'postPassword',
		'post_name'         => 'postName',
		'post_modified'     => 'postModified',
		'post_modified_gmt' => 'postModifiedGmt',
		'post_parent'       => 'postParent',
		'menu_order'        => 'menuOrder',
		'post_type'         => 'postType',
		'post_mime_type'    => 'postMimeType',
		'meta'              => 'meta',
		'wnd_meta'          => 'wndMeta',
		'terms'             => 'terms',
		'term_ids'          => 'termIds',
	);

	public readonly ?int $postAuthor;
	public readonly ?string $postDate;
	public readonly ?string $postDateGmt;
	public readonly ?string $postContent;
	public readonly ?string $postTitle;
	public readonly ?string $postExcerpt;
	public readonly ?string $postStatus;
	public readonly ?string $postPassword;
	public readonly ?string $postName;
	public readonly ?string $postModified;
	public readonly ?string $postModifiedGmt;
	public readonly ?int $postParent;
	public readonly ?int $menuOrder;
	public readonly ?string $postType;
	public readonly ?string $postMimeType;

	/** @var ?array<string, mixed> 独立 meta 行键到值，增量写入；分区 null 或空数组不改，键值 null 删该键 */
	public readonly ?array $meta;

	/** @var ?array<string, mixed> wnd_meta 数组的扁平子键到值，增量合并；分区 null 或空数组不改，子键 null 删该子键 */
	public readonly ?array $wndMeta;

	/** @var ?array<string, array<int, int|string>> taxonomy 名到分类项列表 */
	public readonly ?array $terms;

	/** @var ?array<int, int> 已解析的分类关联 ID（term_taxonomy_id）列表，与待解析的 terms 相对 */
	public readonly ?array $termIds;

	/**
	 * 私有构造：一律经命名构造器，保证白名单校验不被绕过。
	 * @param array<string, mixed> $fields 已按白名单校验的键值
	 */
	private function __construct( array $fields ) {
		foreach ( static::FIELD_PROPERTIES as $key => $property ) {
			$this->{$property} = $fields[ $key ] ?? null;
		}
	}

	/**
	 * 从动作层或测试的原始字段数组构造，未知键立即抛错。
	 *
	 * @param array<string, mixed> $fields post 列与 meta / wnd_meta / terms / term_ids 分区
	 * @return static 校验并清洗后的写入数据
	 * @throws InvalidArgumentException 字段不在白名单内
	 * @throws ServiceException 日期列不符合 Y-m-d H:i:s 公历格式，携 422 与字段错误
	 */
	public static function createFromFields( array $fields ): static {
		$unknown = array_values( array_diff( array_keys( $fields ), array_keys( static::FIELD_PROPERTIES ) ) );
		if ( $unknown !== array() ) {
			throw new InvalidArgumentException( 'Unknown post write field: ' . (string) $unknown[0] );
		}

		$clean = array();
		foreach ( static::FIELD_PROPERTIES as $key => $property ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				$clean[ $key ] = null;
				continue;
			}

			$value = $fields[ $key ];
			if ( in_array( $key, static::PARTITION_KEYS, true ) ) {
				$clean[ $key ] = is_array( $value ) ? $value : null;
				continue;
			}
			if ( in_array( $key, static::INTEGER_COLUMNS, true ) ) {
				$clean[ $key ] = is_numeric( $value ) ? (int) $value : 0;
				continue;
			}
			// 空串视为未提供，由 Service 补当前时间；非法日期在入口拦下，避免写进 datetime 列。
			if ( in_array( $key, static::DATE_COLUMNS, true ) ) {
				if ( $value === null || $value === '' ) {
					$clean[ $key ] = null;
					continue;
				}
				if ( ! is_string( $value ) || ! static::isValidMysqlDate( trim( $value ) ) ) {
					$message = __( 'Invalid post date format', 'wkr' );
					throw new ServiceException( 'invalid_post_date', $message, 422, array( $key => $message ) );
				}
				$clean[ $key ] = trim( $value );
				continue;
			}
			$clean[ $key ] = is_string( $value ) ? trim( $value ) : '';
		}

		return new static( $clean );
	}

	/**
	 * 输出可写入 posts 表的列：只含本次提供的非 null 字段，键为 DB 列名。
	 *
	 * @return array<string, string|int> 列名到值的映射
	 */
	public function buildPostColumns(): array {
		$columns = array();
		foreach ( static::POST_COLUMNS as $column ) {
			$property = static::FIELD_PROPERTIES[ $column ];
			$value    = $this->{$property};
			if ( $value !== null ) {
				$columns[ $column ] = $value;
			}
		}

		return $columns;
	}

	/**
	 * 校验日期列是否为合法的 Y-m-d H:i:s 公历时间，拒绝零值与溢出日期。
	 *
	 * @param string $value 待校验的日期字符串
	 * @return bool 合法返回 true
	 */
	private static function isValidMysqlDate( string $value ): bool {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		if ( $parsed === false ) {
			return false;
		}

		$errors = DateTimeImmutable::getLastErrors();
		if ( $errors !== false && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return false;
		}

		return $parsed->format( 'Y-m-d H:i:s' ) === $value;
	}

	/**
	 * 判断独立 meta 键是否为内部容器或空键：wnd_meta 与空串。
	 * wnd_meta 只能通过 wnd_meta 分区按子键写入，禁止从独立行通道整行覆盖；
	 * 不按下划线前缀一刀切，让 _wp_page_template 等 WP 核心独立行可写。
	 *
	 * @param string $key 独立 meta 键名
	 * @return bool 容器或空键返回 true，供公开写接口静默忽略
	 */
	public static function isProtectedMetaKey( string $key ): bool {
		return $key === '' || $key === 'wnd_meta';
	}

	/**
	 * 取出分类参数：terms 与 term_ids 任一提供即视为本次要写关联。
	 *
	 * @return array{terms: ?array<string, array<int, int|string>>, termIds: ?array<int, int>}
	 */
	public function getTermInput(): array {
		return array(
			'terms'   => $this->terms,
			'termIds' => $this->termIds,
		);
	}
}
