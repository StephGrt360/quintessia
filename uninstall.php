<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'quintessia-settings' );
delete_option( 'quintessia-cron-offset' );
wp_clear_scheduled_hook( 'quintessia-monthly-check' );

global $wpdb;
// Métas du plugin et cache Ahrefs.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_quintessia-%'" ); // phpcs:ignore
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_quintessia-%' OR option_name LIKE '\\_transient\\_timeout\\_quintessia-%'" ); // phpcs:ignore
