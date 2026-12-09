<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Réglages : sources de données, moteur de rédaction, affichage, alertes.
 */
class QUINTESSIA_Settings {

	const OPTION = 'quintessia-settings';

	/** Sources Brand Radar proposées (Ahrefs, optionnel). */
	public static function ahrefs_sources() {
		return array(
			'google_ai_overviews_keywords' => 'AI Overviews (mots-clés Google)',
			'google_ai_overviews'          => 'AI Overviews (questions)',
			'google_ai_mode'               => 'Google AI Mode',
			'chatgpt'                      => 'ChatGPT',
			'perplexity'                   => 'Perplexity',
			'copilot'                      => 'Copilot',
			'gemini'                       => 'Gemini',
		);
	}

	public static function defaults() {
		return array(
			// Site.
			'own_domain'        => wp_parse_url( home_url(), PHP_URL_HOST ),
			'brand_terms'       => '',
			'competitors'       => '',
			// Search Console.
			'gsc_enabled'       => 0,
			'gsc_property'      => '',
			'gsc_sa_json'       => '',
			'gsc_months'        => 16,
			// Bing Webmaster Tools.
			'bing_enabled'      => 0,
			'bing_key'          => '',
			'bing_site'         => home_url( '/' ),
			// DataForSEO.
			'dfs_enabled'       => 0,
			'dfs_login'         => '',
			'dfs_password'      => '',
			'dfs_location'      => 2250,
			'dfs_language'      => 'fr',
			'dfs_platform'      => 'google',
			'dfs_limit'         => 30,
			'dfs_topics_max'    => 3,
			// Ahrefs (optionnel).
			'ahrefs_enabled'    => 0,
			'ahrefs_key'        => '',
			'country'           => 'FR',
			'sources'           => array( 'google_ai_overviews_keywords', 'chatgpt', 'perplexity', 'copilot' ),
			'limit'             => 30,
			'ahrefs_unit_eur'   => 0.000349,
			// Méthode.
			'fanout_share'      => 30,
			'prompts_max'       => 15,
			'stale_terms'       => '',
			'cache_days'        => 7,
			// Moteur de rédaction.
			'provider'          => 'anthropic',
			'anthropic_key'     => '',
			'anthropic_model'   => 'claude-sonnet-5-5',
			'openai_key'        => '',
			'openai_model'      => 'gpt-4.1',
			'mistral_key'       => '',
			'mistral_model'     => 'mistral-large-latest',
			'price_in'          => 2,
			'price_out'         => 10,
			'usd_eur'           => 1.1193,
			'fetch_competitors' => 1,
			'competitor_pages'  => 3,
			'instructions'      => '',
			// Affichage.
			'post_types'        => array( 'post', 'page' ),
			'position'          => 'top',
			'heading'           => "L'essentiel",
			'faq_display'       => 1,
			'faq_heading'       => 'Questions fréquentes',
			'schema_faq'        => 1,
			// Alertes.
			'alert_email'       => get_option( 'admin_email' ),
			'alert_threshold'   => 2,
			'cron_enabled'      => 1,
			'cron_batch'        => 200,
		);
	}

	public static function get( $key = null ) {
		$opts = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );

		$migrated = false;
		foreach ( self::SECRETS as $k ) {
			if ( empty( $opts[ $k ] ) || ! is_string( $opts[ $k ] ) ) {
				continue;
			}
			if ( QUINTESSIA_Crypto::is_encrypted( $opts[ $k ] ) ) {
				$opts[ $k ] = QUINTESSIA_Crypto::decrypt( $opts[ $k ] );
			} else {
				$migrated = true;
			}
		}
		if ( $migrated ) {
			$to_save = (array) get_option( self::OPTION, array() );
			foreach ( self::SECRETS as $k ) {
				if ( ! empty( $to_save[ $k ] ) && is_string( $to_save[ $k ] ) && ! QUINTESSIA_Crypto::is_encrypted( $to_save[ $k ] ) ) {
					$to_save[ $k ] = QUINTESSIA_Crypto::encrypt( $to_save[ $k ] );
				}
			}
			remove_filter( 'sanitize_option_' . self::OPTION, array( __CLASS__, 'sanitize' ) );
			update_option( self::OPTION, $to_save );
			add_filter( 'sanitize_option_' . self::OPTION, array( __CLASS__, 'sanitize' ) );
		}

