<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lecture de l'article tel qu'il est publié : texte structuré (titres, listes, tableaux),
 * dates et signaux de chiffres datés.
 */
class QUINTESSIA_Article {

	const MAX_CHARS = 60000;

	/**
	 * @return array { text, source, title, published, modified, headings[], stale[] }
	 */
	public static function read( $post_id ) {
		$post  = get_post( $post_id );
		$html  = '';
		$from  = 'contenu de l\'éditeur';
		$url   = get_permalink( $post_id );

		// 1. Page publiée : inclut les blocs ajoutés par le thème, ACF ou le constructeur de pages.
		if ( 'publish' === get_post_status( $post_id ) && $url ) {
			$res = wp_remote_get( $url, array( 'timeout' => 20, 'user-agent' => 'Mozilla/5.0 (compatible; QuintessIA/2.0; lecture interne)' ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$main = self::main_content( wp_remote_retrieve_body( $res ) );
				if ( mb_strlen( wp_strip_all_tags( $main ) ) > 500 ) {
					$html = $main;
					$from = 'page publiée';
				}
			}
		}
		// 2. Repli : contenu de l'éditeur.
		if ( '' === $html ) {
			$html = strip_shortcodes( do_blocks( (string) $post->post_content ) );
		}

		$text     = self::to_text( $html );
		$headings = array();
		foreach ( preg_split( "/\n/", $text ) as $line ) {
			if ( preg_match( '/^(#{2,4}) (.+)$/', $line, $m ) ) {
				$headings[] = str_repeat( '  ', strlen( $m[1] ) - 2 ) . $m[2];
			}
		}

		return array(
			'text'      => mb_substr( $text, 0, self::MAX_CHARS ),
			'truncated' => mb_strlen( $text ) > self::MAX_CHARS,
			'source'    => $from,
			'title'     => wp_strip_all_tags( get_the_title( $post_id ) ),
			'published' => get_the_date( 'Y-m-d', $post_id ),
			'modified'  => get_the_modified_date( 'Y-m-d', $post_id ),
			'headings'  => $headings,
			'stale'     => self::stale_signals( $text ),
		);
	}

	/** Isole le contenu principal d'une page HTML. */
	public static function main_content( $html ) {
		if ( ! class_exists( 'DOMDocument' ) || '' === trim( $html ) ) {
			return '';
		}
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		$xp = new DOMXPath( $dom );

		// Retirer ce qui n'est pas l'article (et le bloc du plugin lui-même).
		$junk = '//script|//style|//noscript|//nav|//footer|//header|//aside|//form|//iframe|//svg'
			. '|//*[contains(@class,"quintessia-")]|//*[contains(@class,"comments")]|//*[contains(@class,"related")]'
			. '|//*[contains(@class,"share")]|//*[contains(@class,"breadcrumb")]|//*[contains(@class,"sidebar")]|//*[contains(@class,"newsletter")]';
		foreach ( iterator_to_array( $xp->query( $junk ) ) as $n ) {
			if ( $n->parentNode ) {
				$n->parentNode->removeChild( $n );
			}
		}

		$candidates = array( '//article', '//*[contains(@class,"entry-content")]', '//*[contains(@class,"post-content")]', '//*[contains(@class,"article-content")]', '//main', '//body' );
		foreach ( $candidates as $q ) {
			$best = null;
			$len  = 0;
			foreach ( $xp->query( $q ) as $node ) {
				$l = mb_strlen( trim( $node->textContent ) );
				if ( $l > $len ) {
					$len  = $l;
					$best = $node;
				}
			}
			if ( $best && $len > 500 ) {
				return $dom->saveHTML( $best );
			}
		}
		return '';
	}

	/** HTML vers texte structuré : titres en #, listes en tirets, tableaux en lignes | séparées. */
	public static function to_text( $html ) {
		$html = preg_replace( '#<(script|style)[^>]*>.*?</\1>#si', ' ', $html );
		$html = preg_replace_callback( '#<h([1-6])[^>]*>(.*?)</h\1>#si', function ( $m ) {
			return "\n\n" . str_repeat( '#', max( 2, (int) $m[1] ) ) . ' ' . trim( wp_strip_all_tags( $m[2] ) ) . "\n";
		}, $html );
		$html = preg_replace( '#<li[^>]*>#i', "\n- ", $html );
		$html = preg_replace( '#<tr[^>]*>#i', "\n| ", $html );
		$html = preg_replace( '#</t[dh]>#i', ' | ', $html );
		$html = preg_replace( '#<(br)\s*/?>#i', "\n", $html );
		$html = preg_replace( '#</(p|div|ul|ol|table|blockquote|section)>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t\x{00A0}\x{202F}]+/u", ' ', $text );
		$text = preg_replace( "/ *\n */", "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}

	/**
	 * Signaux de données datées : années anciennes associées à un chiffre, termes périmés déclarés.
	 *
	 * @return array Liste de { type, extrait }.
	 */
	public static function stale_signals( $text ) {
		$out   = array();
		$year  = (int) gmdate( 'Y' );
		$sents = preg_split( '/(?<=[.!?])\s+|\n+/u', $text );
		foreach ( $sents as $s ) {
			$s = trim( $s );
			if ( mb_strlen( $s ) < 15 ) {
				continue;
			}
			if ( preg_match_all( '/\b(20[0-9]{2})\b/', $s, $m ) ) {
				$old = array_filter( array_map( 'intval', $m[1] ), function ( $y ) use ( $year ) {
					return $y <= $year - 2;
				} );
				$recent = array_filter( array_map( 'intval', $m[1] ), function ( $y ) use ( $year ) {
					return $y >= $year - 1;
				} );
				if ( $old && ! $recent && preg_match( '/\d[\d\s.,]*\s?(%|€|euros?|ans?)/u', $s ) ) {
					$out[] = array( 'type' => 'année ' . max( $old ), 'extrait' => mb_substr( $s, 0, 220 ) );
				}
			}
		}
		$terms = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) QUINTESSIA_Settings::get( 'stale_terms' ) ) ) );
		foreach ( $terms as $t ) {
			foreach ( $sents as $s ) {
				if ( false !== mb_stripos( $s, $t ) ) {
					$out[] = array( 'type' => 'terme « ' . $t . ' »', 'extrait' => mb_substr( trim( $s ), 0, 220 ) );
					break;
				}
			}
		}
		return array_slice( $out, 0, 25 );
	}
}
