/**
 * GA4 admin settings page behaviors.
 *
 * Replaces the previously inline admin scripts. Dynamic values (nonces,
 * translated strings, auth state) are provided via wp_localize_script as
 * the global `beardoGa4AdminSettings` object.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 */
( function( $ ) {
	'use strict';

	const settings = window.beardoGa4AdminSettings || {};
	const nonces = settings.nonces || {};
	const i18n = settings.i18n || {};

	/**
	 * Copy text to the clipboard with a graceful fallback.
	 *
	 * @param {string} text        Text to copy.
	 * @param {string} doneMessage Message shown on success.
	 */
	function copyText( text, doneMessage ) {
		if ( ! text ) {
			return;
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( function() {
				window.alert( doneMessage );
			} ).catch( function() {
				window.prompt( i18n.copyRedirectUri, text );
			} );
			return;
		}

		window.prompt( i18n.copyRedirectUri, text );
	}

	/**
	 * Bind the redirect URI copy buttons (Settings and Instructions tabs).
	 */
	function bindCopyButtons() {
		$( '#ga4-copy-redirect-uri-settings' ).on( 'click', function() {
			const text = ( $( '#ga4-redirect-uri-settings' ).val() || '' ).toString().trim();
			copyText( text, i18n.copiedToClipboard );
		} );

		$( '#ga4-copy-redirect-uri' ).on( 'click', function() {
			const text = $( '#ga4-redirect-uri' ).text().trim();
			copyText( text, i18n.copiedToClipboard );
		} );
	}

	/**
	 * Bind the test-connection button.
	 */
	function bindTestConnection() {
		$( '#ga4-test-connection' ).on( 'click', function() {
			const $button = $( this );
			$button.prop( 'disabled', true ).text( i18n.testing );

			$.post( window.ajaxurl, {
				action: 'beardo_ga4_test_connection',
				nonce: nonces.testConnection
			}, function( response ) {
				if ( response && response.success ) {
					window.alert( i18n.connectionSuccess );
				} else if ( response && response.data && response.data.message ) {
					window.alert( i18n.connectionFailed + response.data.message );
				}
			} ).always( function() {
				$button.prop( 'disabled', false ).text( i18n.testConnection );
			} );
		} );
	}

	/**
	 * Bind the disconnect button.
	 */
	function bindDisconnect() {
		$( '#ga4-disconnect' ).on( 'click', function() {
			if ( ! window.confirm( i18n.disconnectConfirm ) ) {
				return;
			}

			const $button = $( this );
			$button.prop( 'disabled', true );

			$.post( window.ajaxurl, {
				action: 'beardo_ga4_disconnect',
				nonce: nonces.disconnect
			}, function( response ) {
				if ( response && response.success ) {
					window.location.reload();
				}
			} );
		} );
	}

	/**
	 * Bind the re-sync properties button.
	 */
	function bindResyncProperties() {
		$( '#ga4-resync-properties' ).on( 'click', function() {
			const $button = $( this );
			$button.prop( 'disabled', true ).find( '.dashicons' ).addClass( 'spin' );

			$.post( window.ajaxurl, {
				action: 'beardo_ga4_resync_properties',
				nonce: nonces.resyncProperties
			}, function( response ) {
				if ( response && response.success ) {
					window.location.reload();
				} else if ( response && response.data && response.data.message ) {
					window.alert( i18n.resyncFailed + response.data.message );
					$button.prop( 'disabled', false ).find( '.dashicons' ).removeClass( 'spin' );
				}
			} );
		} );
	}

	/**
	 * Bind the subsite clear-cache button.
	 */
	function bindClearCache() {
		// Single-site uses #ga4-clear-cache; multisite subsite uses
		// #ga4-subsite-clear-cache. Both post the same action.
		$( '#ga4-clear-cache, #ga4-subsite-clear-cache' ).on( 'click', function() {
			const $button = $( this );
			$button.prop( 'disabled', true ).text( i18n.clearing );

			$.post( window.ajaxurl, {
				action: 'beardo_ga4_clear_cache',
				nonce: nonces.clearCache
			}, function( response ) {
				if ( response && response.success ) {
					window.alert( i18n.cacheCleared );
					window.location.reload();
				} else {
					window.alert( i18n.clearCacheFailed );
					$button.prop( 'disabled', false ).text( i18n.clearCache );
				}
			} );
		} );
	}

	/**
	 * Fetch GA4 property web domains for the currently-visible rows in batches.
	 */
	function fetchPropertyDomains() {
		if ( ! settings.isAuthenticated ) {
			return;
		}

		const $cells = $( '.ga4-property-domain[data-property-id]' );
		if ( ! $cells.length ) {
			return;
		}

		const ids = [];
		$cells.each( function() {
			const pid = ( $( this ).data( 'property-id' ) || '' ).toString().trim();
			if ( pid ) {
				ids.push( pid );
			}
		} );
		if ( ! ids.length ) {
			return;
		}

		const batchSize = 10;
		let offset = 0;
		let running = false;

		function updateCells( map ) {
			if ( ! map ) {
				return;
			}
			Object.keys( map ).forEach( function( propertyId ) {
				const domains = map[ propertyId ] || [];
				const text = ( domains && domains.length ) ? domains.join( ', ' ) : '—';
				$( '.ga4-property-domain[data-property-id="' + propertyId + '"]' ).text( text );
			} );
		}

		function updateErrors( errors ) {
			if ( ! errors ) {
				return;
			}
			Object.keys( errors ).forEach( function( propertyId ) {
				const msg = ( errors[ propertyId ] || '' ).toString();
				if ( ! msg ) {
					return;
				}
				$( '.ga4-property-domain[data-property-id="' + propertyId + '"]' ).text( 'Error' ).attr( 'title', msg );
			} );
		}

		function fetchNext() {
			if ( running ) {
				return;
			}
			running = true;

			$.post( window.ajaxurl, {
				action: 'beardo_ga4_fetch_property_domains_batch',
				nonce: nonces.fetchPropertyDomains,
				property_ids: ids,
				offset: offset,
				limit: batchSize
			}, function( response ) {
				if ( ! response || ! response.success ) {
					running = false;
					return;
				}
				updateCells( response.data.domains_by_property || {} );
				updateErrors( response.data.errors_by_property || {} );
				offset = response.data.next_offset || 0;
				running = false;
				if ( ! response.data.done ) {
					window.setTimeout( fetchNext, 150 );
				}
			} );
		}

		fetchNext();
	}

	$( function() {
		bindCopyButtons();
		bindTestConnection();
		bindDisconnect();
		bindResyncProperties();
		bindClearCache();
		fetchPropertyDomains();
	} );
}( jQuery ) );