		if ( self::is_shared_network() ) {
			$main      = self::main_site_settings();
			$local_raw = (array) get_option( self::OPTION, array() );
			foreach ( self::NETWORK_KEYS as $nk ) {
				if ( ! array_key_exists( $nk, $local_raw ) ) {
					$opts[ $nk ] = $main[ $nk ];
				}
			}
		}

		if ( null === $key ) {
			return $opts;
		}
		return isset( $opts[ $key ] ) ? $opts[ $key ] : null;
	}

	private static function is_shared_network() {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( get_current_blog_id() === get_main_site_id() ) {
			return false;
		}
		$main_host = wp_parse_url( get_home_url( get_main_site_id() ), PHP_URL_HOST );
		$this_host = wp_parse_url( home_url(), PHP_URL_HOST );
		return $main_host === $this_host;
	}

	private static function main_site_settings() {
		switch_to_blog( get_main_site_id() );
		$raw = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		foreach ( self::SECRETS as $k ) {
			if ( ! empty( $raw[ $k ] ) && is_string( $raw[ $k ] ) && QUINTESSIA_Crypto::is_encrypted( $raw[ $k ] ) ) {
				$raw[ $k ] = QUINTESSIA_Crypto::decrypt( $raw[ $k ] );
			}
		}
		restore_current_blog();
		return $raw;
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'wp_ajax_quintessia-test', array( __CLASS__, 'ajax_test' ) );
	}

	public static function menu() {
		add_options_page( 'QuintessIA', 'QuintessIA', 'manage_options', 'quintessia', array( __CLASS__, 'page' ) );
	}

	public static function register() {
		register_setting( 'quintessia', self::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	const SECRETS = array( 'ahrefs_key', 'anthropic_key', 'openai_key', 'mistral_key', 'bing_key', 'dfs_password', 'gsc_sa_json' );

	const NETWORK_KEYS = array(
		'provider', 'anthropic_key', 'anthropic_model', 'openai_key', 'openai_model',
		'mistral_key', 'mistral_model', 'price_in', 'price_out', 'usd_eur',
		'gsc_enabled', 'gsc_sa_json', 'gsc_property', 'gsc_months',
		'bing_enabled', 'bing_key',
		'dfs_enabled', 'dfs_login', 'dfs_password', 'dfs_location', 'dfs_language', 'dfs_platform', 'dfs_limit', 'dfs_topics_max',
		'ahrefs_enabled', 'ahrefs_key', 'ahrefs_unit_eur', 'sources', 'country', 'limit',
		'own_domain', 'brand_terms', 'competitors',
		'fetch_competitors', 'competitor_pages',
		'fanout_share', 'prompts_max', 'cache_days',
	);

	public static function sanitize( $in ) {
		$old = self::get();
		$out = self::defaults();
		$in  = is_array( $in ) ? $in : array();

		// Secrets : un champ vide conserve la valeur existante.
		foreach ( self::SECRETS as $k ) {
			$v         = isset( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
			$out[ $k ] = ( '' === $v ) ? $old[ $k ] : ( 'gsc_sa_json' === $k ? $v : sanitize_text_field( $v ) );
			if ( ! empty( $in[ $k . '_clear' ] ) ) {
				$out[ $k ] = '';
			}
		}
		if ( $out['gsc_sa_json'] && ! is_array( json_decode( $out['gsc_sa_json'], true ) ) ) {
			add_settings_error( self::OPTION, 'gsc-json', 'Le fichier JSON du compte de service Search Console est invalide : ancienne valeur conservée.' );
			$out['gsc_sa_json'] = $old['gsc_sa_json'];
		}

		$text = array( 'own_domain', 'gsc_property', 'bing_site', 'dfs_login', 'dfs_language', 'country', 'anthropic_model', 'openai_model', 'mistral_model', 'heading', 'faq_heading' );
		foreach ( $text as $k ) {
			$out[ $k ] = sanitize_text_field( $in[ $k ] ?? $out[ $k ] );
		}
		foreach ( array( 'brand_terms', 'competitors', 'stale_terms', 'instructions' ) as $k ) {
			$out[ $k ] = sanitize_textarea_field( $in[ $k ] ?? '' );
		}
		foreach ( array( 'gsc_enabled', 'bing_enabled', 'dfs_enabled', 'ahrefs_enabled', 'fetch_competitors', 'faq_display', 'schema_faq', 'cron_enabled' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$ints = array(
			'gsc_months'       => array( 1, 16 ),
			'dfs_location'     => array( 1, 99999999 ),
			'dfs_limit'        => array( 10, 1000 ),
			'dfs_topics_max'   => array( 1, 10 ),
			'limit'            => array( 10, 500 ),
			'fanout_share'     => array( 0, 50 ),
			'prompts_max'      => array( 5, 50 ),
			'cache_days'       => array( 0, 60 ),
			'competitor_pages' => array( 0, 5 ),
			'alert_threshold'  => array( 1, 1000 ),
			'cron_batch'       => array( 10, 5000 ),
		);
		foreach ( $ints as $k => $r ) {
			$out[ $k ] = max( $r[0], min( $r[1], (int) ( $in[ $k ] ?? $out[ $k ] ) ) );
		}
		foreach ( array( 'ahrefs_unit_eur', 'price_in', 'price_out', 'usd_eur' ) as $k ) {
			$out[ $k ] = max( 0, (float) str_replace( ',', '.', (string) ( $in[ $k ] ?? $out[ $k ] ) ) );
		}
		$out['country']      = strtoupper( substr( $out['country'], 0, 2 ) );
		$out['dfs_platform'] = in_array( $in['dfs_platform'] ?? '', array( 'google', 'chat_gpt', 'both' ), true ) ? $in['dfs_platform'] : 'google';
		$out['sources']      = array_values( array_intersect( array_keys( self::ahrefs_sources() ), (array) ( $in['sources'] ?? array() ) ) );
		$out['provider']     = in_array( $in['provider'] ?? '', array( 'anthropic', 'openai', 'mistral' ), true ) ? $in['provider'] : 'anthropic';
		$out['post_types']   = array_map( 'sanitize_key', (array) ( $in['post_types'] ?? array() ) );
		$out['position']     = in_array( $in['position'] ?? '', array( 'top', 'after_first_p', 'shortcode' ), true ) ? $in['position'] : 'top';
		$out['alert_email']  = sanitize_email( $in['alert_email'] ?? '' );

		foreach ( self::SECRETS as $k ) {
			if ( '' !== (string) $out[ $k ] ) {
				$out[ $k ] = QUINTESSIA_Crypto::encrypt( $out[ $k ] );
			}
		}

		return $out;
	}

	/** Domaines concurrents (2 au plus, comme dans prompt-finder). */
	public static function competitors() {
		$list = array_filter( array_map( function ( $d ) {
			return preg_replace( '/^(https?:\/\/)?(www\.)?/', '', strtolower( trim( $d, " /\t" ) ) );
		}, preg_split( '/\r\n|\r|\n|,/', (string) self::get( 'competitors' ) ) ) );
		return array_slice( array_values( array_unique( $list ) ), 0, 2 );
	}

	public static function own_domain() {
		return preg_replace( '/^www\./', '', strtolower( (string) self::get( 'own_domain' ) ) );
	}

	private static function masked( $key ) {
		$v = self::get( $key );
		if ( ! $v ) {
			return 'non renseigné';
		}
		$inherited = '';
		if ( self::is_shared_network() && in_array( $key, self::NETWORK_KEYS, true ) ) {
			$local_raw = (array) get_option( self::OPTION, array() );
			if ( ! array_key_exists( $key, $local_raw ) || empty( $local_raw[ $key ] ) ) {
				$inherited = ' (hérité du site principal)';
			}
		}
		if ( 'gsc_sa_json' === $key ) {
			$j = json_decode( $v, true );
			return 'enregistré : ' . ( $j['client_email'] ?? 'compte de service' ) . $inherited;
		}
		return '•••• ' . substr( $v, -4 ) . $inherited;
	}

	/* ---------- Test des sources ---------- */

	public static function ajax_test() {
		check_ajax_referer( 'quintessia-test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Droits insuffisants.' ), 403 );
		}
		$rows = array();
		$rows['Search Console']        = QUINTESSIA_Source_GSC::test();
		$rows['Bing Webmaster Tools']  = QUINTESSIA_Source_Bing::test();
		$rows['DataForSEO']            = QUINTESSIA_Source_DataForSEO::test();
		$rows['Ahrefs Brand Radar']    = QUINTESSIA_Source_Ahrefs::test();
		$rows['Moteur de rédaction']   = QUINTESSIA_LLM::test();
		$html = '<table class="widefat striped"><tbody>';
		foreach ( $rows as $name => $r ) {
			$html .= '<tr><th>' . esc_html( $name ) . '</th><td>' . ( $r['ok'] ? '<span style="color:#008a20">OK</span>' : ( $r['off'] ?? false ? '<span style="color:#646970">désactivé</span>' : '<span style="color:#d63638">Erreur</span>' ) ) . '</td><td>' . esc_html( $r['message'] ) . '</td></tr>';
		}
		wp_send_json_success( array( 'html' => $html . '</tbody></table>' ) );
	}

	/* ---------- Page ---------- */

	private static function secret_field( $n, $key, $textarea = false ) {
		if ( $textarea ) {
			echo '<textarea name="' . esc_attr( $n . '[' . $key . ']' ) . '" rows="4" class="large-text code" placeholder="' . esc_attr( self::masked( $key ) ) . '"></textarea>';
		} else {
			echo '<input type="password" name="' . esc_attr( $n . '[' . $key . ']' ) . '" value="" class="regular-text" autocomplete="off" placeholder="' . esc_attr( self::masked( $key ) ) . '">';
		}
		echo ' <label><input type="checkbox" name="' . esc_attr( $n . '[' . $key . '_clear]' ) . '" value="1"> effacer</label>';
	}

	private static function field( $n, $key, $o, $type = 'text', $attrs = '' ) {
		echo '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $n . '[' . $key . ']' ) . '" value="' . esc_attr( $o[ $key ] ) . '" ' . $attrs . '>'; // phpcs:ignore -- attrs fixes.
	}

	private static function check( $n, $key, $o, $label ) {
		echo '<label><input type="checkbox" name="' . esc_attr( $n . '[' . $key . ']' ) . '" value="1" ' . checked( $o[ $key ], 1, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o = self::get();
		$n = self::OPTION;
		settings_errors( self::OPTION );
		?>
		<div class="wrap quintessia-settings">
			<h1>QuintessIA</h1>
			<?php if ( self::is_shared_network() ) : ?>
			<div class="notice notice-info inline"><p>Ce site fait partie d'un réseau Multisite. Les clés API, les sources activées et la configuration non renseignées ici sont héritées du <a href="<?php echo esc_url( get_admin_url( get_main_site_id(), 'options-general.php?page=quintessia' ) ); ?>">site principal</a>.</p></div>
			<?php endif; ?>
			<p>Par article : lecture du contenu, collecte des formulations réelles (Search Console, Bing, DataForSEO, Ahrefs en option), regroupement par intention, repérage des sites cités, note de chaque prompt sur 100, puis rédaction d'un bloc « L'essentiel » validé à la main.</p>

			<p><button type="button" class="button" id="quintessia-test" data-nonce="<?php echo esc_attr( wp_create_nonce( 'quintessia-test' ) ); ?>">Tester les sources (après enregistrement)</button></p>
			<div id="quintessia-test-result"></div>

			<form method="post" action="options.php">
				<?php settings_fields( 'quintessia' ); ?>

				<h2>Site et concurrents</h2>
				<table class="form-table" role="presentation">
					<tr><th>Domaine du site</th><td><?php self::field( $n, 'own_domain', $o, 'text', 'class="regular-text"' ); ?></td></tr>
					<tr><th>Termes de marque</th><td><textarea name="<?php echo esc_attr( $n ); ?>[brand_terms]" rows="2" class="large-text" placeholder="un par ligne : les requêtes qui les contiennent sont mises à part"><?php echo esc_textarea( $o['brand_terms'] ); ?></textarea></td></tr>
					<tr><th>Concurrents (1 ou 2)</th><td><textarea name="<?php echo esc_attr( $n ); ?>[competitors]" rows="2" class="large-text" placeholder="un domaine par ligne"><?php echo esc_textarea( $o['competitors'] ); ?></textarea>
						<p class="description">Leur présence est relevée en face de chaque prompt, avec la page citée.</p></td></tr>
				</table>

				<h2>Search Console <span class="description">(gratuit)</span></h2>
				<table class="form-table" role="presentation">
					<tr><th>Activer</th><td><?php self::check( $n, 'gsc_enabled', $o, 'utiliser les requêtes Search Console de chaque page' ); ?></td></tr>
					<tr><th>Propriété</th><td><?php self::field( $n, 'gsc_property', $o, 'text', 'class="regular-text" placeholder="sc-domain:exemple.fr ou https://www.exemple.fr/"' ); ?></td></tr>
					<tr><th>Compte de service (JSON)</th><td><?php self::secret_field( $n, 'gsc_sa_json', true ); ?>
						<p class="description">Google Cloud : créer un compte de service, activer l'API Search Console, télécharger la clé JSON et la coller ici. Ajouter l'e-mail du compte de service comme utilisateur (lecture) de la propriété dans Search Console.</p></td></tr>
					<tr><th>Période</th><td><?php self::field( $n, 'gsc_months', $o, 'number', 'min="1" max="16"' ); ?> mois</td></tr>
				</table>

				<h2>Bing Webmaster Tools <span class="description">(gratuit)</span></h2>
				<table class="form-table" role="presentation">
					<tr><th>Activer</th><td><?php self::check( $n, 'bing_enabled', $o, 'utiliser les requêtes Bing de chaque page' ); ?></td></tr>
					<tr><th>Clé API</th><td><?php self::secret_field( $n, 'bing_key' ); ?>
						<p class="description">Bing Webmaster Tools > Paramètres > Accès API > Clé API. L'API donne les requêtes par page ; le rapport « AI Performance » (citations Copilot) n'est pas exposé par l'API à ce jour.</p></td></tr>
					<tr><th>URL du site dans Bing</th><td><?php self::field( $n, 'bing_site', $o, 'text', 'class="regular-text"' ); ?></td></tr>
				</table>

				<h2>DataForSEO <span class="description">(à l'usage : 0,10 $ par requête + 0,001 $ par ligne)</span></h2>
				<table class="form-table" role="presentation">
					<tr><th>Activer</th><td><?php self::check( $n, 'dfs_enabled', $o, 'utiliser LLM Mentions (questions posées aux IA et sources citées)' ); ?></td></tr>
					<tr><th>Identifiant API</th><td><?php self::field( $n, 'dfs_login', $o, 'text', 'class="regular-text" autocomplete="off"' ); ?></td></tr>
					<tr><th>Mot de passe API</th><td><?php self::secret_field( $n, 'dfs_password' ); ?></td></tr>
					<tr><th>Marché</th><td>code lieu <?php self::field( $n, 'dfs_location', $o, 'number', 'style="width:110px"' ); ?> langue <?php self::field( $n, 'dfs_language', $o, 'text', 'size="4"' ); ?>
						<p class="description">France : 2250 / fr. « Tester les sources » vérifie que le marché est couvert.</p></td></tr>
					<tr><th>Plateforme</th><td><select name="<?php echo esc_attr( $n ); ?>[dfs_platform]">
						<option value="google" <?php selected( $o['dfs_platform'], 'google' ); ?>>AI Overviews</option>
						<option value="chat_gpt" <?php selected( $o['dfs_platform'], 'chat_gpt' ); ?>>ChatGPT (États-Unis, anglais uniquement)</option>
						<option value="both" <?php selected( $o['dfs_platform'], 'both' ); ?>>Les deux</option>
					</select></td></tr>
					<tr><th>Volume</th><td><?php self::field( $n, 'dfs_limit', $o, 'number', 'min="10" max="1000"' ); ?> lignes par sujet, <?php self::field( $n, 'dfs_topics_max', $o, 'number', 'min="1" max="10"' ); ?> sujets par article au plus</td></tr>
				</table>

				<h2>Ahrefs Brand Radar <span class="description">(optionnel, 22 unités par ligne renvoyée)</span></h2>
				<table class="form-table" role="presentation">
					<tr><th>Activer</th><td><?php self::check( $n, 'ahrefs_enabled', $o, 'utiliser Brand Radar' ); ?></td></tr>
					<tr><th>Clé API v3</th><td><?php self::secret_field( $n, 'ahrefs_key' ); ?></td></tr>
					<tr><th>Pays</th><td><?php self::field( $n, 'country', $o, 'text', 'size="3"' ); ?></td></tr>
					<tr><th>Sources</th><td><?php foreach ( self::ahrefs_sources() as $k => $label ) : ?>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[sources][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, (array) $o['sources'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?></td></tr>
					<tr><th>Lignes par requête</th><td><?php self::field( $n, 'limit', $o, 'number', 'min="10" max="500"' ); ?> — prix d'une unité : <?php self::field( $n, 'ahrefs_unit_eur', $o, 'text', 'size="9"' ); ?> €</td></tr>
				</table>

				<h2>Méthode</h2>
				<table class="form-table" role="presentation">
					<tr><th>Prompts retenus par article</th><td><?php self::field( $n, 'prompts_max', $o, 'number', 'min="5" max="50"' ); ?></td></tr>
					<tr><th>Part maximale d'hypothèses (fan-out)</th><td><?php self::field( $n, 'fanout_share', $o, 'number', 'min="0" max="50"' ); ?> %</td></tr>
					<tr><th>Termes périmés à signaler</th><td><textarea name="<?php echo esc_attr( $n ); ?>[stale_terms]" rows="2" class="large-text" placeholder="un par ligne, ex. : dispositif fermé, ancien nom de produit"><?php echo esc_textarea( $o['stale_terms'] ); ?></textarea></td></tr>
					<tr><th>Cache des sources</th><td><?php self::field( $n, 'cache_days', $o, 'number', 'min="0" max="60"' ); ?> jours</td></tr>
				</table>

				<h2>Moteur de rédaction</h2>
				<table class="form-table" role="presentation">
					<tr><th>Fournisseur</th><td><select name="<?php echo esc_attr( $n ); ?>[provider]">
						<option value="anthropic" <?php selected( $o['provider'], 'anthropic' ); ?>>Anthropic</option>
						<option value="openai" <?php selected( $o['provider'], 'openai' ); ?>>OpenAI</option>
						<option value="mistral" <?php selected( $o['provider'], 'mistral' ); ?>>Mistral</option>
					</select></td></tr>
					<?php foreach ( array( 'anthropic' => 'Anthropic', 'openai' => 'OpenAI', 'mistral' => 'Mistral' ) as $p => $label ) : ?>
					<tr><th><?php echo esc_html( $label ); ?></th><td><?php self::secret_field( $n, $p . '_key' ); ?><br>Modèle : <?php self::field( $n, $p . '_model', $o ); ?></td></tr>
					<?php endforeach; ?>
					<tr><th>Prix du modèle</th><td><?php self::field( $n, 'price_in', $o, 'text', 'size="5"' ); ?> $ / M tokens en entrée, <?php self::field( $n, 'price_out', $o, 'text', 'size="5"' ); ?> $ en sortie — 1 € = <?php self::field( $n, 'usd_eur', $o, 'text', 'size="6"' ); ?> $</td></tr>
					<tr><th>Pages concurrentes</th><td><?php self::check( $n, 'fetch_competitors', $o, 'lire le plan des pages concurrentes les plus citées' ); ?> — nombre : <?php self::field( $n, 'competitor_pages', $o, 'number', 'min="0" max="5"' ); ?></td></tr>
					<tr><th>Consignes éditoriales</th><td><textarea name="<?php echo esc_attr( $n ); ?>[instructions]" rows="4" class="large-text"><?php echo esc_textarea( $o['instructions'] ); ?></textarea></td></tr>
				</table>

				<h2>Affichage</h2>
				<table class="form-table" role="presentation">
					<tr><th>Types de contenus</th><td><?php foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) : ?>
						<label style="margin-right:12px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[post_types][]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $o['post_types'], true ) ); ?>> <?php echo esc_html( $pt->labels->singular_name ); ?></label>
					<?php endforeach; ?></td></tr>
					<tr><th>Position du bloc</th><td><select name="<?php echo esc_attr( $n ); ?>[position]">
						<option value="top" <?php selected( $o['position'], 'top' ); ?>>En tête de contenu</option>
						<option value="after_first_p" <?php selected( $o['position'], 'after_first_p' ); ?>>Après le premier paragraphe</option>
						<option value="shortcode" <?php selected( $o['position'], 'shortcode' ); ?>>Manuelle : [geo-resume] et [geo-faq]</option>
					</select></td></tr>
					<tr><th>Titre du bloc</th><td><?php self::field( $n, 'heading', $o ); ?></td></tr>
					<tr><th>FAQ</th><td><?php self::check( $n, 'faq_display', $o, 'afficher la FAQ validée en fin d\'article' ); ?><br>Titre : <?php self::field( $n, 'faq_heading', $o ); ?><br><?php self::check( $n, 'schema_faq', $o, 'balisage FAQPage (JSON-LD) quand la FAQ est affichée' ); ?></td></tr>
				</table>

				<h2>Suivi mensuel</h2>
				<table class="form-table" role="presentation">
					<tr><th>Activer</th><td><?php self::check( $n, 'cron_enabled', $o, 'revérifier tous les 30 jours les contenus déjà analysés' ); ?></td></tr>
					<tr><th>Contenus par passage</th><td><?php self::field( $n, 'cron_batch', $o, 'number', 'min="10" max="5000"' ); ?></td></tr>
					<tr><th>E-mail</th><td><?php self::field( $n, 'alert_email', $o, 'email', 'class="regular-text"' ); ?></td></tr>
					<tr><th>Seuil</th><td><?php self::field( $n, 'alert_threshold', $o, 'number', 'min="1"' ); ?> réponses citant la page (hausse ou baisse)</td></tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<script>
		jQuery(function($){$('#quintessia-test').on('click',function(){var b=$(this);b.prop('disabled',true);$('#quintessia-test-result').html('<p>Test en cours…</p>');
		$.post(ajaxurl,{action:'quintessia-test',nonce:b.data('nonce')}).done(function(r){$('#quintessia-test-result').html(r&&r.success?r.data.html:'<p>Erreur.</p>');}).fail(function(){$('#quintessia-test-result').html('<p>Erreur réseau.</p>');}).always(function(){b.prop('disabled',false);});});});
		</script>
		<?php
	}
}
