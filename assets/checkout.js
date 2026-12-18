/**
 * The pay screen: open the hosted checkout, listen, and let the server decide.
 *
 * Nothing here decides whether an order is paid. The checkout window reports what a wallet did; the
 * server asks P2Flux, which reads the chain. That split is the whole point - a page can claim
 * anything, and this one deliberately cannot grant itself a payment.
 *
 * The other rule: once a payment MAY exist, never offer to pay again. A closed window is not a
 * failed payment, so the button becomes "Check payment", which asks whether the money arrived.
 */
( function () {
	'use strict';

	var config = window.p2fluxWc;
	// Automatic payment checks after the wallet sent: 120 x 5 s, about 10 minutes.
	var MAX_POLLS = 120;
	if ( ! config ) {
		return;
	}

	var origin = new URL( config.checkout ).origin;
	var button = document.getElementById( 'p2flux-pay' );
	var check = document.getElementById( 'p2flux-check' );
	var statusLine = document.getElementById( 'p2flux-status' );
	var popup = null;
	var settled = false;
	// True once the first payment is being asked for: by the wallet window's message, or by the watch below.
	var activating = false;
	// A Base subscription window closed without a result: the next one gets a fresh setup (Base item H).
	var freshSetup = false;
	var openedToken = '';
	var modeLink = document.getElementById( 'p2flux-mode' );
	var gasNote = document.getElementById( 'p2flux-gas-note' );
	var txKnown = false;

	/**
	 * The status line is the only thing that talks.
	 *
	 * `tone` is 'busy' | 'warn' | 'bad' | '' and only changes how it reads - what it says is the whole
	 * message. A blank message hides the line rather than leaving an empty box on the page.
	 */
	function say( text, tone ) {
		if ( ! statusLine ) {
			return;
		}
		statusLine.textContent = text || '';
		statusLine.className = 'p2flux-pay__status' + ( tone ? ' p2flux-pay__status--' + tone : '' );
	}

	/**
	 * Once a payment may exist, the primary button stops being an option.
	 *
	 * Leaving "Pay with your wallet" enabled next to "check my payment" is how somebody pays twice: the
	 * first is the familiar shape, and the customer has no way to know the money already left.
	 */
	function paymentMayExist() {
		if ( button ) {
			button.disabled = true;
			button.hidden = true;
		}
		if ( check ) {
			check.hidden = false;
		}
	}

	/**
	 * The button, the fee line and the switch link, for the way of paying the network fee this page
	 * currently holds. The link goes once a transaction exists: from then on the question is whether
	 * it arrived, never how to pay again.
	 */
	function showMode() {
		if ( 'pay' !== config.mode ) {
			return;
		}
		if ( button ) {
			button.textContent = 'sponsored' === config.gas ? config.i18n.payUsdc : config.i18n.payWallet;
		}
		if ( gasNote ) {
			gasNote.hidden = 'sponsored' !== config.gas;
		}
		if ( modeLink ) {
			modeLink.textContent = 'native' === config.switchTo ? config.i18n.toNative : config.i18n.toUsdc;
			modeLink.hidden = txKnown || ! config.switchTo;
		}
	}

	function transactionKnown() {
		txKnown = true;
		showMode();
	}

	function post( url, body ) {
		var form = new FormData();
		form.append( 'nonce', config.nonce );
		form.append( 'order_id', config.orderId );
		form.append( 'order_key', config.orderKey );
		Object.keys( body || {} ).forEach( function ( key ) {
			form.append( key, body[ key ] );
		} );

		return fetch( url, { method: 'POST', body: form, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} );
	}

	function done( redirect ) {
		settled = true;
		if ( popup && ! popup.closed ) {
			popup.close();
		}
		window.location.href = redirect || config.redirect;
	}

	/**
	 * Ask the server about a transaction the checkout reported.
	 *
	 * PAYMENT_CONFIRMING is not a failure: the money is on chain and settling. The page keeps asking
	 * about that same transaction, and never suggests paying again.
	 */
	function verify( txHash, receipt, polls ) {
		polls = polls || 0;
		say( config.i18n.verifying, 'busy' );
		transactionKnown();

		post( config.ajax.verify, { tx_hash: txHash, settlement_receipt: receipt || '', intent: openedToken || config.token || '' } )
			.then( function ( response ) {
				var result = response && response.data ? response.data : {};

				if ( 'paid' === result.status ) {
					done( result.redirect );
					return;
				}
				if ( 'confirming' === result.status ) {
					say( config.i18n.confirming, 'busy' );
					paymentMayExist();
					// About 10 minutes of automatic checks; after that the customer asks with the button.
					if ( polls >= MAX_POLLS ) {
						say( config.i18n.stillConfirming, 'warn' );
						offerCheck();
						return;
					}
					window.setTimeout( function () {
						verify( txHash, '', polls + 1 );
					}, 5000 );
					return;
				}

				say( config.i18n.failed, 'bad' );
				offerCheck();
			} )
			.catch( function () {
				say( config.i18n.retry, 'warn' );
				offerCheck();
			} );
	}

	/**
	 * Drive the subscription's first charge, then tell the still-open checkout window.
	 *
	 * The window is showing "the seller is collecting the first charge" until it hears back. Only
	 * outcomes the store will not quietly recover from are reported as failures - a transient error
	 * is ours to retry, and calling it a failure would ask the customer to fix something that is not
	 * broken.
	 */
	function activate( capability ) {
		activating = true;
		say( config.i18n.collecting, 'busy' );

		post( config.ajax.activate, capability ? { subscription: capability } : {} )
			.then( function ( response ) {
				var result = response && response.data ? response.data : {};

				if ( 'finalized' === result.status ) {
					tell( { type: 'p2flux.finalized', tx_hash: result.tx_hash || undefined } );
					done( result.redirect );
					return;
				}
				if ( 'confirming' === result.status || 'pending' === result.status ) {
					say( config.i18n.confirming, 'busy' );
					window.setTimeout( function () {
						// BUSY: the signature was not stored yet (another request held the lock), so send it again.
						activate( 'BUSY' === result.code ? capability : '' );
					}, 5000 );
					return;
				}

				// A bare code. The checkout window composes the sentence the customer reads; a
				// merchant page names a failure but never writes on that screen.
				tell( { type: 'p2flux.activation_failed', code: result.code } );
				say( config.i18n.failed, 'bad' );
			} )
			.catch( function () {
				say( config.i18n.retry, 'warn' );
				window.setTimeout( function () {
					activate( '' );
				}, 15000 );
			} );
	}

	function tell( message ) {
		if ( popup && ! popup.closed ) {
			popup.postMessage( message, origin );
		}
	}

	function offerCheck() {
		paymentMayExist();
	}

	function onMessage( event ) {
		if ( event.origin !== origin || event.source !== popup ) {
			return;
		}

		var data = event.data || {};

		// The handshake. The checkout sends results only to the origin this reply came from, so
		// without it nothing is ever delivered anywhere.
		if ( 'p2flux.ready' === data.type ) {
			popup.postMessage( { type: 'p2flux.hello' }, origin );
			return;
		}

		if ( 'p2flux.payment.completed' === data.type ) {
			verify( data.tx_hash, data.settlement_receipt );
			return;
		}

		if ( 'p2flux.subscription.created' === data.type ) {
			activate( data.subscription );
		}
	}

	/**
	 * Watch for the window closing without a result.
	 *
	 * A wallet may already have broadcast a payment by then, so the page offers to CHECK rather than
	 * to pay - and says so, because "try again" in front of someone who has just paid is how a
	 * customer pays twice.
	 */
	function watchPopup() {
		var timer = window.setInterval( function () {
			if ( settled ) {
				window.clearInterval( timer );
				return;
			}
			if ( popup && popup.closed ) {
				window.clearInterval( timer );
				freshSetup = 'subscribe' === config.mode && ! config.tron && ! config.dual && !! config.ajax.setup;
				say( config.i18n.closed, 'warn' );
				offerCheck();
			}
		}, 1000 );
	}

	/**
	 * While the wallet window is open for a subscription, ask the store whether it has been authorized.
	 *
	 * A customer who finishes on their phone (no wallet in this browser, so the window sent them there)
	 * never makes that window speak. The store hears of the signature from P2Flux's server instead, and
	 * this is how this page finds out: it then collects the first payment as if the window had told it,
	 * and closes the window, which would otherwise wait on "continue on your phone" for good.
	 */
	function watchAuthorized() {
		if ( 'subscribe' !== config.mode || ! config.ajax.state ) {
			return;
		}
		var timer = window.setInterval( function () {
			if ( settled || activating ) {
				window.clearInterval( timer );
				return;
			}
			post( config.ajax.state, {} )
				.then( function ( response ) {
					var state = response && response.success && response.data ? response.data : {};
					if ( ( ! state.authorized && ! state.paid ) || settled || activating ) {
						return;
					}
					window.clearInterval( timer );
					if ( popup && ! popup.closed ) {
						popup.close();
					}
					popup = null;
					activate( '' );
				} )
				.catch( function () {} );
		}, 5000 );
	}

	/**
	 * While the wallet window is open for a USDT payment (or a Base order the customer may pay in USDT),
	 * ask the store whether the payment arrived. Tron's checkout window never messages this page, so
	 * this is how the page learns of it. Every 12 seconds (the store answers one check per 10 seconds),
	 * for about 15 minutes; the button below the line stays for anyone slower.
	 */
	var watchingPaid = false;
	function watchPaid() {
		if ( 'pay' !== config.mode || ! config.poll || watchingPaid ) {
			return;
		}
		watchingPaid = true;
		var polls = 0;
		var timer = window.setInterval( function () {
			polls++;
			if ( settled || polls > 75 ) {
				window.clearInterval( timer );
				watchingPaid = false;
				return;
			}
			post( config.ajax.check, {} )
				.then( function ( response ) {
					var result = response && response.data ? response.data : {};
					if ( 'paid' === result.status ) {
						window.clearInterval( timer );
						done( result.redirect );
						return;
					}
					if ( 'confirming' === result.status ) {
						transactionKnown();
						say( config.i18n.confirming, 'busy' );
						paymentMayExist();
					}
					if ( 'review' === result.status ) {
						window.clearInterval( timer );
						review();
					}
					if ( 'underpaid' === result.status ) {
						short( result );
					}
				} )
				.catch( function () {} );
		}, 12000 );
	}

	// Paid, but in a way only the store can settle (P2Flux reports it, the store confirms by hand): no more waiting.
	function review() {
		settled = true;
		transactionKnown();
		paymentMayExist();
		say( config.i18n.review, 'warn' );
	}

	/*
	 * Part of a USDT payment arrived and the window is still open: ask for the rest, to the same address. The
	 * pay button stays off (it would send the whole amount again); the page keeps checking.
	 */
	function short( result ) {
		paymentMayExist();
		var text = result.missing ? config.i18n.sendRest.replace( '%1$s', result.missing ) : config.i18n.sendRestNoAmount;
		say( text.replace( '%2$s', result.to || '' ), 'warn' );
	}

	function hostedUrl() {
		// Remember which intent the window was sent to pay: the one verification must ask about,
		// even if the page's current intent changes while that window is still open.
		openedToken = config.token;
		return config.checkout + '/#/' + config.mode + '/' + encodeURIComponent( config.token );
	}

	/**
	 * A window the checkout page opened from the "Place order" click, asking for an address.
	 *
	 * The window polls its opener for this function; the first call after this page is ready gets
	 * the hosted checkout address and the page treats that window as its own. Anything odd - a
	 * second window, a call after settlement, a mode with no window - is refused and the page keeps
	 * its own button.
	 */
	window.p2fluxHandoffAdopt = function ( win ) {
		if ( settled || popup || ! win || win.closed || 'collect' === config.mode || ! button ) {
			return false;
		}
		popup = win;
		try {
			popup.location = hostedUrl();
		} catch ( e ) {
			popup = null;
			return false;
		}
		button.hidden = true;
		say( config.i18n.opening, 'busy' );
		watchPopup();
		watchAuthorized();
		watchPaid();
		return true;
	};

	if ( button ) {
		// The markup ships it disabled, so a click that lands before this file has loaded cannot be
		// swallowed silently. From here on it is a real button.
		button.disabled = false;
		button.removeAttribute( 'aria-disabled' );

		button.addEventListener( 'click', function () {
			// Opened straight from the click: a window opened later, from a callback, is blocked.
			if ( 'collect' === config.mode ) {
				activate( '' );
				return;
			}

			if ( freshSetup ) {
				reopenWithFreshSetup();
				return;
			}

			popup = window.open( hostedUrl(), 'p2flux', 'width=460,height=680' );

			if ( ! popup ) {
				say( config.i18n.blocked, 'bad' );
				return;
			}

			say( config.i18n.opening, 'busy' );
			watchPopup();
			watchAuthorized();
			watchPaid();
		} );
	}

	/**
	 * Base item H: a setup belongs to the first wallet that signs it, and another wallet is refused on the hosted page
	 * ("go back to the store and start again"). So after a window closed without a result, the next one asks the store
	 * for a fresh setup first. The window opens straight from the click (a later one is blocked) and is pointed at the
	 * checkout once the store answers. The store never makes one for a paid order; authorized already: collect.
	 */
	function reopenWithFreshSetup() {
		popup = window.open( '', 'p2flux', 'width=460,height=680' );
		if ( ! popup ) {
			say( config.i18n.blocked, 'bad' );
			return;
		}
		say( config.i18n.freshSetup || config.i18n.opening, 'busy' );
		var giveUp = function ( text ) {
			if ( popup && ! popup.closed ) {
				popup.close();
			}
			popup = null;
			say( text || config.i18n.retry, 'bad' );
		};
		post( config.ajax.setup, {} )
			.then( function ( response ) {
				var result = response && response.data ? response.data : {};
				if ( response && response.success && 'collect' === result.mode ) {
					if ( popup && ! popup.closed ) {
						popup.close();
					}
					popup = null;
					config.mode = 'collect';
					activate( '' );
					return;
				}
				if ( ! response || ! response.success || ! result.token || ! popup || popup.closed ) {
					giveUp( result.message );
					return;
				}
				freshSetup = false;
				config.token = result.token;
				popup.location = hostedUrl();
				watchPopup();
				watchAuthorized();
			} )
			.catch( function () {
				giveUp( '' );
			} );
	}

	/**
	 * Switch how the network fee is paid. The server first asks whether the current intent was
	 * already paid; only if not does it hand back an intent of the other kind.
	 */
	if ( modeLink ) {
		modeLink.addEventListener( 'click', function () {
			var target = config.switchTo;
			if ( ! target || txKnown ) {
				return;
			}
			modeLink.disabled = true;
			if ( popup && ! popup.closed ) {
				popup.close();
			}
			popup = null;
			say( config.i18n.switching, 'busy' );

			post( config.ajax.mode, { mode: target } )
				.then( function ( response ) {
					var result = response && response.data ? response.data : {};
					modeLink.disabled = false;

					if ( ! response || ! response.success ) {
						say( result.message || config.i18n.retry, 'warn' );
						return;
					}
					if ( 'paid' === result.status ) {
						done( result.redirect );
						return;
					}
					if ( 'confirming' === result.status ) {
						transactionKnown();
						say( config.i18n.confirming, 'busy' );
						paymentMayExist();
						return;
					}

					config.token = result.token;
					config.gas = result.mode;
					// Asked for USDC and was given ETH: the fee service refused it just now, so do not
					// offer the same switch straight back.
					config.switchTo = result.mode !== target ? '' : ( 'native' === result.mode ? 'sponsored' : 'native' );
					showMode();
					if ( button ) {
						button.hidden = false;
						button.disabled = false;
					}
					if ( check ) {
						check.hidden = true;
					}
					say( '', '' );
				} )
				.catch( function () {
					modeLink.disabled = false;
					say( config.i18n.retry, 'warn' );
				} );
		} );
	}

	showMode();

	// Back on this page for an intent handed out earlier: ask once whether it was already paid, and
	// never offer the pay button in front of a payment that is on its way.
	if ( 'pay' === config.mode && config.recheck ) {
		post( config.ajax.check, {} )
			.then( function ( response ) {
				var result = response && response.data ? response.data : {};
				if ( 'paid' === result.status ) {
					done( result.redirect );
					return;
				}
				if ( 'confirming' === result.status ) {
					transactionKnown();
					say( config.i18n.confirming, 'busy' );
					paymentMayExist();
				}
				if ( 'review' === result.status ) {
					review();
				}
				if ( 'underpaid' === result.status ) {
					short( result );
				}
			} )
			.catch( function () {} );
	}

	if ( check ) {
		check.addEventListener( 'click', function () {
			check.disabled = true;
			say( config.i18n.checking, 'busy' );

			post( config.ajax.check, {} )
				.then( function ( response ) {
					var result = response && response.data ? response.data : {};

					if ( 'paid' === result.status ) {
						done( result.redirect );
						return;
					}

					if ( 'confirming' === result.status ) {
						transactionKnown();
					}
					if ( 'review' === result.status ) {
						review();
					} else if ( 'underpaid' === result.status ) {
						short( result );
					} else if ( 'wait' === result.status ) {
						say( config.i18n.wait, 'warn' );
					} else {
						say(
							'confirming' === result.status ? config.i18n.confirming : config.i18n.notFound,
							'confirming' === result.status ? 'busy' : 'warn'
						);
					}
					check.disabled = false;
				} )
				.catch( function () {
					say( config.i18n.retry, 'warn' );
					check.disabled = false;
				} );
		} );
	}

	window.addEventListener( 'message', onMessage );
} )();
