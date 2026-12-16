<?php
/**
 * The endpoints the pay screen and the admin box call.
 *
 * Every one of them treats its input as a claim. A browser saying "I paid, here is a hash" is not
 * evidence; the server asks P2Flux, which reads the chain. A browser saying "here is the
 * subscription capability" is checked against the setup this order actually created before it is
 * stored. That is the whole trust model, and it lives here.
 *
 * Authorization is the order key, not a login: guests buy things, and an order key is unguessable
 * and specific to one order. Admin endpoints require the capability that manages orders.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * AJAX handlers.
 */
class P2Flux_WC_Ajax {

	/** Per-order transient that spaces out mode switches. Uninstall deletes it by this name. */
	const MODE_COOLDOWN   = 'p2flux_wc_mode_';
	const VERIFY_COOLDOWN = 'p2flux_wc_verify_';
	const SETUP_COOLDOWN  = 'p2flux_wc_setup_';

	/**
	 * Register them.
	 *
	 * @return void
	 */
	public static function init() {
		foreach ( array( 'verify', 'check', 'activate', 'mode', 'state', 'setup' ) as $endpoint ) {
			add_action( 'wc_ajax_p2flux_' . $endpoint, array( __CLASS__, $endpoint ) );
			add_action( 'wc_ajax_nopriv_p2flux_' . $endpoint, array( __CLASS__, $endpoint ) );
		}

		add_action( 'wp_ajax_p2flux_refund_prepare', array( __CLASS__, 'refund_prepare' ) );
		add_action( 'wp_ajax_p2flux_refund_wallet', array( __CLASS__, 'refund_wallet' ) );
		add_action( 'wp_ajax_p2flux_setup_check', array( __CLASS__, 'setup_check' ) );
		add_action( 'wp_ajax_p2flux_refund_verify', array( __CLASS__, 'refund_verify' ) );
		add_action( 'wp_ajax_p2flux_recover_charge', array( __CLASS__, 'recover_charge' ) );
		add_action( 'wp_ajax_p2flux_duplicate_wallet', array( __CLASS__, 'duplicate_wallet' ) );
		add_action( 'wp_ajax_p2flux_duplicate_prepare', array( __CLASS__, 'duplicate_prepare' ) );
		add_action( 'wp_ajax_p2flux_duplicate_verify', array( __CLASS__, 'duplicate_verify' ) );
		add_action( 'wp_ajax_p2flux_duplicate_record', array( __CLASS__, 'duplicate_record' ) );
		add_action( 'wp_ajax_p2flux_setup_redeliver', array( __CLASS__, 'setup_redeliver' ) );
	}

