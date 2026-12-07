<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Analyse d'un contenu selon la méthode prompt-finder, ramenée à une page :
 * lecture de l'article, collecte par levier, regroupement par intention,
 * présence du site et des concurrents, score sur 100, sélection des prompts.
 */
class QUINTESSIA_Analyzer {

	/* =========================================================
	 * 1. Lecture de l'article (fiche de lecture, sans données SEO)
	 * ========================================================= */

	private static function reading_prompt() {
		return "Tu es éditeur senior. Tu lis un article publié et tu en fais une fiche de lecture rigoureuse, en français.\n"
			. "Tu ne connais rien du référencement de la page : tu décris seulement ce que l'article dit vraiment.\n\n"
			. "Règles :\n"
			. "- Chaque fait retenu est accompagné d'une citation exacte et courte de l'article (copiée mot pour mot).\n"
			. "- Repère les données datées : chiffre, taux, plafond, barème ou dispositif rattaché à une année passée, ou présenté comme actuel alors qu'il dépend d'une date ancienne. Ne corrige rien, signale.\n"
			. "- Distingue ce que l'article affirme de ce qu'il ne fait qu'évoquer.\n"
			. "- Propose 3 sujets de recherche courts (2 à 4 mots, sans article ni année) qui décrivent ce que l'article couvre, tels qu'un internaute les taperait.\n\n"
			. "Réponds uniquement par un objet JSON valide :\n"
			. "{\n"
			. "  \"question_principale\": \"la question à laquelle l'article répond d'abord\",\n"
			. "  \"reponse_courte\": \"la réponse de l'article en 2 phrases, avec ses chiffres clés\",\n"
			. "  \"public\": \"à qui s'adresse l'article\",\n"
			. "  \"angle\": \"ce qui distingue cet article (méthode, données propres, cas pratiques...) ou 'générique'\",\n"
			. "  \"sujets_recherche\": [\"...\", \"...\", \"...\"],\n"
			. "  \"sections\": [{\"titre\": \"titre de section\", \"resume\": \"ce qu'elle établit, en une phrase\"}],\n"
			. "  \"faits\": [{\"fait\": \"énoncé autonome\", \"citation\": \"extrait exact\", \"section\": \"titre de section\"}],\n"
			. "  \"questions_couvertes\": [\"questions précises auxquelles l'article répond complètement\"],\n"
			. "  \"questions_effleurees\": [\"questions évoquées sans réponse complète\"],\n"
			. "  \"donnees_datees\": [{\"citation\": \"extrait exact\", \"raison\": \"pourquoi c'est probablement périmé\"}]\n"
			. "}\n"
			. "Faits : 8 à 20, les plus utiles au lecteur. Sections : toutes les sections de niveau 2.";
	}

	/** @return array|WP_Error */
	public static function reading( $post_id, array $article, $force = false ) {
		$hash = md5( $article['text'] );
		$prev = get_post_meta( $post_id, QUINTESSIA_Meta::READING, true );
		if ( ! $force && is_array( $prev ) && ( $prev['hash'] ?? '' ) === $hash ) {
			return $prev;
		}
		$user = "TITRE : {$article['title']}\nPUBLIÉ : {$article['published']} — MIS À JOUR : {$article['modified']}\nDATE DU JOUR : " . gmdate( 'Y-m-d' ) . "\n\n=== ARTICLE ===\n" . $article['text'];
		$data = QUINTESSIA_LLM::complete_json( self::reading_prompt(), $user, 'Lecture de l\'article', 12000 );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['hash'] = $hash;
		$data['date'] = current_time( 'mysql' );
		update_post_meta( $post_id, QUINTESSIA_Meta::READING, $data );
		return $data;
	}

	/* =========================================================
	 * 2. Sujets cibles
	 * ========================================================= */

