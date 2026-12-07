<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ahrefs Brand Radar (optionnel) : réponses IA sur les sujets de la page, avec liens cités.
 */
class QUINTESSIA_Source_Ahrefs {

	const BASE = 'https://api.ahrefs.com/v3/';

	public static function enabled() {
		$o = QUINTESSIA_Settings::get();
		return $o['ahrefs_enabled'] && $o['ahrefs_key'] && ! empty( $o['sources'] );
	}

	private static function request( $endpoint, array $params, $force ) {
		$params['output'] = 'json';
		$ttl              = (int) QUINTESSIA_Settings::get( 'cache_days' ) * DAY_IN_SECONDS;
		return QUINTESSIA_Util::cached( 'ahrefs|' . $endpoint . wp_json_encode( $params ), $ttl, function () use ( $endpoint, $params ) {
			$url = add_query_arg( array_map( 'rawurlencode', $params ), self::BASE . $endpoint );
			$r   = QUINTESSIA_Util::http_json( 'GET', $url, array( 'Authorization' => 'Bearer ' . QUINTESSIA_Settings::get( 'ahrefs_key' ) ) );
			if ( ! is_wp_error( $r ) ) {
				$rows = count( (array) ( $r['ai_responses'] ?? array() ) );
				QUINTESSIA_Costs::add( 'ahrefs', 'Brand Radar', array( 'units' => max( 50, 22 * $rows ), 'estimated' => true ) );
			}
			return $r;
		}, $force );
	}

	public static function test() {
		if ( ! self::enabled() ) {
			return array( 'ok' => false, 'off' => true, 'message' => 'Non activé (optionnel).' );
		}
		$r = QUINTESSIA_Util::http_json( 'GET', self::BASE . 'subscription-info/limits-and-usage', array( 'Authorization' => 'Bearer ' . QUINTESSIA_Settings::get( 'ahrefs_key' ) ) );
		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'message' => $r->get_error_message() );
		}
		$l = $r['limits_and_usage'] ?? array();
		return array( 'ok' => true, 'message' => 'Clé valide.' . ( isset( $l['units_usage_api_key'] ) ? ' Unités utilisées par la clé : ' . $l['units_usage_api_key'] . '.' : '' ) );
	}

	public static function collect( $post_id, $url, array $topics, $force = false ) {
		if ( ! self::enabled() ) {
			return array( 'active' => false, 'message' => 'Non activé', 'candidates' => array() );
		}
		$o  = QUINTESSIA_Settings::get();
		$or = array();
		foreach ( $topics as $t ) {
			$or[] = array( 'field' => 'question', 'is' => array( 'iphrase_match', $t ) );
		}
		$params = array(
			'select'      => 'question,data_source,volume,links',
			'data_source' => implode( ',', (array) $o['sources'] ),
			'where'       => wp_json_encode( count( $or ) === 1 ? $or[0] : array( 'or' => $or ) ),
			'order_by'    => 'volume',
			'limit'       => (int) $o['limit'],
		);
		if ( $o['country'] ) {
			$params['country'] = strtolower( $o['country'] );
		}
		$r = self::request( 'brand-radar/ai-responses', $params, $force );
		if ( is_wp_error( $r ) ) {
			return array( 'active' => false, 'message' => $r->get_error_message(), 'candidates' => array() );
		}
		$labels = array( 'google_ai_overviews_keywords' => 'AI Overviews', 'google_ai_overviews' => 'AI Overviews', 'google_ai_mode' => 'AI Mode', 'chatgpt' => 'ChatGPT', 'perplexity' => 'Perplexity', 'copilot' => 'Copilot', 'gemini' => 'Gemini' );
		$cands  = array();
		foreach ( (array) ( $r['ai_responses'] ?? array() ) as $x ) {
			$plat  = $labels[ $x['data_source'] ?? '' ] ?? ( $x['data_source'] ?? '' );
			$cites = array();
			foreach ( (array) ( $x['links'] ?? array() ) as $l ) {
				if ( ! empty( $l['url'] ) ) {
					$cites[] = array( 'url' => $l['url'], 'domain' => QUINTESSIA_Util::host( $l['url'] ), 'title' => $l['title'] ?? '', 'platform' => $plat );
				}
			}
			$cands[] = array(
				'text'      => (string) ( $x['question'] ?? '' ),
				'source'    => 'ahrefs',
				'volume'    => (int) ( $x['volume'] ?? 0 ),
				'ai_count'  => 1,
				'platforms' => array( $plat ),
				'citations' => $cites,
			);
		}
		return array( 'active' => true, 'message' => sprintf( '%d réponses IA', count( $cands ) ), 'candidates' => $cands );
	}

	/** Revérification bon marché : réponses qui citent l'URL. */
	public static function citations_of( $url ) {
		$o      = QUINTESSIA_Settings::get();
		$params = array(
			'select'      => 'question,data_source',
			'data_source' => implode( ',', (array) $o['sources'] ),
			'where'       => wp_json_encode( array( 'field' => 'cited_url_prefix', 'is' => array( 'eq', untrailingslashit( strtok( $url, '?#' ) ) ) ) ),
			'limit'       => 200,
		);
		if ( $o['country'] ) {
			$params['country'] = strtolower( $o['country'] );
		}
		$r = self::request( 'brand-radar/ai-responses', $params, true );
		return is_wp_error( $r ) ? $r : count( (array) ( $r['ai_responses'] ?? array() ) );
	}
}
