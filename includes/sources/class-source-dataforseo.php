<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DataForSEO LLM Mentions : questions posées aux IA sur un sujet, réponses et sources citées.
 */
class QUINTESSIA_Source_DataForSEO {

	const BASE = 'https://api.dataforseo.com/v3/ai_optimization/llm_mentions/';

	public static function enabled() {
		$o = QUINTESSIA_Settings::get();
		return $o['dfs_enabled'] && $o['dfs_login'] && $o['dfs_password'];
	}

	private static function headers() {
		$o = QUINTESSIA_Settings::get();
		return array( 'Authorization' => 'Basic ' . base64_encode( $o['dfs_login'] . ':' . $o['dfs_password'] ) );
	}

	public static function test() {
		if ( ! self::enabled() ) {
			return array( 'ok' => false, 'off' => true, 'message' => 'Non configuré.' );
		}
		$r = QUINTESSIA_Util::http_json( 'GET', self::BASE . 'locations_and_languages', self::headers() );
		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'message' => $r->get_error_message() );
		}
		$o     = QUINTESSIA_Settings::get();
		$found = array();
		foreach ( (array) ( $r['tasks'][0]['result'] ?? array() ) as $loc ) {
			if ( (int) ( $loc['location_code'] ?? 0 ) !== (int) $o['dfs_location'] ) {
				continue;
			}
			foreach ( (array) ( $loc['available_languages'] ?? array() ) as $l ) {
				if ( ( $l['language_code'] ?? '' ) === $o['dfs_language'] ) {
					$found[] = implode( ', ', (array) ( $l['available_platforms'] ?? $loc['available_platforms'] ?? array( 'disponible' ) ) );
				}
			}
			if ( ! $found ) {
				$found[] = 'lieu trouvé, langue « ' . $o['dfs_language'] . ' » absente';
			}
		}
		if ( ! $found ) {
			return array( 'ok' => false, 'message' => 'Identifiants valides, mais le marché ' . $o['dfs_location'] . ' / ' . $o['dfs_language'] . ' n\'est pas couvert par LLM Mentions.' );
		}
		return array( 'ok' => true, 'message' => 'Identifiants valides. Marché ' . $o['dfs_location'] . ' / ' . $o['dfs_language'] . ' : ' . implode( ' ; ', $found ) . '.' );
	}

	private static function search( $topic, $platform, $force ) {
		$o    = QUINTESSIA_Settings::get();
		$task = array(
			'target'        => array( array( 'keyword' => $topic, 'search_scope' => array( 'question' ), 'match_type' => 'word_match' ) ),
			'location_code' => (int) $o['dfs_location'],
			'language_code' => $o['dfs_language'],
			'order_by'      => array( 'ai_search_volume,desc' ),
			'limit'         => (int) $o['dfs_limit'],
		);
		if ( 'both' !== $platform ) {
			$task['platform'] = $platform;
		}
		$ttl = (int) $o['cache_days'] * DAY_IN_SECONDS;
		return QUINTESSIA_Util::cached( 'dfs|' . wp_json_encode( $task ), $ttl, function () use ( $task, $topic ) {
			$r = QUINTESSIA_Util::http_json( 'POST', self::BASE . 'search_mentions/live', self::headers(), array( $task ), 120 );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$t = $r['tasks'][0] ?? array();
			if ( (int) ( $t['status_code'] ?? 0 ) !== 20000 ) {
				return new WP_Error( 'quintessia-dfs', 'DataForSEO : ' . ( $t['status_message'] ?? $r['status_message'] ?? 'erreur' ) );
			}
			QUINTESSIA_Costs::add( 'dataforseo', 'LLM Mentions « ' . $topic . ' »', array( 'usd' => (float) ( $r['cost'] ?? 0 ) ) );
			return (array) ( $t['result'][0]['items'] ?? array() );
		}, $force );
	}

	public static function collect( $post_id, $url, array $topics, $force = false ) {
		if ( ! self::enabled() ) {
			return array( 'active' => false, 'message' => 'Non configuré', 'candidates' => array() );
		}
		$o      = QUINTESSIA_Settings::get();
		$cands  = array();
		$errors = array();
		foreach ( array_slice( $topics, 0, (int) $o['dfs_topics_max'] ) as $topic ) {
			$items = self::search( $topic, $o['dfs_platform'], $force );
			if ( is_wp_error( $items ) ) {
				$errors[] = $items->get_error_message();
				continue;
			}
			foreach ( $items as $it ) {
				$plat  = ( $it['platform'] ?? '' ) === 'chat_gpt' ? 'ChatGPT' : 'AI Overviews';
				$cites = array();
				foreach ( (array) ( $it['sources'] ?? array() ) as $s ) {
					if ( ! empty( $s['url'] ) ) {
						$cites[] = array( 'url' => $s['url'], 'domain' => preg_replace( '/^www\./', '', strtolower( $s['domain'] ?? QUINTESSIA_Util::host( $s['url'] ) ) ), 'title' => $s['title'] ?? '', 'platform' => $plat );
					}
				}
				$cands[] = array(
					'text'      => (string) ( $it['question'] ?? '' ),
					'source'    => 'dataforseo',
					'volume'    => (int) ( $it['ai_search_volume'] ?? 0 ),
					'ai_count'  => 1,
					'platforms' => array( $plat ),
					'citations' => $cites,
					'answer'    => mb_substr( (string) ( $it['answer'] ?? '' ), 0, 600 ),
					'fan_out'   => array_slice( (array) ( $it['fan_out_queries'] ?? array() ), 0, 5 ),
				);
				foreach ( array_slice( (array) ( $it['fan_out_queries'] ?? array() ), 0, 3 ) as $fq ) {
					$fq_text = is_array( $fq ) ? (string) ( $fq['question'] ?? $fq['query'] ?? '' ) : (string) $fq;
					if ( '' !== trim( $fq_text ) ) {
						$cands[] = array(
							'text'      => $fq_text,
							'source'    => 'dataforseo',
							'volume'    => 0,
							'ai_count'  => 0,
							'platforms' => array( $plat ),
							'citations' => array(),
						);
					}
				}
			}
		}
		$cands = array_values( array_filter( $cands, function ( $c ) {
			return '' !== $c['text'];
		} ) );
		if ( ! $cands && $errors ) {
			return array( 'active' => false, 'message' => implode( ' ; ', $errors ), 'candidates' => array() );
		}
		return array(
			'active'     => true,
			'message'    => sprintf( '%d questions IA sur %d sujet(s)%s', count( $cands ), min( count( $topics ), (int) $o['dfs_topics_max'] ), $errors ? ' ; erreurs : ' . implode( ' ; ', $errors ) : '' ),
			'candidates' => $cands,
		);
	}
}
