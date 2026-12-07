<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bing Webmaster Tools : requêtes de la page (GetPageQueryStats).
 */
class QUINTESSIA_Source_Bing {

	const BASE = 'https://ssl.bing.com/webmaster/api.svc/json/';

	public static function enabled() {
		$o = QUINTESSIA_Settings::get();
		return $o['bing_enabled'] && $o['bing_key'] && $o['bing_site'];
	}

	private static function call( $method, array $params ) {
		$params['apikey'] = QUINTESSIA_Settings::get( 'bing_key' );
		$url              = self::BASE . $method . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		return QUINTESSIA_Util::http_json( 'GET', $url, array( 'Content-Type' => 'application/json; charset=utf-8' ) );
	}

	public static function test() {
		if ( ! self::enabled() ) {
			return array( 'ok' => false, 'off' => true, 'message' => 'Non configuré.' );
		}
		$r = self::call( 'GetUserSites', array() );
		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'message' => $r->get_error_message() );
		}
		$site  = untrailingslashit( QUINTESSIA_Settings::get( 'bing_site' ) );
		$found = false;
		foreach ( (array) ( $r['d'] ?? array() ) as $s ) {
			if ( untrailingslashit( $s['Url'] ?? '' ) === $site ) {
				$found = true;
			}
		}
		return array( 'ok' => $found, 'message' => $found ? 'Site trouvé dans le compte Bing.' : 'Clé valide, mais le site « ' . $site . ' » n\'est pas dans le compte (vérifier l\'URL exacte).' );
	}

	public static function collect( $post_id, $url, array $topics, $force = false ) {
		if ( ! self::enabled() ) {
			return array( 'active' => false, 'message' => 'Non configuré', 'candidates' => array() );
		}
		$ttl = (int) QUINTESSIA_Settings::get( 'cache_days' ) * DAY_IN_SECONDS;
		$res = QUINTESSIA_Util::cached( 'bing|' . $url, $ttl, function () use ( $url ) {
			return self::call( 'GetPageQueryStats', array(
				'siteUrl' => QUINTESSIA_Settings::get( 'bing_site' ),
				'page'    => wp_json_encode( $url ), // Format attendu : chaîne JSON entre guillemets.
			) );
		}, $force );
		if ( is_wp_error( $res ) ) {
			return array( 'active' => false, 'message' => $res->get_error_message(), 'candidates' => array() );
		}

		// L'API renvoie une ligne par requête et par semaine : on agrège.
		$agg = array();
		foreach ( (array) ( $res['d'] ?? array() ) as $r ) {
			$q = trim( (string) ( $r['Query'] ?? '' ) );
			if ( '' === $q ) {
				continue;
			}
			$k = QUINTESSIA_Util::normalize( $q );
			if ( ! isset( $agg[ $k ] ) ) {
				$agg[ $k ] = array( 'text' => $q, 'source' => 'bing', 'impressions' => 0, 'clicks' => 0, 'pos_sum' => 0 );
			}
			$imp                     = (int) ( $r['Impressions'] ?? 0 );
			$agg[ $k ]['impressions'] += $imp;
			$agg[ $k ]['clicks']      += (int) ( $r['Clicks'] ?? 0 );
			$agg[ $k ]['pos_sum']     += $imp * (float) ( $r['AvgImpressionPosition'] ?? 0 );
		}
		$cands = array();
		foreach ( $agg as $c ) {
			if ( $c['impressions'] < 3 ) {
				continue;
			}
			$c['position'] = $c['impressions'] ? round( $c['pos_sum'] / $c['impressions'], 1 ) : null;
			unset( $c['pos_sum'] );
			$cands[] = $c;
		}
		usort( $cands, function ( $a, $b ) {
			return $b['impressions'] <=> $a['impressions'];
		} );
		$cands = array_slice( $cands, 0, 80 );
		return array(
			'active'     => true,
			'message'    => sprintf( '%d requêtes Bing retenues', count( $cands ) ),
			'candidates' => $cands,
		);
	}
}
