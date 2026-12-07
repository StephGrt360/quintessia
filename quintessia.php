<?php
/**
 * Plugin Name:       QuintessIA
 * Description:       Par article : lecture du contenu, collecte des formulations réelles (Search Console, Bing Webmaster Tools, DataForSEO, Ahrefs en option), regroupement par intention et score des prompts selon la méthode prompt-finder, puis rédaction d'un bloc « L'essentiel » et d'une FAQ validés à la main.
 * Version:           2.3.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Optimize 360
 * License:           GPL-2.0-or-later
 * Text Domain:       quintessia
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'QUINTESSIA_VERSION', '2.3.2' );
define( 'QUINTESSIA_FILE', __FILE__ );
define( 'QUINTESSIA_DIR', plugin_dir_path( __FILE__ ) );
define( 'QUINTESSIA_URL', plugin_dir_url( __FILE__ ) );

require_once QUINTESSIA_DIR . 'includes/class-util.php';
require_once QUINTESSIA_DIR . 'includes/class-settings.php';
require_once QUINTESSIA_DIR . 'includes/class-llm.php';
require_once QUINTESSIA_DIR . 'includes/sources/class-source-gsc.php';
require_once QUINTESSIA_DIR . 'includes/sources/class-source-bing.php';
require_once QUINTESSIA_DIR . 'includes/sources/class-source-dataforseo.php';
require_once QUINTESSIA_DIR . 'includes/sources/class-source-ahrefs.php';
require_once QUINTESSIA_DIR . 'includes/class-article.php';
require_once QUINTESSIA_DIR . 'includes/class-analyzer.php';
require_once QUINTESSIA_DIR . 'includes/class-generator.php';
require_once QUINTESSIA_DIR . 'includes/class-metabox.php';
require_once QUINTESSIA_DIR . 'includes/class-render.php';
require_once QUINTESSIA_DIR . 'includes/class-cron.php';
require_once QUINTESSIA_DIR . 'includes/class-updater.php';

/**
 * Clés de méta utilisées par le plugin (préfixe _quintessia).
 */
final class QUINTESSIA_Meta {
	const KEYWORDS    = '_quintessia-keywords';     // Sujets cibles saisis par l'éditeur.
	const READING     = '_quintessia-reading';      // Fiche de lecture de l'article.
	const DIAGNOSTIC  = '_quintessia-diagnostic';   // Dernière analyse (leviers, groupes, scores...).
	const SUMMARY     = '_quintessia-summary';      // Résumé, FAQ, manques, alertes.
	const STATUS      = '_quintessia-status';       // draft | validated | review.
	const DISPLAY     = '_quintessia-display';      // 1 = afficher sur le site.
	const VALIDATED   = '_quintessia-validated-at';
	const CONTENT_MD5 = '_quintessia-content-hash';
	const ALERT       = '_quintessia-alert';
}

add_action( 'plugins_loaded', function () {
	quintessia_maybe_migrate();
	QUINTESSIA_Settings::init();
	QUINTESSIA_Metabox::init();
	QUINTESSIA_Render::init();
	QUINTESSIA_Cron::init();
	QUINTESSIA_Updater::init();
} );

function quintessia_maybe_migrate() {
	$old_opts = get_option( 'o360geo-settings' );
	if ( ! is_array( $old_opts ) ) {
		return;
	}
	$migrated = get_option( 'quintessia-migrated-v2' );
	if ( ! $migrated ) {
		update_option( 'quintessia-settings', $old_opts );
		global $wpdb;
		$old_metas = array(
			'_o360geo-keywords'     => '_quintessia-keywords',
			'_o360geo-reading'      => '_quintessia-reading',
			'_o360geo-diagnostic'   => '_quintessia-diagnostic',
			'_o360geo-summary'      => '_quintessia-summary',
			'_o360geo-status'       => '_quintessia-status',
			'_o360geo-display'      => '_quintessia-display',
			'_o360geo-validated-at' => '_quintessia-validated-at',
			'_o360geo-content-hash' => '_quintessia-content-hash',
			'_o360geo-alert'        => '_quintessia-alert',
			'_o360geo-candidates'   => '_quintessia-candidates',
		);
		foreach ( $old_metas as $old_key => $new_key ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s AND NOT EXISTS (SELECT 1 FROM (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s) AS t WHERE t.post_id = {$wpdb->postmeta}.post_id)",
				$new_key, $old_key, $new_key
			) );
		}
		update_option( 'quintessia-migrated-v2', 1, false );
	}
}

register_activation_hook( __FILE__, array( 'QUINTESSIA_Cron', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'QUINTESSIA_Cron', 'deactivate' ) );
