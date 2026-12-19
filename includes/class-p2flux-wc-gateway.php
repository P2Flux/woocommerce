<?php
/**
 * The WooCommerce side: settings, availability, checkout, and the renewal hook.
 *
 * This class is deliberately thin. It knows what WooCommerce wants and translates; the decisions
 * live in the classes it calls, where they can be tested without a store. What it does own is the
 * refusal to sell something this gateway cannot honour - a subscription with a free trial, a
 * sign-up fee, a currency it cannot convert - because every one of those is a checkout that would
 * succeed and a renewal that could never collect.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * P2Flux payment gateway.
 */
class P2Flux_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Wire it up.
	 */
	public function __construct() {
		$this->id                 = 'p2flux';
		/* The brand mark, so the method is recognisable in a list of payment options rather than being
		 * the one line of plain text among logos. WooCommerce prints it beside the title. */
		$this->icon               = plugins_url( 'assets/p2flux-mark.svg', P2FLUX_WC_FILE );
		$this->method_title       = __( 'P2Flux', 'p2flux-for-woocommerce' );
		$this->method_description = __( 'Accept USDC on Base directly to your own wallet. Non-custodial: payments go from the customer’s wallet to yours, and P2Flux never holds your money.', 'p2flux-for-woocommerce' );
		// The network picker, only for a store that takes both (payment_fields()).
		$this->has_fields         = false;

		/*
		 * `refunds` is deliberately absent. A P2Flux refund is a transfer from the merchant's OWN
		 * wallet, which no server-side call can make - so Woo's refund button would promise
		 * something this gateway cannot do. The order screen gets its own box instead.
		 *
		 * The four subscription flags are all load-bearing: WCS refuses the on-hold and active
		 * transitions its own renewal cycle needs unless suspension and reactivation are declared.
		 */
		$this->supports = array(
			'products',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			// The Store API requirement a native subscription cart declares; no other gateway has it.
			P2Flux_WC_Native_Product::REQUIREMENT,
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->buyer_text( 'title', 'Pay with USDC', __( 'Pay with crypto', 'p2flux-for-woocommerce' ) );
		$this->description = $this->buyer_text( 'description', 'Pay in USDC from your own wallet on Base. No account needed.', __( 'Pay from your own crypto wallet. No account needed.', 'p2flux-for-woocommerce' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
		add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'scheduled_subscription_payment' ), 10, 2 );
	}

	/**
	 * A buyer-facing setting. A store taking both coins names no coin before the wallet decides
	 * (P2F-DUAL-SUB-001 owner rule), so there the untouched Base default reads neutral; a merchant's
	 * own text and a single-network store's text are kept.
	 *
	 * @param string $key     Setting key.
	 * @param string $english The Base default in English (WooCommerce stores the default, translated, on the first save).
	 * @param string $neutral The text for a store taking both coins.
	 * @return string
	 */
	private function buyer_text( $key, $english, $neutral ) {
		$value = (string) $this->get_option( $key );
		if ( 2 !== count( P2Flux_WC_Networks::enabled( $this->settings ) ) ) {
			return $value;
		}

		// shortcut: a merchant who typed exactly the old default gets the neutral one too (indistinguishable from a stored default).
		return in_array( $value, array( $english, (string) $this->form_fields[ $key ]['default'] ), true ) ? $neutral : $value;
	}

	/**
	 * Settings.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'p2flux-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable P2Flux', 'p2flux-for-woocommerce' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'p2flux-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'What customers see at checkout.', 'p2flux-for-woocommerce' ),
				'default'     => __( 'Pay with USDC', 'p2flux-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'   => __( 'Description', 'p2flux-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay in USDC from your own wallet on Base. No account needed.', 'p2flux-for-woocommerce' ),
			),
			'environment' => array(
				'title'       => __( 'Environment', 'p2flux-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					P2Flux_WC_Client::TEST => __( 'Test — Base Sepolia, faucet money', 'p2flux-for-woocommerce' ),
					P2Flux_WC_Client::LIVE => __( 'Live — Base Mainnet, real USDC', 'p2flux-for-woocommerce' ),
				),
				'default'     => P2Flux_WC_Client::TEST,
				'description' => __( 'Orders and subscriptions keep the environment they were created in, so switching this never affects existing ones.', 'p2flux-for-woocommerce' ),
			),
			'recipient'   => array(
				'title'       => __( 'Payout wallet', 'p2flux-for-woocommerce' ),
				'type'        => 'text',
				'placeholder' => '0x…',
				'description' => __( 'Your own wallet address on Base. Payments arrive here directly. Changing it affects new payments and new subscriptions only: existing subscriptions keep paying the wallet the customer authorized, including when they re-authorize.', 'p2flux-for-woocommerce' ),
			),
			'networks'    => array(
				'title'       => __( 'Networks', 'p2flux-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					P2Flux_WC_Networks::BASE => __( 'USDC on Base only', 'p2flux-for-woocommerce' ),
					P2Flux_WC_Networks::TRON => __( 'USDT on Tron only', 'p2flux-for-woocommerce' ),
					P2Flux_WC_Networks::BOTH => __( 'Both — the customer chooses at checkout', 'p2flux-for-woocommerce' ),
				),
				'default'     => P2Flux_WC_Networks::BASE,
				'description' => __( 'Which coin and network customers pay with. Each one needs its own wallet below. Orders and subscriptions keep the network they were paid on, so changing this never affects existing ones. Same P2Flux fees on both. On Tron the customer pays the network fee in TRX.', 'p2flux-for-woocommerce' ),
			),
			'tron_recipient' => array(
				'title'       => __( 'Payout wallet on Tron', 'p2flux-for-woocommerce' ),
				'type'        => 'text',
				'placeholder' => 'T…',
				'description' => __( 'Your own Tron address (starts with T). USDT payments arrive here directly. Needed only when Tron is selected above; a Tron-only store needs no Base wallet.', 'p2flux-for-woocommerce' ),
			),
			'sponsored'   => array(
				'title'       => __( 'No-ETH checkout', 'p2flux-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Let customers pay the network fee in USDC, so they need no ETH', 'p2flux-for-woocommerce' ),
				'default'     => 'yes',
				'description' => __( 'Each payment made this way costs you an additional fixed 0.05 USDC on top of the 1% fee: that network fee comes out of the amount you receive. Customers can still choose to pay the network fee in ETH themselves. Subscriptions are not affected.', 'p2flux-for-woocommerce' ),
			),
			'private_payment' => array(
				'title'       => __( 'Private payments', 'p2flux-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Also offer "Pay privately with Hinkal" (live network only)', 'p2flux-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Customers with a Hinkal private balance can pay without their own wallet appearing on chain. You receive the same amount and pay the same 1% fee; the customer pays Hinkal\'s small fee on top. Such a payment cannot be refunded automatically: refund it from your own wallet to an address the customer gives you. Offered on one-time payments when the customer pays the network fee in ETH, not on subscriptions or the test network.', 'p2flux-for-woocommerce' ),
			),
			'rate_mode'   => array(
				'title'       => __( 'Exchange rate', 'p2flux-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					'auto'   => __( 'Fetch automatically (Coinbase)', 'p2flux-for-woocommerce' ),
					'manual' => __( 'Fixed rate I set below', 'p2flux-for-woocommerce' ),
				),
				'default'     => 'auto',
				'description' => __( 'Only used when your store currency is not USD. USD is always 1:1 with USDC.', 'p2flux-for-woocommerce' ),
			),
			'manual_rate' => array(
				'title'       => __( 'Store currency per 1 USDC', 'p2flux-for-woocommerce' ),
				'type'        => 'text',
				'placeholder' => '0.92',
				'description' => __( 'For a euro store where 1 USDC costs 0.92 EUR, enter 0.92.', 'p2flux-for-woocommerce' ),
			),
			'allowance'   => array(
				'title'       => __( 'USDC approval for subscriptions', 'p2flux-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					'unlimited' => __( 'Unlimited — one approval, the wallet is never asked again (default)', 'p2flux-for-woocommerce' ),
					'12'        => __( '12 billing periods, then the customer approves again', 'p2flux-for-woocommerce' ),
					'24'        => __( '24 billing periods, then the customer approves again', 'p2flux-for-woocommerce' ),
					'36'        => __( '36 billing periods, then the customer approves again', 'p2flux-for-woocommerce' ),
				),
				'default'     => 'unlimited',
				'description' => __( 'How much USDC spending the customer’s wallet approves for the P2Flux recurring contract at signup. The approval can only ever be used for the terms the customer signed; a bounded one limits what a fault in that contract could reach, at the cost of a wallet prompt when it runs out. Existing subscriptions keep the approval they were set up with.', 'p2flux-for-woocommerce' ),
			),
			'debug'       => array(
				'title'   => __( 'Debug log', 'p2flux-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Log P2Flux activity (WooCommerce → Status → Logs). Payment references are never written to the log.', 'p2flux-for-woocommerce' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * Is this gateway usable right now, for this cart?
	 *
	 * Availability is the honest place to refuse. Hiding the method at checkout costs a sale;
	 * accepting a subscription this gateway can never renew costs the merchant a customer and a
	 * support thread.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->get_option( 'enabled' ) ) {
			return false;
		}
		if ( ! P2Flux_WC_Money::supported_platform() || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return false;
		}
		// A network is offered only with a valid wallet for it; a Base-only store reads exactly what it did.
		if ( ! P2Flux_WC_Networks::enabled( $this->settings ) ) {
			return false;
		}
		if ( null === $this->rate() ) {
			return false;
		}

		if ( is_admin() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return true;
		}

		if ( self::cart_has_subscription() ) {
			return true === $this->subscription_cart_supported();
		}

		return true;
	}

	/**
	 * A Tron address must pass its checksum before it is saved: USDT sent to a mistyped address is gone.
	 * An empty field is fine (no Tron).
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_tron_recipient_field( $key, $value ) {
		$value = trim( (string) $value );
		if ( '' !== $value && ! P2Flux_WC_Networks::valid_tron_address( $value ) ) {
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				WC_Admin_Settings::add_error( __( 'The Tron payout wallet is not a valid Tron address (T…, 34 characters, with a correct checksum). It was not saved.', 'p2flux-for-woocommerce' ) );
			}

			return (string) $this->get_option( $key );
		}

		return $value;
	}

	/**
	 * The network a new payment for this order uses (P2Flux_WC_Networks::for_order()).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public function network_for( $order ) {
		return P2Flux_WC_Networks::for_order( $order, $this->settings );
	}

	/**
	 * What a one-time intent for this order is made of (P2Flux_WC_Networks::one_time_context()).
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $units       Amount in micro-units.
	 * @param string   $rate        Store currency per coin.
	 * @param string   $environment TEST | LIVE.
	 * @return array<string,mixed>|WP_Error
	 */
	public function one_time_context( $order, $units, $rate, $environment ) {
		return P2Flux_WC_Networks::one_time_context( $order, $this->settings, $units, $rate, $environment );
	}

	/**
	 * The store-currency-per-USDC rate, or null when there is none to use.
	 *
	 * @return string|null
	 */
	public function rate() {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';

		if ( 'USD' === $currency ) {
			return '1';
		}

		if ( 'manual' === $this->get_option( 'rate_mode' ) ) {
			$manual = trim( (string) $this->get_option( 'manual_rate' ) );

			return ( '' !== $manual && null !== P2Flux_WC_Money::to_scaled( $manual ) ) ? $manual : null;
		}

		return P2Flux_WC_Rates::fetch( $currency );
	}

	/**
	 * Can this gateway honour the subscription in the cart?
	 *
	 * @return true|string True, or a reason code.
	 */
	public function subscription_cart_supported() {
		// A native subscription cart has its own rules, and they are the whole answer.
		if ( class_exists( 'P2Flux_WC_Native_Product' ) && P2Flux_WC_Native_Product::cart_native_product() ) {
			return null === P2Flux_WC_Native_Product::cart_problem() ? true : 'native';
		}

		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';

		/*
		 * USD only, and this is a commercial limit rather than a technical one. A recurring
		 * authorization fixes ONE USDC amount for its whole life; a euro-priced subscription would
		 * drift away from its own price with the exchange rate, and neither the customer nor the
		 * merchant would have agreed to what it became.
		 */
		if ( 'USD' !== $currency ) {
			return 'currency';
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return true;
		}

		/*
		 * The cart's own contents, not `recurring_carts`.
		 *
		 * WooCommerce only fills `recurring_carts` once totals have been calculated, and this is asked
		 * in contexts where they have not been - the block checkout builds its payment method list
		 * early. Reading the items works everywhere and answers the same question.
		 */
		$subscriptions = 0;
		$one_offs      = 0;
		$recurring     = 0.0;

		foreach ( WC()->cart->get_cart() as $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			if ( ! $product ) {
				continue;
			}

			if ( ! class_exists( 'WC_Subscriptions_Product' ) || ! WC_Subscriptions_Product::is_subscription( $product ) ) {
				$one_offs++;
				continue;
			}

			$subscriptions++;
			$recurring += (float) ( isset( $item['line_total'] ) ? $item['line_total'] : 0 );
			$recurring += (float) ( isset( $item['line_tax'] ) ? $item['line_tax'] : 0 );

			// A free trial or a sign-up fee makes the first payment differ from the recurring one,
			// and the signed authorization has room for exactly one amount and one start.
			if ( WC_Subscriptions_Product::get_trial_length( $product ) > 0 ) {
				return 'trial';
			}
			if ( (float) WC_Subscriptions_Product::get_sign_up_fee( $product ) > 0 ) {
				return 'signup_fee';
			}
		}

		if ( $subscriptions < 1 ) {
			return true;
		}
		// One authorization covers one subscription.
		if ( $subscriptions > 1 ) {
			return 'multiple';
		}
		/*
		 * Anything else in the cart makes the first payment differ from the renewals - a one-off
		 * product alongside the subscription, most often. The authorization carries ONE amount, so
		 * this cannot be honoured, and the honest place to say so is here: offering the method and
		 * then refusing at the last click of checkout is the worst of both.
		 */
		if ( $one_offs > 0 ) {
			return 'initial_differs';
		}

		$units = P2Flux_WC_Money::to_units( wc_format_decimal( $recurring, 6 ), '1' );
		if ( null === $units || true !== P2Flux_WC_Money::check_bounds( $units, true ) ) {
			return 'amount';
		}

		return true;
	}

	/**
	 * Start a payment.
	 *
	 * Both flows end the same way: the customer goes to the order-pay page, and the popup opens from
	 * a button there. That is not indirection for its own sake - a popup has to open from a real
	 * click or the browser blocks it, and a fragment token must never travel through a redirect.
	 *
	 * @param int $order_id Order.
	 * @return array<string,string>
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		$rate = $this->rate();
		if ( null === $rate ) {
			wc_add_notice( __( 'The USDC exchange rate is unavailable, so this payment method cannot be used right now.', 'p2flux-for-woocommerce' ), 'error' );

			return array( 'result' => 'failure' );
		}

		$native = $this->native_product_in( $order );
		if ( $native && ! $order->get_meta( P2Flux_WC_Subscriptions::NATIVE_META ) ) {
			$created = $this->create_native_subscription( $order, $native );
			if ( is_wp_error( $created ) ) {
				wc_add_notice( $created->get_error_message(), 'error' );

				return array( 'result' => 'failure' );
			}
		}

		$prepared = $this->is_subscription_order( $order )
			? $this->prepare_subscription( $order, $rate )
			: $this->prepare_one_time( $order, $rate );

		if ( is_wp_error( $prepared ) ) {
			wc_add_notice( $prepared->get_error_message(), 'error' );

			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * Mint (or reuse) a one-time intent for this order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $rate  Store currency per USDC.
	 * @return array|WP_Error
	 */
	private function prepare_one_time( $order, $rate ) {
		$units = P2Flux_WC_Money::to_units( $order->get_total(), $rate );
		if ( null === $units ) {
			return new WP_Error( 'p2flux_amount', __( 'This order total cannot be converted to USDC.', 'p2flux-for-woocommerce' ) );
		}

		$bounds = P2Flux_WC_Money::check_bounds( $units, false );
		if ( true !== $bounds ) {
			return new WP_Error(
				'p2flux_bounds',
				'too_small' === $bounds
					? __( 'This order is below the minimum P2Flux can settle (0.01 USDC).', 'p2flux-for-woocommerce' )
					: __( 'This order is above the maximum P2Flux can settle (10,000 USDC).', 'p2flux-for-woocommerce' )
			);
		}

		$context = $this->one_time_context( $order, $units, $rate, P2Flux_WC_Client::current_environment() );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		return P2Flux_WC_Payments::ensure_intent( $order, $context );
	}

	/**
	 * The pay page's wallet window closed without a result and the customer starts again (Base item H: another
	 * wallet cannot use the setup the first one signed). Never for a paid or authorized order; a Tron setup is kept.
	 *
	 * @param WC_Order $order Parent order.
	 * @param bool     $fresh False within the endpoint's cooldown: the open setup is answered again, none is made.
	 * @return array|WP_Error ['mode' => 'subscribe', 'token' => ...] or ['mode' => 'collect'].
	 */
	public function fresh_setup( $order, $fresh = true ) {
		$subscription = P2Flux_WC_Subscriptions::for_order( $order, true );
		if ( ! $subscription ) {
			return P2Flux_WC_Jobs::base_retry( $order, null );
		}
		$rate = $this->rate();
		if ( null === $rate ) {
			return new WP_Error( 'p2flux_rate', __( 'The USDC exchange rate is unavailable, so this payment method cannot be used right now.', 'p2flux-for-woocommerce' ) );
		}
		// Under the subscription lock (Activation::store takes it too): two calls make one setup, and a hand-off
		// stored meanwhile is seen (collect), never replaced.
		$answer = P2Flux_WC_Lock::with(
			P2Flux_WC_Subscriptions::lock_key( $subscription ),
			function () use ( $order, $subscription, $rate, $fresh ) {
				if ( method_exists( $order, 'read_meta_data' ) ) {
					$order->read_meta_data( true );
				}
				$current = P2Flux_WC_Subscriptions::load( P2Flux_WC_Subscriptions::ref( $subscription ) );
				$may     = P2Flux_WC_Jobs::base_retry( $order, $current ? $current : $subscription );
				if ( is_wp_error( $may ) ) {
					return $may;
				}
				$setup = $this->prepare_subscription( $order, $rate, $fresh && 'fresh' === $may );
				if ( is_wp_error( $setup ) ) {
					return $setup;
				}

				return '' === (string) ( $setup['setup_token'] ?? '' ) ? array( 'mode' => 'collect' ) : array( 'mode' => 'subscribe', 'token' => (string) $setup['setup_token'] );
			}
		);

		return false === $answer ? new WP_Error( 'p2flux_busy', __( 'Please wait a few seconds and try again.', 'p2flux-for-woocommerce' ) ) : $answer;
	}

	/**
	 * Create the setup a customer will authorize, and remember it on the subscription.
	 *
	 * @param WC_Order $order Parent order.
	 * @param string   $rate  Store currency per USDC.
	 * @param bool     $fresh A Base setup is made anew, never the pending one re-offered (fresh_setup()).
	 * @return array|WP_Error
	 */
	private function prepare_subscription( $order, $rate, $fresh = false ) {
		if ( function_exists( 'wcs_get_subscriptions_for_order' ) && ! $order->get_meta( P2Flux_WC_Subscriptions::NATIVE_META ) ) {
			$subscriptions = wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) );
			if ( count( $subscriptions ) > 1 ) {
				return new WP_Error( 'p2flux_multiple', __( 'P2Flux can pay one subscription per order.', 'p2flux-for-woocommerce' ) );
			}
		}

		$subscription = P2Flux_WC_Subscriptions::for_order( $order, true );
		if ( ! $subscription ) {
			return new WP_Error( 'p2flux_multiple', __( 'P2Flux can pay one subscription per order.', 'p2flux-for-woocommerce' ) );
		}
		if ( P2Flux_WC_Subscriptions::is_native( $subscription ) && ! $subscription->has_status( P2Flux_WC_Native_Subscription::PENDING ) ) {
			return new WP_Error( 'p2flux_native_state', __( 'This subscription signup is no longer open. Please start a new order.', 'p2flux-for-woocommerce' ) );
		}
		$units        = P2Flux_WC_Money::to_units( $subscription->get_total(), $rate );
		$period       = self::billing_period( $subscription );

		if ( null === $units || true !== P2Flux_WC_Money::check_bounds( $units, true ) ) {
			return new WP_Error( 'p2flux_amount', __( 'This subscription amount is outside what P2Flux can collect.', 'p2flux-for-woocommerce' ) );
		}
		if ( null === $period ) {
			return new WP_Error( 'p2flux_period', __( 'This billing schedule is outside what P2Flux supports.', 'p2flux-for-woocommerce' ) );
		}
		if ( P2Flux_WC_Money::to_units( $order->get_total(), $rate ) !== $units ) {
			// A different first payment means a different amount than the one being authorized, and
			// the authorization has room for exactly one.
			return new WP_Error( 'p2flux_initial', __( 'P2Flux cannot take a first payment that differs from the recurring amount.', 'p2flux-for-woocommerce' ) );
		}

		// Already authorized: nothing to set up, the first charge just has not been collected yet.
		if ( P2Flux_WC_Auth_History::active( $subscription ) ) {
			return array( 'setup_token' => '' );
		}

		/* A native subscription was created a moment ago with its network; a WooCommerce Subscriptions one
		 * takes the order's. Either way the network is fixed from here: there is no cross-network subscription. */
		$network = P2Flux_WC_Subscriptions::is_native( $subscription ) && '' !== (string) $subscription->get_meta( P2Flux_WC_Networks::PAID_META )
			? (string) $subscription->get_meta( P2Flux_WC_Networks::PAID_META )
			: $this->network_for( $order );
		if ( '' === $network ) {
			return new WP_Error( 'p2flux_wallet', __( 'This store has no payout wallet set up for P2Flux.', 'p2flux-for-woocommerce' ) );
		}
		/* P2F-DUAL-SUB-001: a store taking both networks makes ONE Base setup that also takes USDT on Tron; the buyer's
		 * wallet in the P2Flux checkout decides, and the signup event says which network won (P2Flux_WC_Activation). */
		$dual_tron = P2Flux_WC_Networks::BASE === $network ? P2Flux_WC_Networks::dual_tron_recipient( $this->settings ) : '';

		/* A dual setup is never replaced by a fresh one while it is open (like Tron): once a network holds it, the
		 * other is refused, and a Tron signature has paid the first period - a second setup could charge twice. */
		$pending = P2Flux_WC_Auth_History::pending( $subscription );
		if ( $pending && P2Flux_WC_Auth_History::reusable( $pending ) && (int) $pending['units'] === $units && (int) $pending['period'] === $period
			&& P2Flux_WC_Networks::of_record( $pending ) === $network && (string) ( $pending['tron_recipient'] ?? '' ) === $dual_tron
			&& ! ( $fresh && P2Flux_WC_Networks::TRON !== $network && '' === $dual_tron ) ) {
			return $pending;
		}

		$environment = P2Flux_WC_Client::current_environment();
		$recipient = P2Flux_WC_Networks::recipient( $network, $this->settings );
		$client    = P2Flux_WC_Client::for_environment( $environment );
		$tron      = P2Flux_WC_Networks::TRON === $network;

		if ( $tron || '' !== $dual_tron ) {
			// A dual setup must suit the Tron side too, or there is none (never a silent Base-only one; the API refuses it too).
			$problem = self::tron_subscription_problem( $order, $units, $period, $environment, '' !== $dual_tron );
			if ( null !== $problem ) {
				return $problem;
			}
		}
		if ( $tron ) {
			// Tron takes no approval size and no contract version: the buyer approves the amount plus the network fee cap.
			$terms = array(
				'recipient' => $recipient,
				'amount'    => P2Flux_WC_Money::format( $units ),
				'period'    => $period,
			);
		} else {
			/* Base item H (API from Dec 2026): the first wallet that signs a setup takes it; another wallet gets
			 * SETUP_ALREADY_USED on the hosted page (never a second subscription). The request is unchanged; a customer
			 * who switches wallet gets a new setup from the pay page (fresh_setup(), P2Flux_WC_Jobs::base_retry()). */
			$terms = array(
				'recipient' => $recipient,
				'amount'    => P2Flux_WC_Money::format( $units ),
				'period'    => $period,
				'allowance' => P2Flux_WC_Money::allowance_term( (string) $this->get_option( 'allowance', 'unlimited' ) ),
			) + P2Flux_WC_Client::setup_version_term( $units );
			if ( '' !== $dual_tron ) {
				$terms['tron_recipient'] = $dual_tron;
			}
		}
		// The signup order's number; each renewal charge later carries its own (P2Flux_WC_Charger).
		$merchant_ref = P2Flux_WC_Client::merchant_ref( $order );
		if ( null !== $merchant_ref ) {
			$terms['merchant_ref'] = $merchant_ref;
		}

		// Never a new Tron setup while the earlier one of this order is already paid (it would charge twice).
		$may = $tron || '' !== $dual_tron ? P2Flux_WC_Jobs::may_replace_tron_setup( $order, $subscription ) : true;
		if ( is_wp_error( $may ) ) {
			return $may;
		}

		try {
			try {
				$setup = P2Flux_WC_Webhook::create_setup( $client, $terms, $order );
			} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
				/* An API with dual subscriptions switched off (DUAL_SUBSCRIPTIONS_OFF; an older one gives no reason): a plain
				 * USDC (Base) setup instead, as before (owner, P2F-DUAL-SUB-001). Any other refusal stays an error. */
				if ( '' === $dual_tron || 'INVALID_REQUEST' !== $e->status || ! in_array( $e->raw['reason'] ?? null, array( null, 'DUAL_SUBSCRIPTIONS_OFF' ), true ) ) {
					throw $e;
				}
				// Always logged (like an error): the store takes USDT, but this subscription runs on USDC only.
				P2Flux_WC_Logger::error( 'this P2Flux API has no subscriptions that take both coins: a USDC (Base) subscription setup instead', array( 'order' => $order->get_id() ) );
				unset( $terms['tron_recipient'] );
				$dual_tron = '';
				$setup     = P2Flux_WC_Webhook::create_setup( $client, $terms, $order );
			}
			// The Tron side's own token (the same one the checkout makes from this setup): what P2Flux_WC_Jobs asks about a Tron signup.
			$twin = '' !== $dual_tron ? $client->tronPost( '/v1/subscriptions/for-base', array( 'setup' => (string) $setup['setup_token'] ) ) : array();
			if ( '' !== $dual_tron && 0 !== strpos( (string) ( $twin['setup'] ?? '' ), 'p2tsetup' ) ) {
				throw new \RuntimeException( 'no Tron side for a dual setup' );
			}
		} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
			P2Flux_WC_Logger::error( 'could not create a subscription setup', array( 'order' => $order->get_id(), 'error' => $e->status ) );
			if ( 'TRON_SIDE_REFUSED' === ( $e->raw['reason'] ?? '' ) ) {
				return new WP_Error( 'p2flux_tron_side', __( 'This subscription cannot be offered with both wallets right now: it needs at least $1 per period and can renew at most once a day.', 'p2flux-for-woocommerce' ) );
			}

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		} catch ( \Exception $e ) {
			P2Flux_WC_Logger::error( 'could not create a subscription setup', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}

		$record = array(
			'purpose'      => 'initial',
			'allowance'    => $tron ? 'tron' : (string) $this->get_option( 'allowance', 'unlimited' ),
			'setup_token'  => (string) $setup['setup_token'],
			'salt'         => isset( $setup['salt'] ) ? (string) $setup['salt'] : '',
			// Signable (and its signature accepted) until the token expires; offered again only until reuse_until.
			'expires'      => isset( $setup['expires_at'] ) ? (int) $setup['expires_at'] : time() + DAY_IN_SECONDS,
			'reuse_until'  => P2Flux_WC_Webhook::reusable_until( $setup ),
			'units'        => $units,
			'period'       => $period,
			'recipient'    => $recipient,
			'environment'  => $environment,
			'order_id'     => $order->get_id(),
			'contract_version' => P2Flux_WC_Client::version_of( $setup ),
		);
		if ( $tron ) {
			$record = array_merge( $record, P2Flux_WC_Webhook::tron_setup_fields( $setup ) );
		}
		if ( '' !== $dual_tron ) {
			$record['tron_recipient']   = $dual_tron;
			$record['tron_setup_token'] = (string) ( $twin['setup'] ?? '' );
		}

		P2Flux_WC_Auth_History::set_pending( $subscription, $record );

		if ( $tron ) {
			$subscription->update_meta_data( P2Flux_WC_Networks::PAID_META, P2Flux_WC_Networks::TRON );
			$order->update_meta_data( P2Flux_WC_Networks::PAID_META, P2Flux_WC_Networks::TRON );
			// The customer pays period 0 when signing, so the order stays open while the setup can be signed (cancel_unpaid).
			$order->update_meta_data( '_p2flux_expires_at', (int) $record['expires'] );
		}
		if ( '' !== $dual_tron ) {
			// Its network is known only from the signup event; until then a Tron signup (paid when signing) is possible.
			$order->update_meta_data( P2Flux_WC_Networks::DUAL_META, '1' );
			$order->update_meta_data( '_p2flux_expires_at', (int) $record['expires'] );
		}
		$subscription->update_meta_data( '_p2flux_env', $environment );
		$subscription->update_meta_data( '_p2flux_recipient', $recipient );
		$subscription->update_meta_data( '_p2flux_units', $units );
		$subscription->update_meta_data( '_p2flux_period', $period );
		$subscription->update_meta_data( '_p2flux_rate', $rate );
		$subscription->save();

		$order->update_meta_data( '_p2flux_env', $environment );
		$order->update_meta_data( '_p2flux_recipient', $recipient );
		$order->update_meta_data( '_p2flux_units', $units );
		$order->update_meta_data( '_p2flux_rate', $rate );
		$order->update_meta_data( '_p2flux_contract_version', $record['contract_version'] );
		$order->save();

		return $record;
	}

	/**
	 * The order-pay screen: one button, which opens the hosted checkout.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		P2Flux_WC_Checkout_Page::render( $order, $this );
	}

	/**
	 * WooCommerce Subscriptions says a renewal is due.
	 *
	 * Everything that makes this safe is inside the charger: the lock, the re-read, the period
	 * claim. This hook's only job is to find the subscription and hand over.
	 *
	 * @param float    $amount        What WCS expects to collect.
	 * @param WC_Order $renewal_order Renewal order.
	 * @return void
	 */
	public function scheduled_subscription_payment( $amount, $renewal_order ) {
		$subscription = P2Flux_WC_Subscriptions::for_order( $renewal_order );
		if ( ! $subscription || P2Flux_WC_Subscriptions::is_native( $subscription ) ) {
			return;
		}

		$outcome = P2Flux_WC_Charger::collect( P2Flux_WC_Subscriptions::ref( $subscription ), $renewal_order->get_id() );

		if ( 'busy' === $outcome['status'] ) {
			P2Flux_WC_Jobs::schedule( 'recharge', $renewal_order->get_id(), 60 );
		}
	}

	/**
	 * Woo's own refund button is not offered, and this says why if something calls it anyway.
	 *
	 * @param int    $order_id Order.
	 * @param float  $amount   Amount.
	 * @param string $reason   Reason.
	 * @return WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return new WP_Error(
			'p2flux_refund',
			__( 'A P2Flux refund is sent from your own wallet. Use the P2Flux box on this order.', 'p2flux-for-woocommerce' )
		);
	}

	/**
	 * The contract period for a subscription's billing schedule.
	 *
	 * The filter exists for one purpose: a developer proving multi-period behaviour on Base Sepolia
	 * without waiting a day between renewals. It is honoured only in test mode, and the development
	 * fixture that uses it never ships - the release check fails the build if it does.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return int|null
	 */
	public static function billing_period( $subscription ) {
		$period = P2Flux_WC_Money::period_seconds( $subscription->get_billing_period(), $subscription->get_billing_interval() );

		if ( null === $period || P2Flux_WC_Client::TEST !== P2Flux_WC_Client::current_environment() ) {
			return $period;
		}

		/**
		 * Filter the contract period. Test environment only.
		 *
		 * @param int             $period       Seconds.
		 * @param WC_Subscription $subscription Subscription.
		 */
		$filtered = (int) apply_filters( 'p2flux_wc_period_seconds', $period, $subscription );

		return ( $filtered >= 60 && $filtered <= P2Flux_WC_Money::MAX_PERIOD ) ? $filtered : $period;
	}

	/**
	 * Does this order carry a subscription?
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function is_subscription_order( $order ) {
		// A renewal order paid by hand is an ordinary one-time payment; only the parent is a signup.
		return null !== P2Flux_WC_Subscriptions::for_order( $order, true );
	}

	/**
	 * Is there a subscription in the cart?
	 *
	 * @return bool
	 */
	public static function cart_has_subscription() {
		if ( class_exists( 'P2Flux_WC_Native_Product' ) && P2Flux_WC_Native_Product::cart_native_product() ) {
			return true;
		}

		return class_exists( 'WC_Subscriptions_Cart' ) && WC_Subscriptions_Cart::cart_contains_subscription();
	}

	/**
	 * The native subscription product on an order, if the order is such a purchase.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Product|null
	 */
	private function native_product_in( $order ) {
		if ( ! class_exists( 'P2Flux_WC_Native_Product' ) ) {
			return null;
		}
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && 'yes' === $product->get_meta( P2Flux_WC_Native_Product::RECURRING_META ) ) {
				return $product;
			}
		}

		return null;
	}

	/**
	 * The plugin's own subscription record for a native purchase, created pending at checkout.
	 *
	 * Every rule that makes the authorization honest is checked again here, on the ORDER rather than
	 * the cart, because this is the last moment before a setup exists: one line, quantity one, the
	 * product still eligible, an account to attach it to, the amount inside bounds, and P2Flux as the
	 * payment method - which is this gateway, but a plugin can call process_payment on anything.
	 *
	 * @param WC_Order   $order   Parent order.
	 * @param WC_Product $product The native product.
	 * @return P2Flux_WC_Native_Subscription|WP_Error
	 */
	private function create_native_subscription( $order, $product ) {
		if ( 'p2flux' !== $order->get_payment_method() ) {
			return new WP_Error( 'p2flux_native_gateway', __( 'This subscription can only be paid through P2Flux.', 'p2flux-for-woocommerce' ) );
		}
		if ( (int) $order->get_customer_id() < 1 ) {
			return new WP_Error( 'p2flux_native_account', __( 'A customer account is required for a subscription. Please log in or create an account.', 'p2flux-for-woocommerce' ) );
		}
		$problem = P2Flux_WC_Native_Product::product_problem( $product );
		if ( null !== $problem ) {
			return new WP_Error( 'p2flux_native_product', P2Flux_WC_Native_Product::describe_problem( $problem ) );
		}
		if ( 'USD' !== $order->get_currency() ) {
			return new WP_Error( 'p2flux_native_currency', __( 'P2Flux Native Subscriptions are sold in US dollars only.', 'p2flux-for-woocommerce' ) );
		}
		$items = $order->get_items();
		if ( 1 !== count( $items ) || 1 !== (int) reset( $items )->get_quantity() || $order->get_coupon_codes() || $order->get_fees() ) {
			return new WP_Error( 'p2flux_native_cart', __( 'A subscription is bought on its own, one at a time, without coupons or fees.', 'p2flux-for-woocommerce' ) );
		}

		$units = P2Flux_WC_Money::to_units( $order->get_total(), '1' );
		if ( null === $units || true !== P2Flux_WC_Money::check_bounds( $units, true )
			|| $units !== P2Flux_WC_Money::to_units( (string) $product->get_price(), '1' ) ) {
			return new WP_Error( 'p2flux_native_amount', __( 'This order total does not match the subscription price P2Flux can collect.', 'p2flux-for-woocommerce' ) );
		}

		$network = $this->network_for( $order );
		if ( '' === $network ) {
			return new WP_Error( 'p2flux_wallet', __( 'This store has no payout wallet set up for P2Flux.', 'p2flux-for-woocommerce' ) );
		}

		$subscription = P2Flux_WC_Native_Subscription::create(
			array(
				'user_id'         => $order->get_customer_id(),
				'product_id'      => $product->get_id(),
				'parent_order_id' => $order->get_id(),
				'currency'        => 'USD',
				'amount_units'    => $units,
				'amount_display'  => P2Flux_WC_Money::format( $units ),
				'product_name'    => $product->get_name(),
				'interval_type'   => P2Flux_WC_Native_Product::interval( $product ),
				'env'             => P2Flux_WC_Client::current_environment(),
				'recipient'       => P2Flux_WC_Networks::recipient( $network, $this->settings ),
			)
		);
		if ( ! $subscription ) {
			return new WP_Error( 'p2flux_native_store', __( 'The subscription could not be recorded. Please try again.', 'p2flux-for-woocommerce' ) );
		}
		if ( P2Flux_WC_Networks::TRON === $network ) {
			$subscription->update_meta_data( P2Flux_WC_Networks::PAID_META, P2Flux_WC_Networks::TRON );
			$subscription->save();
		}

		$order->update_meta_data( P2Flux_WC_Subscriptions::NATIVE_META, $subscription->get_id() );
		$order->update_meta_data( P2Flux_WC_Native_Scheduler::CYCLE_META, 0 );
		$order->save();
		/* translators: %1$d: native subscription id, %2$d: order id. */
		$subscription->add_order_note( sprintf( __( 'Native subscription #%1$d created for order #%2$d.', 'p2flux-for-woocommerce' ), $subscription->get_id(), $order->get_id() ) );

		return $subscription;
	}

	/**
	 * Why a Tron subscription cannot be set up for this order, or null.
	 *
	 * Tron hands the subscription to the store only through the webhook (its checkout window sends the
	 * page nothing), so a store P2Flux cannot reach cannot take one. The API's own limits are checked
	 * here too, so the customer reads a sentence instead of a refused setup.
	 *
	 * @param WC_Order $order       Parent order.
	 * @param int      $units       Amount per period.
	 * @param int      $period      Seconds.
	 * @param string   $environment TEST | LIVE.
	 * @param bool     $dual        A dual setup (both coins, P2F-DUAL-SUB-001): no "choose USDC" advice.
	 * @return WP_Error|null
	 */
	public static function tron_subscription_problem( $order, $units, $period, $environment, $dual = false ) {
		$extras = P2Flux_WC_Webhook::setup_extras( $order );
		if ( $dual && ( empty( $extras['notify_url'] ) || (int) $units < P2Flux_WC_Networks::TRON_MIN_UNITS || (int) $period < P2Flux_WC_Networks::tron_min_period( $environment ) ) ) {
			// One setup for both coins, so no coin to fall back to: the store sells this plan with P2Flux only when both work.
			return new WP_Error( 'p2flux_tron_side', empty( $extras['notify_url'] )
				? __( 'This subscription cannot be offered with both wallets right now: this store needs to be reachable over https.', 'p2flux-for-woocommerce' )
				: __( 'This subscription cannot be offered with both wallets right now: it needs at least $1 per period and can renew at most once a day.', 'p2flux-for-woocommerce' ) );
		}
		if ( empty( $extras['notify_url'] ) ) {
			return new WP_Error( 'p2flux_tron_webhook', __( 'USDT subscriptions need this store to be reachable over https. Please choose USDC on Base for this subscription.', 'p2flux-for-woocommerce' ) );
		}
		if ( (int) $units < P2Flux_WC_Networks::TRON_MIN_UNITS ) {
			return new WP_Error( 'p2flux_bounds', __( 'USDT subscriptions start at 1 USDT per period. Please choose USDC on Base for this subscription.', 'p2flux-for-woocommerce' ) );
		}
		if ( (int) $period < P2Flux_WC_Networks::tron_min_period( $environment ) ) {
			return new WP_Error( 'p2flux_period', __( 'USDT subscriptions renew at most once a day. Please choose USDC on Base for this subscription.', 'p2flux-for-woocommerce' ) );
		}

		return null;
	}

	/**
	 * A usable payout wallet: well-formed, and not the burn address.
	 *
	 * @param string $address Address.
	 * @return bool
	 */
	public static function valid_recipient( $address ) {
		$address = trim( (string) $address );

		if ( ! preg_match( '/^0x[0-9a-fA-F]{40}$/', $address ) ) {
			return false;
		}

		// Paying the zero address burns the money. It is a plausible typo and an unrecoverable one.
		return '0x0000000000000000000000000000000000000000' !== strtolower( $address );
	}
}
