<?php
declare(strict_types=1);

namespace Affilicard\Util;

/**
 * option のリクエスト内キャッシュを捨てる。
 *
 * 別のワーカー（別のプロセス）が書いた option を読み直したいときに使う。永続オブジェクト
 * キャッシュが無いと、WP は「option が無い」ことまでリクエストの間覚えている（notoptions）ので、
 * 値と「無い」という記録の両方を捨てる。
 */
final class OptionCache {

	public static function forget( string $key ): void {
		wp_cache_delete( $key, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $key ] ) ) {
			unset( $notoptions[ $key ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}
}
