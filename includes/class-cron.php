<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Revérification mensuelle des citations de chaque page analysée, alerte e-mail.
 */
class QUINTESSIA_Cron {

	const HOOK = 'quintessia-monthly-check';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function schedules( $s ) {
		$s['quintessia-monthly'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => 'Tous les 30 jours (QuintessIA)' );
		return $s;
	}

	public static function activate() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'quintessia-monthly', self::HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	private static function stored_count( $diag ) {
		return isset( $diag['kpi'] ) ? (int) $diag['kpi']['page_citations'] : (int) ( $diag['cited_count'] ?? 0 );
	}

	public static function run() {
		if ( ! QUINTESSIA_Settings::get( 'cron_enabled' ) ) {
			return;
		}
		@set_time_limit( 600 ); // phpcs:ignore
		$batch  = (int) QUINTESSIA_Settings::get( 'cron_batch' );
		$offset = (int) get_option( 'quintessia-cron-offset', 0 );
		$ids    = get_posts( array(
			'post_type'      => (array) QUINTESSIA_Settings::get( 'post_types' ),
			'post_status'    => 'publish',
			'posts_per_page' => $batch,
			'offset'         => $offset,
			'fields'         => 'ids',
			'meta_key'       => QUINTESSIA_Meta::DIAGNOSTIC, // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );
		update_option( 'quintessia-cron-offset', count( $ids ) < $batch ? 0 : $offset + $batch, false );

		$threshold = (int) QUINTESSIA_Settings::get( 'alert_threshold' );
		$report    = array();
		foreach ( $ids as $id ) {
			$diag = get_post_meta( $id, QUINTESSIA_Meta::DIAGNOSTIC, true );
			if ( ! is_array( $diag ) ) {
				continue;
			}
			$after = QUINTESSIA_Analyzer::citation_count( $id );
			if ( is_wp_error( $after ) ) {
				$report[] = 'Revérification interrompue : ' . $after->get_error_message();
				break;
			}
			$before = self::stored_count( $diag );
			$delta  = $after - $before;
			if ( abs( $delta ) >= $threshold ) {
				$msg = sprintf( 'Revérification du %s : %d réponses IA citent la page contre %d à la dernière analyse (%+d). Relancez l\'analyse.', wp_date( 'd/m/Y' ), $after, $before, $delta );
				update_post_meta( $id, QUINTESSIA_Meta::ALERT, array( 'date' => time(), 'before' => $before, 'after' => $after, 'message' => $msg ) );
				$report[] = sprintf( '%s : %d → %d (%+d) %s', wp_strip_all_tags( get_the_title( $id ) ), $before, $after, $delta, get_edit_post_link( $id, 'raw' ) );
			}
		}
		$to = QUINTESSIA_Settings::get( 'alert_email' );
		if ( $report && $to ) {
			wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ) ) . '] Variations des citations IA', "Contenus dont le nombre de réponses IA citantes a varié d'au moins {$threshold} :\n\n" . implode( "\n", $report ) );
		}
	}
}
