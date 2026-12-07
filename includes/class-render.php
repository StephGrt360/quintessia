<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Affichage public : HTML rendu côté serveur, identique pour les visiteurs et les robots.
 */
class QUINTESSIA_Render {

	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'filter' ), 20 );
		add_shortcode( 'geo-resume', array( __CLASS__, 'shortcode_summary' ) );
		add_shortcode( 'geo-faq', array( __CLASS__, 'shortcode_faq' ) );
		add_action( 'wp_head', array( __CLASS__, 'schema' ), 30 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Le résumé est-il publiable pour ce contenu ? */
	public static function active( $post_id ) {
		if ( ! in_array( get_post_type( $post_id ), (array) QUINTESSIA_Settings::get( 'post_types' ), true ) ) {
			return false;
		}
		$sum = get_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, true );
		return is_array( $sum )
			&& 'validated' === get_post_meta( $post_id, QUINTESSIA_Meta::STATUS, true )
			&& (int) get_post_meta( $post_id, QUINTESSIA_Meta::DISPLAY, true ) === 1
			&& ( ! empty( $sum['intro'] ) || ! empty( $sum['points'] ) );
	}

	public static function assets() {
		if ( is_singular() && self::active( get_queried_object_id() ) ) {
			wp_enqueue_style( 'quintessia-front', QUINTESSIA_URL . 'assets/front.css', array(), QUINTESSIA_VERSION );
			wp_enqueue_script( 'quintessia-front', QUINTESSIA_URL . 'assets/front.js', array(), QUINTESSIA_VERSION, true );
		}
	}

	public static function summary_html( $post_id ) {
		$sum = get_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, true );
		$h   = QUINTESSIA_Settings::get( 'heading' );
		$out  = '<details class="quintessia-essentiel">';
		$out .= '<summary class="quintessia-essentiel-header">';
		$out .= '<h2 class="quintessia-essentiel-title">' . esc_html( $h ) . '</h2>';
		$out .= '<span class="quintessia-toggle"><span class="quintessia-toggle-label"></span>';
		$out .= '<svg class="quintessia-toggle-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>';
		$out .= '</span></summary>';
		$out .= '<div class="quintessia-essentiel-body">';
		if ( ! empty( $sum['intro'] ) ) {
			$out .= wpautop( esc_html( $sum['intro'] ) );
		}
		if ( ! empty( $sum['points'] ) ) {
			$out .= '<ul>';
			foreach ( $sum['points'] as $p ) {
				$out .= '<li>' . esc_html( $p ) . '</li>';
			}
			$out .= '</ul>';
		}
		$out .= '</div></details>';
		return $out;
	}

	public static function faq_html( $post_id ) {
		$sum = get_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, true );
		if ( empty( $sum['faq'] ) ) {
			return '';
		}
		$out = '<section class="quintessia-faq"><h2>' . esc_html( QUINTESSIA_Settings::get( 'faq_heading' ) ) . '</h2>';
		foreach ( $sum['faq'] as $f ) {
			$out .= '<details class="quintessia-faq-item">';
			$out .= '<summary class="quintessia-faq-q"><h3>' . esc_html( $f['q'] ) . '</h3></summary>';
			$out .= '<div class="quintessia-faq-a">' . wpautop( esc_html( $f['a'] ) ) . '</div>';
			$out .= '</details>';
		}
		return $out . '</section>';
	}

	public static function filter( $content ) {
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() || is_feed() ) {
			return $content;
		}
		$post_id = get_the_ID();
		if ( ! self::active( $post_id ) || 'shortcode' === QUINTESSIA_Settings::get( 'position' ) ) {
			return $content;
		}

		$block  = '<div class="quintessia-wrap quintessia-summary-wrap">';
		$block .= self::summary_html( $post_id );
		$block .= '</div>';

		if ( QUINTESSIA_Settings::get( 'faq_display' ) ) {
			$block .= '<div class="quintessia-wrap quintessia-faq-wrap">';
			$block .= self::faq_html( $post_id );
			$block .= '</div>';
		}

		return $block . $content;
	}

	public static function shortcode_summary() {
		$id = get_the_ID();
		return ( $id && self::active( $id ) ) ? self::summary_html( $id ) : '';
	}

	public static function shortcode_faq() {
		$id = get_the_ID();
		return ( $id && self::active( $id ) ) ? self::faq_html( $id ) : '';
	}

	/** JSON-LD FAQPage, uniquement si la FAQ est réellement affichée sur la page. */
	public static function schema() {
		if ( ! is_singular() || ! QUINTESSIA_Settings::get( 'schema_faq' ) ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! self::active( $post_id ) ) {
			return;
		}
		$shortcode_mode = 'shortcode' === QUINTESSIA_Settings::get( 'position' );
		$visible        = $shortcode_mode ? has_shortcode( get_post_field( 'post_content', $post_id ), 'geo-faq' ) : (bool) QUINTESSIA_Settings::get( 'faq_display' );
		$sum            = get_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, true );
		if ( ! $visible || empty( $sum['faq'] ) ) {
			return;
		}
		$items = array();
		foreach ( $sum['faq'] as $f ) {
			$items[] = array(
				'@type'          => 'Question',
				'name'           => $f['q'],
				'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $f['a'] ),
			);
		}
		$data = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => $items,
		);
		echo "\n<script type=\"application/ld+json\">" . wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n";
	}
}
