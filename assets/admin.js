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
					watch( popup, function ( txHash ) {
						verify( orderId, txHash );
					} );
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
	function tronProof( orderId, walletAction, tell ) {
		tell = tell || say;
		var link = window.tronLink;
		if ( ! link && ! window.tronWeb ) {
			return Promise.reject( stop( config.i18n.tronlink ) );
		}
		var request;
		return post( walletAction || 'p2flux_refund_wallet', { order_id: orderId } )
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
				tell( config.i18n.signing );
				return web.trx.signMessageV2( request.message ).catch( function () {
					throw stop( config.i18n.notSigned );
				} );
			} )
			.then( function ( signature ) {
				tell( config.i18n.sending );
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

	function watch( popup, onTransfer ) {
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
				onTransfer( data.tx_hash );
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

	/*
	 * Duplicate payments: each refunded by its own refund reference, through the same hosted page, and recorded on
	 * the duplicate only (never a WooCommerce refund). Same rules: a transfer that exists is only ever re-checked.
	 */
	var dupLine = document.getElementById( 'p2flux-dup-status' );
	function dupSay( text ) {
		if ( dupLine ) {
			dupLine.textContent = text;
		}
	}
	function dupButtons( disabled ) {
		Array.prototype.forEach.call( document.querySelectorAll( '.p2flux-dup-refund, .p2flux-dup-recheck, .p2flux-dup-record' ), function ( button ) {
			button.disabled = disabled;
		} );
	}
	function dupVerify( orderId, ref, txHash, tries ) {
		tries = tries || 0;
		if ( tries >= MAX_TRIES ) {
			dupSay( config.i18n.notSeen );
			dupButtons( false );
			return;
		}
		dupSay( config.i18n.confirming );
		var again = function ( delay ) {
			window.setTimeout( function () {
				dupVerify( orderId, ref, txHash, tries + 1 );
			}, delay );
		};
		post( 'p2flux_duplicate_verify', { order_id: orderId, ref: ref, refund_tx_hash: txHash || '' } )
			.then( function ( response ) {
				if ( response && response.success && 'refunded' === response.data.status ) {
					dupSay( config.i18n.refunded );
					window.location.reload();
					return;
				}
				if ( response && response.success && 'confirming' === response.data.status ) {
					again( 5000 );
					return;
				}
				dupSay( response && response.data ? response.data.message : '' );
				dupButtons( false );
			} )
			.catch( function () {
				again( 10000 );
			} );
	}
	Array.prototype.forEach.call( document.querySelectorAll( '.p2flux-dup-refund' ), function ( button ) {
		button.addEventListener( 'click', function () {
			var orderId = button.getAttribute( 'data-order' );
			var ref = button.getAttribute( 'data-ref' );
			var popup = window.open( 'about:blank', 'p2fluxRefund', 'width=460,height=680' );
			if ( ! popup ) {
				dupSay( config.i18n.blocked );
				return;
			}
			dupButtons( true );
			dupSay( config.i18n.sending );
			var proof = 'tron' === button.getAttribute( 'data-network' ) ? tronProof( orderId, 'p2flux_duplicate_wallet', dupSay ) : Promise.resolve( {} );
			proof
				.then( function ( signed ) {
					return post( 'p2flux_duplicate_prepare', Object.assign( { order_id: orderId, ref: ref }, signed ) );
				} )
				.then( function ( response ) {
					if ( ! response || ! response.success ) {
						popup.close();
						dupSay( response && response.data ? response.data.message : '' );
						dupButtons( false );
						return;
					}
					popup.location = response.data.url;
					watch( popup, function ( txHash ) {
						dupVerify( orderId, ref, txHash );
					} );
				} )
				.catch( function ( error ) {
					popup.close();
					if ( error && error.p2flux ) {
						dupSay( error.p2flux );
					}
					dupButtons( false );
				} );
		} );
	} );
	Array.prototype.forEach.call( document.querySelectorAll( '.p2flux-dup-recheck' ), function ( button ) {
		button.addEventListener( 'click', function () {
			dupButtons( true );
			dupVerify( button.getAttribute( 'data-order' ), button.getAttribute( 'data-ref' ), '' );
		} );
	} );
	// A duplicate whose refund transfer did not match: P2Flux checks the transaction the merchant names instead.
	Array.prototype.forEach.call( document.querySelectorAll( '.p2flux-dup-check' ), function ( button ) {
		button.addEventListener( 'click', function () {
			var field = button.previousElementSibling;
			var tx = field && field.value ? field.value.trim() : '';
			if ( ! /^(0x)?[0-9a-fA-F]{64}$/.test( tx ) ) {
				return;
			}
			dupButtons( true );
			dupVerify( button.getAttribute( 'data-order' ), button.getAttribute( 'data-ref' ), tx );
		} );
	} );
	// A duplicate P2Flux cannot refund (a Tron subscription payment): the merchant's own transfer, recorded as evidence.
	Array.prototype.forEach.call( document.querySelectorAll( '.p2flux-dup-record' ), function ( button ) {
		button.addEventListener( 'click', function () {
			var field = button.previousElementSibling;
			var tx = field && field.value ? field.value.trim() : '';
			if ( ! /^(0x)?[0-9a-fA-F]{64}$/.test( tx ) ) {
				return;
			}
			dupButtons( true );
			post( 'p2flux_duplicate_record', { order_id: button.getAttribute( 'data-order' ), ref: button.getAttribute( 'data-ref' ), refund_tx_hash: tx } )
				.then( function ( response ) {
					if ( response && response.success ) {
						dupSay( config.i18n.recorded );
						window.location.reload();
						return;
					}
					dupSay( response && response.data ? response.data.message : '' );
					dupButtons( false );
				} )
				.catch( function () {
					dupButtons( false );
				} );
		} );
	} );

	// A Tron signup P2Flux reports paid whose details never arrived: the store's Tron wallet asks for them again.
	var redeliver = document.getElementById( 'p2flux-setup-redeliver' );
	if ( redeliver ) {
		redeliver.addEventListener( 'click', function () {
			var line = document.getElementById( 'p2flux-setup-status' );
			var tell = function ( text ) {
				if ( line ) {
					line.textContent = text;
				}
			};
			var orderId = redeliver.getAttribute( 'data-order' );
			redeliver.disabled = true;
			tronProof( orderId, 'p2flux_duplicate_wallet', tell )
				.then( function ( signed ) {
					return post( 'p2flux_setup_redeliver', Object.assign( { order_id: orderId }, signed ) );
				} )
				.then( function ( response ) {
					tell( response && response.data ? response.data.message : '' );
					redeliver.disabled = false;
				} )
				.catch( function ( error ) {
					if ( error && error.p2flux ) {
						tell( error.p2flux );
					}
					redeliver.disabled = false;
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