	public static function topics( $post_id, $reading = null ) {
		$raw = (string) get_post_meta( $post_id, QUINTESSIA_Meta::KEYWORDS, true );
		if ( '' === trim( $raw ) ) {
			$raw = (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
		}
		if ( '' === trim( $raw ) ) {
			$raw = str_replace( ',', "\n", (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
		}
		if ( '' === trim( $raw ) && is_array( $reading ) && ! empty( $reading['sujets_recherche'] ) ) {
			$raw = implode( "\n", (array) $reading['sujets_recherche'] );
		}
		if ( '' === trim( $raw ) ) {
			$raw = wp_strip_all_tags( get_the_title( $post_id ) );
		}
		$topics = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) ) );
		return array_slice( array_values( array_unique( $topics ) ), 0, 10 );
	}

	/* =========================================================
	 * 3. Collecte et fusion des candidats
	 * ========================================================= */

	public static function sources() {
		return array(
			'gsc'        => array( 'QUINTESSIA_Source_GSC', 'Search Console' ),
			'bing'       => array( 'QUINTESSIA_Source_Bing', 'Bing Webmaster Tools' ),
			'dataforseo' => array( 'QUINTESSIA_Source_DataForSEO', 'DataForSEO LLM Mentions' ),
			'ahrefs'     => array( 'QUINTESSIA_Source_Ahrefs', 'Ahrefs Brand Radar' ),
		);
	}

	/** Fusionne les formulations identiques (après normalisation) en gardant toutes les preuves. */
	public static function merge( array $cands ) {
		$m = array();
		foreach ( $cands as $c ) {
			$k = QUINTESSIA_Util::normalize( $c['text'] );
			if ( '' === $k ) {
				continue;
			}
			if ( ! isset( $m[ $k ] ) ) {
				$m[ $k ] = array( 'text' => $c['text'], 'sources' => array(), 'gsc_imp' => 0, 'bing_imp' => 0, 'clicks' => 0, 'position' => null, 'volume' => 0, 'ai_count' => 0, 'platforms' => array(), 'citations' => array(), 'answers' => array() );
			}
			$x = &$m[ $k ];
			$x['sources'][] = $c['source'];
			if ( 'gsc' === $c['source'] ) {
				$x['gsc_imp'] += (int) $c['impressions'];
				$x['text']     = $c['text']; // La formulation GSC est la plus fidèle.
			}
			if ( 'bing' === $c['source'] ) {
				$x['bing_imp'] += (int) $c['impressions'];
			}
			$x['clicks'] += (int) ( $c['clicks'] ?? 0 );
			if ( isset( $c['position'] ) && $c['position'] ) {
				$x['position'] = null === $x['position'] ? $c['position'] : min( $x['position'], $c['position'] );
			}
			$x['volume']    = max( $x['volume'], (int) ( $c['volume'] ?? 0 ) );
			$x['ai_count'] += (int) ( $c['ai_count'] ?? 0 );
			$x['platforms'] = array_merge( $x['platforms'], (array) ( $c['platforms'] ?? array() ) );
			$x['citations'] = array_merge( $x['citations'], (array) ( $c['citations'] ?? array() ) );
			if ( ! empty( $c['answer'] ) ) {
				$x['answers'][] = $c['answer'];
			}
			unset( $x );
		}
		foreach ( $m as &$x ) {
			$x['sources']   = array_values( array_unique( $x['sources'] ) );
			$x['platforms'] = array_values( array_unique( array_filter( $x['platforms'] ) ) );
		}
		unset( $x );
		$list = array_values( $m );
		usort( $list, function ( $a, $b ) {
			return self::demand_value( $b ) <=> self::demand_value( $a );
		} );
		return $list;
	}

	private static function demand_value( $x ) {
		return ( $x['gsc_imp'] + $x['bing_imp'] ) * 1000 + $x['volume'] * 10 + $x['ai_count'];
	}

	/* =========================================================
	 * 4. Regroupement par intention (moteur), avec repli sans moteur
	 * ========================================================= */

