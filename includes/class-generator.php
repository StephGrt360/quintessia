<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rédaction du bloc « L'essentiel » et de la FAQ :
 * à partir de la fiche de lecture et de l'article complet (seules sources de faits),
 * orientée par les prompts retenus et le plan des pages concurrentes citées.
 */
class QUINTESSIA_Generator {

	/** Plan (titres H2/H3) des pages concurrentes citées sur les prompts retenus. */
	public static function competitor_outlines( array $diag ) {
		if ( ! QUINTESSIA_Settings::get( 'fetch_competitors' ) ) {
			return array();
		}
		$n     = (int) QUINTESSIA_Settings::get( 'competitor_pages' );
		$pages = array();
		foreach ( (array) $diag['selected'] as $i ) {
			$g = $diag['groups'][ $i ];
			foreach ( (array) $g['competitors'] as $c ) {
				if ( ! empty( $c['page']['url'] ) ) {
					$pages[ $c['page']['url'] ] = ( $pages[ $c['page']['url'] ] ?? 0 ) + 2;
				}
			}
			foreach ( (array) ( $g['other_pages'] ?? array() ) as $p ) {
				$pages[ $p['url'] ] = ( $pages[ $p['url'] ] ?? 0 ) + $p['count'];
			}
		}
		arsort( $pages );
		$out = array();
		foreach ( array_keys( $pages ) as $url ) {
			if ( count( $out ) >= $n ) {
				break;
			}
			if ( preg_match( '#youtube\.com|dailymotion\.com|facebook\.com|instagram\.com|tiktok\.com|reddit\.com#i', $url ) ) {
				continue;
			}
			if ( ! QUINTESSIA_URL_Validator::is_safe_url( $url ) ) {
				continue;
			}
			$res = wp_remote_get( $url, array( 'timeout' => 15, 'user-agent' => 'Mozilla/5.0 (compatible; QuintessIA/2.0)' ) );
			if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				continue;
			}
			preg_match_all( '#<h([23])[^>]*>(.*?)</h\1>#si', wp_remote_retrieve_body( $res ), $m );
			$heads = array();
			foreach ( $m[2] as $h ) {
				$h = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $h ), ENT_QUOTES, 'UTF-8' ) ) );
				if ( $h && mb_strlen( $h ) < 160 ) {
					$heads[] = $h;
				}
			}
			if ( $heads ) {
				$out[] = array( 'url' => $url, 'headings' => array_slice( array_values( array_unique( $heads ) ), 0, 25 ) );
			}
		}
		return $out;
	}

	private static function system_prompt() {
		$rules = trim( (string) QUINTESSIA_Settings::get( 'instructions' ) );
		return "Tu es éditeur web senior, spécialiste des moteurs de réponse (AI Overviews, ChatGPT, Perplexity, Copilot).\n"
			. "Tu rédiges en français le bloc d'ouverture « L'essentiel » d'un article et sa FAQ. Le bloc doit pouvoir être extrait et cité tel quel par un moteur, et donner au lecteur la réponse en dix secondes.\n\n"
			. "Sources :\n"
			. "- Faits : uniquement l'ARTICLE et sa FICHE DE LECTURE. Chaque chiffre, montant, taux, date ou condition doit figurer dans l'article. N'invente rien, n'actualise rien, ne complète rien de mémoire.\n"
			. "- PROMPTS RETENUS : les demandes réelles à servir, classées par score. Ils décident de l'ordre et de la formulation, jamais du fond.\n"
			. "- PLANS CONCURRENTS : seulement pour repérer les angles manquants. Aucune phrase ni donnée n'en est reprise.\n\n"
			. "Règles d'écriture :\n"
			. "1. La première phrase répond à la question principale, avec le chiffre clé. Elle reprend les mots du prompt le mieux noté que l'article couvre.\n"
			. "2. Phrases autonomes et citables : sujet explicite, une idée par phrase, 25 mots au plus.\n"
			. "3. Les points clés suivent l'ordre d'importance pour le lecteur et couvrent en priorité les prompts couverts par l'article à fort score.\n"
			. "4. Donnée datée signalée dans la fiche : ne la mets pas dans l'introduction ni dans les points ; si elle est indispensable, date-la explicitement (« en 2021 ») et liste-la dans \"alertes\".\n"
			. "5. Prompt retenu sans réponse dans l'article : ne le traite pas, liste-le dans \"manques\" avec ce qu'il faudrait ajouter à l'article.\n"
			. "6. FAQ : 4 à 6 questions formulées comme les prompts retenus (sans marque), réponses de 1 à 3 phrases tirées de l'article.\n"
			. "7. Pas d'emojis, pas de superlatifs, pas de formules creuses, pas de tiret cadratin.\n"
			. ( $rules ? "8. Consignes propres au site :\n" . $rules . "\n" : '' )
			. "\nRéponds uniquement par un objet JSON valide, aussi concis que possible :\n"
			. "{\n"
			. "  \"intro\": \"2 ou 3 phrases\",\n"
			. "  \"points\": [\"4 à 6 points, une phrase chacun\"],\n"
			. "  \"faq\": [{\"q\": \"...\", \"a\": \"1 à 3 phrases\"}],\n"
			. "  \"prompts_servis\": [numéros des prompts retenus auxquels le bloc ou la FAQ répond],\n"
			. "  \"manques\": [{\"question\": \"prompt non couvert\", \"a_ajouter\": \"ce qu'il faudrait\"}],\n"
			. "  \"angles\": [\"angle concurrent absent de l'article\"],\n"
			. "  \"alertes\": [\"donnée datée ou fragile\"]\n"
			. "}";
	}

	private static function user_prompt( $post_id, array $diag, array $reading, array $article, array $outlines ) {
		$l   = array();
		$l[] = 'TITRE : ' . $article['title'];
		$l[] = 'URL : ' . $diag['url'];
		$l[] = 'MISE À JOUR : ' . $article['modified'] . ' — DATE DU JOUR : ' . gmdate( 'Y-m-d' );
		$l[] = '';
		$l[] = 'PROMPTS RETENUS (n° | score | étage | couverture par l\'article | prompt | formulation source | présence du site) :';
		foreach ( (array) $diag['selected'] as $n => $i ) {
			$g   = $diag['groups'][ $i ];
			$l[] = sprintf( '%d | %d | %s | %s | %s | %s | %s%s', $n + 1, $g['score'], $g['etage'], $g['couverture'], $g['prompt'], $g['verbatim_text'] ? $g['verbatim_text'] : 'hypothèse', $g['client'], $g['others'] ? ' (cités : ' . implode( ', ', $g['others'] ) . ')' : '' );
		}
		$stale = array_merge(
			array_map( function ( $s ) {
				return $s['extrait'];
			}, (array) $diag['article']['stale'] ),
			array_map( function ( $s ) {
				return ( $s['citation'] ?? '' ) . ' — ' . ( $s['raison'] ?? '' );
			}, (array) ( $reading['donnees_datees'] ?? array() ) )
		);
		if ( $stale ) {
			$l[] = '';
			$l[] = 'DONNÉES DATÉES REPÉRÉES :';
			foreach ( array_slice( $stale, 0, 20 ) as $s ) {
				$l[] = '- ' . $s;
			}
		}
		if ( $outlines ) {
			$l[] = '';
			$l[] = 'PLANS CONCURRENTS (angles uniquement) :';
			foreach ( $outlines as $o ) {
				$l[] = '### ' . $o['url'];
				foreach ( $o['headings'] as $h ) {
					$l[] = '- ' . $h;
				}
			}
		}
		$l[] = '';
		$l[] = 'FICHE DE LECTURE :';
		$l[] = 'Question principale : ' . ( $reading['question_principale'] ?? '' );
		$l[] = 'Réponse courte : ' . ( $reading['reponse_courte'] ?? '' );
		$l[] = 'Public : ' . ( $reading['public'] ?? '' );
		$l[] = 'Angle : ' . ( $reading['angle'] ?? '' );
		if ( ! empty( $reading['questions_couvertes'] ) ) {
			$l[] = 'Questions couvertes : ' . implode( ' ; ', array_slice( (array) $reading['questions_couvertes'], 0, 10 ) );
		}
		if ( ! empty( $reading['questions_effleurees'] ) ) {
			$l[] = 'Questions effleurées : ' . implode( ' ; ', array_slice( (array) $reading['questions_effleurees'], 0, 5 ) );
		}
		if ( ! empty( $reading['donnees_datees'] ) ) {
			$l[] = 'Données datées :';
			foreach ( array_slice( (array) $reading['donnees_datees'], 0, 10 ) as $dd ) {
				$l[] = '- ' . ( $dd['citation'] ?? '' ) . ' — ' . ( $dd['raison'] ?? '' );
			}
		}
		$l[] = '';
		$l[] = '=== ARTICLE (seule source autorisée pour les faits) ===';
		$text = $article['text'];
		if ( mb_strlen( $text ) > 15000 ) {
			$text = mb_substr( $text, 0, 15000 ) . "\n[…article tronqué à 15 000 caractères]";
		}
		$l[] = $text;
		return implode( "\n", $l );
	}

	/** Chiffres du résumé introuvables dans l'article. */
	public static function unverified_numbers( array $summary, $article_text ) {
		$norm = function ( $s ) {
			$s = str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", ' ', '.' ), '', $s );
			return str_replace( ',', '.', $s );
		};
		$hay  = $norm( $article_text );
		$text = ( $summary['intro'] ?? '' ) . ' ' . implode( ' ', (array) ( $summary['points'] ?? array() ) );
		foreach ( (array) ( $summary['faq'] ?? array() ) as $f ) {
			$text .= ' ' . ( $f['a'] ?? '' );
		}
		// Chiffre avec son unité quand il en a une (« 3 % » doit exister tel quel, pas seulement « 3 »).
		$hay_u = $norm( preg_replace( '/\beuros?\b/u', '€', mb_strtolower( $article_text ) ) );
		$find  = function ( $needle, $in ) {
			return (bool) preg_match( '/(?<![\d.])' . preg_quote( $needle, '/' ) . ( preg_match( '/\d$/', $needle ) ? '(?![\d])' : '' ) . '/u', $in );
		};
		preg_match_all( '/(\d[\d\s\x{00A0}\x{202F}.,]*\d|\d)(\s?(%|€|euros?|ans?|mois)\b|\s?%|\s?€)?/u', $text, $m, PREG_SET_ORDER );
		$bad = array();
		foreach ( $m as $hit ) {
			$num  = $norm( trim( $hit[1] ) );
			$unit = isset( $hit[2] ) ? mb_strtolower( trim( $hit[2] ) ) : '';
			$unit = preg_replace( '/^euros?$/u', '€', $unit );
			if ( '' === $num ) {
				continue;
			}
			$needle = $num . $unit;
			$found  = $unit ? $find( $needle, $hay_u ) : $find( $num, $hay );
			if ( ! $found ) {
				$bad[] = trim( $hit[0] );
			}
		}
		return array_values( array_unique( $bad ) );
	}

	/** @return array|WP_Error */
	public static function run( $post_id ) {
		$diag = get_post_meta( $post_id, QUINTESSIA_Meta::DIAGNOSTIC, true );
		if ( empty( $diag['groups'] ) ) {
			return new WP_Error( 'quintessia-no-diag', 'Lancez d\'abord l\'analyse (aucun prompt disponible).' );
		}
		if ( ! QUINTESSIA_LLM::available() ) {
			return new WP_Error( 'quintessia-no-llm', 'Moteur de rédaction non configuré.' );
		}
		@set_time_limit( 300 ); // phpcs:ignore
		QUINTESSIA_Costs::reset();

		$article = QUINTESSIA_Article::read( $post_id );
		$reading = QUINTESSIA_Analyzer::reading( $post_id, $article );
		if ( is_wp_error( $reading ) ) {
			return $reading;
		}
		$outlines = self::competitor_outlines( $diag );
		$data     = QUINTESSIA_LLM::complete_json( self::system_prompt(), self::user_prompt( $post_id, $diag, $reading, $article, $outlines ), 'Rédaction du résumé', 6000 );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$clean_list = function ( $a ) {
			return array_values( array_filter( array_map( 'sanitize_text_field', (array) $a ) ) );
		};
		$summary = array(
			'intro'    => sanitize_textarea_field( $data['intro'] ?? '' ),
			'points'   => $clean_list( $data['points'] ?? array() ),
			'faq'      => array(),
			'served'   => array_values( array_map( 'intval', (array) ( $data['prompts_servis'] ?? array() ) ) ),
			'gaps'     => array(),
			'angles'   => $clean_list( $data['angles'] ?? array() ),
			'alerts'   => $clean_list( $data['alertes'] ?? array() ),
			'facts'    => array(),
			'outlines' => wp_list_pluck( $outlines, 'url' ),
			'provider' => QUINTESSIA_Settings::get( 'provider' ),
			'model'    => QUINTESSIA_Settings::get( QUINTESSIA_Settings::get( 'provider' ) . '_model' ),
			'date'     => current_time( 'mysql' ),
		);
		foreach ( (array) ( $data['faq'] ?? array() ) as $f ) {
			if ( ! empty( $f['q'] ) && ! empty( $f['a'] ) ) {
				$summary['faq'][] = array( 'q' => sanitize_text_field( $f['q'] ), 'a' => sanitize_textarea_field( $f['a'] ) );
			}
		}
		foreach ( (array) ( $data['manques'] ?? array() ) as $g ) {
			if ( ! empty( $g['question'] ) ) {
				$summary['gaps'][] = array( 'question' => sanitize_text_field( $g['question'] ), 'why' => sanitize_text_field( $g['a_ajouter'] ?? '' ) );
			}
		}
		foreach ( (array) ( $data['facts'] ?? array() ) as $f ) {
			if ( ! empty( $f['value'] ) ) {
				$summary['facts'][] = array( 'value' => sanitize_text_field( $f['value'] ), 'quote' => sanitize_text_field( $f['quote'] ?? '' ) );
			}
		}
		$summary['unverified'] = self::unverified_numbers( $summary, $article['text'] );
		$summary['stale']      = ! empty( $summary['alerts'] ) || ! empty( $diag['article']['stale'] ) || ! empty( $reading['donnees_datees'] );
		$summary['costs']      = QUINTESSIA_Costs::all();
		$summary['cost_eur']   = QUINTESSIA_Costs::euros( $summary['costs'] );

		update_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, $summary );
		update_post_meta( $post_id, QUINTESSIA_Meta::STATUS, 'draft' );
		return $summary;
	}
}
