<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\PostType\ProductPostType;
use Affilicard\Provider\ProviderRegistry;
use Affilicard\Provider\Rakuten\RakutenProvider;
use Affilicard\Queue\AccountPause;
use Affilicard\Queue\Enqueuer;
use Affilicard\Queue\FreshnessTally;
use Affilicard\Queue\PriceFreshnessLog;
use Affilicard\Queue\QueueMaintenance;
use Affilicard\Queue\SweepCursor;
use Affilicard\Repository\ProductRepositoryInterface;
use Affilicard\Settings\GeneralSettings;
use Affilicard\Stocktake\StocktakePolicy;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Affilicard\Upgrade\PluginUpgrade;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

/**
 * QueueMaintenance::sweep() / registerRetentionFilters() のテスト。
 *
 * Enqueuer は final class のため Mockery でモックできず、他の Queue テスト
 * （RefreshHandlerTest/AutoCreateHandlerTest）と同様に実 Enqueuer を使い、
 * Action Scheduler 関数（as_schedule_single_action 等）呼び出しの有無で
 * enqueueBatch が実質的に呼ばれたかどうかを観測する。StocktakePolicy も final の
 * ため、既定インスタンス（stocktake_enabled=false スタブで無効化）か、
 * PublicationDate 実体 + WP 関数スタブで動かす。
 */
final class QueueMaintenanceTest extends TestCase {

	use InMemoryOptions;

	/** @var array<string, mixed> account の一時停止（AccountPause）の記録。 */
	private array $pauseOptions = array();

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		// account の一時停止（AccountPause）。既定は記録なし＝止めていない。
		WP_Mock::userFunction( 'get_option' )
			->with( \Mockery::pattern( '/^affilicard_account_pause_/' ), null )
			->andReturnUsing( fn( $key ) => $this->pauseOptions[ $key ] ?? null );
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/** affilicard_platforms option を rakuten-kobo 1件で stub する（priceTtlHours=24）。 */
	private function stubRakutenPlatform(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( \Affilicard\Platform\PlatformConfig::OPTION_KEY, array() )
			->andReturn(
				array(
					array(
						'code'          => 'rakuten-kobo',
						'name'          => '楽天Kobo',
						'provider'      => 'rakuten-kobo',
						'displayOrder'  => 3,
						'enabled'       => true,
						'priceTtlHours' => 24,
					),
				)
			);
	}

	/** RakutenProvider（code='rakuten-kobo', accountCode='rakuten'）を登録した ProviderRegistry。 */
	private function registry(): ProviderRegistry {
		$registry = new ProviderRegistry();
		$registry->register( new RakutenProvider() );
		return $registry;
	}

	/**
	 * affilicard_platforms option を rakuten-kobo（account=rakuten）・dmm-books
	 * （account=dmm）の2件で stub する。レビュー Major 2（端数バッチの queue_depth_cap
	 * 再確認漏れ）は account 別にバケットが分かれることが前提のため、複数 account を
	 * 必要とするテストで使う。
	 */
	private function stubTwoPlatforms(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( \Affilicard\Platform\PlatformConfig::OPTION_KEY, array() )
			->andReturn(
				array(
					array(
						'code'          => 'rakuten-kobo',
						'name'          => '楽天Kobo',
						'provider'      => 'rakuten-kobo',
						'displayOrder'  => 3,
						'enabled'       => true,
						'priceTtlHours' => 24,
					),
					array(
						'code'          => 'dmm-books',
						'name'          => 'DMMブックス',
						'provider'      => 'dmm-ebook',
						'displayOrder'  => 1,
						'enabled'       => true,
						'priceTtlHours' => 24,
					),
				)
			);
	}

	/** RakutenProvider（account='rakuten'）＋ DmmProvider（account='dmm'）を登録した ProviderRegistry。 */
	private function registryWithDmm(): ProviderRegistry {
		$registry = new ProviderRegistry();
		$registry->register( new RakutenProvider() );
		$registry->register( new \Affilicard\Provider\Dmm\DmmProvider() );
		return $registry;
	}

	/** @param list<array<string, mixed>> $listings */
	private function product( int $id, array $listings ): array {
		return array(
			'id'           => $id,
			'title'        => '対象作品',
			'content'      => '',
			'status'       => 'publish',
			'product_type' => 'generic',
			'stock_status' => 'available',
			'extras'       => array(),
			'listings'     => $listings,
		);
	}

	/** SweepCursor::get() が読む option をスタブする。 */
	private function stubCursor( int $current = 0 ): void {
		WP_Mock::userFunction( 'get_option' )
			->with( SweepCursor::OPTION_KEY, 0 )
			->andReturn( $current );
	}

	/**
	 * affilicard_general option をスタブする。既定は queue_depth_cap=500（cap に掛から
	 * ない）・stocktake_enabled=false（他テストの意図を邪魔しないよう棚卸しを無効化）。
	 *
	 * @param array<string, mixed> $overrides
	 */
	private function stubGeneralSettings( array $overrides = array() ): void {
		WP_Mock::userFunction( 'get_option' )
			->with( GeneralSettings::OPTION_KEY, array() )
			->andReturn(
				array_merge(
					array(
						'queue_depth_cap'   => 500,
						'stocktake_enabled' => false,
					),
					$overrides
				)
			);
	}

	/** Enqueuer::queueDepth()（accountCodes 未指定の既定経路）が読む pending 件数をスタブする。 */
	private function stubQueueDepth( int $pending = 0 ): void {
		WP_Mock::userFunction( 'as_get_scheduled_actions' )->andReturn( array_fill( 0, $pending, 1 ) );
	}

	/**
	 * posts_where フィルタの後始末（remove_filter）をスタブする。WP_Mock には
	 * remove_filter の組み込み polyfill が無いため、sweep() を呼ぶテストは全て
	 * これが必要（Ruling 1 の専用テストだけは呼び出しを厳密検証するため個別に書く）。
	 */
	private function stubFilterCleanup(): void {
		WP_Mock::userFunction( 'remove_filter' )->andReturn( true );
	}

	/** sweep 完走時の後処理（カーソル消去・完走時刻記録）を緩くスタブする。 */
	private function stubCompletion(): void {
		WP_Mock::userFunction( 'delete_option' )->andReturn( true );
		WP_Mock::userFunction( 'update_option' )->andReturn( true );
	}

