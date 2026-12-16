/**
 * The order screen's P2Flux actions.
 *
 * The refund window is opened synchronously on the click and only THEN pointed at the prepared URL:
 * a window opened after an await is a window the browser blocks, and a merchant who has to disable
 * their pop-up blocker mid-refund is a merchant who does something else instead.
 *
 * Once a transfer has a hash this screen never offers to send another. It re-checks.
 */
( function () {
	'use strict';

	var config = window.p2fluxWcAdmin;
	if ( ! config ) {
		return;
	}

	var statusLine = document.getElementById( 'p2flux-refund-status' );

	function say( text ) {
		if ( statusLine ) {
			statusLine.textContent = text;
		}
	}

	function post( action, body ) {
		var form = new FormData();
		form.append( 'action', action );
		form.append( 'nonce', config.nonce );
		Object.keys( body || {} ).forEach( function ( key ) {
			form.append( key, body[ key ] );
		} );

		return fetch( config.ajax, { method: 'POST', body: form, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} );
	}

	var refund = document.getElementById( 'p2flux-refund' );
	if ( refund ) {
		refund.addEventListener( 'click', function () {
			var orderId = refund.getAttribute( 'data-order' );
			var popup = window.open( 'about:blank', 'p2fluxRefund', 'width=460,height=680' );

			if ( ! popup ) {
				say( config.i18n.blocked );
				return;
			}

			refund.disabled = true;
			say( config.i18n.sending );

			var proof = 'tron' === refund.getAttribute( 'data-network' ) ? tronProof( orderId ) : Promise.resolve( {} );

			proof
				.then( function ( signed ) {
					return post( 'p2flux_refund_prepare', Object.assign( { order_id: orderId }, signed ) );
				} )
				.then( function ( response ) {
					if ( ! response || ! response.success ) {
						popup.close();
						say( response && response.data ? response.data.message : '' );
						refund.disabled = false;
						return;
					}

					popup.location = response.data.url;
					watch( popup, orderId );
				} )
				.catch( function ( error ) {
					popup.close();
					if ( error && error.p2flux ) {
						say( error.p2flux );
					}
					refund.disabled = false;
				} );
		} );
	}

	function stop( text ) {
		var error = new Error( text );
		error.p2flux = text;
		return error;
	}

	/*
	 * USDT on Tron: the store's Tron wallet signs, in TronLink in this browser, the message the store hands
	 * over (a merchant token message: it moves nothing). Only the signature goes to the store, for one refund.
	 */
	function tronProof( orderId ) {
		var link = window.tronLink;
		if ( ! link && ! window.tronWeb ) {
			return Promise.reject( stop( config.i18n.tronlink ) );
		}
		var request;
		return post( 'p2flux_refund_wallet', { order_id: orderId } )
			.then( function ( response ) {
				if ( ! response || ! response.success ) {
					throw stop( response && response.data ? response.data.message : '' );
				}
				request = response.data;
				return link && link.request ? link.request( { method: 'tron_requestAccounts' } ).catch( function () {} ) : null;
			} )
			.then( function () {
				var web = ( link && link.tronWeb ) || window.tronWeb;
				var address = web && web.defaultAddress ? web.defaultAddress.base58 : '';
				if ( ! address ) {
					throw stop( config.i18n.tronlink );
				}
				if ( address !== request.wallet ) {
					throw stop( config.i18n.wrongWallet );
				}
				if ( ! web.trx || ! web.trx.signMessageV2 ) {
					throw stop( config.i18n.tronlink );
				}
				say( config.i18n.signing );
				return web.trx.signMessageV2( request.message ).catch( function () {
					throw stop( config.i18n.notSigned );
				} );
			} )
			.then( function ( signature ) {
				say( config.i18n.sending );
				return {
					wallet: request.wallet,
					issued_at: request.issued_at,
					signature: 0 === String( signature ).indexOf( '0x' ) ? signature : '0x' + signature,
				};
			} );
	}

	// A refund already sent from the Tron wallet by hand: checked on chain by P2Flux, recorded only then.
	var paste = document.getElementById( 'p2flux-refund-paste' );
	if ( paste ) {
		paste.addEventListener( 'click', function () {
			var field = document.getElementById( 'p2flux-refund-tx' );
			var tx = field ? field.value.trim() : '';
			if ( ! /^(0x)?[0-9a-fA-F]{64}$/.test( tx ) ) {
				return;
			}
			paste.disabled = true;
			if ( refund ) {
				refund.disabled = true;
			}
			verify( paste.getAttribute( 'data-order' ), tx, true );
		} );
	}

	function watch( popup, orderId ) {
		var origin = null;

		window.addEventListener( 'message', function ( event ) {
			if ( event.source !== popup ) {
				return;
			}
			if ( null === origin ) {
				origin = event.origin;
			}
			if ( event.origin !== origin ) {
				return;
			}

			var data = event.data || {};

			if ( 'p2flux.ready' === data.type ) {
				popup.postMessage( { type: 'p2flux.hello' }, origin );
				return;
			}

			// Sent as soon as the wallet broadcasts, and again when it confirms. Both are recorded:
			// the first is what stops this screen ever offering to send a second transfer.
			if ( 'p2flux.refund.sent' === data.type || 'p2flux.refund.confirmed' === data.type ) {
				verify( orderId, data.tx_hash );
			}
		} );
	}

	/*
	 * Asked every 5 seconds for about two minutes (a Tron refund is final in about one), then the page stops
	 * and says so: Re-check or Verify asks again. Never an endless loop on an id that does not exist.
	 */
	var MAX_TRIES = 24;

	// A pasted id that was not the refund changed nothing, so sending one stays possible too.
	function settledButtons( pasted ) {
		[ 'p2flux-refund-paste', 'p2flux-refund-recheck', pasted ? 'p2flux-refund' : '' ].forEach( function ( id ) {
			var button = document.getElementById( id );
			if ( button ) {
				button.disabled = false;
			}
		} );
	}

	function verify( orderId, txHash, pasted, tries ) {
		tries = tries || 0;
		if ( tries >= MAX_TRIES ) {
			say( config.i18n.notSeen );
			settledButtons( pasted );
			return;
		}
		say( config.i18n.confirming );
		var again = function ( delay ) {
			window.setTimeout( function () {
				verify( orderId, txHash, pasted, tries + 1 );
			}, delay );
		};

		post( 'p2flux_refund_verify', { order_id: orderId, refund_tx_hash: txHash || '', pasted: pasted ? '1' : '' } )
			.then( function ( response ) {
				if ( response && response.success && 'refunded' === response.data.status ) {
					say( config.i18n.refunded );
					window.location.reload();
					return;
				}
				if ( response && response.success && 'confirming' === response.data.status ) {
					again( 5000 );
					return;
				}

				say( response && response.data ? response.data.message : '' );
				settledButtons( pasted );
			} )
			.catch( function () {
				again( 10000 );
			} );
	}

	var recheck = document.getElementById( 'p2flux-refund-recheck' );
	if ( recheck ) {
		recheck.addEventListener( 'click', function () {
			recheck.disabled = true;
			verify( recheck.getAttribute( 'data-order' ), '' );
		} );
	}

	var setupCheck = document.getElementById( 'p2flux-setup-check' );
	if ( setupCheck ) {
		setupCheck.addEventListener( 'click', function () {
			var line = document.getElementById( 'p2flux-setup-status' );
			setupCheck.disabled = true;
			if ( line ) {
				line.textContent = config.i18n.checking;
			}
			post( 'p2flux_setup_check', { order_id: setupCheck.getAttribute( 'data-order' ) } )
				.then( function ( response ) {
					if ( line ) {
						line.textContent = response && response.data ? response.data.message : '';
					}
					setupCheck.disabled = false;
				} )
				.catch( function () {
					setupCheck.disabled = false;
				} );
		} );
	}

	var recover = document.getElementById( 'p2flux-recover' );
	if ( recover ) {
		recover.addEventListener( 'click', function () {
			recover.disabled = true;
			say( config.i18n.recovering );

			post( 'p2flux_recover_charge', { order_id: recover.getAttribute( 'data-order' ) } )
				.then( function () {
					window.location.reload();
				} )
				.catch( function () {
					recover.disabled = false;
				} );
		} );
	}
} )();