	private static function grouping_prompt( $fanout_max ) {
		return "Tu appliques la méthode « prompt-finder » à une seule page. Tu reçois des formulations réelles (Search Console, Bing, questions posées aux IA) avec leur source et leur preuve, et la fiche de lecture de l'article.\n\n"
			. "Tâches :\n"
			. "1. Regroupe les formulations par intention : plusieurs formulations du même besoin forment un groupe. Une formulation n'appartient qu'à un groupe. 25 groupes au plus ; écarte les formulations hors sujet de la page ou purement navigationnelles (liste \"ecartees\").\n"
			. "2. Pour chaque groupe, rédige le prompt tel qu'un internaute le poserait à une IA : demande complète en français naturel, à la première personne quand c'est le registre réel, avec le contexte restrictif (profil, budget, lieu, contrainte) seulement s'il figure dans les formulations sources. Sans nom de marque du site. Reformule sans changer le sens.\n"
			. "3. Étage : BOFU (prix, coût, meilleur, comparatif, avis, alternative, souscrire, simulation), MOFU (choisir, critères, différence, avantages), TOFU (définition, fonctionnement).\n"
			. "4. Couverture par l'article, d'après la fiche : \"oui\" (répond complètement), \"partiel\" (évoque sans répondre), \"non\".\n"
			. "5. Ajoute au plus {$fanout_max} intentions de fan-out : sous-questions qu'un moteur génératif poserait pour répondre au sujet principal (critères, prix, comparaison, objection) et qu'aucune formulation ne couvre. Elles sont des hypothèses.\n\n"
			. "Réponds uniquement par un objet JSON valide :\n"
			. "{\n"
			. "  \"groupes\": [{\"intention\": \"libellé court\", \"prompt\": \"...\", \"verbatim\": id de la formulation la plus représentative, \"membres\": [ids], \"etage\": \"BOFU|MOFU|TOFU\", \"couverture\": \"oui|partiel|non\"}],\n"
			. "  \"fanout\": [{\"intention\": \"...\", \"prompt\": \"...\", \"etage\": \"BOFU|MOFU|TOFU\", \"couverture\": \"oui|partiel|non\"}],\n"
			. "  \"ecartees\": [ids]\n"
			. "}";
	}

	private static function simple_groups( array $slice ) {
		$groups = array();
		foreach ( array_slice( $slice, 0, 60, true ) as $i => $x ) {
			$groups[] = array( 'intention' => $x['text'], 'prompt' => $x['text'], 'verbatim' => $i, 'membres' => array( $i ), 'etage' => QUINTESSIA_Util::funnel_hint( $x['text'] ), 'couverture' => 'inconnu', 'hypothese' => false );
		}
		return $groups;
	}

