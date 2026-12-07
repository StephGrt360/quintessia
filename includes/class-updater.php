<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mise à jour automatique depuis GitHub Releases.
 *
 * Vérifie la dernière release du dépôt GitHub et propose la mise à jour
 * dans l'interface standard de WordPress (Tableau de bord > Mises à jour).
 */
class QUINTESSIA_Updater {

	private static $repo  = 'StephGrt360/quintessia';
	private static $slug  = 'quintessia/quintessia.php';
	private static $cache = 'quintessia-gh-update';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 10, 3 );
		add_filter( 'upgrader_post_install', array( __CLASS__, 'post_install' ), 10, 3 );
	}

	private static function fetch_release() {
		$cached = get_transient( self::$cache );
		if ( false !== $cached ) {
			return $cached;
		}
		$url  = 'https://api.github.com/repos/' . self::$repo . '/releases/latest';
		$resp = wp_remote_get( $url, array(
			'timeout' => 15,
			'headers' => array( 'Accept' => 'application/vnd.github.v3+json', 'User-Agent' => 'QuintessIA-WP-Updater' ),
		) );
		if ( is_wp_error( $resp ) || 200 !== wp_remote_retrieve_response_code( $resp ) ) {
			set_transient( self::$cache, array(), 3600 );
			return array();
		}
		$data = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			set_transient( self::$cache, array(), 3600 );
			return array();
		}
		$version = ltrim( $data['tag_name'], 'vV' );
		$zip_url = '';
		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( '.zip' === substr( $asset['name'] ?? '', -4 ) ) {
				$zip_url = $asset['browser_download_url'];
				break;
			}
		}
		if ( ! $zip_url ) {
			$zip_url = $data['zipball_url'] ?? '';
		}
		$release = array(
			'version'     => $version,
			'zip_url'     => $zip_url,
			'url'         => $data['html_url'] ?? '',
			'body'        => $data['body'] ?? '',
			'published'   => $data['published_at'] ?? '',
		);
		set_transient( self::$cache, $release, 6 * HOUR_IN_SECONDS );
		return $release;
	}

	public static function check( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}
		$release = self::fetch_release();
		if ( empty( $release['version'] ) || empty( $release['zip_url'] ) ) {
			return $transient;
		}
		$current = $transient->checked[ self::$slug ] ?? QUINTESSIA_VERSION;
		if ( version_compare( $release['version'], $current, '>' ) ) {
			$transient->response[ self::$slug ] = (object) array(
				'slug'        => 'quintessia',
				'plugin'      => self::$slug,
				'new_version' => $release['version'],
				'url'         => $release['url'],
				'package'     => $release['zip_url'],
			);
		}
		return $transient;
	}

	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== 'quintessia' ) {
			return $result;
		}
		$release = self::fetch_release();
		if ( empty( $release['version'] ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'QuintessIA',
			'slug'          => 'quintessia',
			'version'       => $release['version'],
			'author'        => '<a href="https://www.optimize360.fr">Optimize 360</a>',
			'homepage'      => 'https://github.com/' . self::$repo,
			'download_link' => $release['zip_url'],
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'tested'        => '6.7',
			'sections'      => array(
				'description' => 'Analyse d\'articles par IA, bloc « L\'essentiel » et FAQ.',
				'changelog'   => '<pre>' . esc_html( $release['body'] ) . '</pre>',
			),
		);
	}

	public static function post_install( $response, $hook_extra, $result ) {
		if ( ! isset( $hook_extra['plugin'] ) || self::$slug !== $hook_extra['plugin'] ) {
			return $response;
		}
		global $wp_filesystem;
		$proper_dir = WP_PLUGIN_DIR . '/quintessia';
		if ( $result['destination'] !== $proper_dir ) {
			$wp_filesystem->move( $result['destination'], $proper_dir );
			$result['destination'] = $proper_dir;
		}
		activate_plugin( self::$slug );
		return $result;
	}
}
