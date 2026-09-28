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
			}, function() {
				// Reload on success AND failure: a failed sync is persisted
				// server-side and rendered as an actionable notice.
				window.location.reload();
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
	 * Decide what to look up. Network Properties tab: every property never
	 * looked up, across all table pages (the server pages over the full
	 * list, so no IDs are sent). Single-site box: the pending IDs it lists.
	 *
	 * @return {?{ids: ?Array<string>, total: number, pending: number}} Plan, or null when nothing is pending.
	 */
	function getDomainLookupPlan() {
		const $progress = $( '#ga4-domains-progress' );
		if ( $progress.length ) {
			const pending = parseInt( $progress.data( 'pending-count' ), 10 ) || 0;
			return pending > 0
				? { ids: null, total: parseInt( $progress.data( 'total' ), 10 ) || pending, pending: pending }
				: null;
		}

		const ids = [];
		$( '.ga4-property-domain[data-property-id][data-pending]' ).each( function() {
			const pid = ( $( this ).data( 'property-id' ) || '' ).toString().trim();
			if ( pid ) {
				ids.push( pid );
			}
		} );

		return ids.length ? { ids: ids, total: ids.length, pending: ids.length } : null;
	}

	/**
	 * Write looked-up domains (and lookup errors) into any visible cells.
	 *
	 * @param {Object} data Batch response data.
	 */
	function updateDomainCells( data ) {
		const domainsByProperty = data.domains_by_property || {};
		const errorsByProperty = data.errors_by_property || {};

		Object.keys( domainsByProperty ).forEach( function( propertyId ) {
			const domains = domainsByProperty[ propertyId ] || [];
			$( '.ga4-property-domain[data-property-id="' + propertyId + '"]' ).text( domains.length ? domains.join( ', ' ) : '—' );
		} );
		Object.keys( errorsByProperty ).forEach( function( propertyId ) {
			const msg = ( errorsByProperty[ propertyId ] || '' ).toString();
			if ( msg ) {
				$( '.ga4-property-domain[data-property-id="' + propertyId + '"]' ).text( 'Error' ).attr( 'title', msg );
			}
		} );
	}

	/**
	 * Status UI for a running lookup: the progress line on the network
	 * Properties tab, or the single-site "Checking…" box, whose dropdown and
	 * Save button stay disabled meanwhile (saving the incomplete list would
	 * clear the selection).
	 *
	 * @param {{total: number}} plan Lookup plan.
	 * @return {{progress: Function, finish: Function}} Status callbacks.
	 */
	function createDomainLookupStatus( plan ) {
		const $progress = $( '#ga4-domains-progress' );
		const $pending = $( '#ga4-domains-pending' );
		const $propertyControls = $( '#beardo_ga4_property_id' ).closest( 'form' ).find( 'select, :submit' );

		if ( $pending.length ) {
			$propertyControls.prop( 'disabled', true );
		}

		function progress( offset ) {
			$progress.prop( 'hidden', false ).find( 'p' ).text(
				( i18n.domainsProgress || '' )
					.replace( '%1$s', Math.min( offset, plan.total ) )
					.replace( '%2$s', plan.total )
			);
		}

		/**
		 * Single site reloads once something was fetched, so the list only
		 * shows this site's properties; if every lookup failed it says so
		 * instead of promising a refresh that won't come.
		 *
		 * @param {boolean} anyUpdated Whether any domains were fetched.
		 * @param {number}  failed     Properties that could not be checked.
		 */
		function finish( anyUpdated, failed ) {
			if ( ! $pending.length ) {
				$progress.toggleClass( 'ga4-inline-status--warning', failed > 0 ).find( 'p' ).text(
					failed > 0 ? ( i18n.domainsDoneErrors || '' ).replace( '%s', failed ) : i18n.domainsDone
				);
			} else if ( anyUpdated ) {
				window.location.reload();
			} else {
				$pending.addClass( 'ga4-inline-status--warning' ).find( 'p' ).text( i18n.domainsLookupFailed );
				$propertyControls.prop( 'disabled', false );
			}
		}

		return { progress: progress, finish: finish };
	}

	/**
	 * Look up web stream domains in batches, one request at a time.
	 */
	function fetchPropertyDomains() {
		const plan = settings.isAuthenticated ? getDomainLookupPlan() : null;
		if ( ! plan ) {
			return;
		}

		const status = createDomainLookupStatus( plan );
		const batchSize = 10;
		let offset = 0;
		let anyUpdated = false;
		let failed = 0;

		// A request failed outright: what it had not reached counts as not
		// checked (capped, as the network offset also passes known properties).
		function failRemaining() {
			failed = Math.min( plan.pending, failed + Math.max( 0, plan.total - offset ) );
			status.finish( anyUpdated, failed );
		}

		function fetchNext() {
			const request = {
				action: 'beardo_ga4_fetch_property_domains_batch',
				nonce: nonces.fetchPropertyDomains,
				offset: offset,
				limit: batchSize
			};
			if ( plan.ids ) {
				request.property_ids = plan.ids;
			}

			$.post( window.ajaxurl, request, function( response ) {
				if ( ! response || ! response.success ) {
					failRemaining();
					return;
				}
				updateDomainCells( response.data );
				anyUpdated = anyUpdated || Object.keys( response.data.domains_by_property || {} ).length > 0;
				failed += Object.keys( response.data.errors_by_property || {} ).length;
				offset = response.data.next_offset || 0;
				status.progress( offset );
				if ( response.data.done ) {
					status.finish( anyUpdated, failed );
				} else {
					window.setTimeout( fetchNext, 150 );
				}
			} ).fail( failRemaining );
		}

		status.progress( 0 );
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