	public function test_sweep_get_postsにmaxProductsとID昇順カーソルクエリを渡す(): void {
		$this->stubCursor( 7 );
		$this->stubFilterCleanup();

		WP_Mock::userFunction( 'get_posts' )->once()->with(
			Mockery::on(
				function ( $args ) {
					return ProductPostType::POST_TYPE === $args['post_type']
						&& 'publish' === $args['post_status']
						&& 'ids' === $args['fields']
						&& 5 === $args['posts_per_page']
						&& 'ID' === $args['orderby']
						&& 'ASC' === $args['order']
						&& true === $args['no_found_rows']
						// レビュー Critical 1: これが無いと posts_where を含む句フィルタが
						// WP_Query 側で一切適用されず、カーソルが SQL に反映されない。
						&& false === $args['suppress_filters']
						// レビュー Important 3: posts_where フィルタが自クエリだけを
						// 識別するための private query var。値がカーソルと一致すること。
						&& 7 === $args['affilicard_sweep_after'];
				}
			)
		)->andReturn( array() );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldNotReceive( 'find' );

		WP_Mock::userFunction( 'delete_option' )->once()->with( SweepCursor::OPTION_KEY );
		WP_Mock::userFunction( 'update_option' )
			->once()
			->with( QueueMaintenance::OPTION_LAST_COMPLETED, Mockery::type( 'string' ), false );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 5 );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Ruling 1: カーソル絞り込みを posts_where フィルタで SQL に落とし、使用後は
	 * 必ず remove_filter で外す（他のクエリに漏らさない）。
	 *
	 * Important 3: フィルタは private query var（affilicard_sweep_after）で自クエリ
	 * だけを識別する。$query がこの query var を持たない（＝他プラグインが窓内で
	 * 副次的に走らせた無関係なクエリ）場合は $where を書き換えないことも検証する。
	 */
	public function test_sweep_posts_whereフィルタでカーソル以降のみに絞り使用後に外す(): void {
		$this->stubCursor( 42 );
		$this->stubCompletion();

		// add_filter は WP_Mock の組み込み polyfill（\WP_Mock::onFilterAdded 経由）が
		// 常に使われ、WP_Mock::userFunction() では横取りできない。'posts_where' へ
		// priority=10・accepted_args=2 で Closure が登録されたことは expectFilterAdded
		// で確認する（宣言はテスト末尾で tearDown の Mockery::close() が検証する
		// intercept モックとして働く）。accepted_args=2 は $query（Important 3 の
		// クエリ識別に使う）を受け取るために必須。
		WP_Mock::expectFilterAdded( 'posts_where', Mockery::type( 'Closure' ), 10, 2 );

		// remove_filter には組み込み polyfill が無いため WP_Mock::userFunction() で
		// 横取りできる。sweep() は add_filter と remove_filter に同一の $whereCursor
		// 変数を渡すため、ここで捕捉した callback がそのまま「実際に登録された
		// クロージャ」そのものになる。
		$removedCallback = null;
		WP_Mock::userFunction( 'remove_filter' )
			->once()
			->with( 'posts_where', Mockery::type( 'Closure' ), 10 )
			->andReturnUsing(
				function ( $tag, $cb ) use ( &$removedCallback ) {
					$removedCallback = $cb;
					return true;
				}
			);

		WP_Mock::userFunction( 'get_posts' )->once()->andReturn( array() );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldNotReceive( 'find' );

		( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertIsCallable( $removedCallback );
		$capturedCallback = $removedCallback;

		$wpdb        = Mockery::mock();
		$wpdb->posts = 'wp_posts';
		$wpdb->shouldReceive( 'prepare' )
			->once()
			->with( ' AND wp_posts.ID > %d', 42 )
			->andReturn( ' AND wp_posts.ID > 42' );
		$GLOBALS['wpdb'] = $wpdb;

		// 自クエリ（affilicard_sweep_after が sweep 時のカーソルと一致）には WHERE を足す。
		$ownQuery = Mockery::mock();
		$ownQuery->shouldReceive( 'get' )->with( 'affilicard_sweep_after', null )->andReturn( 42 );
		$this->assertSame( 'WHERE 1=1 AND wp_posts.ID > 42', $capturedCallback( 'WHERE 1=1', $ownQuery ) );

		// 他クエリ（query var を持たない＝他プラグインが窓内で副次的に走らせたクエリ）
		// には一切手を加えない（Important 3）。
		$otherQuery = Mockery::mock();
		$otherQuery->shouldReceive( 'get' )->with( 'affilicard_sweep_after', null )->andReturn( null );
		$this->assertSame( 'WHERE unrelated = 1', $capturedCallback( 'WHERE unrelated = 1', $otherQuery ) );

		unset( $GLOBALS['wpdb'] );
		$this->assertConditionsMet();
	}

	public function test_sweep_get_postsが配列以外なら何もしない(): void {
		$this->stubCursor( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldNotReceive( 'find' );

		WP_Mock::userFunction( 'delete_option' )->never();
		WP_Mock::userFunction( 'update_option' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	public function test_sweep_商品が見つからない場合はスキップする(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 99 ) );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 99 )->andReturn( null );

		WP_Mock::userFunction( 'delete_option' )->once()->with( SweepCursor::OPTION_KEY );
		WP_Mock::userFunction( 'update_option' )
			->once()
			->with( QueueMaintenance::OPTION_LAST_COMPLETED, Mockery::type( 'string' ), false );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	public function test_sweep_公開商品のstaleな自動listingをバッチ投入する(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 12 ) );
		$this->stubRakutenPlatform();
		// B: give-up マーカー無し（get_transient=false）→ 通常通りバッチへ積む。
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 12 )->andReturn(
			$this->product(
				12,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'deadbeef01',
								'price'           => '500',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ), // 直近の試行がTTL超過（TTL=24h）
							),
						),
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'rakuten',
					'items'   => array(
						array(
							'post_id'  => 12,
							'platform' => 'rakuten-kobo',
						),
					),
				),
				'affilicard-rakuten', // group = affilicard-{account}（v2.4.0）
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 200 );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * last_fetched_at（最終試行時刻）が TTL 内なら、last_verified_at（成功時刻）が
	 * 古い/空・price が空（＝失敗が続いている listing）でもスキップする。
	 * これにより毎掃引で際限なく再エンキューされる perpetual retry を防ぐ。
	 */
	public function test_sweep_last_fetched_atがTTL内のlistingはバッチ投入されない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 15 ) );
		$this->stubRakutenPlatform();
		// B: give-up マーカー無し（get_transient=false）。鮮度スキップの前に give-up 判定が走る。
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 15 )->andReturn(
			$this->product(
				15,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'      => 'deadbeef02',
								'price'            => '',
								'last_verified_at' => '',
								'last_fetched_at'  => gmdate( 'c', time() - 3600 ), // 直近の試行はTTL内（TTL=24h）
							),
						),
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * B: give-up マーカー（RefreshHandler::giveUpTransientKey）が立っている listing は、
	 * eligibility・account 解決を満たし stale であってもバッチへ積まずスキップする。
	 * 恒久失敗（廃盤/無効 ID）listing の再取得 TTL 毎の毎周回リトライを COOLDOWN 中は抑える。
	 */
	public function test_sweep_giveup済みlistingはバッチ投入されない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 16 ) );
		$this->stubRakutenPlatform();

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 16 )->andReturn(
			$this->product(
				16,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							// give-up マーカーは、ListingRefresher が fetch_status=terminal を
							// 書き込んだのと対で立つ。マーカーだけを持つ形は実データに無い。
							array(
								'external_id'     => 'deadbeef03',
								'price'           => '',
								'fetch_status'    => 'terminal',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ), // stale だが give-up 中
							),
						),
					),
				)
			)
		);

		// give-up マーカーが立っている（truthy）→ 掃引はこの listing をスキップする。
		WP_Mock::userFunction( 'get_transient' )
			->once()
			->with( 'affilicard_refresh_gaveup_16_rakuten-kobo' )
			->andReturn( 1 );
		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	public function test_sweep_止めているaccountのlistingはバッチ投入しない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 12 ) );
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );
		// 429 で rakuten account を 10 分止めている。
		$this->pauseOptions[ AccountPause::OPTION_PREFIX . 'rakuten' ] = array(
			'until'  => time() + 600,
			'reason' => AccountPause::REASON_RATE_LIMITED,
			'since'  => time() - 60,
			'streak' => 1,
		);

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 12 )->andReturn(
			$this->product(
				12,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'deadbeef01',
								'price'           => '500',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
							),
						),
					),
				)
			)
		);
		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	public function test_sweep_manualかdisabledかauto_update無効のlistingはバッチ投入しない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 13 ) );
		$this->stubRakutenPlatform();

		$stale = gmdate( 'c', time() - 25 * 3600 );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 13 )->andReturn(
			$this->product(
				13,
				array(
					array(
						'platform'         => 'rakuten-kobo',
						'enabled'          => true,
						'update_mode'      => 'manual', // manual → 対象外
						'auto_update'      => true,
						'external_id'      => 'e1',
						'last_verified_at' => $stale,
					),
					array(
						'platform'         => 'rakuten-kobo',
						'enabled'          => false, // disabled → 対象外
						'update_mode'      => 'auto',
						'auto_update'      => true,
						'external_id'      => 'e2',
						'last_verified_at' => $stale,
					),
					array(
						'platform'         => 'rakuten-kobo',
						'enabled'          => true,
						'update_mode'      => 'auto',
						'auto_update'      => false, // auto_update off → 対象外
						'external_id'      => 'e3',
						'last_verified_at' => $stale,
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	public function test_sweep_未知platformのlistingはバッチ投入しない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 14 ) );
		WP_Mock::userFunction( 'get_option' )
			->with( \Affilicard\Platform\PlatformConfig::OPTION_KEY, array() )
			->andReturn( array() ); // platform 定義なし → find() は null

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 14 )->andReturn(
			$this->product(
				14,
				array(
					array(
						'platform'         => 'unknown-platform',
						'enabled'          => true,
						'update_mode'      => 'auto',
						'auto_update'      => true,
						'external_id'      => 'e1',
						'last_verified_at' => gmdate( 'c', time() - 25 * 3600 ),
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/** 商品数が $maxProducts に達したら、カーソルを保存して未完走（false）を返す。 */
	public function test_sweep_maxProducts上限に達したらカーソルを保存し未完走を返す(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->once()->andReturn( array( 10, 11 ) );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->twice()->andReturn( $this->product( 0, array() ) );

		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 11, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 2 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/** 最後の商品まで到達したら（走査件数 < maxProducts）カーソルを消し完走時刻を記録する。 */
	public function test_sweep_最後まで到達したらカーソルを消し完走時刻を記録する(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 10 ) );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->andReturn( $this->product( 10, array() ) );

		WP_Mock::userFunction( 'delete_option' )->once()->with( SweepCursor::OPTION_KEY );
		WP_Mock::userFunction( 'update_option' )
			->once()
			->with( QueueMaintenance::OPTION_LAST_COMPLETED, Mockery::type( 'string' ), false );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 200 );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * 設計要点 1: queue_depth_cap に既に達している場合、商品を 1 件も処理せずカーソル
	 * を保持（前回位置のまま）して打ち切る。cap は「1 回の sweep で積む量の上限」であり
	 * 「更新できる商品数の天井」ではないため、取りこぼしにしない。
	 */
	public function test_sweep_queue_depth_capに既に達していたらカーソルを保持して打ち切る(): void {
		$this->stubCursor( 5 );
		$this->stubGeneralSettings( array( 'queue_depth_cap' => 1 ) );
		$this->stubQueueDepth( 1 ); // 開始時点で既に cap 到達済み
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 10, 11 ) );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldNotReceive( 'find' );

		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 5, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		// Task 12: cap は GeneralSettings を静的に読まず注入する。stubGeneralSettings の
		// queue_depth_cap は無関係（他の GeneralSettings 読み出しのための緩いスタブ）。
		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), depthCap: 1 ) )->sweep( 200 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * 設計要点 1（続き）: sweep の途中でバッチ投入が積み重なり cap に達した場合も、
	 * その時点で走査を打ち切りカーソルを保持する。BATCH_SIZE(22) 件溜めた 1 商品目
	 * 分のバッチ投入で depth が cap(1) に達し、23 商品目には手を付けない。
	 */
	public function test_sweep_バッチ投入でcapに達したら以降の商品を打ち切る(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings( array( 'queue_depth_cap' => 1 ) );
		$this->stubQueueDepth( 0 ); // 開始時点は空
		$this->stubFilterCleanup();
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		WP_Mock::userFunction( 'get_posts' )->andReturn( range( 1, 23 ) );

		$stale = gmdate( 'c', time() - 25 * 3600 );
		$repo  = Mockery::mock( ProductRepositoryInterface::class );
		foreach ( range( 1, 22 ) as $id ) {
			$repo->shouldReceive( 'find' )->once()->with( $id )->andReturn(
				$this->product(
					$id,
					array(
						array(
							'platform'    => 'rakuten-kobo',
							'enabled'     => true,
							'update_mode' => 'auto',
							'auto_update' => true,
							'offers'      => array(
								array(
									'external_id'     => 'e' . $id,
									'last_fetched_at' => $stale,
								),
							),
						),
					)
				)
			);
		}

		// 22 件たまったところで 1 回だけバッチ投入する（BATCH_SIZE=22）。
		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 555 );

		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 22, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		// Task 12: cap は GeneralSettings を静的に読まず注入する。stubGeneralSettings の
		// queue_depth_cap は無関係（stocktake_enabled=false 等、他の読み出しのための緩いスタブ）。
		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), depthCap: 1 ) )->sweep( 200 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Task 12: depthCap を注入しない場合は GeneralSettings のデフォルト値（500）と
	 * 同じコンストラクタ既定値が使われる。cap の出所を Enqueuer と QueueMaintenance の
	 * 2 箇所に分散させず、Plugin が両方へ同じ値を注入する契約に寄せたため、この既定値が
	 * ずれると（例えば 0 になる等）、depthCap を省略した呼び出しが常に「即 cap 到達」に
	 * なってしまう。
	 */
	public function test_sweep_depthCap未指定時は既定500が使われる(): void {
		$this->stubCursor( 5 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 500 ); // 開始時点で既定 cap(500) に到達済み
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 10, 11 ) );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldNotReceive( 'find' );

		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 5, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 200 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Task 12・Ruling 8: queueAtCapacity() は sweep() 冒頭の cap チェック
	 * （$depth >= $cap でループ 1 巡目から打ち切り＝cursor 前進ゼロ）と同じ判定を
	 * sweep() を呼ばずに事前確認できる。呼び出し側（Plugin::handleSweepAction）は
	 * これが true の間 sweep() を呼ばず遅延して積み直す。
	 */
	public function test_queueAtCapacity_depthがcap以上ならtrue(): void {
		$this->stubQueueDepth( 5 );

		$maintenance = new QueueMaintenance(
			Mockery::mock( ProductRepositoryInterface::class ),
			new Enqueuer(),
			$this->registry(),
			new SweepCursor(),
			new StocktakePolicy(),
			0,
			5
		);

		$this->assertTrue( $maintenance->queueAtCapacity() );
	}

	public function test_queueAtCapacity_depthがcap未満ならfalse(): void {
		$this->stubQueueDepth( 4 );

		$maintenance = new QueueMaintenance(
			Mockery::mock( ProductRepositoryInterface::class ),
			new Enqueuer(),
			$this->registry(),
			new SweepCursor(),
			new StocktakePolicy(),
			0,
			5
		);

		$this->assertFalse( $maintenance->queueAtCapacity() );
	}

	/**
	 * レビュー Major 1: `enqueueBatch()` の戻り値 0 は「unique 重複でスキップ」と
	 * 「投入失敗」の 2 つの意味を持つため、`as_has_scheduled_action()` で判別する
	 * （spec §4-3）。ここは投入失敗（重複ではない）のケース: 作業が失われるため、
	 * カーソルは「進捗どおり（10）」ではなく「最初の未投入商品の手前（9）」へ巻き戻る。
	 */
	public function test_sweep_バッチ投入に失敗した場合は最初の未投入商品の手前へカーソルを巻き戻す(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->once()->andReturn( array( 10 ) );
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 10 )->andReturn(
			$this->product(
				10,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e1',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
							),
						),
					),
				)
			)
		);

		// 0 = 投入失敗。as_has_scheduled_action=false（既存の pending が無い＝重複ではない）
		// のため、作業が失われる本物の失敗として扱われる。
		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 0 );
		WP_Mock::userFunction( 'as_has_scheduled_action' )->once()->andReturn( false );

		// 進捗どおりの 10 ではなく、投入できなかった最初の商品（10）の手前＝9 を保存する。
		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 9, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		// maxProducts=1 と一致させ、cap 以外の理由（続きがある）で未完走になる経路を通す。
		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 1 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * レビュー Major 1（続き）: `enqueueBatch()` が 0 を返しても、
	 * `as_has_scheduled_action()` が true（既に pending として登録済み＝unique 重複）
	 * なら作業は失われていないため、投入失敗として扱わない。カーソルは巻き戻さず
	 * 通常どおり進捗を保存し、最終ページであれば完走扱いにもなる。
	 */
	public function test_sweep_投入がunique重複の場合は投入失敗として扱わず完走できる(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 10 ) );
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 10 )->andReturn(
			$this->product(
				10,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e1',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
							),
						),
					),
				)
			)
		);

		// 0 = 既に同じジョブが pending（unique 重複）。作業は失われていない。
		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 0 );
		WP_Mock::userFunction( 'as_has_scheduled_action' )->once()->andReturn( true );

		WP_Mock::userFunction( 'delete_option' )->once()->with( SweepCursor::OPTION_KEY );
		WP_Mock::userFunction( 'update_option' )
			->once()
			->with( QueueMaintenance::OPTION_LAST_COMPLETED, Mockery::type( 'string' ), false );

		// maxProducts を大きく取り、走査済み件数がページ上限を下回る「最終ページ」経路にする。
		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 200 );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * レビュー Major 1 の核心シナリオ（実バグの回帰テスト）: 最終ページ
	 * （走査件数 < maxProducts）に到達していても、バッチ投入の失敗（重複ではない）を
	 * 完走として扱ってはならない。修正前は `enqueueBatch()` の戻り値を見ずにカーソルを
	 * 消して完走時刻を記録していたため、この listing は次回の定期 sweep（既定 3 時間後）
	 * まで更新されなかった。
	 */
	public function test_sweep_最終ページでも投入失敗を完走として扱わない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		// 走査件数(1) < maxProducts(200) ＝ 修正前なら「最終ページ＝完走」と判定される条件。
		WP_Mock::userFunction( 'get_posts' )->once()->andReturn( array( 10 ) );
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 10 )->andReturn(
			$this->product(
				10,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e1',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
							),
						),
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 0 );
		WP_Mock::userFunction( 'as_has_scheduled_action' )->once()->andReturn( false );

		// 完走扱いにはならない。クリアも完走時刻記録も起きず、未投入だった商品
		// post_id=10 の手前である 9 をカーソルとして保存する。
		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 9, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep( 200 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * レビュー Major 2: 完全バッチ（main loop 内で BATCH_SIZE 到達により流すもの）だけが
	 * $depth を確認しており、ループ終了後に流す端数バッチ（BATCH_SIZE 未満のまま残った
	 * bucket）は queue_depth_cap を再確認していなかった。残り容量が 1 件しか無いのに
	 * rakuten・dmm 2 account 分の端数バッチが両方投入されると cap を超える。
	 *
	 * cap=1・開始 depth=0 の状態で rakuten の端数バッチ（1 件）を投入すると depth が
	 * 1 になり cap に到達するため、続く dmm の端数バッチは as_schedule_single_action へ
	 * 到達せず、その最初の商品（11）の手前（10）へカーソルが巻き戻る。
	 */
	public function test_sweep_端数バッチはqueue_depth_capを再確認して超過分は投入しない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings( array( 'queue_depth_cap' => 1 ) );
		$this->stubQueueDepth( 0 ); // 開始時点は空。
		$this->stubFilterCleanup();
		$this->stubTwoPlatforms();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		WP_Mock::userFunction( 'get_posts' )->once()->andReturn( array( 10, 11 ) );

		$stale = gmdate( 'c', time() - 25 * 3600 );
		$repo  = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 10 )->andReturn(
			$this->product(
				10,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e10',
								'last_fetched_at' => $stale,
							),
						),
					),
				)
			)
		);
		$repo->shouldReceive( 'find' )->once()->with( 11 )->andReturn(
			$this->product(
				11,
				array(
					array(
						'platform'    => 'dmm-books',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e11',
								'last_fetched_at' => $stale,
							),
						),
					),
				)
			)
		);

		// rakuten の端数バッチ（1 件・post_id=10）だけが投入され、depth が cap(1) に達する。
		// dmm 分の呼び出しがあれば「一致する期待が無い」として WP_Mock が検出するため、
		// ここでの ->once()->with(...) が「dmm は as_schedule_single_action に到達しない」
		// ことの検証を兼ねる。
		WP_Mock::userFunction( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'rakuten',
					'items'   => array(
						array(
							'post_id'  => 10,
							'platform' => 'rakuten-kobo',
						),
					),
				),
				'affilicard-rakuten',
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 701 );

		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 10, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		$maintenance = new QueueMaintenance(
			$repo,
			new Enqueuer(),
			$this->registryWithDmm(),
			new SweepCursor(),
			depthCap: 1
		);

		$result = $maintenance->sweep( 200 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * CodeRabbit レビュー Major: 完全バッチ（main loop 内で BATCH_SIZE 到達により
	 * その場で flush するもの）は、端数バッチと異なり flushBucket() 呼び出し前に
	 * queue_depth_cap を確認していなかった。ループ先頭の cap チェックは次の商品に
	 * 到達するまで働かないため、1 商品が複数 account（例: 楽天・DMM）の listing を
	 * 持つ場合、同じ商品を処理している最中に 2 回目の flushBucket() が cap 超過後も
	 * 実行されてしまう。
	 *
	 * cap=1・開始 depth=0・両 account ともバッチサイズ 1（filter で強制）にし、1 商品
	 * （id=10）に楽天・DMM 両方の stale な自動 listing を持たせる。楽天の listing が
	 * 先に処理され flush で depth が cap(1) に到達するため、続く DMM の listing は
	 * （修正後は）as_schedule_single_action へ到達せず、その開始商品（10）の手前
	 * （9）へカーソルが巻き戻る。
	 */
	public function test_sweep_完全バッチもqueue_depth_capを再確認して超過分は投入しない(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings( array( 'queue_depth_cap' => 1 ) );
		$this->stubQueueDepth( 0 ); // 開始時点は空。
		$this->stubFilterCleanup();
		$this->stubTwoPlatforms();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		// 既定の算出結果（time limit 30・安全マージン 5）は楽天 22 件・DMM 25 件。
		// どちらもバッチサイズ 1 に強制し、1 件目の listing で即座に flush 条件を満たす
		// ようにする。
		WP_Mock::onFilter( 'affilicard_refresh_batch_size' )->with( 22, 'rakuten' )->reply( 1 );
		WP_Mock::onFilter( 'affilicard_refresh_batch_size' )->with( 25, 'dmm' )->reply( 1 );

		WP_Mock::userFunction( 'get_posts' )->once()->andReturn( array( 10 ) );

		$stale = gmdate( 'c', time() - 25 * 3600 );
		$repo  = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 10 )->andReturn(
			$this->product(
				10,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e10r',
								'last_fetched_at' => $stale,
							),
						),
					),
					array(
						'platform'    => 'dmm-books',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e10d',
								'last_fetched_at' => $stale,
							),
						),
					),
				)
			)
		);

		// 楽天の完全バッチ（1 件・post_id=10）だけが投入され、depth が cap(1) に達する。
		// DMM 分の呼び出しがあれば「一致する期待が無い」として WP_Mock が検出するため、
		// ここでの ->once()->with(...) が「DMM は as_schedule_single_action に到達しない」
		// ことの検証を兼ねる。
		WP_Mock::userFunction( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'rakuten',
					'items'   => array(
						array(
							'post_id'  => 10,
							'platform' => 'rakuten-kobo',
						),
					),
				),
				'affilicard-rakuten',
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 801 );

		WP_Mock::userFunction( 'update_option' )->once()->with( SweepCursor::OPTION_KEY, 9, false );
		WP_Mock::userFunction( 'delete_option' )->never();

		$maintenance = new QueueMaintenance(
			$repo,
			new Enqueuer(),
			$this->registryWithDmm(),
			new SweepCursor(),
			depthCap: 1
		);

		$result = $maintenance->sweep( 200 );

		$this->assertFalse( $result );
		$this->assertConditionsMet();
	}

	/**
	 * 設計要点 5: 棚卸し対象の商品は listing 単位ではなく商品単位で丸ごと除外する
	 * （PlatformConfig::find 等、listing ループに一切到達しない）。
	 */
	public function test_sweep_棚卸し対象の商品は商品単位でスキップする(): void {
		$this->stubCursor( 0 );
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 20 ) );

		// stocktake_enabled=true・stocktake_days=1、最終掲載日は無し（get_post_meta=''）→
		// 棚卸し基準日（epoch 0）にフォールバックし、1 日を大きく過ぎているので棚卸し対象。
		WP_Mock::userFunction( 'get_option' )
			->with( GeneralSettings::OPTION_KEY, array() )
			->andReturn(
				array(
					'queue_depth_cap'   => 500,
					'stocktake_enabled' => true,
					'stocktake_days'    => 1,
				)
			);
		WP_Mock::userFunction( 'get_option' )
			->with( PluginUpgrade::OPTION_STOCKTAKE_BASELINE, '' )
			->andReturn( gmdate( 'c', 0 ) );
		WP_Mock::userFunction( 'get_post_meta' )->andReturn( '' );
		$this->stubQueueDepth( 0 );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 20 )->andReturn(
			$this->product(
				20,
				array(
					array(
						'platform'        => 'rakuten-kobo',
						'enabled'         => true,
						'update_mode'     => 'auto',
						'auto_update'     => true,
						'external_id'     => 'e1',
						'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
					),
				)
			)
		);

		// PlatformConfig::find に到達しない＝listing ループへ入っていないことの傍証。
		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		WP_Mock::userFunction( 'delete_option' )->once()->with( SweepCursor::OPTION_KEY );
		WP_Mock::userFunction( 'update_option' )
			->once()
			->with( QueueMaintenance::OPTION_LAST_COMPLETED, Mockery::type( 'string' ), false );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Ruling 2: QueueMaintenance のコンストラクタが $sweepLeadSeconds を受け取り、
	 * PriceFreshness::needsRefetch に渡す。既定 0（前倒しなし）では TTL 内の listing は
	 * 再取得されない。
	 */
	public function test_sweepLeadSecondsが既定0のときは表示TTLどおりに判定する(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 30 ) );
		$this->stubRakutenPlatform(); // priceTtlHours=24 → ttl=86400
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		// age=85000s。lead=0 のときの閾値は ttl=86400 のため、まだ再取得不要。
		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 30 )->andReturn(
			$this->product(
				30,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e1',
								'last_fetched_at' => gmdate( 'c', time() - 85000 ),
							),
						),
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->never();

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Ruling 2（続き）: $sweepLeadSeconds を明示的に渡すと、同じ age でも表示 TTL より
	 * 前倒しで再取得対象になる（PriceFreshness::needsRefetch の閾値が下がるため）。
	 */
	public function test_sweepLeadSecondsを渡すと表示期限より前倒しで再取得対象になる(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 31 ) );
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		// 同じ age=85000s でも lead=3600 を渡すと閾値が 82800 に下がり再取得対象になる。
		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 31 )->andReturn(
			$this->product(
				31,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							array(
								'external_id'     => 'e1',
								'last_fetched_at' => gmdate( 'c', time() - 85000 ),
							),
						),
					),
				)
			)
		);

		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 900 );

		$maintenance = new QueueMaintenance(
			$repo,
			new Enqueuer(),
			$this->registry(),
			new SweepCursor(),
			new StocktakePolicy(),
			3600
		);

		$this->assertTrue( $maintenance->sweep() );
		$this->assertConditionsMet();
	}

	/** affilicard_general option を retention 値でスタブする。 */
	private function stubRetention( int $doneHours, int $failedDays ): void {
		WP_Mock::userFunction( 'get_option' )
			->with( GeneralSettings::OPTION_KEY, array() )
			->andReturn(
				array(
					'retention_done_hours'  => $doneHours,
					'retention_failed_days' => $failedDays,
				)
			);
	}

	/**
	 * spec §4-1 Important 2: バッチサイズは AS の `action_scheduler_queue_runner_time_limit`
	 * フィルタ（既定 30 秒。AS 自身も同じフィルタを適用する）から安全マージン 5 秒を引いた
	 * 実効秒数を、account の実効レート間隔（楽天 1.1s）で割って算出する。フィルタで
	 * time limit を 15 秒に引き下げると、実効 10 秒 ÷ 1.1s = floor(9.09) = 9 件で
	 * flush されるようになる（既定の 22 件より小さい）。
	 */
	public function test_sweep_バッチサイズはtime_limitフィルタから算出される(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		WP_Mock::onFilter( 'action_scheduler_queue_runner_time_limit' )
			->with( 30 )
			->reply( 15 );

		WP_Mock::userFunction( 'get_posts' )->andReturn( range( 1, 9 ) );

		$stale = gmdate( 'c', time() - 25 * 3600 );
		$repo  = Mockery::mock( ProductRepositoryInterface::class );
		foreach ( range( 1, 9 ) as $id ) {
			$repo->shouldReceive( 'find' )->once()->with( $id )->andReturn(
				$this->product(
					$id,
					array(
						array(
							'platform'    => 'rakuten-kobo',
							'enabled'     => true,
							'update_mode' => 'auto',
							'auto_update' => true,
							'offers'      => array(
								array(
									'external_id'     => 'e' . $id,
									'last_fetched_at' => $stale,
								),
							),
						),
					)
				)
			);
		}

		// 9 件たまったところで 1 回だけバッチ投入する（time limit 15 秒 → 実効 10 秒 ÷ 1.1s = 9 件）。
		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 600 );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * spec §4-1 Important 2 / §8-2: 算出結果は `affilicard_refresh_batch_size`
	 * フィルタで上書き可能。既定なら 2 件は末尾で 1 回のバッチにまとめられるところ、
	 * フィルタでバッチサイズを 1 に強制すると 1 件ごとに個別のバッチジョブへ分割される
	 * ——コードリリース無しで安全マージンを調整できることの回帰テスト。
	 */
	public function test_sweep_バッチサイズはaffilicard_refresh_batch_sizeフィルタで上書きできる(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		// 既定の算出結果（time limit 30・安全マージン 5・楽天 1.1s）は 22 件。
		WP_Mock::onFilter( 'affilicard_refresh_batch_size' )
			->with( 22, 'rakuten' )
			->reply( 1 );

		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 41, 42 ) );

		$stale = gmdate( 'c', time() - 25 * 3600 );
		$repo  = Mockery::mock( ProductRepositoryInterface::class );
		foreach ( array( 41, 42 ) as $id ) {
			$repo->shouldReceive( 'find' )->once()->with( $id )->andReturn(
				$this->product(
					$id,
					array(
						array(
							'platform'    => 'rakuten-kobo',
							'enabled'     => true,
							'update_mode' => 'auto',
							'auto_update' => true,
							'offers'      => array(
								array(
									'external_id'     => 'e' . $id,
									'last_fetched_at' => $stale,
								),
							),
						),
					)
				)
			);
		}

		WP_Mock::userFunction( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'rakuten',
					'items'   => array(
						array(
							'post_id'  => 41,
							'platform' => 'rakuten-kobo',
						),
					),
				),
				'affilicard-rakuten',
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 601 );
		WP_Mock::userFunction( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'rakuten',
					'items'   => array(
						array(
							'post_id'  => 42,
							'platform' => 'rakuten-kobo',
						),
					),
				),
				'affilicard-rakuten',
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 602 );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/** affilicard_platforms option を amazon-kindle（自動取得に切り替え済み）1件で stub する。 */
	private function stubAmazonPlatform(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( \Affilicard\Platform\PlatformConfig::OPTION_KEY, array() )
			->andReturn(
				array(
					array(
						'code'          => 'amazon-kindle',
						'name'          => 'Amazon Kindle',
						'provider'      => 'amazon-creators',
						'displayOrder'  => 2,
						'enabled'       => true,
						'priceTtlHours' => 24,
					),
				)
			);
	}

	private function amazonRegistry(): ProviderRegistry {
		$registry = new ProviderRegistry();
		$registry->register( new \Affilicard\Provider\Amazon\AmazonProvider() );
		return $registry;
	}

	public function test_sweep_まとめ取得できるProviderはバッチサイズにmaxBatchSizeを掛ける(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		$this->stubAmazonPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		// time limit 30・安全マージン 5・1.1s で 22 件、まとめ取得（10 件/リクエスト）で ×10＝220 件。
		// 掛けた値がフィルタに渡ることを、フィルタで 1 に落として個別バッチになることで確かめる。
		WP_Mock::onFilter( 'affilicard_refresh_batch_size' )
			->with( 220, 'amazon' )
			->reply( 1 );

		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 41, 42 ) );

		$stale = gmdate( 'c', time() - 25 * 3600 );
		$repo  = Mockery::mock( ProductRepositoryInterface::class );
		foreach ( array( 41, 42 ) as $id ) {
			$repo->shouldReceive( 'find' )->once()->with( $id )->andReturn(
				$this->product(
					$id,
					array(
						array(
							'platform'    => 'amazon-kindle',
							'enabled'     => true,
							'update_mode' => 'auto',
							'auto_update' => true,
							'offers'      => array(
								array(
									'external_id'     => 'e' . $id,
									'last_fetched_at' => $stale,
								),
							),
						),
					)
				)
			);
		}

		WP_Mock::userFunction( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'amazon',
					'items'   => array(
						array(
							'post_id'  => 41,
							'platform' => 'amazon-kindle',
						),
					),
				),
				'affilicard-amazon',
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 601 );
		WP_Mock::userFunction( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				Enqueuer::HOOK_REFRESH_BATCH,
				array(
					'account' => 'amazon',
					'items'   => array(
						array(
							'post_id'  => 42,
							'platform' => 'amazon-kindle',
						),
					),
				),
				'affilicard-amazon',
				true,
				Enqueuer::PRIORITY_SWEEP
			)
			->andReturn( 602 );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->amazonRegistry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	public function test_registerRetentionFilters_completedとfailedの両フィルタを登録する(): void {
		WP_Mock::expectFilterAdded(
			'action_scheduler_retention_period',
			array( QueueMaintenance::class, 'doneRetentionSeconds' )
		);
		WP_Mock::expectFilterAdded(
			'action_scheduler_retention_period_for_failed',
			array( QueueMaintenance::class, 'failedRetentionSeconds' )
		);

		QueueMaintenance::registerRetentionFilters();

		$this->assertConditionsMet();
	}

	public function test_doneRetentionSeconds_retention_done_hoursを秒に変換して返す(): void {
		$this->stubRetention( 48, 7 );

		$this->assertSame( 48 * HOUR_IN_SECONDS, QueueMaintenance::doneRetentionSeconds() );
	}

	public function test_failedRetentionSeconds_retention_failed_daysを秒に変換して返す(): void {
		$this->stubRetention( 24, 10 );

		$this->assertSame( 10 * DAY_IN_SECONDS, QueueMaintenance::failedRetentionSeconds() );
	}

	/**
	 * v4.0.0: QueueMaintenance::sweep() を post_id=100・listings=$listings の1商品に対して
	 * 走らせ、バッチ投入（enqueueBatch → as_schedule_single_action）された listing の
	 * platform コードを配列で返す。fallback_on_terminal は $fallbackEnabled（既定 true）。
	 *
	 * @param list<array<string, mixed>> $listings
	 * @return list<string>
	 */
	private function sweepAndCollectEnqueued( array $listings, int $now, bool $fallbackEnabled = true ): array {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings( array( 'fallback_on_terminal' => $fallbackEnabled ) );
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 100 ) );
		$this->stubRakutenPlatform();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 100 )->andReturn( $this->product( 100, $listings ) );

		$enqueued = array();
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturnUsing(
			function ( $timestamp, $hook, $args ) use ( &$enqueued ) {
				foreach ( (array) ( $args['items'] ?? array() ) as $item ) {
					if ( isset( $item['platform'] ) ) {
						$enqueued[] = (string) $item['platform'];
					}
				}
				return 1;
			}
		);

		( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		return $enqueued;
	}

	/**
	 * v4.0.0: 掃引の鮮度判定（PriceFreshness::needsRefetch）は listing 自身ではなく
	 * OfferSelector が選んだ購入リンク（表示中の offer）を見る。先頭（display_order 最小・
	 * 表示中）が stale なら、後続（非表示）がどれだけ新しくても再取得対象になる。
	 *
	 * $now は実時計（time()）を基準にする。sweep() 内部の鮮度判定も同じ実時計（time()）で
	 * 行われるため、固定タイムスタンプを使うとテスト実行時刻とずれて判定が壊れる。
	 */
	public function test_掃引の鮮度判定は選択された購入リンクを見る(): void {
		$now      = time();
		$listings = array(
			array(
				'platform'    => 'rakuten-kobo',
				'enabled'     => true,
				'auto_update' => true,
				'offers'      => array(
					array(
						'display_order'   => 10,
						'external_id'     => 'shown',
						'regular_url'     => 'https://example.test/a',
						'last_fetched_at' => gmdate( 'c', $now - 30 * 3600 ),
					),
					array(
						'display_order'   => 100,
						'external_id'     => 'hidden',
						'regular_url'     => 'https://example.test/b',
						'last_fetched_at' => gmdate( 'c', $now ),
					),
				),
			),
		);

		$enqueued = $this->sweepAndCollectEnqueued( $listings, $now );

		$this->assertSame( array( 'rakuten-kobo' ), $enqueued );
	}

	/**
	 * v4.6.0: バージョン違い（variant_label）はバージョンごとに 1 件ずつ更新する。2 つ目のバージョンが
	 * 古ければ、1 つ目が新しくても積む（積まないと 2 つ目の価格が 24 時間で消える）。
	 */
	public function test_掃引はどれか1つのバージョンが古ければ投入する(): void {
		$now      = time();
		$listings = array(
			array(
				'platform'    => 'rakuten-kobo',
				'enabled'     => true,
				'auto_update' => true,
				'offers'      => array(
					array(
						'display_order'   => 100,
						'external_id'     => 'theatrical',
						'variant_label'   => '劇場公開版',
						'last_fetched_at' => gmdate( 'c', $now ),
					),
					array(
						'display_order'   => 100,
						'external_id'     => 'extended',
						'variant_label'   => 'エクステンデッド版',
						'last_fetched_at' => gmdate( 'c', $now - 30 * 3600 ),
					),
				),
			),
		);

		$this->assertSame( array( 'rakuten-kobo' ), $this->sweepAndCollectEnqueued( $listings, $now ) );

		// 両方とも新しければ積まない。
		$listings[0]['offers'][1]['last_fetched_at'] = gmdate( 'c', $now );
		$this->assertSame( array(), $this->sweepAndCollectEnqueued( $listings, $now ) );
	}

	/** 選択された購入リンク（先頭・表示中）自体が鮮度内なら投入しない。 */
	public function test_選択された購入リンクが新しければ投入しない(): void {
		$now      = time();
		$listings = array(
			array(
				'platform'    => 'rakuten-kobo',
				'enabled'     => true,
				'auto_update' => true,
				'offers'      => array(
					array(
						'display_order'   => 10,
						'external_id'     => 'shown',
						'regular_url'     => 'https://example.test/a',
						'last_fetched_at' => gmdate( 'c', $now ),
					),
				),
			),
		);

		$this->assertSame( array(), $this->sweepAndCollectEnqueued( $listings, $now ) );
	}

	/**
	 * fallback_on_terminal が OFF のときは、先頭が terminal（恒久失敗）でも OfferSelector は
	 * 先頭を選び続ける（spec §7-2 (b)）。先頭自体が鮮度内なら、後続がどれだけ古くても
	 * 表示されない購入リンクの鮮度は見ず、更新は止まる。
	 */
	public function test_設定OFFで先頭がterminalなら更新が止まる(): void {
		$now      = time();
		$listings = array(
			array(
				'platform'    => 'rakuten-kobo',
				'enabled'     => true,
				'auto_update' => true,
				'offers'      => array(
					array(
						'display_order'   => 10,
						'external_id'     => 'dead',
						'regular_url'     => 'https://example.test/dead',
						'fetch_status'    => 'terminal',
						'last_fetched_at' => gmdate( 'c', $now ),
					),
					array(
						'display_order'   => 100,
						'external_id'     => 'alive',
						'regular_url'     => 'https://example.test/alive',
						'last_fetched_at' => gmdate( 'c', $now - 30 * 3600 ),
					),
				),
			),
		);

		// 先頭（terminal・取得したて）が対象なので投入されない。後続の古さは見ない。
		$this->assertSame( array(), $this->sweepAndCollectEnqueued( $listings, $now, false ) );
	}

	/**
	 * B: 移行前の flat な listing（offers キーを持たず、取得結果フィールドが listing 直下に
	 * 並ぶ v3 以前の形）も掃引の対象にする。
	 *
	 * offers を直接読むと、移行バッチが止まっているインストールでは該当商品が掃引から
	 * 恒久的に外れ、自動更新が二度と走らない。読み取り側と同じ
	 * LegacyOffer::offersWithFallback() を通して判定する。
	 */
	public function test_sweep_移行前のflat_listingもフォールバックして投入する(): void {
		$now      = time();
		$listings = array(
			array(
				'platform'        => 'rakuten-kobo',
				'enabled'         => true,
				'auto_update'     => true,
				'external_id'     => 'flat-1',
				'regular_url'     => 'https://example.test/flat',
				'last_fetched_at' => gmdate( 'c', $now - 30 * 3600 ), // TTL=24h 超過
			),
		);

		$this->assertSame( array( 'rakuten-kobo' ), $this->sweepAndCollectEnqueued( $listings, $now ) );
	}

	/**
	 * B: フォールバックしても鮮度のゲートはそのまま効く。flat な listing でも
	 * last_fetched_at が TTL 内なら投入しない（フォールバックが「全部投入する」に
	 * ならないことの対照）。
	 */
	public function test_sweep_移行前のflat_listingでも鮮度内なら投入しない(): void {
		$now      = time();
		$listings = array(
			array(
				'platform'        => 'rakuten-kobo',
				'enabled'         => true,
				'auto_update'     => true,
				'external_id'     => 'flat-1',
				'regular_url'     => 'https://example.test/flat',
				'last_fetched_at' => gmdate( 'c', $now ),
			),
		);

		$this->assertSame( array(), $this->sweepAndCollectEnqueued( $listings, $now ) );
	}

	/**
	 * C: give-up マーカーは (post_id, platform) 単位でしか立たないため、恒久失敗した
	 * 購入リンク A のマーカーが、繰り上げた別の購入リンク B にまで効いてしまっていた。
	 * B は一度も失敗していないのに TTL（3日）のあいだ掃引から外れる。マーカーは
	 * 「今使う購入リンク自身が terminal のとき」だけ効かせる
	 * （{@see \Affilicard\Queue\RefreshHandler::isGivenUp()}）。
	 */
	public function test_sweep_giveup中でも繰り上げた別の購入リンクは投入する(): void {
		$this->stubCursor( 0 );
		$this->stubGeneralSettings();
		$this->stubQueueDepth( 0 );
		$this->stubFilterCleanup();
		$this->stubCompletion();
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 17 ) );
		$this->stubRakutenPlatform();

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->once()->with( 17 )->andReturn(
			$this->product(
				17,
				array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'auto',
						'auto_update' => true,
						'offers'      => array(
							// 恒久失敗した購入リンク（give-up マーカーの原因）。後ろへ回した。
							array(
								'display_order'   => 100,
								'external_id'     => 'gone',
								'regular_url'     => 'https://example.test/g',
								'fetch_status'    => 'terminal',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
							),
							// 先頭へ繰り上げた購入リンク。一度も失敗していない。
							array(
								'display_order'   => 10,
								'external_id'     => 'promoted',
								'regular_url'     => 'https://example.test/p',
								'last_fetched_at' => gmdate( 'c', time() - 25 * 3600 ),
							),
						),
					),
				)
			)
		);

		WP_Mock::userFunction( 'get_transient' )
			->with( 'affilicard_refresh_gaveup_17_rakuten-kobo' )
			->andReturn( 1 );
		WP_Mock::userFunction( 'as_schedule_single_action' )->once()->andReturn( 200 );

		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor() ) )->sweep();

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * 鮮度を数える掃引の option（カーソル・集計・記録・設定・プラットフォーム）を、テストの中だけの保存先で
	 * 読み書きする。sweep() を何回か続けて呼ぶテストで、前の呼び出しが残したものを次が読む。
	 *
	 * @param list<array<string, mixed>> $platforms
	 */
	private function stubFreshnessStore( array $platforms ): void {
		$this->stubOptions();
		$this->options[ \Affilicard\Platform\PlatformConfig::OPTION_KEY ] = $platforms;
		$this->options[ GeneralSettings::OPTION_KEY ]                     = array(
			'queue_depth_cap'   => 500,
			'stocktake_enabled' => false,
		);
		$this->stubFilterCleanup();
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );
	}

	/** @return array<string, mixed> 楽天Kobo（account=rakuten・priceTtlHours=24）の設定。 */
	private static function rakutenPlatform( bool $enabled = true ): array {
		return array(
			'code'          => 'rakuten-kobo',
			'name'          => '楽天Kobo',
			'provider'      => 'rakuten-kobo',
			'displayOrder'  => 3,
			'enabled'       => $enabled,
			'priceTtlHours' => 24,
		);
	}

	/**
	 * FreshnessTally を渡して 1 回 sweep し、保存先を返す。
	 *
	 * @param array<int, list<array<string, mixed>>> $listingsByPostId
	 * @param array<string, mixed>|null              $tallyState 掃引の前に保存されていた集計
	 * @return array<string, mixed>
	 */
	private function sweepWithFreshness( array $listingsByPostId, ?array $tallyState = null, bool $platformEnabled = true ): array {
		$this->stubFreshnessStore( array( self::rakutenPlatform( $platformEnabled ) ) );
		if ( null !== $tallyState ) {
			$this->options[ FreshnessTally::OPTION_KEY ] = $tallyState;
		}
		$this->stubQueueDepth( 0 );
		WP_Mock::userFunction( 'get_posts' )->andReturn( array_keys( $listingsByPostId ) );
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturn( 1 );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		foreach ( $listingsByPostId as $id => $listings ) {
			$repo->shouldReceive( 'find' )->with( $id )->andReturn( $this->product( $id, $listings ) );
		}

		( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), freshness: new FreshnessTally() ) )->sweep();

		return $this->options;
	}

	/**
	 * @param array<string, mixed> $offer
	 * @return list<array<string, mixed>>
	 */
	private static function rakutenListing( array $offer ): array {
		return array(
			array(
				'platform'    => 'rakuten-kobo',
				'enabled'     => true,
				'update_mode' => 'auto',
				'auto_update' => true,
				'offers'      => array(
					array_merge(
						array(
							'external_id'     => 'deadbeef01',
							'price'           => '500',
							'last_fetched_at' => gmdate( 'c', time() - 3600 ),
						),
						$offer
					),
				),
			),
		);
	}

	/**
	 * @return array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, max_gap_seconds: int|null, last_pass_at: int}|null
	 */
	private function freshnessRow( string $account ): ?array {
		return $this->options[ PriceFreshnessLog::OPTION_PREFIX . $account ][ wp_date( 'Y-m-d', time() ) ] ?? null;
	}

	public function test_sweep_周回が終わったら価格を出せない購入リンクの数を記録する(): void {
		$now = time();
		$this->sweepWithFreshness(
			array(
				10 => self::rakutenListing( array( 'last_verified_at' => gmdate( 'c', $now - 3600 ) ) ),
				11 => self::rakutenListing( array( 'last_verified_at' => gmdate( 'c', $now - 30 * 3600 ) ) ),
				// 取得を試したのに一度も確かめられていない購入リンクも鮮度切れ。
				12 => self::rakutenListing( array() ),
				// まだ一度も価格を確かめておらず取得も試していない（公開した直後など）購入リンクは、鮮度切れと分けて数える。
				13 => self::rakutenListing( array( 'last_fetched_at' => '' ) ),
				// 外から価格と確かめた時刻を書いて登録した購入リンク（取得の時刻は空）も、期限を過ぎたら鮮度切れ。
				17 => self::rakutenListing(
					array(
						'last_fetched_at'  => '',
						'last_verified_at' => gmdate( 'c', $now - 30 * 3600 ),
					)
				),
				// 確かめた時刻が読めない値の購入リンクは、価格を出せないので鮮度切れ（未取得ではない）。
				18 => self::rakutenListing(
					array(
						'last_fetched_at'  => '',
						'last_verified_at' => 'not-a-date',
					)
				),
				// 恒久失敗（ストアから消えた）・自動取得の対象外（設定の問題）は数えない。
				14 => self::rakutenListing(
					array(
						'fetch_status'     => 'terminal',
						'last_verified_at' => gmdate( 'c', $now - 30 * 3600 ),
					)
				),
				15 => self::rakutenListing( array( 'fetch_status' => 'unsupported' ) ),
				// 手動の listing は自動更新の対象外なので数えない。
				16 => array(
					array(
						'platform'    => 'rakuten-kobo',
						'enabled'     => true,
						'update_mode' => 'manual',
						'offers'      => array( array( 'price' => '100' ) ),
					),
				),
			),
			array( 'last_pass_start_by_account' => array( 'rakuten' => $now - 3 * 3600 ) )
		);

		$row = $this->freshnessRow( 'rakuten' );
		$this->assertNotNull( $row );
		$this->assertSame( 1, $row['passes'] );
		$this->assertSame( 6, $row['offers_max'] );
		$this->assertSame( 4, $row['stale_max'] );
		$this->assertSame( 1, $row['unfetched_max'] );
		// 周回ごとの記録にも、この周回の数（未取得は 13 だけ。鮮度切れは 11・12・17・18）と始まり・終わりを残す。
		$pass = PriceFreshnessLog::passes( 'rakuten', time() )[0];
		$this->assertSame( array( 6, 4, 1 ), array( $pass['offers'], $pass['stale'], $pass['unfetched'] ) );
		$this->assertLessThanOrEqual( $pass['ended_at'], $pass['started_at'] );
		$this->assertEqualsWithDelta( time(), $pass['ended_at'], 5 );
		$this->assertEqualsWithDelta( 3 * 3600, $row['max_gap_seconds'], 5 );
		$this->assertSame( 0, $this->options[ FreshnessTally::OPTION_KEY ]['counted_through'] );
	}

	public function test_sweep_止めているaccountの商品も鮮度を数える(): void {
		$this->pauseOptions[ AccountPause::OPTION_PREFIX . 'rakuten' ] = array(
			'until'  => time() + 3600,
			'reason' => AccountPause::REASON_NOT_ELIGIBLE,
			'since'  => time() - 30 * 3600,
			'streak' => 5,
		);

		$this->sweepWithFreshness(
			array( 10 => self::rakutenListing( array( 'last_verified_at' => gmdate( 'c', time() - 30 * 3600 ) ) ) )
		);

		$row = $this->freshnessRow( 'rakuten' );
		$this->assertSame( 1, $row['stale_max'] );
		// 初めての周回なので、前の周回からの間隔は分からない。
		$this->assertNull( $row['max_gap_seconds'] );
	}

	public function test_sweep_無効にしたプラットフォームの購入リンクはカードに出ないので数えない(): void {
		$this->sweepWithFreshness(
			array( 10 => self::rakutenListing( array( 'last_verified_at' => gmdate( 'c', time() - 30 * 3600 ) ) ) ),
			null,
			false
		);

		$this->assertNull( $this->freshnessRow( 'rakuten' ) );
	}

	public function test_sweep_周回の途中なら記録せず集計と続きの位置を持ち越す(): void {
		$this->stubFreshnessStore( array( self::rakutenPlatform() ) );
		$this->stubQueueDepth( 0 );
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 10 ) );
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturn( 1 );
		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'find' )->with( 10 )->andReturn(
			$this->product( 10, self::rakutenListing( array( 'last_verified_at' => gmdate( 'c', time() - 30 * 3600 ) ) ) )
		);

		// maxProducts=1 で 1 件読んだので、続きがある（未完走）。
		$result = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), freshness: new FreshnessTally() ) )->sweep( 1 );

		$this->assertFalse( $result );
		$tallyState = $this->options[ FreshnessTally::OPTION_KEY ];
		// 周回が始まった時刻（この掃引を呼んだ時刻）を残す。
		$this->assertEqualsWithDelta( time(), $tallyState['pass_started_at'], 5 );
		unset( $tallyState['pass_started_at'] );
		$this->assertSame(
			array(
				'counted_through'            => 10,
				'accounts'                   => array(
					'rakuten' => array(
						'offers'    => 1,
						'stale'     => 1,
						'unfetched' => 0,
					),
				),
				'last_pass_start_by_account' => array(),
				'next_cursor'                => 10,
				'partial'                    => false,
			),
			$tallyState
		);
		$this->assertSame( 10, $this->options[ SweepCursor::OPTION_KEY ] );
		$this->assertNull( $this->freshnessRow( 'rakuten' ) );
	}

	/**
	 * 鮮度切れの購入リンク（自動更新・楽天Kobo）を持つ商品を返すリポジトリ。
	 *
	 * @param list<int> $ids
	 */
	private function staleProductsRepo( array $ids ): ProductRepositoryInterface {
		$repo = Mockery::mock( ProductRepositoryInterface::class );
		foreach ( $ids as $id ) {
			$repo->shouldReceive( 'find' )->with( $id )->andReturn(
				$this->product(
					$id,
					self::rakutenListing(
						array(
							'external_id'      => 'e' . $id,
							'last_fetched_at'  => gmdate( 'c', time() - 25 * 3600 ),
							'last_verified_at' => gmdate( 'c', time() - 30 * 3600 ),
						)
					)
				)
			);
		}
		return $repo;
	}

	public function test_sweep_投入に失敗して巻き戻した商品は次の呼び出しで二重に数えない(): void {
		$this->stubFreshnessStore( array( self::rakutenPlatform() ) );
		$this->stubQueueDepth( 0 );
		// 1 回目は 10・11 を読み（maxProducts=2 なので続きがある）、端数バッチの投入に失敗して 9 へ巻き戻す。
		// 2 回目は 9 の続きから 10・11 を読み直し、投入に成功して周回を終える。
		WP_Mock::userFunction( 'get_posts' )->andReturnValues( array( array( 10, 11 ), array( 10, 11 ) ) );
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturnValues( array( 0, 1 ) );
		WP_Mock::userFunction( 'as_has_scheduled_action' )->andReturn( false );
		$repo = $this->staleProductsRepo( array( 10, 11 ) );

		$first = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), freshness: new FreshnessTally() ) )->sweep( 2 );
		$this->assertFalse( $first );
		$this->assertSame( 9, $this->options[ SweepCursor::OPTION_KEY ] );

		$second = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), freshness: new FreshnessTally() ) )->sweep( 3 );
		$this->assertTrue( $second );

		$row = $this->freshnessRow( 'rakuten' );
		$this->assertSame( 2, $row['offers_max'] );
		$this->assertSame( 2, $row['stale_max'] );
	}

	public function test_sweep_上限で打ち切った商品は数えず_次の呼び出しで続きから数える(): void {
		$this->stubFreshnessStore( array( self::rakutenPlatform() ) );
		// 上限 1。1 回目は 22 件たまったところでバッチを 1 つ積み（BATCH_SIZE=22）、23 件目で打ち切る。
		// 2 回目はキューが空いて 23 件目から読む。
		WP_Mock::userFunction( 'as_get_scheduled_actions' )->andReturnValues( array( array(), array() ) );
		WP_Mock::userFunction( 'get_posts' )->andReturnValues( array( range( 1, 23 ), array( 23 ) ) );
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturn( 1 );
		$repo = $this->staleProductsRepo( range( 1, 23 ) );

		$first = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), depthCap: 1, freshness: new FreshnessTally() ) )->sweep( 200 );
		$this->assertFalse( $first );
		$this->assertSame( 22, $this->options[ SweepCursor::OPTION_KEY ] );
		$this->assertSame( 22, $this->options[ FreshnessTally::OPTION_KEY ]['counted_through'] );

		$second = ( new QueueMaintenance( $repo, new Enqueuer(), $this->registry(), new SweepCursor(), depthCap: 1, freshness: new FreshnessTally() ) )->sweep( 200 );
		$this->assertTrue( $second );

		$row = $this->freshnessRow( 'rakuten' );
		$this->assertSame( 23, $row['offers_max'] );
		$this->assertSame( 23, $row['stale_max'] );
	}

	public function test_sweep_周回の途中から数え始めたら_その周回は記録しない(): void {
		// 周回の途中（カーソル 50）でこの版に上げた。集計はまだ無い。
		$this->stubFreshnessStore( array( self::rakutenPlatform() ) );
		$this->options[ SweepCursor::OPTION_KEY ] = 50;
		$this->stubQueueDepth( 0 );
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 60 ) );
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturn( 1 );

		$result = ( new QueueMaintenance( $this->staleProductsRepo( array( 60 ) ), new Enqueuer(), $this->registry(), new SweepCursor(), freshness: new FreshnessTally() ) )->sweep();

		$this->assertTrue( $result );
		// 50 より手前の鮮度切れを数えていないので、1 周ぶんとして書かない（少なく出さない）。
		$this->assertNull( $this->freshnessRow( 'rakuten' ) );
		// 記録しなかった周回の時刻は、次の周回の間隔に使わない。
		$this->assertSame( array(), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );
	}

	public function test_sweep_鮮度を数えるときは別のワーカーが進めたカーソルを読み直す(): void {
		// 別のワーカーがカーソルと集計を 10 まで進めた。このリクエストのキャッシュには古いカーソル（5）が残っている。
		$this->stubFreshnessStore( array( self::rakutenPlatform() ) );
		$this->options[ SweepCursor::OPTION_KEY ]       = 10;
		$this->cachedOptions[ SweepCursor::OPTION_KEY ] = 5;
		$this->options[ FreshnessTally::OPTION_KEY ]    = array(
			'counted_through'            => 10,
			'accounts'                   => array(
				'rakuten' => array(
					'offers'    => 1,
					'stale'     => 1,
					'unfetched' => 0,
				),
			),
			'pass_started_at'            => time() - 600,
			'last_pass_start_by_account' => array(),
			'next_cursor'                => 10,
			'partial'                    => false,
		);
		$this->stubQueueDepth( 0 );
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 11 ) );
		WP_Mock::userFunction( 'as_schedule_single_action' )->andReturn( 1 );

		$result = ( new QueueMaintenance( $this->staleProductsRepo( array( 11 ) ), new Enqueuer(), $this->registry(), new SweepCursor(), freshness: new FreshnessTally() ) )->sweep();

		$this->assertTrue( $result );
		// 古いカーソルを読むと集計の続きの位置と食い違い、この周回を記録しなくなる。
		$this->assertSame( 2, $this->freshnessRow( 'rakuten' )['stale_max'] );
	}
}
