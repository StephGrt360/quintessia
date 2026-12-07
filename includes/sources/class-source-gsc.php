<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Search Console : requêtes de la page (compte de service, API Search Analytics).
 */
class QUINTESSIA_Source_GSC {

	public static function enabled() {
		$o = QUINTESSIA_Settings::get();
		return $o['gsc_enabled'] && $o['gsc_property'] && $o['gsc_sa_json'];
	}

	private static function b64url( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}

	/** Jeton OAuth du compte de service (mis en cache 50 minutes). */
	public static function token() {
		$cached = get_transient( 'quintessia-gsc-token' );
		if ( $cached ) {
			return $cached;
		}
		$sa = json_decode( (string) QUINTESSIA_Settings::get( 'gsc_sa_json' ), true );
		if ( empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return new WP_Error( 'quintessia-gsc-sa', 'Compte de service Search Console incomplet (client_email ou private_key manquant).' );
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'quintessia-gsc-openssl', 'Extension PHP OpenSSL absente sur le serveur.' );
		}
		$now    = time();
		$header = self::b64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claim  = self::b64url( wp_json_encode( array(
			'iss'   => $sa['client_email'],
			'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
			'aud'   => 'https://oauth2.googleapis.com/token',
			'iat'   => $now,
			'exp'   => $now + 3600,
		) ) );
		$sig = '';
		if ( ! openssl_sign( $header . '.' . $claim, $sig, $sa['private_key'], 'sha256WithRSAEncryption' ) ) {
			return new WP_Error( 'quintessia-gsc-sign', 'Signature impossible avec la clé privée du compte de service.' );
		}
		$res = QUINTESSIA_Util::http_json( 'POST', 'https://oauth2.googleapis.com/token', array( 'Content-Type' => 'application/x-www-form-urlencoded' ), http_build_query( array(
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion'  => $header . '.' . $claim . '.' . self::b64url( $sig ),
		) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['access_token'] ) ) {
			return new WP_Error( 'quintessia-gsc-token', 'Jeton Search Console non obtenu.' );
		}
		set_transient( 'quintessia-gsc-token', $res['access_token'], 50 * MINUTE_IN_SECONDS );
		return $res['access_token'];
	}

	private static function query( array $body ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$prop = QUINTESSIA_Settings::get( 'gsc_property' );
		$url  = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $prop ) . '/searchAnalytics/query';
		return QUINTESSIA_Util::http_json( 'POST', $url, array( 'Authorization' => 'Bearer ' . $token ), $body );
	}

	public static function test() {
		if ( ! self::enabled() ) {
			return array( 'ok' => false, 'off' => true, 'message' => 'Non configuré.' );
		}
		$r = self::query( array(
			'startDate'  => gmdate( 'Y-m-d', strtotime( '-30 days' ) ),
			'endDate'    => gmdate( 'Y-m-d', strtotime( '-3 days' ) ),
			'dimensions' => array( 'query' ),
			'rowLimit'   => 1,
		) );
		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'message' => $r->get_error_message() . ' (vérifier la propriété et l\'accès du compte de service)' );
		}
		return array( 'ok' => true, 'message' => 'Accès à la propriété confirmé.' );
	}

	/**
	 * Requêtes de la page sur la période.
	 *
	 * @return array { active, message, candidates[] }
	 */
	public static function collect( $post_id, $url, array $topics, $force = false ) {
		if ( ! self::enabled() ) {
			return array( 'active' => false, 'message' => 'Non configuré', 'candidates' => array() );
		}
		$months = (int) QUINTESSIA_Settings::get( 'gsc_months' );
		$body   = array(
			'startDate'             => gmdate( 'Y-m-d', strtotime( '-' . ( $months * 30 + 3 ) . ' days' ) ),
			'endDate'               => gmdate( 'Y-m-d', strtotime( '-3 days' ) ),
			'dimensions'            => array( 'query' ),
			'dimensionFilterGroups' => array( array( 'filters' => array( array( 'dimension' => 'page', 'operator' => 'equals', 'expression' => $url ) ) ) ),
			'rowLimit'              => 5000,
		);
		$ttl = (int) QUINTESSIA_Settings::get( 'cache_days' ) * DAY_IN_SECONDS;
		$res = QUINTESSIA_Util::cached( 'gsc|' . $url . '|' . $months, $ttl, function () use ( $body ) {
			return self::query( $body );
		}, $force );
		if ( is_wp_error( $res ) ) {
			return array( 'active' => false, 'message' => $res->get_error_message(), 'candidates' => array() );
		}
		$rows  = (array) ( $res['rows'] ?? array() );
		$brand = array_filter( array_map( array( 'QUINTESSIA_Util', 'normalize' ), preg_split( '/\r\n|\r|\n/', (string) QUINTESSIA_Settings::get( 'brand_terms' ) ) ) );

		$cands = array();
		$head  = array();
		foreach ( $rows as $r ) {
			$q   = (string) ( $r['keys'][0] ?? '' );
			$imp = (int) ( $r['impressions'] ?? 0 );
			if ( '' === $q || $imp < 3 ) {
				continue;
			}
			$nq = QUINTESSIA_Util::normalize( $q );
			foreach ( $brand as $b ) {
				if ( $b && false !== strpos( $nq, $b ) ) {
					continue 2;
				}
			}
			$c = array(
				'text'        => $q,
				'source'      => 'gsc',
				'impressions' => $imp,
				'clicks'      => (int) ( $r['clicks'] ?? 0 ),
				'position'    => round( (float) ( $r['position'] ?? 0 ), 1 ),
			);
			if ( QUINTESSIA_Util::is_conversational( $q ) || QUINTESSIA_Util::has_decision_marker( $q ) ) {
				$cands[] = $c;
			} else {
				$head[] = $c;
			}
		}
		// On garde aussi les 15 requêtes têtes les plus vues : elles disent ce que la page capte vraiment.
		usort( $head, function ( $a, $b ) {
			return $b['impressions'] <=> $a['impressions'];
		} );
		$cands = array_merge( $cands, array_slice( $head, 0, 15 ) );

		return array(
			'active'     => true,
			'message'    => sprintf( '%d requêtes sur %d mois, %d retenues (questions, 8 mots et plus, marqueurs de décision, 15 têtes)', count( $rows ), $months, count( $cands ) ),
			'candidates' => $cands,
		);
	}
}