	private static function group( array $merged, $reading, &$note ) {
		$fanout_max = max( 0, (int) round( (int) QUINTESSIA_Settings::get( 'prompts_max' ) * (int) QUINTESSIA_Settings::get( 'fanout_share' ) / 100 ) );
		$slice      = array_slice( $merged, 0, 200 );

		if ( ! QUINTESSIA_LLM::available() ) {
			$note = 'Regroupement simple (moteur de rédaction non configuré) : une formulation = un groupe.';
			return self::simple_groups( $slice );
		}

		$lines = array();
		foreach ( $slice as $i => $x ) {
			$proof = array();
			if ( $x['gsc_imp'] ) {
				$proof[] = 'GSC ' . $x['gsc_imp'] . ' impr.';
			}
			if ( $x['bing_imp'] ) {
				$proof[] = 'Bing ' . $x['bing_imp'] . ' impr.';
			}
			if ( $x['volume'] ) {
				$proof[] = 'volume ' . $x['volume'];
			}
			if ( $x['ai_count'] ) {
				$proof[] = $x['ai_count'] . ' réponse(s) IA';
			}
			$lines[] = $i . ' | ' . $x['text'] . ' | ' . implode( ', ', $x['sources'] ) . ' | ' . implode( ', ', $proof );
		}
		$fiche = is_array( $reading ) ? wp_json_encode( array(
			'question_principale'  => $reading['question_principale'] ?? '',
			'sections'             => $reading['sections'] ?? array(),
			'questions_couvertes'  => $reading['questions_couvertes'] ?? array(),
			'questions_effleurees' => $reading['questions_effleurees'] ?? array(),
		), JSON_UNESCAPED_UNICODE ) : '(fiche indisponible)';

		$user = "FICHE DE LECTURE :\n{$fiche}\n\nFORMULATIONS (id | texte | sources | preuve) :\n" . implode( "\n", $lines );
		$data = QUINTESSIA_LLM::complete_json( self::grouping_prompt( $fanout_max ), $user, 'Regroupement par intention', 6000 );
		if ( is_wp_error( $data ) ) {
			$note = 'Regroupement par le moteur impossible (' . $data->get_error_message() . ') : une formulation = un groupe.';
			return self::simple_groups( $slice );
		}

		$groups = array();
		$used   = array();
		foreach ( (array) ( $data['groupes'] ?? array() ) as $g ) {
			$members = array_values( array_filter( array_map( 'intval', (array) ( $g['membres'] ?? array() ) ), function ( $id ) use ( $slice, &$used ) {
				if ( ! isset( $slice[ $id ] ) || isset( $used[ $id ] ) ) {
					return false;
				}
				$used[ $id ] = true;
				return true;
			} ) );
			if ( ! $members || empty( $g['prompt'] ) ) {
				continue;
			}
			$verb     = isset( $slice[ (int) ( $g['verbatim'] ?? -1 ) ] ) && in_array( (int) $g['verbatim'], $members, true ) ? (int) $g['verbatim'] : $members[0];
			$groups[] = array(
				'intention'  => sanitize_text_field( $g['intention'] ?? '' ),
				'prompt'     => sanitize_text_field( $g['prompt'] ),
				'verbatim'   => $verb,
				'membres'    => $members,
				'etage'      => in_array( $g['etage'] ?? '', array( 'BOFU', 'MOFU', 'TOFU' ), true ) ? $g['etage'] : 'TOFU',
				'couverture' => in_array( $g['couverture'] ?? '', array( 'oui', 'partiel', 'non' ), true ) ? $g['couverture'] : 'non',
				'hypothese'  => false,
			);
		}
		foreach ( array_slice( (array) ( $data['fanout'] ?? array() ), 0, $fanout_max ) as $f ) {
			if ( empty( $f['prompt'] ) ) {
				continue;
			}
			$groups[] = array(
				'intention'  => sanitize_text_field( $f['intention'] ?? '' ),
				'prompt'     => sanitize_text_field( $f['prompt'] ),
				'verbatim'   => null,
				'membres'    => array(),
				'etage'      => in_array( $f['etage'] ?? '', array( 'BOFU', 'MOFU', 'TOFU' ), true ) ? $f['etage'] : 'TOFU',
				'couverture' => in_array( $f['couverture'] ?? '', array( 'oui', 'partiel', 'non' ), true ) ? $f['couverture'] : 'non',
				'hypothese'  => true,
			);
		}
		$note = sprintf( '%d formulations regroupées en %d intentions, %d hypothèses de fan-out, %d écartées.', count( $slice ), count( array_filter( $groups, function ( $g ) {
			return ! $g['hypothese'];
		} ) ), count( array_filter( $groups, function ( $g ) {
			return $g['hypothese'];
		} ) ), count( (array) ( $data['ecartees'] ?? array() ) ) );
		return $groups;
	}

	/* =========================================================
	 * 5. Présence et score (déterministes, sans moteur)
	 * ========================================================= */

	private static function domain_match( $domain, $target ) {
		return $domain === $target || substr( $domain, - strlen( '.' . $target ) ) === '.' . $target;
	}