	/**
	 * The browser reports a transaction. The server decides whether it paid this order.
	 *
	 * @return void
	 */
	public static function verify() {
		$order = self::authorized_order();
		if ( ! $order ) {
			wp_send_json_error( array( 'code' => 'FORBIDDEN' ), 403 );
		}

		$hash = isset( $_POST['tx_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['tx_hash'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in authorized_order() before this runs.
		// A Tron transaction id comes without 0x; it is checked in the 0x form the order stores.
		if ( preg_match( '/^[0-9a-fA-F]{64}$/', $hash ) && P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( P2Flux_WC_Intents::active( $order ) ) ) {
			$hash = '0x' . $hash;
		}
		if ( ! preg_match( '/^0x[0-9a-fA-F]{64}$/', $hash ) ) {
			wp_send_json_error( array( 'code' => 'INVALID_TX' ), 400 );
		}

		// The receipt is a courier from the checkout: it lets the API answer without re-reading the
		// chain. A bad one costs nothing - verification falls back to the full check.
		$receipt = isset( $_POST['settlement_receipt'] ) ? sanitize_text_field( wp_unslash( $_POST['settlement_receipt'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in authorized_order() before this runs.
		/*
		 * Which intent the checkout was paying. The page says, because the order may hold more than
		 * one payable intent; but the page is only believed when the token is one of THIS order's own
		 * intents, and even then it only chooses which intent the API verifies - the API's verdict and
		 * the amount check still decide whether anything is paid.
		 */
		$posted = isset( $_POST['intent'] ) ? sanitize_text_field( wp_unslash( $_POST['intent'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in authorized_order() before this runs.
		$intent = P2Flux_WC_Intents::find( $order, $posted );
		if ( ! $intent ) {
			$intent = P2Flux_WC_Intents::active( $order );
		}
		if ( ! $intent ) {
			wp_send_json_error( array( 'code' => 'NO_INTENT' ), 400 );
		}

		// The transaction that already paid this order: nothing to ask. Any other transaction still goes to
		// the API, so a second payment is found and flagged for a refund.
		if ( $order->is_paid() && 0 === strcasecmp( $hash, (string) $order->get_meta( '_p2flux_tx_hash' ) ) ) {
			wp_send_json_success(
				array(
					'status'   => 'paid',
					'redirect' => $order->get_checkout_order_received_url(),
				)
			);
		}

		// One API verification per order every few seconds: the order key authorizes this call, and it
		// should not be a lever on the merchant's API quota. The page polls every 5 seconds, so a normal
		// payment never meets this; a faster caller is told "still confirming" and asks again later.
		$cooldown = self::VERIFY_COOLDOWN . $order->get_id();
		if ( get_transient( $cooldown ) ) {
			wp_send_json_success( array( 'status' => 'confirming' ) );
		}
		set_transient( $cooldown, 1, 3 );

		$result = P2Flux_WC_Payments::verify( $order, $intent['intent'], $hash, $receipt );

		wp_send_json_success( $result );
	}

	/**
	 * "I closed the window and I am not sure whether I paid."
	 *
	 * Never offers to pay again. Once a payment may exist, the only safe thing a page can do is ask
	 * whether it does - which is what this does, against every intent the order has that could still
	 * settle.
	 *
	 * @return void
	 */
	public static function check() {
		$order = self::authorized_order();
		if ( ! $order ) {
			wp_send_json_error( array( 'code' => 'FORBIDDEN' ), 403 );
		}

		if ( $order->is_paid() ) {
			wp_send_json_success(
				array(
					'status'   => 'paid',
					'redirect' => $order->get_checkout_order_received_url(),
				)
			);
		}

		$client = P2Flux_WC_Client::for_object( $order );

		// One recovery pass per order every few seconds, over the newest few intents: the order
		// key authorizes this call, and it should not be a lever on the merchant's API quota.
		$cooldown = 'p2flux_wc_check_' . $order->get_id();
		if ( get_transient( $cooldown ) ) {
			// Not "no payment yet": this order was checked seconds ago and the answer is not known here.
			wp_send_json_success( array( 'status' => 'wait' ) );
		}
		set_transient( $cooldown, 1, 10 );

		foreach ( array_slice( array_reverse( P2Flux_WC_Intents::recoverable( $order ) ), 0, 5 ) as $intent ) {
			try {
				$found = $client->recoverPayment( $intent['intent'] );
			} catch ( \Exception $e ) {
				continue;
			}
			P2Flux_WC_Payments::observe( $order, $intent['intent'], $found );

			// Part paid, window open: the buyer is asked for the rest, nothing is flagged yet.
			if ( P2Flux_WC_Payments::tron_short( $order, $found ) ) {
				wp_send_json_success( self::short_answer( $client, $order, $intent['intent'] ) );
			}
			// Paid, but not in a way the store can settle by itself: a person decides, the page stops waiting.
			if ( ( ! empty( $found['found'] ) && empty( $found['valid'] ) && P2Flux_WC_Payments::other_network( $order, $intent['intent'], $found ) )
				|| P2Flux_WC_Payments::tron_unsettled( $order, $found ) ) {
				wp_send_json_success( array( 'status' => 'review' ) );
			}
			if ( ! empty( $found['found'] ) && ! empty( $found['valid'] ) ) {
				P2Flux_WC_Payments::settle( $order, $intent['intent'], $found );

				$fresh = wc_get_order( $order->get_id() );
				if ( $fresh && $fresh->is_paid() ) {
					wp_send_json_success(
						array(
							'status'   => 'paid',
							'redirect' => $fresh->get_checkout_order_received_url(),
						)
					);
				}
			}

			// Found but not settled deep enough yet: the customer HAS paid. Never a "not found".
			if ( ! empty( $found['found'] ) ) {
				wp_send_json_success( array( 'status' => 'confirming' ) );
			}
		}

		wp_send_json_success( array( 'status' => 'not_found' ) );
	}

	/**
	 * What is still missing from a part-paid Tron order, and where it goes: the order's own USDT address.
	 *
	 * @param \P2FluxWC\Vendor\P2Flux\P2FluxClient $client Client.
	 * @param WC_Order                              $order  Order.
	 * @param string                                $intent The intent part-paid.
	 * @return array<string,string>
	 */
	private static function short_answer( $client, $order, $intent ) {
		$answer = array(
			'status' => 'underpaid',
			'to'     => (string) $order->get_meta( '_p2flux_recipient' ),
		);
		try {
			$state = $client->exchangePaymentStatus( $intent );
			if ( isset( $state['missing'] ) && is_string( $state['missing'] ) && 1 === preg_match( '/^\d+(\.\d+)?$/D', $state['missing'] ) ) {
				$answer['missing'] = $state['missing'];
			}
			// The address P2Flux watches wins, when it names one (it is the order's own).
			if ( isset( $state['to'] ) && P2Flux_WC_Networks::valid_tron_address( $state['to'] ) ) {
				$answer['to'] = (string) $state['to'];
			}
		} catch ( \Exception $e ) {
			unset( $e ); // Without the amount the page still asks for the rest.
		}

		return $answer;
	}

	/**
	 * The customer chose the other way of paying the network fee: in ETH, or in USDC.
	 *
	 * Spaced out per order, because each switch asks P2Flux whether the current intent was paid and
	 * may mint a new one - the order key authorizes this call, and it should not be a lever on the
	 * merchant's API quota.
	 *
	 * @return void
	 */
	public static function mode() {
		$order = self::authorized_order();
		if ( ! $order ) {
			wp_send_json_error( array( 'code' => 'FORBIDDEN' ), 403 );
		}

		$mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in authorized_order() before this runs.
		if ( ! in_array( $mode, array( P2Flux_WC_Sponsorship::NATIVE, P2Flux_WC_Sponsorship::SPONSORED ), true ) ) {
			wp_send_json_error( array( 'code' => 'INVALID_MODE' ), 400 );
		}

		$cooldown = self::MODE_COOLDOWN . $order->get_id();
		if ( get_transient( $cooldown ) ) {
			wp_send_json_error(
				array(
					'code'    => 'COOLDOWN',
					'message' => __( 'Please wait a few seconds and try again.', 'p2flux-for-woocommerce' ),
				),
				429
			);
		}
		set_transient( $cooldown, 1, 10 );

		$result = P2Flux_WC_Payments::switch_mode( $order, $mode );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Store a new subscription authorization and collect its first payment.
	 *
	 * Idempotent on purpose: the page calls it with the capability once and then polls it with
	 * nothing, and both land here. Whatever has already happened, calling again either finishes the
	 * job or reports where it got to.
	 *
	 * @return void
	 */
	public static function activate() {
		$order = self::authorized_order();
		if ( ! $order ) {
			wp_send_json_error( array( 'code' => 'FORBIDDEN' ), 403 );
		}

		$subscription = P2Flux_WC_Subscriptions::for_order( $order, true );
		if ( ! $subscription ) {
			wp_send_json_error( array( 'code' => 'NOT_A_SUBSCRIPTION' ), 400 );
		}

		$capability = isset( $_POST['subscription'] ) ? sanitize_text_field( wp_unslash( $_POST['subscription'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in authorized_order() before this runs.

		if ( '' !== $capability && ! P2Flux_WC_Auth_History::active( $subscription ) ) {
			$stored = P2Flux_WC_Activation::store( $subscription, $order, $capability );
			unset( $capability );

			if ( is_wp_error( $stored ) && 'BUSY' === $stored->get_error_code() ) {
				// Being stored by another request right now: the page asks again.
				wp_send_json_success( array( 'status' => 'pending', 'code' => 'BUSY' ) );
			}
			if ( is_wp_error( $stored ) ) {
				// The checkout window is still open and waiting. It composes the customer-facing
				// sentence itself from this bare code - a merchant page names a failure, it never
				// writes on that screen.
				wp_send_json_success(
					array(
						'status' => 'failed',
						'code'   => $stored->get_error_code(),
					)
				);
			}
		}

		$outcome = P2Flux_WC_Charger::collect( P2Flux_WC_Subscriptions::ref( $subscription ), $order->get_id() );

		wp_send_json_success( P2Flux_WC_Activation::to_page_result( $outcome, $order ) );
	}

	/**
	 * Has this order's subscription been authorized yet? Asked by the pay page while the wallet window is
	 * open: a customer who finished on their phone never makes that window speak, and the store hears of
	 * it from P2Flux's webhook instead. Read-only; `activate` does the work once this says yes.
	 *
	 * @return void
	 */
	public static function state() {
		$order = self::authorized_order();
		if ( ! $order ) {
			wp_send_json_error( array( 'code' => 'FORBIDDEN' ), 403 );
		}

		$subscription = P2Flux_WC_Subscriptions::for_order( $order, true );

		wp_send_json_success(
			array(
				'authorized' => $subscription && (bool) P2Flux_WC_Auth_History::active( $subscription ),
				'paid'       => $order->is_paid(),
			)
		);
	}

	/**
	 * The pay page's wallet window closed without a result and the customer opens it again: a fresh Base setup
	 * (another wallet cannot use the one the first wallet signed), or "collect" when the order is authorized already.
	 * Never a new setup for a paid order.
	 *
	 * @return void
	 */
	public static function setup() {
		$order = self::authorized_order();
		if ( ! $order ) {
			wp_send_json_error( array( 'code' => 'FORBIDDEN' ), 403 );
		}
		// One new setup per order every 10 seconds, so the order key is no lever on the merchant's API quota (as
		// verify, check and mode). Within it the open setup is answered again; a wallet switch takes longer anyway.
		$cooldown = self::SETUP_COOLDOWN . $order->get_id();
		$fresh    = ! get_transient( $cooldown );
		set_transient( $cooldown, 1, 10 );
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$answer   = empty( $gateways['p2flux'] ) ? new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Please try again in a moment.', 'p2flux-for-woocommerce' ) )
			: $gateways['p2flux']->fresh_setup( $order, $fresh );
		if ( is_wp_error( $answer ) ) {
			wp_send_json_error( array( 'code' => $answer->get_error_code(), 'message' => $answer->get_error_message() ), 400 );
		}

		wp_send_json_success( $answer );
	}

	/**
	 * Admin: reserve this order's one refund and get the checkout link for it.
	 *
	 * @return void
	 */
	public static function refund_prepare() {
		$order = self::admin_order();
		// A Tron refund: the merchant's wallet signature from TronLink (wallet_request()'s message). Used once, never kept.
		$proof = array();
		foreach ( array( 'wallet', 'signature', 'issued_at' ) as $field ) {
			if ( isset( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in admin_order() before this runs.
				$proof[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
			}
		}

		$prepared = P2Flux_WC_Refunds::prepare( $order, $proof );
		if ( is_wp_error( $prepared ) ) {
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ), 400 );
		}

		wp_send_json_success( $prepared );
	}

	/**
	 * Admin: a Tron subscription signup P2Flux never reported. Settles the first period when the authorization
	 * has arrived since; otherwise says so. Nothing is charged: Tron's period 0 is paid when signing.
	 *
	 * @return void
	 */
	public static function setup_check() {
		$order = self::admin_order();

		wp_send_json_success( array( 'message' => P2Flux_WC_Jobs::check_tron_signup( $order ) ) );
	}

	/**
	 * Admin: what the store's Tron wallet signs (in TronLink, in the merchant's browser) to refund a USDT payment.
	 *
	 * @return void
	 */
	public static function refund_wallet() {
		$order = self::admin_order();

		$request = P2Flux_WC_Refunds::wallet_request( $order );
		if ( is_wp_error( $request ) ) {
			wp_send_json_error( array( 'message' => $request->get_error_message() ), 400 );
		}

		wp_send_json_success( $request );
	}

	/**
	 * Admin: the merchant's wallet sent a refund; confirm it on chain and record it.
	 *
	 * @return void
	 */
	public static function refund_verify() {
		$order = self::admin_order();
		$hash  = isset( $_POST['refund_tx_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['refund_tx_hash'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in admin_order() before this runs.

		// A Tron refund's transaction id has no 0x (the Tron refund page reports it bare).
		$pattern = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_order( $order ) ? '/^(0x)?[0-9a-fA-F]{64}$/' : '/^0x[0-9a-fA-F]{64}$/';
		if ( '' !== $hash && ! preg_match( $pattern, $hash ) ) {
			wp_send_json_error( array( 'message' => __( 'That is not a transaction hash.', 'p2flux-for-woocommerce' ) ), 400 );
		}

		// Typed in by the merchant (Tron "Verify refund"): a question, never written before P2Flux confirms it.
		$pasted = ! empty( $_POST['pasted'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in admin_order() before this runs.
		$result = P2Flux_WC_Refunds::verify( $order, $hash, $pasted );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Admin: what the store's Tron wallet signs (TronLink) to refund a duplicate USDT payment, or to ask P2Flux to
	 * send a Tron signup's details again. Moves nothing.
	 *
	 * @return void
	 */
	public static function duplicate_wallet() {
		$order   = self::admin_order();
		$request = P2Flux_WC_Refunds::wallet_message( $order, P2Flux_WC_Refunds::tron_wallet( $order ) );
		if ( is_wp_error( $request ) ) {
			wp_send_json_error( array( 'message' => $request->get_error_message() ), 400 );
		}

		wp_send_json_success( $request );
	}

	/**
	 * Admin: reserve one duplicate payment's refund (by its refund reference) and get the refund page.
	 *
	 * @return void
	 */
	public static function duplicate_prepare() {
		$order    = self::admin_order();
		$prepared = P2Flux_WC_Duplicates::prepare( $order, self::posted( 'ref' ), self::proof() );
		if ( is_wp_error( $prepared ) ) {
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ), 400 );
		}

		wp_send_json_success( $prepared );
	}

	/**
	 * Admin: a duplicate's refund was sent; confirm it with P2Flux and record it on the duplicate.
	 *
	 * @return void
	 */
	public static function duplicate_verify() {
		$order = self::admin_order();
		$hash  = self::posted( 'refund_tx_hash' );
		if ( '' !== $hash && ! preg_match( '/^(0x)?[0-9a-fA-F]{64}$/D', $hash ) ) {
			wp_send_json_error( array( 'message' => __( 'That is not a transaction hash.', 'p2flux-for-woocommerce' ) ), 400 );
		}
		$result = P2Flux_WC_Duplicates::verify( $order, self::posted( 'ref' ), $hash );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Admin: record a refund sent by hand for a duplicate P2Flux cannot refund (a duplicate subscription).
	 *
	 * @return void
	 */
	public static function duplicate_record() {
		$order  = self::admin_order();
		$result = P2Flux_WC_Duplicates::record_manual( $order, self::posted( 'ref' ), self::posted( 'refund_tx_hash' ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Admin: ask P2Flux to send a paid Tron signup's `subscription.created` again (the store's Tron wallet signs).
	 *
	 * @return void
	 */
	public static function setup_redeliver() {
		$order  = self::admin_order();
		$answer = P2Flux_WC_Jobs::redeliver_tron_signup( $order, self::proof() );
		if ( is_wp_error( $answer ) ) {
			wp_send_json_error( array( 'message' => $answer->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'message' => $answer ) );
	}

	/**
	 * One posted text field.
	 *
	 * @param string $field Name.
	 * @return string
	 */
	private static function posted( $field ) {
		return isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- admin_order() checked the nonce before any caller reads a field.
	}

	/**
	 * The Tron wallet signature an admin request carries (TronLink), used once and never kept.
	 *
	 * @return array<string,string>
	 */
	private static function proof() {
		$proof = array();
		foreach ( array( 'wallet', 'signature', 'issued_at' ) as $field ) {
			if ( '' !== self::posted( $field ) ) {
				$proof[ $field ] = self::posted( $field );
			}
		}

		return $proof;
	}

	/**
	 * Admin: find the settlement behind a period the contract says was collected.
	 *
	 * @return void
	 */
	public static function recover_charge() {
		$order = self::admin_order();

		P2Flux_WC_Jobs::reconcile( $order->get_id() );

		$fresh = wc_get_order( $order->get_id() );
		$hash  = $fresh ? (string) $fresh->get_meta( '_p2flux_tx_hash' ) : '';

		wp_send_json_success(
			array(
				'tx_hash' => $hash,
				'paid'    => $fresh ? $fresh->is_paid() : false,
			)
		);
	}

	/**
	 * The order this request is allowed to act on, or null.
	 *
	 * @return WC_Order|null
	 */
	private static function authorized_order() {
		check_ajax_referer( 'p2flux_wc', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$key      = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
		$order    = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * The order an admin request is allowed to act on, or die trying.
	 *
	 * @return WC_Order
	 */
	private static function admin_order() {
		check_ajax_referer( 'p2flux_wc_admin', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'p2flux-for-woocommerce' ) ), 403 );
		}

		return $order;
	}
}
