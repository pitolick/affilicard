<?php
declare(strict_types=1);

namespace Affilicard\Rest;

use Affilicard\Account\AccountRegistry;
use Affilicard\Queue\AccountPause;
use Affilicard\Queue\ApiLog;
use Affilicard\Queue\ApiUsage;
use Affilicard\Queue\PauseHistory;
use Affilicard\Queue\PriceFreshnessLog;
use Affilicard\Settings\GeneralSettings;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/affilicard/v1/api-status` — account ごとの API の利用記録と停止の履歴。
 *
 * - GET: 日次集計（ApiUsage）・価格の鮮度（PriceFreshnessLog の日ごと・周回ごと）・停止の履歴（PauseHistory）・今の停止（AccountPause）を
 *   返す読み取り専用の口。
 *   管理画面の外（サイトの運用スクリプト等）から API の状態を確かめられるよう、既定では `edit_posts`
 *   （投稿者以上）で読める。認証情報や価格は含めない。`affilicard_api_status_capability` フィルタで
 *   必要な権限を変えられる。
 * - DELETE: 記録をすべて消す（manage_options）。記録を OFF にしても今ある記録は残るため、消す操作は別に置く。
 *
 * 時刻は ISO 8601（UTC）、日付（usage[].date・freshness[].date）はサイトのタイムゾーンで区切った日付。
 * 期間（1 か月など）について価格が欠けなかったかを確かめるときは、日付の区切りに頼らない freshness_passes を使う。
 */
final class ApiStatusController {

	/** 読むのに要る権限を変えるフィルタ（apply_filters にはリテラルで書く。PHPCS の接頭辞の検査のため）。 */
	public const CAPABILITY_FILTER = 'affilicard_api_status_capability';

	/**
	 * @param list<string> $accountCodes 自動更新対象 account コード（並び順もこの順）。
	 */
	public function __construct(
		private array $accountCodes,
		private AccountRegistry $accountRegistry
	) {}

	public function registerRoutes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/api-status',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'canManageOptions' ),
				),
			)
		);
	}

	/**
	 * `affilicard_api_status_capability` フィルタは primitive capability（`edit_posts` など）を返すこと。
	 * `edit_post` のような meta capability は投稿 ID を渡さないため、誰も読めなくなる。
	 */
	public function canRead(): bool {
		$capability = apply_filters( 'affilicard_api_status_capability', 'edit_posts' );
		return is_string( $capability ) && '' !== $capability && current_user_can( $capability );
	}

	public function canManageOptions(): bool {
		return current_user_can( 'manage_options' );
	}

	public function show( WP_REST_Request $request ): WP_REST_Response {
		$now      = time();
		$accounts = array();
		foreach ( $this->accountCodes as $code ) {
			$definition = $this->accountRegistry->get( $code );
			$current    = AccountPause::get( $code );
			$accounts[] = array(
				'code'             => $code,
				'label'            => null !== $definition ? $definition->label() : $code,
				'usage'            => ApiUsage::days( $code, $now ),
				'freshness'        => array_map(
					static fn( array $day ): array => array_merge( $day, array( 'last_pass_at' => self::iso( $day['last_pass_at'] ) ) ),
					PriceFreshnessLog::days( $code, $now )
				),
				'freshness_passes' => array_map(
					static fn( array $pass ): array => array_merge(
						$pass,
						array(
							'started_at' => self::iso( $pass['started_at'] ),
							'ended_at'   => self::iso( $pass['ended_at'] ),
						)
					),
					PriceFreshnessLog::passes( $code, $now )
				),
				'pauses'           => array_map(
					static fn( array $entry ): array => self::pauseEntry( $entry, $current ),
					PauseHistory::entries( $code, $now )
				),
				'current_pause'    => null === $current ? null : array(
					'reason'  => $current['reason'],
					'since'   => self::iso( $current['since'] ),
					'until'   => self::iso( $current['until'] ),
					'updated' => self::iso( $current['updated'] ),
					// 再開してよい時刻を過ぎても、次の呼び出しが成功するまで記録は残る（false ならもう呼んでよい）。
					'active'  => $current['until'] > $now,
				),
			);
		}

		return new WP_REST_Response(
			array(
				'logging'      => array(
					'enabled'        => GeneralSettings::isApiLogEnabled(),
					'retention_days' => GeneralSettings::apiLogRetentionDays(),
				),
				'timezone'     => wp_timezone_string(),
				'generated_at' => self::iso( $now ),
				'accounts'     => $accounts,
			),
			200
		);
	}

	public function destroy( WP_REST_Request $request ): WP_REST_Response {
		ApiLog::deleteAll();
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * 停止の履歴 1 件。status は ongoing（今の停止＝AccountPause の記録と同じ停止）/ recovered（取得に
	 * 成功して解けた）/ superseded（終わりを記録しないまま次の停止が始まった）/ unknown（終わりを記録して
	 * いない。記録を OFF にしていた間に解けたなど）。
	 *
	 * @param array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null} $entry
	 * @param array{until: int, reason: string, since: int, streak: int, updated: int}|null                              $current
	 * @return array{reason: string, status: string, started: string, last_failed_at: string, failures: int, ended: string|null}
	 */
	private static function pauseEntry( array $entry, ?array $current ): array {
		$status = PauseHistory::isCurrent( $entry, $current ) ? 'ongoing' : ( $entry['end'] ?? 'unknown' );
		return array(
			'reason'         => $entry['reason'],
			'status'         => $status,
			'started'        => self::iso( $entry['started'] ),
			'last_failed_at' => self::iso( $entry['last_failed_at'] ),
			'failures'       => $entry['failures'],
			'ended'          => null !== $entry['ended'] ? self::iso( $entry['ended'] ) : null,
		);
	}


	private static function iso( int $timestamp ): string {
		return gmdate( 'c', $timestamp );
	}
}