	public static function score( array $groups, array $merged, $page_url ) {
		$own      = QUINTESSIA_Settings::own_domain();
		$comps    = QUINTESSIA_Settings::competitors();
		$page_key = QUINTESSIA_Util::url_key( $page_url );

		foreach ( $groups as &$g ) {
			$members = array();
			foreach ( $g['membres'] as $id ) {
				$members[] = $merged[ $id ];
			}
			$sources = array();
			$imp     = 0;
			$vol     = 0;
			$ai      = 0;
			$best    = null;
			$cites   = array();
			$plats   = array();
			foreach ( $members as $x ) {
				$sources = array_merge( $sources, $x['sources'] );
				$imp    += $x['gsc_imp'] + $x['bing_imp'];
				$vol     = max( $vol, $x['volume'] );
				$ai     += $x['ai_count'];
				if ( null !== $x['position'] ) {
					$best = null === $best ? $x['position'] : min( $best, $x['position'] );
				}
				$cites = array_merge( $cites, $x['citations'] );
				$plats = array_merge( $plats, $x['platforms'] );
			}
			$sources        = array_values( array_unique( $sources ) );
			$has_corpus     = (bool) array_intersect( $sources, array( 'dataforseo', 'ahrefs' ) );
			$g['sources']   = $g['hypothese'] ? array( 'fan-out' ) : $sources;
			$g['proof']     = array( 'impressions' => $imp, 'volume' => $vol, 'ai' => $ai, 'position' => $best );
			$g['platforms'] = array_values( array_unique( $plats ) );
			$g['verbatim_text'] = null !== $g['verbatim'] ? $merged[ $g['verbatim'] ]['text'] : '';

			// Pages du site citées.
			$own_urls   = array();
			$others     = array();
			$other_urls = array();
			$comp_hit = array_fill_keys( $comps, null );
			foreach ( $cites as $c ) {
				$d = $c['domain'];
				if ( $own && self::domain_match( $d, $own ) ) {
					$k = QUINTESSIA_Util::url_key( $c['url'] );
					if ( ! isset( $own_urls[ $k ] ) ) {
						$own_urls[ $k ] = array( 'url' => $c['url'], 'platforms' => array(), 'count' => 0 );
					}
					$own_urls[ $k ]['count']++;
					$own_urls[ $k ]['platforms'][] = $c['platform'];
					continue;
				}
				$matched = false;
				foreach ( $comps as $cd ) {
					if ( self::domain_match( $d, $cd ) ) {
						$matched = true;
						if ( ! $comp_hit[ $cd ] ) {
							$comp_hit[ $cd ] = array( 'url' => $c['url'], 'title' => $c['title'] ?? '', 'count' => 0 );
						}
						$comp_hit[ $cd ]['count']++;
					}
				}
				if ( ! $matched ) {
					$others[ $d ] = ( $others[ $d ] ?? 0 ) + 1;
					$ou           = strtok( $c['url'], '#' );
					if ( ! isset( $other_urls[ $ou ] ) ) {
						$other_urls[ $ou ] = array( 'url' => $ou, 'title' => $c['title'] ?? '', 'domain' => $d, 'count' => 0 );
					}
					$other_urls[ $ou ]['count']++;
				}
			}
			foreach ( $own_urls as &$u ) {
				$u['platforms'] = array_values( array_unique( array_filter( $u['platforms'] ) ) );
			}
			unset( $u );
			uasort( $own_urls, function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			} );
			arsort( $others );

			// Présence du site.
			if ( $own_urls ) {
				$client            = 'cite';
				$g['lecture']      = isset( $own_urls[ $page_key ] ) ? 'alignee' : 'autre page';
			} elseif ( null !== $best && $best <= 10 ) {
				$client       = 'seo';
				$g['lecture'] = '';
			} else {
				$client       = $has_corpus ? 'absent' : 'inconnu';
				$g['lecture'] = '';
			}
			$g['client']        = $client;
			$g['client_urls']   = array_slice( array_values( $own_urls ), 0, 3 );
			$g['competitors']   = array();
			$comp_present       = false;
			foreach ( $comps as $cd ) {
				$state = $comp_hit[ $cd ] ? 'cite' : ( $has_corpus ? 'absent' : 'inconnu' );
				if ( 'cite' === $state ) {
					$comp_present = true;
				}
				$g['competitors'][ $cd ] = array( 'state' => $state, 'page' => $comp_hit[ $cd ] );
			}
			$g['others'] = array_slice( array_keys( $others ), 0, 4 );
			uasort( $other_urls, function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			} );
			$g['other_pages'] = array_slice( array_values( $other_urls ), 0, 2 );
			$g['others_cited'] = count( $others ) > 0;

