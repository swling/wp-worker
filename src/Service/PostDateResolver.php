<?php
declare( strict_types=1 );

namespace App\Service;

use App\SiteOptions;
use DateTimeImmutable;
use DateTimeZone;

/**
 * 文章日期口径：按 WordPress 站点时区生成与配对本地/GMT 日期，并判定首次发布是否刷新发布日期。
 * 不读文章表、不写库，供 PostService 在写入编排中调用。
 */
final class PostDateResolver {
	/**
	 * 未发布态：这些状态的 post_date 只是入库时间，转为定稿/发布态时才刷新为当前时刻。
	 * private / wnd-closed 等已定稿态不在此列，避免来回改状态反复重置发布日期。
	 */
	private const UNPUBLISHED_STATUSES = array( 'auto-draft', 'draft', 'pending' );

	/**
	 * 归一化日期列：只提交一侧时按站点时区换算另一侧，新建时补齐四个时间列的默认值。
	 * 先配对再补默认值，避免 now/gmt 抢先占位导致显式提交的另一侧被覆盖。
	 *
	 * @param array<string, string|int> $result   待写入的核心列，按引用回填日期
	 * @param bool                      $isCreate 是否为新建，为 true 时补当前时刻作为默认值
	 * @return array<string, string|int> 日期列补齐后的核心列，供调用方继续落库
	 */
	public function normalizeDates( array $result, bool $isCreate ): array {
		$this->pairDates( $result );

		if ( ! $isCreate ) {
			return $result;
		}

		$times = $this->currentTimes();
		$now   = $times['local'];
		$gmt   = $times['gmt'];
		if ( ( $result['post_date'] ?? '' ) === '' ) {
			$result['post_date'] = $now;
		}
		if ( ( $result['post_date_gmt'] ?? '' ) === '' ) {
			$result['post_date_gmt'] = $gmt;
		}
		if ( ( $result['post_modified'] ?? '' ) === '' ) {
			$result['post_modified'] = $now;
		}
		if ( ( $result['post_modified_gmt'] ?? '' ) === '' ) {
			$result['post_modified_gmt'] = $gmt;
		}

		return $result;
	}

	/**
	 * 判断文章是否由未发布态转为定稿/发布态，且请求未指定发布日期。
	 *
	 * @param array<string, mixed> $existing 已读出的原文行，取原状态判断是否曾发布
	 * @param array<string, mixed> $postData 本次待写入的核心列，取目标状态与是否显式给日期
	 * @return bool true 表示需要用当前时刻覆盖入库时写下的发布日期
	 */
	public function shouldRefreshPostDate( array $existing, array $postData ): bool {
		if ( ! array_key_exists( 'post_status', $postData ) ) {
			return false;
		}
		if ( array_key_exists( 'post_date', $postData ) || array_key_exists( 'post_date_gmt', $postData ) ) {
			return false;
		}
		if ( ! in_array( (string) ( $existing['post_status'] ?? '' ), static::UNPUBLISHED_STATUSES, true ) ) {
			return false;
		}

		return ! in_array( (string) $postData['post_status'], static::UNPUBLISHED_STATUSES, true );
	}

	/**
	 * 取过期草稿的本地时间分界点：当前站点时刻向前一天，用于接管他人久未编辑的 auto-draft。
	 * @return string 可直接用于 post_modified[<] 比较的 Y-m-d H:i:s 时间
	 */
	public function staleDraftCutoff(): string {
		$now       = $this->getSiteNow();
		$threshold = $now->modify( '-1 day' );

		return $threshold->format( 'Y-m-d H:i:s' );
	}

	/**
	 * 取当前本地与 GMT 时间：同一时刻分别按站点时区与 UTC 格式化。
	 * @return array{local: string, gmt: string} 成对写入 posts 日期列的本地时间与 GMT 时间
	 */
	public function currentTimes(): array {
		$now = $this->getSiteNow();
		$utc = $now->setTimezone( new DateTimeZone( 'UTC' ) );

		return array(
			'local' => $now->format( 'Y-m-d H:i:s' ),
			'gmt'   => $utc->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * 取站点当前时刻：按 WordPress 时区选项构造，供本地时间列与过期判断共用。
	 * @return DateTimeImmutable 带站点时区的当前时刻，供格式化与过期 cutoff 计算
	 */
	private function getSiteNow(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( SiteOptions::getTimezoneString() ) );
	}

	/**
	 * 本地时间与 GMT 成对补齐：只提交一侧时按站点时区换算另一侧。
	 *
	 * @param array<string, string|int> $result 待写入的核心列，按引用回填缺失的配对日期
	 * @return void 直接修改 $result，供调用方继续补默认值并落库
	 */
	private function pairDates( array &$result ): void {
		$siteZone = SiteOptions::getTimezoneString();
		$pairs    = array(
			array( 'post_date', 'post_date_gmt' ),
			array( 'post_modified', 'post_modified_gmt' ),
		);

		foreach ( $pairs as $pair ) {
			if ( isset( $result[ $pair[0] ], $result[ $pair[1] ] ) ) {
				continue;
			}
			if ( isset( $result[ $pair[0] ] ) ) {
				$result[ $pair[1] ] = $this->convertDateZone( (string) $result[ $pair[0] ], $siteZone, 'UTC' );
			} elseif ( isset( $result[ $pair[1] ] ) ) {
				$result[ $pair[0] ] = $this->convertDateZone( (string) $result[ $pair[1] ], 'UTC', $siteZone );
			}
		}
	}

	/**
	 * 在指定时区之间换算 Y-m-d H:i:s 时间串，使本地列与 GMT 列始终指向同一时刻。
	 *
	 * @param string $value    源日期字符串，为已通过格式校验的一侧日期列
	 * @param string $fromZone 源日期列所属时区，用于解析 $value
	 * @param string $toZone   目标日期列所属时区，用于输出配对列
	 * @return string 可直接写入另一侧日期列的 Y-m-d H:i:s 时间
	 */
	private function convertDateZone( string $value, string $fromZone, string $toZone ): string {
		$source = new DateTimeImmutable( $value, new DateTimeZone( $fromZone ) );
		$target = $source->setTimezone( new DateTimeZone( $toZone ) );

		return $target->format( 'Y-m-d H:i:s' );
	}
}
