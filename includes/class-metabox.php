<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Panneau « Présence IA et résumé GEO » dans l'éditeur, actions AJAX et sauvegarde.
 */
class QUINTESSIA_Metabox {

	const NONCE  = 'quintessia-nonce';
	const NOTICE = '_quintessia-notice';

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_quintessia-analyze', array( __CLASS__, 'ajax_analyze' ) );
		add_action( 'wp_ajax_quintessia-generate', array( __CLASS__, 'ajax_generate' ) );
		add_action( 'wp_ajax_quintessia-reset', array( __CLASS__, 'ajax_reset' ) );
		add_action( 'wp_ajax_quintessia-csv', array( __CLASS__, 'ajax_csv' ) );
		add_action( 'wp_ajax_quintessia-status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'admin_post_nopriv_quintessia_bg_run', array( __CLASS__, 'bg_run' ) );
		add_action( 'admin_post_quintessia_bg_run', array( __CLASS__, 'bg_run' ) );
		foreach ( (array) QUINTESSIA_Settings::get( 'post_types' ) as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'column' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'column_value' ), 10, 2 );
		}
	}

	public static function add() {
		foreach ( (array) QUINTESSIA_Settings::get( 'post_types' ) as $pt ) {
			add_meta_box( 'quintessia-box', 'Présence IA et résumé GEO', array( __CLASS__, 'render' ), $pt, 'normal', 'high' );
		}
	}

	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'quintessia-admin', QUINTESSIA_URL . 'assets/admin.css', array(), QUINTESSIA_VERSION );
		wp_enqueue_script( 'quintessia-admin', QUINTESSIA_URL . 'assets/admin.js', array( 'jquery' ), QUINTESSIA_VERSION, true );
		wp_localize_script( 'quintessia-admin', 'QuintessIA', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( self::NONCE ),
		) );
	}

	public static function render( $post ) {
		wp_nonce_field( 'quintessia-save', 'quintessia-save-nonce' );
		echo '<div id="quintessia-panel" data-post="' . esc_attr( $post->ID ) . '">';
		echo self::panel_html( $post->ID ); // phpcs:ignore -- échappé dans panel_html.
		echo '</div>';
	}

	/* ---------- Helpers d'affichage ---------- */

	private static function table( array $rows, array $head, callable $cells, $class = '' ) {
		if ( empty( $rows ) ) {
			echo '<p class="quintessia-muted">Aucune donnée.</p>';
			return;
		}
		echo '<table class="widefat striped quintessia-table ' . esc_attr( $class ) . '"><thead><tr>';
		foreach ( $head as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $k => $r ) {
			echo '<tr>';
			foreach ( $cells( $r, $k ) as $c ) {
				echo '<td>' . $c . '</td>'; // phpcs:ignore -- échappé dans le callback.
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function badge( $state, $extra = '' ) {
		$labels = array( 'cite' => 'cité', 'seo' => 'top 10 SEO', 'absent' => 'absent', 'inconnu' => 'inconnu', 'oui' => 'oui', 'partiel' => 'partiel', 'non' => 'non' );
		return '<span class="quintessia-b quintessia-b-' . esc_attr( $state ) . '">' . esc_html( $labels[ $state ] ?? $state ) . '</span>' . ( $extra ? ' ' . $extra : '' );
	}

	private static function short_url( $url ) {
		$p = wp_parse_url( $url );
		return ( $p['path'] ?? '/' ) ?: '/';
	}

	private static function proof_html( $g ) {
		$p   = $g['proof'];
		$out = array();
		if ( $p['impressions'] ) {
			$out[] = number_format_i18n( $p['impressions'] ) . ' impr.';
		}
		if ( $p['volume'] ) {
			$out[] = 'vol. ' . number_format_i18n( $p['volume'] );
		}
		if ( $p['ai'] ) {
			$out[] = $p['ai'] . ' rép. IA';
		}
		if ( null !== $p['position'] ) {
			$out[] = 'pos. ' . $p['position'];
		}
		return esc_html( implode( ', ', $g['sources'] ) ) . '<br><span class="quintessia-muted">' . esc_html( implode( ' · ', $out ) ) . '</span>';
	}

	private static function prompt_row( $g, $n, $comps ) {
		$tip   = sprintf( 'Demande %d/30 · Décision %d/30 · Enjeu %d/25 · Capacité %d/15%s', $g['s_demande'], $g['s_decision'], $g['s_enjeu'], $g['s_capacite'], $g['bonus'] ? ' · +5 deux sources' : '' );
		$cells = array(
			$n,
			'<strong title="' . esc_attr( $tip ) . '">' . (int) $g['score'] . '</strong>',
			esc_html( $g['prompt'] ) . ( $g['hypothese'] ? ' <em class="quintessia-muted">(hypothèse)</em>' : '<br><span class="quintessia-muted">« ' . esc_html( $g['verbatim_text'] ) . ' »</span>' ),
			esc_html( $g['etage'] ),
			self::proof_html( $g ),
			self::badge( $g['couverture'] ),
		);
		$site = self::badge( $g['client'] );
		if ( $g['lecture'] ) {
			$site .= '<br><span class="quintessia-muted">' . esc_html( $g['lecture'] ) . '</span>';
		}
		foreach ( $g['client_urls'] as $u ) {
			$site .= '<br><a href="' . esc_url( $u['url'] ) . '" target="_blank" rel="noopener">' . esc_html( self::short_url( $u['url'] ) ) . '</a> <span class="quintessia-muted">' . esc_html( $u['count'] . ' · ' . implode( ', ', $u['platforms'] ) ) . '</span>';
		}
		$cells[] = $site;
		foreach ( $comps as $cd ) {
			$c    = $g['competitors'][ $cd ] ?? array( 'state' => 'inconnu', 'page' => null );
			$cell = self::badge( $c['state'] );
			if ( ! empty( $c['page']['url'] ) ) {
				$cell .= '<br><a href="' . esc_url( $c['page']['url'] ) . '" target="_blank" rel="noopener">' . esc_html( self::short_url( $c['page']['url'] ) ) . '</a>';
			}
			$cells[] = $cell;
		}
		$cells[] = esc_html( implode( ', ', $g['others'] ) );
		return $cells;
	}

	/* ---------- Panneau ---------- */

	public static function panel_html( $post_id ) {
		$topics   = (string) get_post_meta( $post_id, QUINTESSIA_Meta::KEYWORDS, true );
		$diag     = get_post_meta( $post_id, QUINTESSIA_Meta::DIAGNOSTIC, true );
		$reading  = get_post_meta( $post_id, QUINTESSIA_Meta::READING, true );
		$sum      = get_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, true );
		$status   = get_post_meta( $post_id, QUINTESSIA_Meta::STATUS, true );
		$display  = (int) get_post_meta( $post_id, QUINTESSIA_Meta::DISPLAY, true );
		$alert    = get_post_meta( $post_id, QUINTESSIA_Meta::ALERT, true );
		$notice   = get_post_meta( $post_id, self::NOTICE, true );
		$status   = $status ? $status : 'none';
		$comps    = QUINTESSIA_Settings::competitors();
		$v2       = is_array( $diag ) && isset( $diag['version'] ) && version_compare( $diag['version'], '2.0.0', '>=' );
		$fallback = implode( "\n", QUINTESSIA_Analyzer::topics( $post_id, is_array( $reading ) ? $reading : null ) );

		ob_start();
		?>
		<div class="quintessia-msg" aria-live="polite"></div>
		<?php if ( $notice ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>
		<?php if ( is_array( $alert ) && ! empty( $alert['message'] ) ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $alert['message'] ); ?></p></div>
		<?php endif; ?>
		<?php if ( 'review' === $status ) : ?>
			<div class="notice notice-warning inline"><p>Le contenu a changé depuis la validation du résumé : relisez-le. Il n'est plus affiché tant qu'il n'est pas revalidé.</p></div>
		<?php endif; ?>

		<div class="quintessia-row">
			<div class="quintessia-col">
				<label for="quintessia-topics"><strong>Sujets cibles</strong> (un par ligne, courts : 2 à 4 mots)</label>
				<textarea id="quintessia-topics" name="quintessia[topics]" rows="3" class="widefat" placeholder="<?php echo esc_attr( $fallback ); ?>"><?php echo esc_textarea( $topics ); ?></textarea>
				<p class="description">Servent aux sources « sujet » (DataForSEO, Ahrefs). Vide : mot-clé Yoast / Rank Math, sinon sujets proposés par la lecture de l'article, sinon titre.</p>
			</div>
			<div class="quintessia-col quintessia-actions">
				<button type="button" class="button button-primary" data-quintessia="analyze">1. Lire l'article et analyser les prompts</button>
				<label><input type="checkbox" id="quintessia-force"> ignorer le cache</label>
				<button type="button" class="button" data-quintessia="generate" <?php disabled( ! $v2 ); ?>>2. Générer le résumé</button>
				<?php if ( $v2 || is_array( $sum ) ) : ?>
					<button type="button" class="button quintessia-btn-danger" data-quintessia="reset">Tout supprimer</button>
				<?php endif; ?>
			</div>
		</div>

		<?php if ( is_array( $diag ) && ! $v2 ) : ?>
			<p class="quintessia-warn">Analyse faite avec la version 1 du plugin : relancez l'analyse.</p>
		<?php endif; ?>

		<?php if ( $v2 ) : ?>
			<h3>Analyse du <?php echo esc_html( mysql2date( 'd/m/Y H:i', $diag['date'] ) ); ?> <span class="quintessia-muted">coût estimé <?php echo esc_html( number_format_i18n( $diag['cost_eur'], 3 ) ); ?> €</span></h3>

			<?php self::table( $diag['levers'], array( 'Source', 'État', 'Détail', 'Formulations' ), function ( $l ) {
				return array( esc_html( $l['label'] ), $l['active'] ? '<span class="quintessia-b quintessia-b-oui">active</span>' : '<span class="quintessia-b quintessia-b-inconnu">inactive</span>', esc_html( $l['message'] ), (int) $l['count'] );
			}, 'quintessia-levers' ); ?>
			<?php foreach ( (array) $diag['notes'] as $note ) : ?>
				<p class="quintessia-muted"><?php echo esc_html( $note ); ?></p>
			<?php endforeach; ?>

			<div class="quintessia-kpis">
				<div><span><?php echo (int) $diag['kpi']['groups']; ?></span>intentions trouvées (<?php echo (int) $diag['candidates']; ?> formulations)</div>
				<div><span><?php echo (int) $diag['kpi']['retained']; ?></span>prompts retenus</div>
				<div><span><?php echo (int) $diag['kpi']['cited']; ?></span>intentions où le site est cité</div>
				<div><span><?php echo (int) $diag['kpi']['comp_not_us']; ?></span>concurrent cité, site absent</div>
				<div><span><?php echo (int) $diag['kpi']['page_citations']; ?></span>citations de cette page</div>
			</div>

			<?php if ( is_array( $reading ) && ! empty( $reading['question_principale'] ) ) : ?>
			<details class="quintessia-reading"><summary><strong>Lecture de l'article</strong> <span class="quintessia-muted">(<?php echo esc_html( $diag['article']['source'] . ', ' . number_format_i18n( $diag['article']['chars'] ) . ' caractères' . ( $diag['article']['truncated'] ? ', tronqué' : '' ) ); ?>)</span></summary>
				<p><strong>Question principale :</strong> <?php echo esc_html( $reading['question_principale'] ); ?></p>
				<p><strong>Réponse de l'article :</strong> <?php echo esc_html( $reading['reponse_courte'] ?? '' ); ?></p>
				<p><strong>Public :</strong> <?php echo esc_html( $reading['public'] ?? '' ); ?> — <strong>Angle :</strong> <?php echo esc_html( $reading['angle'] ?? '' ); ?></p>
				<?php if ( ! empty( $reading['faits'] ) ) : ?>
					<p><strong>Faits relevés</strong></p>
					<ul class="quintessia-list"><?php foreach ( (array) $reading['faits'] as $f ) : ?><li><?php echo esc_html( $f['fait'] ?? '' ); ?> <span class="quintessia-muted">« <?php echo esc_html( $f['citation'] ?? '' ); ?> »</span></li><?php endforeach; ?></ul>
				<?php endif; ?>
				<?php if ( ! empty( $reading['questions_effleurees'] ) ) : ?>
					<p><strong>Questions évoquées sans réponse complète :</strong> <?php echo esc_html( implode( ' ; ', (array) $reading['questions_effleurees'] ) ); ?></p>
				<?php endif; ?>
			</details>
			<?php endif; ?>

			<?php
			$stale = (array) $diag['article']['stale'];
			$llm_stale = is_array( $reading ) ? (array) ( $reading['donnees_datees'] ?? array() ) : array();
			if ( $stale || $llm_stale ) :
				?>
				<div class="quintessia-warn"><strong>Données probablement datées dans l'article (<?php echo count( $stale ) + count( $llm_stale ); ?>)</strong> — à mettre à jour dans l'article, le résumé ne les corrige pas.
					<ul class="quintessia-list">
						<?php foreach ( array_slice( $llm_stale, 0, 10 ) as $s ) : ?><li>« <?php echo esc_html( $s['citation'] ?? '' ); ?> » <span class="quintessia-muted"><?php echo esc_html( $s['raison'] ?? '' ); ?></span></li><?php endforeach; ?>
						<?php foreach ( array_slice( $stale, 0, 10 ) as $s ) : ?><li><span class="quintessia-muted"><?php echo esc_html( $s['type'] ); ?> :</span> <?php echo esc_html( $s['extrait'] ); ?></li><?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<h3>Prompts retenus <span class="quintessia-muted">(survoler le score pour le détail)</span></h3>
			<?php
			$head = array( '#', 'Score', 'Prompt', 'Étage', 'Sources et preuve', 'L\'article répond', 'Site' );
			foreach ( $comps as $cd ) {
				$head[] = $cd;
			}
			$head[] = 'Autres cités';
			$sel_rows = array();
			foreach ( (array) $diag['selected'] as $i ) {
				$sel_rows[] = $diag['groups'][ $i ];
			}
			self::table( $sel_rows, $head, function ( $g, $k ) use ( $comps ) {
				return self::prompt_row( $g, $k + 1, $comps );
			}, 'quintessia-prompts' );
			?>

			<details><summary><strong>Banque complète</strong> (<?php echo count( (array) $diag['groups'] ); ?> intentions)</summary>
				<?php
				self::table( (array) $diag['groups'], $head, function ( $g, $k ) use ( $comps, $diag ) {
					$row    = self::prompt_row( $g, in_array( $k, (array) $diag['selected'], true ) ? 'retenu' : '', $comps );
					return $row;
				}, 'quintessia-prompts' );
				?>
			</details>

			<?php if ( ! empty( $diag['cited_pages'] ) ) : ?>
			<details open><summary><strong>Pages du site citées par les IA sur ces intentions</strong></summary>
				<?php self::table( (array) $diag['cited_pages'], array( 'Page', 'Réponses', 'Intentions', 'Plateformes', 'Lecture' ), function ( $p ) {
					return array( '<a href="' . esc_url( $p['url'] ) . '" target="_blank" rel="noopener">' . esc_html( self::short_url( $p['url'] ) ) . '</a>', (int) $p['count'], (int) $p['prompts'], esc_html( implode( ', ', $p['platforms'] ) ), $p['this_page'] ? 'cette page' : '<strong>autre page du site</strong>' );
				} ); ?>
			</details>
			<?php endif; ?>

			<details><summary><strong>Export Brand Radar</strong> (CSV des prompts retenus)</summary>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=quintessia-csv&post=' . $post_id . '&nonce=' . wp_create_nonce( self::NONCE ) ) ); ?>">Télécharger le CSV (<?php echo count( (array) $diag['selected'] ); ?> prompts)</a></p>
				<textarea class="widefat code" rows="6" readonly><?php
					$csv = array( 'prompt,location,tags' );
					foreach ( (array) $diag['selected'] as $i ) {
						$g     = $diag['groups'][ $i ];
						$csv[] = '"' . str_replace( '"', '""', $g['prompt'] ) . '",' . QUINTESSIA_Settings::get( 'country' ) . ',"' . $g['etage'] . ( $g['hypothese'] ? ', hypothese' : '' ) . '"';
					}
					echo esc_textarea( implode( "\n", $csv ) );
				?></textarea>
			</details>

			<details><summary><strong>Coûts de l'analyse</strong></summary>
				<?php self::table( (array) $diag['costs'], array( 'Poste', 'Détail', 'Consommation' ), function ( $c ) {
					$v = isset( $c['usd'] ) ? number_format_i18n( $c['usd'], 4 ) . ' $' : ( isset( $c['units'] ) ? number_format_i18n( $c['units'] ) . ' unités' . ( ! empty( $c['estimated'] ) ? ' (est.)' : '' ) : number_format_i18n( $c['input_tokens'] ) . ' + ' . number_format_i18n( $c['output_tokens'] ) . ' tokens' );
					return array( esc_html( $c['source'] ), esc_html( $c['label'] ), esc_html( $v ) );
				} ); ?>
			</details>
		<?php endif; ?>

		<?php if ( is_array( $sum ) && ! empty( $sum ) ) : ?>
			<h3>Résumé <span class="quintessia-muted">généré le <?php echo esc_html( mysql2date( 'd/m/Y H:i', $sum['date'] ) ); ?> (<?php echo esc_html( $sum['provider'] . ' / ' . $sum['model'] ); ?><?php echo isset( $sum['cost_eur'] ) ? ', ' . esc_html( number_format_i18n( $sum['cost_eur'], 3 ) ) . ' €' : ''; ?>)</span></h3>

			<?php if ( ! empty( $sum['unverified'] ) ) : ?>
				<p class="quintessia-warn"><strong>Chiffres introuvables dans l'article :</strong> <?php echo esc_html( implode( ' ; ', $sum['unverified'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $sum['alerts'] ) ) : ?>
				<div class="quintessia-warn"><strong>Alertes du moteur</strong><ul class="quintessia-list"><?php foreach ( $sum['alerts'] as $a ) : ?><li><?php echo esc_html( $a ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<label><strong>Introduction</strong></label>
			<textarea name="quintessia[intro]" rows="3" class="widefat"><?php echo esc_textarea( $sum['intro'] ); ?></textarea>
			<label><strong>Points clés</strong> (un par ligne)</label>
			<textarea name="quintessia[points]" rows="6" class="widefat"><?php echo esc_textarea( implode( "\n", (array) $sum['points'] ) ); ?></textarea>
			<label><strong>FAQ</strong> (« Q : » puis « R : », ligne vide entre deux questions)</label>
			<textarea name="quintessia[faq]" rows="10" class="widefat"><?php
				$faq_txt = array();
				foreach ( (array) $sum['faq'] as $f ) {
					$faq_txt[] = 'Q : ' . $f['q'] . "\nR : " . $f['a'];
				}
				echo esc_textarea( implode( "\n\n", $faq_txt ) );
			?></textarea>

			<div class="quintessia-row">
				<div class="quintessia-col">
					<?php if ( ! empty( $sum['served'] ) ) : ?>
						<p><strong>Prompts servis :</strong> n° <?php echo esc_html( implode( ', ', $sum['served'] ) ); ?></p>
					<?php endif; ?>
					<?php if ( ! empty( $sum['gaps'] ) ) : ?>
						<p><strong>À ajouter dans l'article</strong> (prompts retenus sans réponse)</p>
						<ul class="quintessia-list"><?php foreach ( $sum['gaps'] as $g ) : ?><li><?php echo esc_html( $g['question'] ); ?><?php echo $g['why'] ? ' <span class="quintessia-muted">— ' . esc_html( $g['why'] ) . '</span>' : ''; ?></li><?php endforeach; ?></ul>
					<?php endif; ?>
					<?php if ( ! empty( $sum['angles'] ) ) : ?>
						<p><strong>Angles présents chez les sites cités</strong></p>
						<ul class="quintessia-list"><?php foreach ( $sum['angles'] as $a ) : ?><li><?php echo esc_html( $a ); ?></li><?php endforeach; ?></ul>
					<?php endif; ?>
				</div>
				<div class="quintessia-col">
					<?php if ( ! empty( $sum['facts'] ) ) : ?>
						<details><summary><strong>Justification des chiffres</strong></summary>
							<ul class="quintessia-list"><?php foreach ( $sum['facts'] as $f ) : ?><li><strong><?php echo esc_html( $f['value'] ); ?></strong> : « <?php echo esc_html( $f['quote'] ); ?> »</li><?php endforeach; ?></ul>
						</details>
					<?php endif; ?>
				</div>
			</div>

			<div class="quintessia-validate">
				<input type="hidden" name="quintessia[shown_status]" value="<?php echo esc_attr( $status ); ?>">
				<label><strong>Statut</strong>
					<select name="quintessia[status]">
						<option value="draft" <?php selected( in_array( $status, array( 'draft', 'none' ), true ) ); ?>>Brouillon</option>
						<option value="validated" <?php selected( $status, 'validated' ); ?>>Validé (relu par un humain)</option>
						<?php if ( 'review' === $status ) : ?><option value="review" selected>À revoir</option><?php endif; ?>
					</select>
				</label>
				<?php if ( ! empty( $sum['stale'] ) ) : ?>
					<label><input type="checkbox" name="quintessia[stale_ack]" value="1"> j'ai vérifié les données datées signalées</label>
				<?php endif; ?>
				<label><input type="checkbox" name="quintessia[display]" value="1" <?php checked( $display ); ?>> afficher sur le site une fois validé</label>
				<span class="quintessia-muted">Mettez à jour l'article pour appliquer.</span>
			</div>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	/* ---------- AJAX ---------- */

	private static function check_ajax() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => 'Droits insuffisants.' ), 403 );
		}
		if ( isset( $_POST['topics'] ) ) {
			update_post_meta( $post_id, QUINTESSIA_Meta::KEYWORDS, sanitize_textarea_field( wp_unslash( $_POST['topics'] ) ) );
		}
		delete_post_meta( $post_id, self::NOTICE );
		return $post_id;
	}

	private static function job_key( $post_id ) {
		return 'quintessia-job-' . $post_id;
	}

	private static $step_labels = array(
		'reading' => 'Étape 1/3 : lecture de l\'article…',
		'collect' => 'Étape 2/3 : collecte des sources…',
		'group'   => 'Étape 3/3 : regroupement et scoring…',
	);

	private static function launch_bg( $post_id, $job, $force = false, $step = '' ) {
		$token   = wp_generate_password( 40, false );
		$job_key = self::job_key( $post_id );
		$label   = $step ? ( self::$step_labels[ $step ] ?? $step ) : '';
		set_transient( $job_key, array(
			'status'  => 'running',
			'action'  => $job,
			'step'    => $step,
			'label'   => $label,
			'token'   => $token,
			'started' => time(),
		), 600 );

		$headers = array();
		if ( isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode(
				$_SERVER['PHP_AUTH_USER'] . ':' . ( $_SERVER['PHP_AUTH_PW'] ?? '' )
			);
		}

		$response = wp_remote_post( admin_url( 'admin-post.php' ), array(
			'timeout'   => 5,
			'blocking'  => true,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'headers'   => $headers,
			'body'      => array(
				'action' => 'quintessia_bg_run',
				'token'  => $token,
				'post'   => $post_id,
				'job'    => $job,
				'step'   => $step,
				'force'  => $force ? 1 : 0,
			),
		) );

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_wp_error( $response ) && strpos( $body, 'QUINTESSIA_OK' ) !== false ) {
			return true;
		}
		return false;
	}

	public static function bg_run() {
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		$token   = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$job     = isset( $_POST['job'] ) ? sanitize_key( $_POST['job'] ) : '';
		$step    = isset( $_POST['step'] ) ? sanitize_key( $_POST['step'] ) : '';
		$force   = ! empty( $_POST['force'] );
		if ( ! $post_id || ! $token || ! $job ) {
			exit;
		}
		$job_key  = self::job_key( $post_id );
		$job_data = get_transient( $job_key );
		if ( ! is_array( $job_data ) || ( $job_data['token'] ?? '' ) !== $token ) {
			exit;
		}

		echo 'QUINTESSIA_OK';
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			if ( ob_get_level() ) {
				@ob_end_flush();
			}
			flush();
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );
		self::run_job( $post_id, $job, $force, $step );
		exit;
	}

	private static function run_job( $post_id, $job, $force, $step = '' ) {
		$job_key = self::job_key( $post_id );

		if ( 'analyze' === $job ) {
			if ( ! $step ) {
				$step = 'reading';
			}
			while ( $step ) {
				@set_time_limit( 300 );
				$label   = self::$step_labels[ $step ] ?? $step;
				$current = get_transient( $job_key );
				if ( is_array( $current ) ) {
					$current['step']  = $step;
					$current['label'] = $label;
					set_transient( $job_key, $current, 600 );
				}

				$res = QUINTESSIA_Analyzer::run_step( $post_id, $step, $force );

				if ( is_wp_error( $res ) ) {
					set_transient( $job_key, array( 'status' => 'error', 'message' => $res->get_error_message() ), 300 );
					return;
				}
				if ( is_string( $res ) ) {
					$step = $res;
					continue;
				}
				delete_post_meta( $post_id, QUINTESSIA_Meta::ALERT );
				set_transient( $job_key, array(
					'status'  => 'done',
					'message' => sprintf( 'Analyse terminée : %d intentions, %d prompts retenus, coût estimé %s €.', $res['kpi']['groups'], $res['kpi']['retained'], number_format( $res['cost_eur'], 3, ',', ' ' ) ),
				), 300 );
				return;
			}
		} elseif ( 'generate' === $job ) {
			@set_time_limit( 300 );
			$res = QUINTESSIA_Generator::run( $post_id );
			if ( is_wp_error( $res ) ) {
				set_transient( $job_key, array( 'status' => 'error', 'message' => $res->get_error_message() ), 300 );
			} else {
				set_transient( $job_key, array(
					'status'  => 'done',
					'message' => 'Résumé généré en brouillon. Relisez-le, passez le statut à « Validé », puis mettez à jour l\'article.',
				), 300 );
			}
		}
	}

	private static function close_and_respond() {
		@header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( array( 'success' => true, 'data' => array( 'status' => 'running' ) ) );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			if ( ob_get_level() ) {
				@ob_end_flush();
			}
			flush();
		}
	}

	public static function ajax_status() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => 'Droits insuffisants.' ), 403 );
		}
		$job_data = get_transient( self::job_key( $post_id ) );
		if ( ! is_array( $job_data ) ) {
			wp_send_json_success( array( 'status' => 'idle' ) );
			return;
		}
		$status = $job_data['status'] ?? 'idle';
		if ( 'running' === $status && ( time() - ( $job_data['started'] ?? 0 ) ) > 720 ) {
			$status = 'error';
			$job_data['message'] = 'L\'étape en cours a dépassé le délai maximum (12 minutes). Vérifiez la configuration PHP du serveur.';
			delete_transient( self::job_key( $post_id ) );
		}
		$response = array( 'status' => $status );
		if ( 'running' === $status && ! empty( $job_data['label'] ) ) {
			$response['label'] = $job_data['label'];
		}
		if ( 'done' === $status || 'error' === $status ) {
			$response['message'] = $job_data['message'] ?? '';
			if ( 'done' === $status ) {
				$response['html'] = self::panel_html( $post_id );
			}
			delete_transient( self::job_key( $post_id ) );
		}
		wp_send_json_success( $response );
	}

	public static function ajax_analyze() {
		$post_id = self::check_ajax();
		$running = get_transient( self::job_key( $post_id ) );
		if ( is_array( $running ) && 'running' === ( $running['status'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => 'Une opération est déjà en cours sur cet article.' ), 429 );
		}
		$force    = ! empty( $_POST['force'] );
		$launched = self::launch_bg( $post_id, 'analyze', $force );
		if ( $launched ) {
			wp_send_json_success( array( 'status' => 'running' ) );
		}
		self::close_and_respond();
		@set_time_limit( 300 );
		ignore_user_abort( true );
		self::run_job( $post_id, 'analyze', $force );
		exit;
	}

	public static function ajax_generate() {
		$post_id = self::check_ajax();
		$running = get_transient( self::job_key( $post_id ) );
		if ( is_array( $running ) && 'running' === ( $running['status'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => 'Une opération est déjà en cours sur cet article.' ), 429 );
		}
		$launched = self::launch_bg( $post_id, 'generate' );
		if ( $launched ) {
			wp_send_json_success( array( 'status' => 'running' ) );
		}
		self::close_and_respond();
		@set_time_limit( 300 );
		ignore_user_abort( true );
		self::run_job( $post_id, 'generate', false );
		exit;
	}

	public static function ajax_reset() {
		$post_id = self::check_ajax();
		delete_post_meta( $post_id, QUINTESSIA_Meta::READING );
		delete_post_meta( $post_id, QUINTESSIA_Meta::DIAGNOSTIC );
		delete_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY );
		delete_post_meta( $post_id, QUINTESSIA_Meta::STATUS );
		delete_post_meta( $post_id, QUINTESSIA_Meta::DISPLAY );
		delete_post_meta( $post_id, QUINTESSIA_Meta::VALIDATED );
		delete_post_meta( $post_id, QUINTESSIA_Meta::CONTENT_MD5 );
		delete_post_meta( $post_id, QUINTESSIA_Meta::ALERT );
		delete_post_meta( $post_id, self::NOTICE );
		wp_send_json_success( array(
			'message' => 'Toutes les données QuintessIA ont été supprimées pour cet article.',
			'html'    => self::panel_html( $post_id ),
		) );
	}

	public static function ajax_csv() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'Droits insuffisants.', 403 );
		}
		$diag = get_post_meta( $post_id, QUINTESSIA_Meta::DIAGNOSTIC, true );
		if ( ! is_array( $diag ) || empty( $diag['selected'] ) ) {
			wp_die( 'Aucune analyse disponible.' );
		}
		$filename = 'brand-radar-' . $post_id . '-' . gmdate( 'Ymd' ) . '.csv';
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'prompt', 'location', 'tags', 'score', 'etage', 'couverture', 'client', 'hypothese' ) );
		foreach ( (array) $diag['selected'] as $i ) {
			$g = $diag['groups'][ $i ];
			fputcsv( $out, array(
				$g['prompt'],
				QUINTESSIA_Settings::get( 'country' ),
				$g['etage'] . ( $g['hypothese'] ? ', hypothese' : '' ),
				$g['score'],
				$g['etage'],
				$g['couverture'],
				$g['client'],
				$g['hypothese'] ? 'oui' : 'non',
			) );
		}
		fclose( $out );
		exit;
	}

	/* ---------- Sauvegarde ---------- */

	public static function content_hash( $post ) {
		return md5( (string) $post->post_content );
	}

	public static function save( $post_id, $post ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, (array) QUINTESSIA_Settings::get( 'post_types' ), true ) ) {
			return;
		}
		$status = get_post_meta( $post_id, QUINTESSIA_Meta::STATUS, true );

		if ( isset( $_POST['quintessia-save-nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['quintessia-save-nonce'] ), 'quintessia-save' ) && current_user_can( 'edit_post', $post_id ) ) {
			$in = isset( $_POST['quintessia'] ) ? wp_unslash( (array) $_POST['quintessia'] ) : array(); // phpcs:ignore -- assaini champ par champ.
			if ( isset( $in['topics'] ) ) {
				update_post_meta( $post_id, QUINTESSIA_Meta::KEYWORDS, sanitize_textarea_field( $in['topics'] ) );
			}
			$sum = get_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, true );
			if ( is_array( $sum ) && isset( $in['intro'] ) ) {
				$sum['intro']      = sanitize_textarea_field( $in['intro'] );
				$sum['points']     = array_values( array_filter( array_map( 'sanitize_text_field', preg_split( '/\r\n|\r|\n/', (string) ( $in['points'] ?? '' ) ) ) ) );
				$sum['faq']        = self::parse_faq( (string) ( $in['faq'] ?? '' ) );
				$sum['unverified'] = QUINTESSIA_Generator::unverified_numbers( $sum, QUINTESSIA_Article::to_text( do_blocks( $post->post_content ) ) );
				update_post_meta( $post_id, QUINTESSIA_Meta::SUMMARY, $sum );

				$new_status = in_array( $in['status'] ?? '', array( 'draft', 'validated', 'review' ), true ) ? $in['status'] : 'draft';
				$shown      = sanitize_key( $in['shown_status'] ?? '' );
				$changed    = get_post_meta( $post_id, QUINTESSIA_Meta::CONTENT_MD5, true ) !== self::content_hash( $post );
				delete_post_meta( $post_id, self::NOTICE );
				// Statut « validé » simplement reconduit alors que le contenu a bougé : pas de revalidation sans relecture.
				if ( 'validated' === $new_status && 'validated' === $shown && ( 'review' === $status || $changed ) ) {
					$new_status = 'review';
				}
				// Données datées signalées : validation seulement après vérification explicite.
				if ( 'validated' === $new_status && 'validated' !== $shown && ! empty( $sum['stale'] ) && empty( $in['stale_ack'] ) ) {
					$new_status = 'draft';
					update_post_meta( $post_id, self::NOTICE, 'Résumé non validé : cochez « j\'ai vérifié les données datées signalées » après les avoir contrôlées.' );
				}
				if ( 'validated' === $new_status ) {
					update_post_meta( $post_id, QUINTESSIA_Meta::VALIDATED, time() );
					update_post_meta( $post_id, QUINTESSIA_Meta::CONTENT_MD5, self::content_hash( $post ) );
				}
				update_post_meta( $post_id, QUINTESSIA_Meta::STATUS, $new_status );
				update_post_meta( $post_id, QUINTESSIA_Meta::DISPLAY, empty( $in['display'] ) ? 0 : 1 );
				return;
			}
		}
		if ( 'validated' === $status && get_post_meta( $post_id, QUINTESSIA_Meta::CONTENT_MD5, true ) !== self::content_hash( $post ) ) {
			update_post_meta( $post_id, QUINTESSIA_Meta::STATUS, 'review' );
		}
	}

	public static function parse_faq( $txt ) {
		$out = array();
		foreach ( preg_split( "/\n\s*\n/", str_replace( "\r", '', trim( $txt ) ) ) as $b ) {
			if ( preg_match( '/^\s*Q\s*:\s*(.+?)\n\s*R\s*:\s*(.+)$/s', $b, $m ) ) {
				$out[] = array( 'q' => sanitize_text_field( $m[1] ), 'a' => sanitize_textarea_field( trim( $m[2] ) ) );
			}
		}
		return $out;
	}

	/* ---------- Colonne de liste ---------- */

	public static function column( $cols ) {
		$cols['quintessia'] = 'IA';
		return $cols;
	}

	public static function column_value( $col, $post_id ) {
		if ( 'quintessia' !== $col ) {
			return;
		}
		$diag   = get_post_meta( $post_id, QUINTESSIA_Meta::DIAGNOSTIC, true );
		$status = get_post_meta( $post_id, QUINTESSIA_Meta::STATUS, true );
		$labels = array( 'draft' => 'brouillon', 'validated' => 'validé', 'review' => 'à revoir' );
		if ( ! is_array( $diag ) ) {
			echo '<span class="quintessia-muted">—</span>';
			return;
		}
		if ( isset( $diag['kpi'] ) ) {
			echo esc_html( (int) $diag['kpi']['page_citations'] . ' citations · ' . (int) $diag['kpi']['retained'] . ' prompts' );
		} else {
			echo esc_html( (int) ( $diag['cited_count'] ?? 0 ) . ' citations' );
		}
		if ( $status && isset( $labels[ $status ] ) ) {
			echo '<br><span class="quintessia-muted">résumé ' . esc_html( $labels[ $status ] ) . '</span>';
		}
	}
}