			// Composantes du score (pondérations du skill prompt-finder).
			$etage = $g['etage'];
			if ( 'BOFU' !== $etage && QUINTESSIA_Util::has_decision_marker( $g['prompt'] . ' ' . $g['verbatim_text'] ) ) {
				$etage = 'BOFU';
			}
			$g['etage']        = $etage;
			$g['s_decision']   = array( 'BOFU' => 30, 'MOFU' => 18, 'TOFU' => 6 )[ $etage ];
			$client_present    = 'cite' === $client;
			$any_present       = $comp_present || $g['others_cited'];
			if ( ! $client_present && $comp_present ) {
				$g['s_enjeu'] = 25;
			} elseif ( ! $client_present && ! $any_present ) {
				$g['s_enjeu'] = 18;
			} elseif ( ! $client_present ) {
				$g['s_enjeu'] = 21; // D'autres sites sont cités, pas les concurrents suivis.
			} elseif ( $comp_present ) {
				$g['s_enjeu'] = 12;
			} else {
				$g['s_enjeu'] = 8; // Prompt de contrôle.
			}
			$cov = $g['couverture'];
			if ( 'oui' === $cov ) {
				$g['s_capacite'] = 15;
			} elseif ( 'partiel' === $cov ) {
				$g['s_capacite'] = 11;
			} elseif ( 'autre page' === $g['lecture'] ) {
				$g['s_capacite'] = 7;
			} elseif ( 'inconnu' === $cov ) {
				$g['s_capacite'] = 11;
			} else {
				$g['s_capacite'] = 3;
			}
			$indep       = array_intersect( $sources, array( 'gsc', 'bing', 'dataforseo', 'ahrefs' ) );
			$g['bonus']  = ( ! $g['hypothese'] && count( $indep ) >= 2 ) ? 5 : 0;
			$g['d_type'] = $g['hypothese'] ? 'none' : ( $imp > 0 ? 'imp' : ( $vol > 0 ? 'vol' : ( $ai > 0 ? 'ai' : 'none' ) ) );
			$g['d_value'] = array( 'imp' => $imp, 'vol' => $vol, 'ai' => $ai, 'none' => 0 )[ $g['d_type'] ];
		}
		unset( $g );

		// Demande réelle : centile dans le lot, par type de preuve (impressions, puis volume, puis réponses IA).
		foreach ( array( 'imp', 'vol', 'ai' ) as $t ) {
			$vals = array();
			foreach ( $groups as $i => $g ) {
				if ( $g['d_type'] === $t ) {
					$vals[ $i ] = $g['d_value'];
				}
			}
			foreach ( QUINTESSIA_Util::percentiles( $vals ) as $i => $p ) {
				$groups[ $i ]['s_demande'] = (int) round( 30 * $p );
			}
		}
		foreach ( $groups as &$g ) {
			$g['s_demande'] = $g['s_demande'] ?? 0;
			$g['score']     = min( 100, $g['s_demande'] + $g['s_decision'] + $g['s_enjeu'] + $g['s_capacite'] + $g['bonus'] );
		}
		unset( $g );
		usort( $groups, function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );
		return $groups;
	}

	/** Sélection : N prompts, part de fan-out plafonnée, prompts de contrôle conservés. */
	public static function select( array $groups ) {
		$max     = (int) QUINTESSIA_Settings::get( 'prompts_max' );
		$fo_max  = (int) floor( $max * (int) QUINTESSIA_Settings::get( 'fanout_share' ) / 100 );
		$sel     = array();
		$fo      = 0;
		foreach ( $groups as $i => $g ) {
			if ( count( $sel ) >= $max ) {
				break;
			}
			if ( $g['hypothese'] ) {
				if ( $fo >= $fo_max ) {
					continue;
				}
				$fo++;
			}
			$sel[] = $i;
		}
		// Garder les prompts où le site est déjà cité : sans eux, une perte de citation passerait inaperçue.
		foreach ( $groups as $i => $g ) {
			if ( 'cite' === $g['client'] && ! in_array( $i, $sel, true ) ) {
				if ( count( $sel ) >= $max ) {
					for ( $j = count( $sel ) - 1; $j >= 0; $j-- ) {
						if ( 'cite' !== $groups[ $sel[ $j ] ]['client'] ) {
							array_splice( $sel, $j, 1 );
							break;
						}
					}
				}
				$sel[] = $i;
			}
		}
		sort( $sel );
		return $sel;
	}

	/* =========================================================
	 * Exécution complète
	 * ========================================================= */

	/** @return array|WP_Error */
	public static function run( $post_id, $force = false ) {
		$url = get_permalink( $post_id );
		if ( ! $url || 'publish' !== get_post_status( $post_id ) ) {
			return new WP_Error( 'quintessia-unpublished', 'Le contenu doit être publié pour être analysé.' );
		}
		@set_time_limit( 300 ); // phpcs:ignore -- appels externes successifs.
		QUINTESSIA_Costs::reset();
		$state = array( 'notes' => array(), 'costs' => array() );
		$state = self::step_reading( $post_id, $state, $force );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$state = self::step_collect( $post_id, $state, $force );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return self::step_group( $post_id, $state );
	}

	private static function state_key( $post_id ) {
		return 'quintessia-state-' . $post_id;
	}

	public static function run_step( $post_id, $step, $force = false ) {
		$url = get_permalink( $post_id );
		if ( ! $url || 'publish' !== get_post_status( $post_id ) ) {
			return new WP_Error( 'quintessia-unpublished', 'Le contenu doit être publié pour être analysé.' );
		}
		@set_time_limit( 120 );

		if ( 'reading' === $step ) {
			QUINTESSIA_Costs::reset();
			$state = array( 'notes' => array(), 'costs' => array() );
			$state = self::step_reading( $post_id, $state, $force );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			set_transient( self::state_key( $post_id ), $state, 1800 );
			return 'collect';
		}

		$state = get_transient( self::state_key( $post_id ) );
		if ( ! is_array( $state ) ) {
			return new WP_Error( 'quintessia-state', 'État intermédiaire perdu, relancez l\'analyse.' );
		}
		QUINTESSIA_Costs::restore( $state['costs'] );

		if ( 'collect' === $step ) {
			$state = self::step_collect( $post_id, $state, $force );
			if ( is_wp_error( $state ) ) {
				delete_transient( self::state_key( $post_id ) );
				return $state;
			}
			set_transient( self::state_key( $post_id ), $state, 1800 );
			return 'group';
		}

		if ( 'group' === $step ) {
			$result = self::step_group( $post_id, $state );
			delete_transient( self::state_key( $post_id ) );
			return $result;
		}

		return new WP_Error( 'quintessia-step', 'Étape inconnue : ' . $step );
	}

	private static function step_reading( $post_id, array $state, $force ) {
		$article = QUINTESSIA_Article::read( $post_id );
		$reading = QUINTESSIA_LLM::available() ? self::reading( $post_id, $article, $force ) : null;
		if ( is_wp_error( $reading ) ) {
			$state['notes'][] = 'Lecture de l\'article par le moteur impossible : ' . $reading->get_error_message();
			$reading = null;
		}
		$state['article'] = $article;
		$state['reading'] = $reading;
		$state['topics']  = self::topics( $post_id, $reading );
		$state['costs']   = QUINTESSIA_Costs::all();
		return $state;
	}

	private static function step_collect( $post_id, array $state, $force ) {
		$url     = get_permalink( $post_id );
		$levers  = array();
		$all     = array();
		foreach ( self::sources() as $key => $def ) {
			$res            = call_user_func( array( $def[0], 'collect' ), $post_id, $url, $state['topics'], $force );
			$levers[ $key ] = array( 'label' => $def[1], 'active' => $res['active'], 'message' => $res['message'], 'count' => count( $res['candidates'] ) );
			$all            = array_merge( $all, $res['candidates'] );
		}
		if ( ! $all ) {
			$state['notes'][] = 'Aucune formulation collectée : vérifier les sources dans les réglages, ou les sujets cibles.';
		}
		$state['levers'] = $levers;
		$state['all']    = $all;
		$state['costs']  = QUINTESSIA_Costs::all();
		return $state;
	}

	private static function step_group( $post_id, array $state ) {
		$url     = get_permalink( $post_id );
		$merged  = self::merge( $state['all'] );
		$levers  = $state['levers'];
		$notes   = $state['notes'];
		$article = $state['article'];
		$reading = $state['reading'];

		update_post_meta( $post_id, '_quintessia-candidates', array(
			'date'   => current_time( 'mysql' ),
			'count'  => count( $merged ),
			'levers' => $levers,
		) );
		$gnote  = '';
		$groups = $merged ? self::group( $merged, $reading, $gnote ) : array();
		if ( $gnote ) {
			$notes[] = $gnote;
		}
		$groups   = self::score( $groups, $merged, $url );
		$selected = self::select( $groups );

		$cited_pages = array();
		foreach ( $groups as $g ) {
			foreach ( $g['client_urls'] as $u ) {
				$k = QUINTESSIA_Util::url_key( $u['url'] );
				if ( ! isset( $cited_pages[ $k ] ) ) {
					$cited_pages[ $k ] = array( 'url' => $u['url'], 'count' => 0, 'platforms' => array(), 'prompts' => 0, 'this_page' => QUINTESSIA_Util::url_key( $url ) === $k );
				}
				$cited_pages[ $k ]['count']    += $u['count'];
				$cited_pages[ $k ]['platforms'] = array_values( array_unique( array_merge( $cited_pages[ $k ]['platforms'], $u['platforms'] ) ) );
				$cited_pages[ $k ]['prompts']++;
			}
		}

		$real = array_filter( $groups, function ( $g ) {
			return ! $g['hypothese'];
		} );
		$diag = array(
			'version'     => QUINTESSIA_VERSION,
			'date'        => current_time( 'mysql' ),
			'url'         => $url,
			'topics'      => $state['topics'],
			'levers'      => $levers,
			'notes'       => $notes,
			'article'     => array( 'source' => $article['source'], 'truncated' => $article['truncated'], 'chars' => mb_strlen( $article['text'] ), 'modified' => $article['modified'], 'stale' => $article['stale'] ),
			'candidates'  => count( $merged ),
			'groups'      => $groups,
			'selected'    => $selected,
			'kpi'         => array(
				'groups'        => count( $real ),
				'retained'      => count( $selected ),
				'cited'         => count( array_filter( $groups, function ( $g ) {
					return 'cite' === $g['client'];
				} ) ),
				'comp_not_us'   => count( array_filter( $groups, function ( $g ) {
					return 'cite' !== $g['client'] && in_array( 'cite', wp_list_pluck( $g['competitors'], 'state' ), true );
				} ) ),
				'page_citations' => array_sum( array_map( function ( $p ) {
					return $p['this_page'] ? $p['count'] : 0;
				}, $cited_pages ) ),
			),
			'cited_pages' => array_values( $cited_pages ),
			'costs'       => QUINTESSIA_Costs::all(),
		);
		$diag['cost_eur'] = QUINTESSIA_Costs::euros( $diag['costs'] );
		update_post_meta( $post_id, QUINTESSIA_Meta::DIAGNOSTIC, $diag );
		return $diag;
	}

	/** Revérification mensuelle : nombre de réponses IA qui citent la page. */
	public static function citation_count( $post_id ) {
		$url = get_permalink( $post_id );
		if ( QUINTESSIA_Source_Ahrefs::enabled() ) {
			return QUINTESSIA_Source_Ahrefs::citations_of( $url );
		}
		if ( QUINTESSIA_Source_DataForSEO::enabled() ) {
			$res = QUINTESSIA_Source_DataForSEO::collect( $post_id, $url, self::topics( $post_id, get_post_meta( $post_id, QUINTESSIA_Meta::READING, true ) ), true );
			if ( ! $res['active'] ) {
				return new WP_Error( 'quintessia-dfs', $res['message'] );
			}
			$key = QUINTESSIA_Util::url_key( $url );
			$n   = 0;
			foreach ( $res['candidates'] as $c ) {
				foreach ( $c['citations'] as $ci ) {
					if ( QUINTESSIA_Util::url_key( $ci['url'] ) === $key ) {
						$n++;
						break;
					}
				}
			}
			return $n;
		}
		return new WP_Error( 'quintessia-no-source', 'Aucune source de citations IA active (DataForSEO ou Ahrefs).' );
	}
}
