/* global jQuery, QuintessIA */
( function ( $ ) {
	'use strict';

	function msg( $panel, text, type ) {
		$panel.find( '.quintessia-msg' ).html(
			text ? '<div class="notice notice-' + ( type || 'info' ) + ' inline"><p>' + $( '<div>' ).text( text ).html() + '</p></div>' : ''
		);
	}

	var pollTimer = null;

	function stopPoll() {
		if ( pollTimer ) {
			clearInterval( pollTimer );
			pollTimer = null;
		}
	}

	function startPoll( $panel, postId ) {
		stopPoll();
		pollTimer = setInterval( function () {
			$.post( QuintessIA.ajax, {
				action: 'quintessia-status',
				nonce: QuintessIA.nonce,
				post: postId
			} ).done( function ( r ) {
				if ( ! r || ! r.success ) {
					return;
				}
				var d = r.data;
				if ( 'running' === d.status && d.label ) {
					msg( $panel, d.label, 'info' );
				} else if ( 'done' === d.status ) {
					stopPoll();
					if ( d.html ) {
						$panel.html( d.html );
					}
					msg( $panel, d.message, 'success' );
					$panel.removeClass( 'quintessia-loading' );
					$panel.find( '[data-quintessia]' ).prop( 'disabled', false );
				} else if ( 'error' === d.status ) {
					stopPoll();
					msg( $panel, d.message || 'Erreur inconnue.', 'error' );
					$panel.removeClass( 'quintessia-loading' );
					$panel.find( '[data-quintessia]' ).prop( 'disabled', false );
				}
			} ).fail( function () {
				// Silently retry on next interval.
			} );
		}, 3000 );
	}

	$( document ).on( 'click', '[data-quintessia]', function ( e ) {
		e.preventDefault();
		var $btn   = $( this ),
			$panel = $( '#quintessia-panel' ),
			action = $btn.data( 'quintessia' ),
			labels = { analyze: 'Lecture de l\'article, collecte des sources et regroupement des prompts (1 à 3 minutes)…', generate: 'Rédaction du résumé en cours (jusqu\'à 2 minutes)…', reset: 'Suppression en cours…' };

		if ( action === 'generate' && $panel.find( 'textarea[name="quintessia[intro]"]' ).length &&
			! window.confirm( 'Le résumé actuel sera remplacé par une nouvelle version en brouillon. Continuer ?' ) ) {
			return;
		}
		if ( action === 'reset' && ! window.confirm( 'Supprimer toutes les données QuintessIA de cet article (analyse, résumé, statut) ? Cette action est irréversible.' ) ) {
			return;
		}

		$panel.find( '[data-quintessia]' ).prop( 'disabled', true );
		$panel.addClass( 'quintessia-loading' );
		msg( $panel, labels[ action ], 'info' );

		$.post( QuintessIA.ajax, {
			action: 'quintessia-' + action,
			nonce: QuintessIA.nonce,
			post: $panel.data( 'post' ),
			topics: $( '#quintessia-topics' ).val(),
			force: $( '#quintessia-force' ).is( ':checked' ) ? 1 : 0
		} ).done( function ( r ) {
			if ( r && r.success ) {
				if ( r.data.status === 'running' ) {
					startPoll( $panel, $panel.data( 'post' ) );
					return;
				}
				$panel.html( r.data.html );
				msg( $panel, r.data.message, 'success' );
			} else {
				msg( $panel, ( r && r.data && r.data.message ) || 'Erreur inconnue.', 'error' );
			}
		} ).fail( function ( xhr ) {
			var m = ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || ( 'Erreur ' + xhr.status + ' (délai dépassé ?)' );
			msg( $panel, m, 'error' );
		} ).always( function () {
			if ( ! pollTimer ) {
				$panel.removeClass( 'quintessia-loading' );
				$panel.find( '[data-quintessia]' ).prop( 'disabled', false );
			}
		} );
	} );
} )( jQuery );
