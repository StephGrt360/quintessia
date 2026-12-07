<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Outils communs : normalisation, motifs prompt-finder, HTTP JSON, coûts.
 */
class QUINTESSIA_Util {

	/** Motifs du bookmarklet « Filtre GEO GSC » (skill prompt-finder). */
	const Q = '(comment|pourquoi|quel|quelle|quels|quelles|combien|quand|où|ou|qui|que|quoi|est-ce|qu\'est-ce|peut-on|faut-il|doit-on|existe-t-il)';

	/** Marqueurs d'intention de décision (BOFU). */
	const BOFU = '/\b(prix|tarif|tarifs|co[uû]t|combien co[uû]te|acheter|achat|meilleur|meilleure|meilleurs|meilleures|comparatif|comparer|comparaison|avis|alternative|devis|promo|pas cher|moins cher|top|classement|souscrire|ouvrir|simulat\w*|vs)\b/u';

	/** Marqueurs d'intention de choix (MOFU). */
	const MOFU = '/\b(choisir|crit[eè]res|diff[eé]rence|avantages|inconv[eé]nients|quel|quelle|quels|quelles|lequel|laquelle|ou bien|comment choisir)\b/u';

	public static function normalize( $s ) {
		$s = mb_strtolower( trim( (string) $s ) );
		$s = str_replace( array( '’', '`', '´' ), "'", $s );
		if ( function_exists( 'remove_accents' ) ) {
			$s = remove_accents( $s );
		} else {
			$s = iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $s );
		}
		$s = preg_replace( '/[^a-z0-9\' ]+/', ' ', $s );
		return trim( preg_replace( '/\s+/', ' ', $s ) );
	}

	/** F1 question, F2 8 mots et plus, F3 question de 8 mots et plus. */
	public static function is_conversational( $q ) {
		$q = mb_strtolower( trim( $q ) );
		return (bool) ( preg_match( '/^' . self::Q . '(\s|$)/u', $q ) || preg_match( '/^(\S+\s){7,}\S+$/u', $q ) );
	}

	public static function has_decision_marker( $q ) {
		return (bool) preg_match( self::BOFU, mb_strtolower( $q ) );
	}

	public static function funnel_hint( $q ) {
		$q = mb_strtolower( $q );
		if ( preg_match( self::BOFU, $q ) ) {
			return 'BOFU';
		}
		if ( preg_match( self::MOFU, $q ) ) {
			return 'MOFU';
		}
		return 'TOFU';
	}

	public static function host( $url ) {
		$h = (string) wp_parse_url( $url, PHP_URL_HOST );
		return preg_replace( '/^www\./', '', strtolower( $h ) );
	}

	/** Clé de comparaison d'URL : hôte sans www + chemin sans slash final. */
	public static function url_key( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		return self::host( $url ) . untrailingslashit( $path );
	}

	/** Rang centile (0 à 1) de chaque valeur dans la liste. */
	public static function percentiles( array $values ) {
		$out    = array();
		$sorted = array_values( $values );
		sort( $sorted );
		$n = count( $sorted );
		foreach ( $values as $k => $v ) {
			if ( $n <= 1 ) {
				$out[ $k ] = $v > 0 ? 1.0 : 0.0;
				continue;
			}
			$below = 0;
			foreach ( $sorted as $s ) {
				if ( $s < $v ) {
					$below++;
				}
			}
			$out[ $k ] = $v > 0 ? $below / ( $n - 1 ) : 0.0;
		}
		return $out;
	}

	/**
	 * Requête HTTP JSON.
	 *
	 * @return array|WP_Error Corps décodé.
	 */
	public static function http_json( $method, $url, array $headers = array(), $body = null, $timeout = 60 ) {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
		);
		if ( null !== $body ) {
			$args['body']                    = is_string( $body ) ? $body : wp_json_encode( $body );
			$args['headers']['Content-Type'] = $args['headers']['Content-Type'] ?? 'application/json';
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_body( $res );
		$data = json_decode( $raw, true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = '';
			if ( is_array( $data ) ) {
				$msg = $data['error']['message'] ?? $data['error_description'] ?? $data['status_message'] ?? ( is_string( $data['error'] ?? null ) ? $data['error'] : '' ) ?? '';
				if ( isset( $data['Message'] ) ) {
					$msg = $data['Message'];
				}
			}
			return new WP_Error( 'quintessia-http-' . $code, 'HTTP ' . $code . ' : ' . wp_strip_all_tags( substr( $msg ? $msg : $raw, 0, 300 ) ) );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'quintessia-json', 'Réponse JSON illisible.' );
		}
		return $data;
	}

	/** Cache transitoire générique. */
	public static function cached( $key, $ttl, callable $fn, $force = false ) {
		$k = 'quintessia-' . md5( $key );
		if ( ! $force && $ttl > 0 ) {
			$v = get_transient( $k );
			if ( false !== $v ) {
				return $v;
			}
		}
		$v = $fn();
		if ( ! is_wp_error( $v ) && $ttl > 0 ) {
			set_transient( $k, $v, $ttl );
		}
		return $v;
	}
}

