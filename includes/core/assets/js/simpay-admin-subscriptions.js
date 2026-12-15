/**
 * WP Simple Pay - Admin Subscriptions: Pause, Resume and Cancel actions
 *
 * Handles the Pause/Resume row action in the Subscriptions list and the
 * Pause/Resume and Cancel buttons on the subscription detail view. They call
 * the `wpsp/__internal__/subscription/pause|resume|cancel` REST routes, then
 * reload the page so the status, badge, and available actions reflect the
 * new state.
 *
 * @since 4.17.8
 */

( function () {
	'use strict';

	const config = window.simpayAdminSubscriptions || {};
	const paths = config.paths || {};
	const i18n = config.i18n || {};
	const errorEl = document.querySelector(
		'.simpay-subscription-pause-error'
	);

	// Drop the one-time success flag so a refresh or a pagination link does
	// not show the notice again.
	if (
		window.history &&
		window.history.replaceState &&
		/[?&]sub_notice=/.test( window.location.search )
	) {
		window.history.replaceState(
			null,
			'',
			removeQueryArg( window.location.href, 'sub_notice' )
		);
	}

	/**
	 * Removes a query variable from a URL.
	 *
	 * @param {string} url URL.
	 * @param {string} key Query variable name.
	 * @return {string} URL without the query variable.
	 */
	function removeQueryArg( url, key ) {
		const parsed = new URL( url, window.location.href );

		parsed.searchParams.delete( key );

		return parsed.toString();
	}

	/**
	 * Shows an error message above the content.
	 *
	 * @param {string} message Message.
	 */
	function showError( message ) {
		if ( ! errorEl ) {
			window.alert( message ); // eslint-disable-line no-alert
			return;
		}

		errorEl.querySelector( 'p' ).textContent = message;
		errorEl.hidden = false;
		errorEl.scrollIntoView( { block: 'nearest' } );
	}

	/**
	 * Opens the upgrade modal for an action that is not available on the
	 * current license, using the button's `data-upgrade-*` attributes.
	 *
	 * Falls back to opening the upgrade page when the admin bundle (which
	 * provides the modal) is not loaded.
	 *
	 * @since {next}
	 *
	 * @param {HTMLButtonElement} button Pause or Resume button.
	 */
	function openUpgradeModal( button ) {
		const args = {
			title: button.getAttribute( 'data-upgrade-title' ) || '',
			description:
				button.getAttribute( 'data-upgrade-description' ) || '',
			url: button.getAttribute( 'data-upgrade-url' ) || '',
			purchasedUrl:
				button.getAttribute( 'data-upgrade-purchased-url' ) || '',
		};

		if ( window.wpsp && 'function' === typeof window.wpsp.upgradeModal ) {
			window.wpsp.upgradeModal( args );
			return;
		}

		if ( args.url ) {
			window.open( args.url, '_blank', 'noopener,noreferrer' );
		}
	}

	/**
	 * Pauses, resumes or cancels a subscription, then reloads the page.
	 *
	 * @param {HTMLButtonElement} button Pause, Resume or Cancel button.
	 */
	function run( button ) {
		// Lite: pausing is a Pro feature, so show the upgrade modal instead.
		if ( 'no' === button.getAttribute( 'data-available' ) ) {
			openUpgradeModal( button );
			return;
		}

		const action = button.getAttribute( 'data-pause-action' );
		const subscriptionId = button.getAttribute( 'data-subscription-id' );
		const path = paths[ action ];

		if (
			! path ||
			! subscriptionId ||
			! window.wp ||
			! window.wp.apiFetch
		) {
			showError( i18n.error );
			return;
		}

		const messages = {
			pause: i18n.confirmPause,
			resume: i18n.confirmResume,
			cancel: i18n.confirmCancel,
		};
		const message = messages[ action ] || i18n.confirmPause;

		// eslint-disable-next-line no-alert -- An admin-only action; the customer-facing flow uses an on-page box.
		if ( ! window.confirm( message ) ) {
			return;
		}

		const originalText = button.textContent;

		if ( errorEl ) {
			errorEl.hidden = true;
		}

		button.disabled = true;
		button.textContent = i18n.working || originalText;

		window.wp
			.apiFetch( {
				path,
				method: 'POST',
				data: {
					subscription_id: subscriptionId,
					livemode: '1' === button.getAttribute( 'data-livemode' ),
				},
			} )
			.then( function ( response ) {
				const url = new URL( window.location.href );
				let notice = 'resume' === action ? 'resumed' : 'paused';

				if ( 'cancel' === action ) {
					notice =
						response && response.cancel_at_period_end
							? 'cancel_scheduled'
							: 'canceled';
				}

				url.searchParams.set( 'sub_notice', notice );

				window.location.assign( url.toString() );
			} )
			.catch( function ( error ) {
				button.disabled = false;
				button.textContent = originalText;

				showError( ( error && error.message ) || i18n.error );
			} );
	}

	// eslint-disable-next-line @wordpress/no-global-event-listener -- Plain admin script, not a component.
	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest
			? event.target.closest( '.simpay-subscription-pause-action' )
			: null;

		if ( ! button ) {
			return;
		}

		event.preventDefault();
		run( button );
	} );
} )();
