/**
 * The customer's own controls: restore an approval, retry a payment, revoke.
 *
 * Each wallet window is opened synchronously from the click and pointed at its URL afterwards,
 * because a window opened after a fetch is a window the browser blocks.
 */
( function () {
	'use strict';

	var config = window.p2fluxWcAccount;
	if ( ! config ) {
		return;
	}

	var origin = new URL( config.checkout ).origin;
	var statusLine = document.getElementById( 'p2flux-account-status' );

	function say( text ) {
		if ( statusLine ) {
			statusLine.textContent = text;
		}
	}

	function post( url, body ) {
		var form = new FormData();
		form.append( 'nonce', config.nonce );
		form.append( 'subscription', config.subscription );
		Object.keys( body || {} ).forEach( function ( key ) {
			form.append( key, body[ key ] );
		} );

		return fetch( url, { method: 'POST', body: form, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} );
	}

	function walletFlow( button, endpoint, path, onResult ) {
		if ( ! button ) {
			return;
		}
		// Base item H: a setup belongs to the first wallet that signs it, so a second try asks for a new one.
		var opened = false;

		button.addEventListener( 'click', function () {
			var popup = window.open( 'about:blank', 'p2fluxWallet', 'width=460,height=680' );
			if ( ! popup ) {
				say( config.i18n.blocked );
				return;
			}

			button.disabled = true;
			say( config.i18n.waiting );

			post( endpoint, opened && 'subscribe' === path ? { fresh: '1' } : {} )
				.then( function ( response ) {
					if ( ! response || ! response.success ) {
						popup.close();
						button.disabled = false;
						say( response && response.data ? response.data.message : config.i18n.failed );
						return;
					}

					popup.location = config.checkout + '/#/' + path + '/' + encodeURIComponent( response.data.token );
					opened = true;

					// Tron's wallet window tells this page nothing: the store learns from P2Flux's server, and
					// this page shows it once the window is closed.
					if ( config.tron ) {
						say( config.i18n.tronWait );
						var closed = window.setInterval( function () {
							if ( popup.closed ) {
								window.clearInterval( closed );
								window.location.reload();
							}
						}, 1000 );
					}

					window.addEventListener( 'message', function ( event ) {
						if ( event.origin !== origin || event.source !== popup ) {
							return;
						}

						var data = event.data || {};

						if ( 'p2flux.ready' === data.type ) {
							popup.postMessage( { type: 'p2flux.hello' }, origin );
							return;
						}

						onResult( data, button, popup );
					} );
				} )
				.catch( function () {
					popup.close();
					button.disabled = false;
					say( config.i18n.failed );
				} );
		} );
	}

	walletFlow( document.getElementById( 'p2flux-restore' ), config.ajax.restore, 'approve', function ( data, button ) {
		if ( 'p2flux.allowance.restored' !== data.type ) {
			return;
		}

		say( config.i18n.restored );
		button.disabled = false;

		// The approval is in place; collecting the outstanding payment is the store's job, and it
		// can happen immediately rather than at the next scheduled attempt.
		post( config.ajax.retry, {} ).then( function ( response ) {
			if ( response && response.success && response.data.message ) {
				say( response.data.message );
			}
		} );
	} );

	walletFlow( document.getElementById( 'p2flux-reauth' ), config.ajax.reauth, 'subscribe', function ( data, button, popup ) {
		if ( 'p2flux.subscription.created' !== data.type ) {
			return;
		}

		// The new authorization is a claim until the store has checked it against P2Flux; the
		// window stays open showing "payment pending" until it hears back.
		( function send() {
			post( config.ajax.reauthorized, { subscription_capability: data.subscription || '' } ).then( function ( response ) {
				var result = response && response.data ? response.data : {};

				if ( 'pending' === result.status && 'BUSY' === result.code ) {
					// Another request is storing this signature right now: ask again in a moment.
					window.setTimeout( send, 5000 );
					return;
				}

				if ( 'finalized' === result.status ) {
					if ( popup && ! popup.closed ) {
						popup.postMessage( { type: 'p2flux.finalized', tx_hash: result.tx_hash || undefined }, origin );
					}
					say( result.message || config.i18n.reauthorized );
					window.setTimeout( function () {
						window.location.reload();
					}, 2500 );
					return;
				}

				if ( popup && ! popup.closed ) {
					popup.postMessage( { type: 'p2flux.activation_failed', code: result.code || 'UNKNOWN' }, origin );
				}
				button.disabled = false;
				say( result.message || config.i18n.failed );
			} );
		}() );
	} );

	walletFlow( document.getElementById( 'p2flux-revoke' ), config.ajax.session, 'cancel', function ( data ) {
		if ( 'p2flux.subscription.revoked' !== data.type ) {
			return;
		}

		post( config.ajax.revoked, { tx_hash: data.tx_hash || '' } ).then( function () {
			say( config.i18n.revoked );
			window.location.reload();
		} );
	} );

	var stop = document.getElementById( 'p2flux-stop' );
	if ( stop ) {
		stop.addEventListener( 'click', function () {
			if ( ! window.confirm( config.i18n.confirmStop ) ) {
				return;
			}
			stop.disabled = true;
			post( config.ajax.revoked, {} )
				.then( function () {
					window.location.reload();
				} )
				.catch( function () {
					stop.disabled = false;
					say( config.i18n.failed );
				} );
		} );
	}

	var retry = document.getElementById( 'p2flux-retry' );
	if ( retry ) {
		retry.addEventListener( 'click', function () {
			retry.disabled = true;
			say( config.i18n.retrying );

			post( config.ajax.retry, {} )
				.then( function ( response ) {
					say( response && response.success && response.data.message ? response.data.message : config.i18n.failed );
					retry.disabled = false;
				} )
				.catch( function () {
					say( config.i18n.failed );
					retry.disabled = false;
				} );
		} );
	}
} )();