/**
 * Chiffrement / déchiffrement des secrets stockés en base.
 * AES-256-CBC, clé dérivée de AUTH_KEY + AUTH_SALT (toujours présents dans wp-config.php).
 */
class QUINTESSIA_Crypto {

	private static function key() {
		return hash( 'sha256', ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' ), true );
	}

	public static function encrypt( $plaintext ) {
		if ( '' === (string) $plaintext ) {
			return '';
		}
		$iv   = openssl_random_pseudo_bytes( 16 );
		$data = openssl_encrypt( $plaintext, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $data ) {
			return $plaintext;
		}
		return 'enc:' . base64_encode( $iv . $data );
	}

	public static function decrypt( $stored ) {
		if ( '' === (string) $stored || 0 !== strpos( $stored, 'enc:' ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, 4 ), true );
		if ( false === $raw || strlen( $raw ) < 17 ) {
			return '';
		}
		$iv   = substr( $raw, 0, 16 );
		$data = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $data ? '' : $data;
	}

	public static function is_encrypted( $stored ) {
		return is_string( $stored ) && 0 === strpos( $stored, 'enc:' );
	}
}

/**
 * Validation d'URL pour les requêtes sortantes (anti-SSRF).
 */
class QUINTESSIA_URL_Validator {

	private static $blocked_ranges = array(
		'10.',
		'172.16.', '172.17.', '172.18.', '172.19.',
		'172.20.', '172.21.', '172.22.', '172.23.',
		'172.24.', '172.25.', '172.26.', '172.27.',
		'172.28.', '172.29.', '172.30.', '172.31.',
		'192.168.',
		'127.',
		'169.254.',
		'0.',
	);

	public static function is_safe_url( $url ) {
		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['host'] ) ) {
			return false;
		}
		$scheme = strtolower( $parsed['scheme'] ?? '' );
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return false;
		}
		$host = strtolower( $parsed['host'] );
		if ( 'localhost' === $host || '::1' === $host ) {
			return false;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP );
		if ( false !== $ip ) {
			foreach ( self::$blocked_ranges as $prefix ) {
				if ( 0 === strpos( $ip, $prefix ) ) {
					return false;
				}
			}
			if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false ) {
				return false;
			}
		}
		$resolved = gethostbyname( $host );
		if ( $resolved !== $host && filter_var( $resolved, FILTER_VALIDATE_IP ) ) {
			foreach ( self::$blocked_ranges as $prefix ) {
				if ( 0 === strpos( $resolved, $prefix ) ) {
					return false;
				}
			}
			if ( filter_var( $resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false ) {
				return false;
			}
		}
		return true;
	}
}

/**
 * Journal des coûts d'une analyse (unités Ahrefs, dollars DataForSEO, tokens des moteurs).
 */
class QUINTESSIA_Costs {
	private static $log = array();

	public static function reset() {
		self::$log = array();
	}

	public static function add( $source, $label, array $values ) {
		self::$log[] = array_merge( array( 'source' => $source, 'label' => $label ), $values );
	}

	public static function all() {
		return self::$log;
	}

	public static function restore( array $log ) {
		self::$log = $log;
	}

	/** Estimation en euros à partir des réglages (prix unitaires). */
	public static function euros( array $log ) {
		$o     = QUINTESSIA_Settings::get();
		$rate  = max( 0.01, (float) $o['usd_eur'] );
		$total = 0.0;
		foreach ( $log as $l ) {
			if ( isset( $l['usd'] ) ) {
				$total += (float) $l['usd'] / $rate;
			}
			if ( isset( $l['units'] ) ) {
				$total += (float) $l['units'] * (float) $o['ahrefs_unit_eur'];
			}
			if ( isset( $l['input_tokens'] ) ) {
				$p      = QUINTESSIA_LLM::prices();
				$total += ( $l['input_tokens'] * $p['in'] + $l['output_tokens'] * $p['out'] ) / 1000000 / $rate;
			}
		}
		return round( $total, 3 );
	}
}
