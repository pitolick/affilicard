<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Rest;

use Affilicard\PostType\ProductPostType;
use Affilicard\Rest\ListingsEditFilter;
use WP_Mock;
use WP_Mock\Tools\TestCase;
use WP_REST_Request;

/**
 * ブロックエディタ（コアの wp/v2 meta 経路）の保存でも、購入リンクの確認日（confirmed_on）を決める。
 */
final class ListingsEditFilterConfirmedDateTest extends TestCase {

	/** @var array<int, mixed> */
	private array $storedListings = array();

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		WP_Mock::userFunction( 'get_post_meta' )
			->andReturnUsing(
				function ( $post_id, $key = '', $single = false ) {
					return ProductPostType::META_LISTINGS === $key ? $this->storedListings : array();
				}
			);
		WP_Mock::userFunction( 'wp_date' )->andReturn( '2026-12-10' );
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $offer
	 * @return array<int, mixed>
	 */
	private function listings( array $offer ): array {
		return array(
			array(
				'platform' => 'u-next',
				'offers'   => array( $offer ),
			),
		);
	}

	private function request( array $listings ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wp/v2/affilicard_product/5' );
		$request->set_param( 'meta', array( ProductPostType::META_LISTINGS => $listings ) );
		return $request;
	}

	public function test_更新で足した購入リンクに今日を入れ_既存の確認日は引き継ぐ(): void {
		$kept                 = array(
			'external_id'  => 'SID1',
			'regular_url'  => 'https://video.unext.jp/title/SID1',
			'confirmed_on' => '2026-11-01',
		);
		$this->storedListings = $this->listings( $kept );

		$incoming = array(
			array(
				'platform' => 'u-next',
				'offers'   => array(
					array(
						'external_id' => 'SID1',
						'regular_url' => 'https://video.unext.jp/title/SID1',
					),
					array(
						'external_id' => 'SID2',
						'regular_url' => 'https://video.unext.jp/title/SID2',
					),
				),
			),
		);
		$request  = $this->request( $incoming );

		ListingsEditFilter::resetEditedOfferStatus( (object) array( 'ID' => 5 ), $request );

		$offers = $request->get_param( 'meta' )[ ProductPostType::META_LISTINGS ][0]['offers'];
		$this->assertSame( '2026-11-01', $offers[0]['confirmed_on'] );
		$this->assertSame( '2026-12-10', $offers[1]['confirmed_on'] );
	}

	public function test_新規作成の購入リンクに今日を入れる(): void {
		$request = $this->request(
			$this->listings(
				array(
					'external_id' => 'SID1',
					'regular_url' => 'https://video.unext.jp/title/SID1',
				)
			)
		);

		ListingsEditFilter::resetEditedOfferStatus( null, $request );

		$this->assertSame( '2026-12-10', $request->get_param( 'meta' )[ ProductPostType::META_LISTINGS ][0]['offers'][0]['confirmed_on'] );
	}
}
