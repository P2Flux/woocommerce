/**
 * The block checkout's payment method entry.
 *
 * Deliberately thin: the flow is the same as the classic checkout - the order-pay screen opens the
 * hosted window - so this only has to present the method honestly and tell the truth about when it
 * can be used. `canMakePayment` mirrors the PHP `is_available()` decision, so a cart the gateway
 * cannot honour is refused identically in both checkouts rather than offered and then failing.
 *
 * The label carries the brand mark itself: the block checkout ignores the classic gateway `icon`
 * property, so a method that does not draw its own logo here is the one plain-text line in a list
 * of logos.
 */
( function () {
	'use strict';

	var settings = window.wc.wcSettings.getSetting( 'p2flux_data', {} );
	var element = window.wp.element.createElement;
	var decode = window.wp.htmlEntities.decodeEntities;
	var __ = window.wp.i18n.__;

	var title = decode( settings.title || 'Pay with USDC' );

	function Label() {
		var parts = [];

		if ( settings.icon ) {
			parts.push(
				element( 'img', { key: 'icon', src: settings.icon, alt: '', width: 22, height: 22 } )
			);
		}
		parts.push( element( 'span', { key: 'title' }, title ) );

		if ( settings.testMode ) {
			parts.push(
				element(
					'span',
					{ key: 'badge', className: 'p2flux-method__badge' },
					__( 'Test mode', 'p2flux-for-woocommerce' )
				)
			);
		}

		return element( 'span', { className: 'p2flux-method' }, parts );
	}

	/**
	 * The network picker, for a store that takes both USDC on Base and USDT on Tron. The choice travels
	 * with the order as `p2flux_network` (the classic checkout posts the same field); the server checks
	 * it against the networks the store takes and falls back to Base, whose checkout can still offer USDT.
	 */
	function NetworkPicker( props ) {
		// A one-time purchase has no coin choice: the wallet in the P2Flux checkout decides.
		var choices = settings.coinChoice ? settings.networks || [] : [];
		var useState = window.wp.element.useState;
		var useEffect = window.wp.element.useEffect;
		var state = useState( choices.length ? choices[ 0 ].value : '' );
		var picked = state[ 0 ];
		var setPicked = state[ 1 ];
		var registration = props && props.eventRegistration ? props.eventRegistration : {};
		var onSetup = registration.onPaymentSetup || registration.onPaymentProcessing;
		var success = props && props.emitResponse ? props.emitResponse.responseTypes.SUCCESS : 'success';

		useEffect(
			function () {
				if ( ! onSetup || choices.length < 2 ) {
					return undefined;
				}
				return onSetup( function () {
					return { type: success, meta: { paymentMethodData: { p2flux_network: picked } } };
				} );
			},
			[ onSetup, picked ]
		);

		if ( choices.length < 2 ) {
			return null;
		}

		return element(
			'fieldset',
			{ className: 'p2flux-networks' },
			[ element( 'legend', { key: 'legend' }, __( 'Pay with', 'p2flux-for-woocommerce' ) ) ].concat(
				choices.map( function ( choice ) {
					return element(
						'label',
						{ key: choice.value, className: 'p2flux-networks__option' },
						element( 'input', {
							type: 'radio',
							name: 'p2flux_network',
							value: choice.value,
							checked: picked === choice.value,
							onChange: function () {
								setPicked( choice.value );
							},
						} ),
						' ' + choice.label
					);
				} )
			)
		);
	}

	function testNetworkNote() {
		var values = ( settings.networks || [] ).map( function ( choice ) {
			return choice.value;
		} );
		if ( values.indexOf( 'tron' ) === -1 ) {
			return __( 'Test mode: settles on Base Sepolia and moves no real money.', 'p2flux-for-woocommerce' );
		}
		return values.length === 1
			? __( 'Test mode: settles on Tron Nile and moves no real money.', 'p2flux-for-woocommerce' )
			: __( 'Test mode: settles on Base Sepolia or Tron Nile and moves no real money.', 'p2flux-for-woocommerce' );
	}

	function Description( props ) {
		var lines = [];
		var text = decode( settings.description || '' );

		if ( text ) {
			lines.push( element( 'p', { key: 'description', className: 'p2flux-method__note' }, text ) );
		}

		// The one thing a first-time buyer cannot guess, and the reason a "place order" click does
		// not finish the payment.
		lines.push(
			element(
				'p',
				{ key: 'flow', className: 'p2flux-method__note' },
				__(
					'After placing the order you will be asked to confirm the payment in your own wallet.',
					'p2flux-for-woocommerce'
				)
			)
		);

		if ( settings.testMode ) {
			lines.push(
				element(
					'p',
					{ key: 'test', className: 'p2flux-method__note' },
					element(
						'strong',
						null,
						testNetworkNote()
					)
				)
			);
		}

		lines.push( element( NetworkPicker, Object.assign( { key: 'networks' }, props ) ) );

		return element( 'div', null, lines );
	}

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'p2flux',
		label: element( Label, null ),
		ariaLabel: title,
		content: element( Description, null ),
		edit: element( Description, null ),
		canMakePayment: function ( args ) {
			if ( ! settings.available ) {
				return false;
			}

			// A cart carrying a subscription is only offered this method when the gateway can
			// actually honour THIS cart: USD, no trial, no sign-up fee, one subscription, and a
			// first payment equal to the renewals. That answer comes with the cart, because it is a
			// question about the cart - the data baked in when this script was registered cannot
			// know what the shopper added since.
			var requirements = ( args && args.paymentRequirements ) || [];
			if ( requirements.indexOf( 'subscriptions' ) === -1 ) {
				return true;
			}

			var extensions = ( args && args.cart && args.cart.extensions ) || {};
			if ( extensions.p2flux && typeof extensions.p2flux.recurring === 'boolean' ) {
				return extensions.p2flux.recurring;
			}

			return !! settings.recurring;
		},
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )();
