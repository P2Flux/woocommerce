<?php
/**
 * One-time payments: minting an intent, and deciding what a settlement means.
 *
 * The rule the whole file turns on: the browser's message is a claim, and the server's verification
 * is what pays an order. A page can say anything; `/v1/payments/verify` reads the chain and answers
 * about the exact intent this order was given.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * One-time payment flow.
 */
class P2Flux_WC_Payments {

	/**
	 * Ensure the order has an intent the customer can pay, minting one if needed.
	 *
	 * An existing intent is reused whenever it still describes this order: same amount, same
	 * recipient, same environment, same way of paying the network fee, and long enough left to be
	 * worth opening. Reuse matters - a fresh intent for every page load would leave a trail of live
	 * payment instructions for one order.
	 *
	 * The way the network fee is paid is sealed into the intent, so it is decided here. It is sticky:
	 * an order that already has an intent keeps that intent's mode, so a reload never undoes the
	 * customer's choice. Only a new order gets the default - USDC when the merchant enabled it, P2Flux
	 * supports it and the amount can carry the fixed fee - and a sponsored order drops to native once
	 * sponsorship is no longer allowed.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $context units, recipient, environment, rate; optionally mode, when the
	 *                          customer chose one (P2Flux_WC_Payments::switch_mode()).
	 * @return array<string,mixed>|WP_Error
	 */
	public static function ensure_intent( $order, array $context ) {
		if ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $context ) ) {
			// A Tron payment has one way to pay the network fee (TRX, or the energy P2Flux lends), and no Hinkal.
			$context['mode']    = P2Flux_WC_Sponsorship::NATIVE;
			$context['private'] = false;
		}
		if ( ! isset( $context['mode'] ) ) {
			$active          = P2Flux_WC_Intents::active( $order );
			$context['mode'] = $active ? P2Flux_WC_Intents::mode( $active ) : P2Flux_WC_Sponsorship::SPONSORED;
		}
		if ( P2Flux_WC_Sponsorship::SPONSORED === $context['mode'] && ! P2Flux_WC_Sponsorship::allowed( $context['environment'], $context['units'] ) ) {
			$context['mode'] = P2Flux_WC_Sponsorship::NATIVE;
		}
		// Whether a native intent for this order offers "Pay privately with Hinkal": decided once per call.
		if ( ! isset( $context['private'] ) ) {
			$context['private'] = self::offers_private( $order, $context );
		}

		$active = P2Flux_WC_Intents::active( $order );
		if ( $active && self::describes( $active, $context ) ) {
			return $active;
		}

		/*
		 * Minting is a read-modify-write on the order's intent ledger. Two requests racing here - a
		 * double click, the pay page and a retry - could each append an intent and one write would
		 * drop the other's record: a payable instruction the order no longer knows about. So one
		 * request mints at a time, and it re-reads the ledger first in case the other just did.
		 */
		$minted = P2Flux_WC_Lock::with(
			'intent-' . $order->get_id(),
			static function () use ( $order, $context ) {
				if ( method_exists( $order, 'read_meta_data' ) ) {
					$order->read_meta_data( true );
				}
				$reusable = self::reusable( $order, $context );

				return $reusable ? $reusable : self::mint( $order, $context );
			}
		);

		if ( false === $minted ) {
			return new WP_Error( 'p2flux_intent_cooldown', __( 'A payment attempt for this order was just created. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}

		return $minted;
	}

	/**
	 * The newest intent this order already has that still describes it, made active again if the
	 * customer had moved away from it. Callers hold the order's intent lock.
	 *
	 * Switching the way of paying back and forth therefore costs at most one intent of each kind,
	 * however often the customer toggles.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $context units, recipient, environment, mode.
	 * @return array<string,mixed>|null
	 */
	private static function reusable( $order, array $context ) {
		foreach ( array_reverse( P2Flux_WC_Intents::all( $order ) ) as $item ) {
			if ( ! in_array( $item['status'], array( P2Flux_WC_Intents::ACTIVE, P2Flux_WC_Intents::REPLACED ), true ) || ! self::describes( $item, $context ) ) {
				continue;
			}
			if ( P2Flux_WC_Intents::ACTIVE !== $item['status'] ) {
				P2Flux_WC_Intents::revive( $order, $item['intent'] );
				$order->update_meta_data( '_p2flux_expires_at', (int) $item['expires'] );
				$order->save();
				$item['status'] = P2Flux_WC_Intents::ACTIVE;
			}

			return $item;
		}

		return null;
	}

	/**
	 * Does this intent still describe the order, and is it worth opening?
	 *
	 * @param array<string,mixed> $item    Ledger record.
	 * @param array               $context units, recipient, environment, mode.
	 * @return bool
	 */
	private static function describes( array $item, array $context ) {
		// Network and second wallet as well: absent on both sides for a Base-only store, as in 1.4.0.
		return (int) $item['units'] === (int) $context['units']
			&& P2Flux_WC_Networks::same_address( $item['recipient'], $context['recipient'] )
			&& P2Flux_WC_Networks::of_record( $item ) === P2Flux_WC_Networks::of_record( $context )
			&& (string) ( $item['tron_recipient'] ?? '' ) === (string) ( $context['tron_recipient'] ?? '' )
			&& $item['environment'] === $context['environment']
			&& P2Flux_WC_Intents::mode( $item ) === $context['mode']
			&& ! empty( $item['private'] ) === self::private_for( $context, $context['mode'] )
			&& (int) $item['expires'] > time() + MINUTE_IN_SECONDS;
	}

	/**
	 * Create a new intent and record it. Callers hold the order's intent lock.
	 *
	 * A sponsored create that P2Flux refuses because it cannot sponsor this payment - the network fee
	 * service is paused, the amount is under its floor - is retried once as native, and sponsorship
	 * is treated as unavailable for a few minutes. Nothing else is retried: a second slow call after a
	 * timeout would outlast the request, and a rate limit is not answered by asking again.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $context units, recipient, environment, rate, mode.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function mint( $order, array $context ) {
		$mode = $context['mode'];
		$may  = P2Flux_WC_Intents::may_mint( $order, $mode );
		if ( true !== $may ) {
			return new WP_Error(
				'p2flux_intent_' . $may,
				'ceiling' === $may
					? __( 'This order has too many unresolved P2Flux payment attempts. Please contact the store.', 'p2flux-for-woocommerce' )
					: __( 'A payment attempt for this order was just created. Please try again in a moment.', 'p2flux-for-woocommerce' )
			);
		}

		$client = P2Flux_WC_Client::for_environment( $context['environment'] );
		$terms  = array(
			'recipient' => $context['recipient'],
			'amount'    => P2Flux_WC_Money::format( (int) $context['units'] ),
		);
		// The order number, so the merchant's books can match the payment (dropped by the transport
		// for an API that does not know the field yet).
		$merchant_ref = P2Flux_WC_Client::merchant_ref( $order );
		if ( null !== $merchant_ref ) {
			$terms['merchant_ref'] = $merchant_ref;
		}
		$tron = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $context );
		if ( ! empty( $context['tron_recipient'] ) ) {
			// One Base order the customer may pay on either network; it is paid once (the API decides which counts).
			$terms['tron_recipient'] = $context['tron_recipient'];
		}

		// A dual order also asks to hear of a second payment (payment.duplicate); a Base-only order asks nothing new.
		$notify = ! empty( $context['tron_recipient'] ) ? self::duplicate_notice( $order ) : array();

		try {
			try {
				// The mode field only when sponsored (native is the API's default). Tron takes none of them.
				$created = self::create( $client, $terms + ( $tron ? array() : self::mode_terms( $context, $mode ) ), $notify, $order );
			} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
				if ( P2Flux_WC_Sponsorship::SPONSORED !== $mode
					|| ( 0 !== strpos( $e->status, 'PAYMENT_TOKEN_GAS' ) && 'AMOUNT_OUT_OF_BOUNDS' !== $e->status ) ) {
					throw $e;
				}
				P2Flux_WC_Logger::log( 'sponsored intent refused, minting a native one', array( 'order' => $order->get_id(), 'error' => $e->status ) );
				P2Flux_WC_Sponsorship::mark_unavailable( $context['environment'] );
				$mode    = P2Flux_WC_Sponsorship::NATIVE;
				$created = self::create( $client, $terms + self::mode_terms( $context, $mode ), $notify, $order );
			}
		} catch ( \Exception $e ) {
			P2Flux_WC_Logger::error( 'could not create a payment intent', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );

			// Sanctions screening: retrying will not help, and the shopper is not told why.
			if ( $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException && 'RECIPIENT_SANCTIONED' === $e->status ) {
				P2Flux_WC_Logger::error( 'the receiving wallet in the P2Flux settings is on the OFAC sanctions list - P2Flux refuses payments to it', array( 'order' => $order->get_id() ) );

				return new WP_Error( 'p2flux_refused', __( 'This payment cannot be processed. No transaction was submitted.', 'p2flux-for-woocommerce' ) );
			}

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}

		$intent = array(
			'intent'      => (string) $created['intent'],
			'reference'   => isset( $created['reference'] ) ? (string) $created['reference'] : '',
			'units'       => (int) $context['units'],
			'recipient'   => P2Flux_WC_Networks::normalize( $context['recipient'] ),
			'environment' => $context['environment'],
			'expires'     => isset( $created['expires_at'] ) ? (int) $created['expires_at'] : time() + HOUR_IN_SECONDS,
			'mode'        => $mode,
			'private'     => self::private_for( $context, $mode ),
			// What P2Flux made it on: a fallback to v1 (a deployment without v2) is recorded as v1.
			'contract_version' => P2Flux_WC_Client::version_of( $created ),
		);
		// Only written when there is something to say: a Base-only store's records stay as they were.
		if ( $tron ) {
			$intent['network'] = P2Flux_WC_Networks::TRON;
		}
		if ( ! empty( $context['tron_recipient'] ) ) {
			$intent['tron_recipient'] = (string) $context['tron_recipient'];
		}
		if ( ! empty( $created['notify_duplicates'] ) ) {
			// P2Flux watches it: its `payment.duplicate` event names this intent (P2Flux_WC_Webhook).
			$intent['notify_duplicates'] = true;
		}

		P2Flux_WC_Intents::add( $order, $intent );

		$order->update_meta_data( '_p2flux_env', $context['environment'] );
		$order->update_meta_data( '_p2flux_recipient', P2Flux_WC_Networks::normalize( $context['recipient'] ) );
		$order->update_meta_data( '_p2flux_units', (int) $context['units'] );
		$order->update_meta_data( '_p2flux_rate', (string) $context['rate'] );
		$order->update_meta_data( '_p2flux_expires_at', (int) $intent['expires'] );
		$order->save();

		P2Flux_WC_Jobs::schedule_recovery( $order->get_id() );

		return $intent;
	}

	/**
	 * What a dual order adds to its payment so P2Flux reports a second payment at once (`payment.duplicate`, opt-in):
	 * the store's webhook address for this order. Nothing for a store P2Flux cannot reach.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>
	 */
	private static function duplicate_notice( $order ) {
		$extras = P2Flux_WC_Webhook::setup_extras( $order );

		return empty( $extras['notify_url'] ) ? array() : array(
			'notify_url'        => $extras['notify_url'],
			'notify_duplicates' => true,
		);
	}

	/**
	 * createPayment, with the duplicate notice when there is one. An API that refuses it (no webhooks, an older
	 * deployment) still gets the payment, without it: the duplicate is then found when the order is checked again.
	 *
	 * @param \P2FluxWC\Vendor\P2Flux\P2FluxClient $client Client.
	 * @param array                                 $terms  Payment terms.
	 * @param array                                 $notify duplicate_notice().
	 * @param WC_Order                              $order  Order.
	 * @return array
	 * @throws \Exception As createPayment.
	 */
	private static function create( $client, array $terms, array $notify, $order ) {
		if ( ! $notify ) {
			return $client->createPayment( $terms );
		}
		try {
			return $client->createPayment( $terms + $notify );
		} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
			if ( 'INVALID_REQUEST' !== $e->action || 0 === strpos( $e->status, 'PAYMENT_TOKEN_GAS' ) || 'AMOUNT_OUT_OF_BOUNDS' === $e->status || 'RECIPIENT_SANCTIONED' === $e->status ) {
				throw $e;
			}
			P2Flux_WC_Logger::log( 'payment created without the duplicate webhook', array( 'order' => $order->get_id(), 'error' => $e->status ) );

			return $client->createPayment( $terms );
		}
	}

	/**
	 * What every verify or recover answer may carry besides the verdict, applied the same way wherever it is read:
	 * the order's duplicate payments (recorded apart, never applied), and a Tron payment window P2Flux extended
	 * (a part payment; backend item G). An answer without these keys - any Base-only order's - changes nothing.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $intent The intent asked about.
	 * @param array    $answer The API's answer.
	 * @return void
	 */
	public static function observe( $order, $intent, array $answer ) {
		P2Flux_WC_Duplicates::record( $order, $intent, $answer );
		if ( in_array( $answer['window'] ?? '', array( 'open', 'closed' ), true ) && is_int( $answer['expires_at'] ?? null )
			&& $answer['expires_at'] > (int) $order->get_meta( '_p2flux_expires_at' ) ) {
			// The real window, never an invented one: 'not_started' carries none. Auto-cancel and "send the rest" follow it.
			$order->update_meta_data( '_p2flux_expires_at', $answer['expires_at'] );
			$order->save();
		}
	}

	/**
	 * The customer chose the other way of paying the network fee.
	 *
	 * The intent they had may already be paid - they signed, then clicked the link - so that is asked
	 * first, and a payment found ends it: nothing new is minted. Otherwise the order gets an intent of
	 * the chosen mode, reusing one it already has.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $mode  P2Flux_WC_Sponsorship::NATIVE | SPONSORED.
	 * @return array<string,mixed>|WP_Error status paid|confirming (with redirect), or switched with
	 *                                      token and mode.
	 */
	public static function switch_mode( $order, $mode ) {
		if ( ! in_array( $mode, array( P2Flux_WC_Sponsorship::NATIVE, P2Flux_WC_Sponsorship::SPONSORED ), true )
			|| 'p2flux' !== $order->get_payment_method()
			|| P2Flux_WC_Subscriptions::for_order( $order, true ) ) {
			return new WP_Error( 'p2flux_mode', __( 'This order cannot change how it is paid.', 'p2flux-for-woocommerce' ) );
		}
		if ( $order->is_paid() ) {
			return array(
				'status'   => 'paid',
				'redirect' => $order->get_checkout_order_received_url(),
			);
		}

		$environment = (string) $order->get_meta( '_p2flux_env' );
		$units       = (int) $order->get_meta( '_p2flux_units' );
		$active      = P2Flux_WC_Intents::active( $order );
		if ( ! $active || '' === $environment || ! $units || P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $active ) ) {
			return new WP_Error( 'p2flux_mode', __( 'This order cannot change how it is paid.', 'p2flux-for-woocommerce' ) );
		}

		try {
			$found = P2Flux_WC_Client::for_environment( $environment )->recoverPayment( $active['intent'] );
		} catch ( \Exception $e ) {
			// Not knowing is not the same as not paid: switching now could invite a second payment.
			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}
		if ( ! empty( $found['found'] ) ) {
			if ( ! empty( $found['valid'] ) ) {
				self::settle( $order, $active['intent'], $found );
			}
			self::observe( $order, $active['intent'], $found );

			return $order->is_paid()
				? array(
					'status'   => 'paid',
					'redirect' => $order->get_checkout_order_received_url(),
				)
				: array( 'status' => 'confirming' );
		}

		if ( P2Flux_WC_Sponsorship::SPONSORED === $mode && ! P2Flux_WC_Sponsorship::allowed( $environment, $units ) ) {
			return new WP_Error( 'p2flux_mode', __( 'Paying the network fee in USDC is not available right now.', 'p2flux-for-woocommerce' ) );
		}

		$intent = self::ensure_intent(
			$order,
			array(
				'units'       => $units,
				'recipient'   => (string) $order->get_meta( '_p2flux_recipient' ),
				'environment' => $environment,
				'rate'        => (string) $order->get_meta( '_p2flux_rate' ),
				'mode'        => $mode,
			) + ( ! empty( $active['tron_recipient'] ) ? array( 'tron_recipient' => (string) $active['tron_recipient'] ) : array() )
		);
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}

		return array(
			'status' => 'switched',
			'token'  => $intent['intent'],
			'mode'   => P2Flux_WC_Intents::mode( $intent ),
		);
	}

	/**
	 * A renewal the customer paid by hand must never also be collected on chain.
	 *
	 * The fallback is real and worth having: a renewal that could not be collected can be paid from
	 * the order-pay screen like any one-off. But the recurring authorization still has that period
	 * uncollected, and a retry queued before the manual payment would happily take it - a second
	 * payment for one renewal.
	 *
	 * So the period is marked satisfied, every queued job for the order is dropped, and the charger
	 * refuses it from then on. The uncollected period costs nothing: there is no catch-up billing,
	 * and the next renewal falls in a later period.
	 *
	 * @param WC_Order $order Order that was just paid.
	 * @return void
	 */
	private static function stop_recurring_collection( $order ) {
		$subscription = P2Flux_WC_Subscriptions::for_order( $order );
		if ( ! $subscription ) {
			return;
		}
		// A parent order paid by hand is not a renewal: nothing recurring exists to stop yet.
		$parent = P2Flux_WC_Subscriptions::for_order( $order, true );
		if ( $parent ) {
			return;
		}

		$order->update_meta_data( '_p2flux_manual_paid', 1 );
		$order->save();

		foreach ( P2Flux_WC_Periods::for_order( $order->get_id() ) as $row ) {
			if ( in_array( $row['state'], array( P2Flux_WC_Periods::SETTLED, P2Flux_WC_Periods::MANUAL ), true ) ) {
				continue;
			}
			P2Flux_WC_Periods::set_state( $row['auth_id'], (int) $row['period_index'], P2Flux_WC_Periods::MANUAL );
		}

		P2Flux_WC_Jobs::unschedule_subscription( $subscription );
		P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::NORMAL, array( 'renewal_order_id' => 0 ) );
		$order->add_order_note( __( 'P2Flux: this renewal was paid directly, so the recurring charge for it has been cancelled. The subscription continues normally.', 'p2flux-for-woocommerce' ) );
		$order->save();

		P2Flux_WC_Subscriptions::after_paid( $order );
	}

	/**
	 * Verify a transaction the browser reported, and pay the order if it is real.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $intent  Intent the customer was paying.
	 * @param string   $tx_hash Transaction the browser named.
	 * @param string   $receipt Optional settlement receipt from the checkout.
	 * @return array<string,mixed> status: paid|confirming|rejected|error, plus code and redirect.
	 */
	public static function verify( $order, $intent, $tx_hash, $receipt = '' ) {
		$client = P2Flux_WC_Client::for_object( $order );

		try {
			$verdict = $client->verifyPayment( $intent, $tx_hash, '' !== $receipt ? $receipt : null );
		} catch ( \Exception $e ) {
			P2Flux_WC_Logger::log( 'verification could not be completed', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );

			return array(
				'status' => 'error',
				'code'   => 'NETWORK_ERROR',
			);
		}

		if ( ! empty( $verdict['valid'] ) ) {
			self::settle( $order, $intent, $verdict );
			self::observe( $order, $intent, $verdict );

			return array(
				'status'   => 'paid',
				'code'     => 'CONFIRMED',
				'redirect' => $order->get_checkout_order_received_url(),
			);
		}

		$code = isset( $verdict['code'] ) ? (string) $verdict['code'] : 'INVALID';

		/* A second payment of a dual order (only those answers carry a refund_reference): the order's own recover
		 * lists it with its amount and network, so it is recorded for a refund now - never applied. */
		if ( 'PAYMENT_ALREADY_PROCESSED' === $code && ! empty( $verdict['refund_reference'] ) ) {
			try {
				self::observe( $order, $intent, $client->recoverPayment( $intent ) );
			} catch ( \Exception $e ) {
				P2Flux_WC_Logger::log( 'duplicate payment not listed yet', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );
			}
		}

		if ( 'PAYMENT_CONFIRMING' === $code ) {
			// On chain, not settled deep enough yet. The customer has paid; the page keeps asking
			// about this same transaction and never offers to pay again.
			return array(
				'status' => 'confirming',
				'code'   => $code,
			);
		}

		return array(
			'status' => 'rejected',
			'code'   => $code,
		);
	}

	/**
	 * A USDT payment on Tron that P2Flux saw but will not count by itself (review M5): it came after the payment
	 * window (`late`), short (`underpaid`), or could be this order's (`possible`). The merchant accepts or refunds
	 * it in P2Flux; once accepted the API reports it valid and it settles here like any late payment (an order
	 * this plugin let WooCommerce cancel comes back). Until then the order says so once per state, a person is
	 * told, and the order is not cancelled automatically. True when the answer was one of those.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $found The recovery answer.
	 * @return bool
	 */
	public static function tron_unsettled( $order, array $found ) {
		$state = (string) ( $found['order_status'] ?? '' );
		if ( ! empty( $found['valid'] ) || ! in_array( $state, array( 'late', 'underpaid', 'possible' ), true ) || self::tron_short( $order, $found ) ) {
			return false;
		}
		if ( $state === (string) $order->get_meta( '_p2flux_tron_unsettled' ) ) {
			return true;
		}
		$order->update_meta_data( '_p2flux_tron_unsettled', $state );
		$order->delete_meta_data( '_p2flux_needs_attention' ); // A new state is said again.
		$notes = array(
			'late'      => __( 'P2Flux: a USDT payment for this order arrived on Tron after the payment window closed. P2Flux does not count it until you accept it (or you refund it) in P2Flux; once accepted, this order is paid automatically. The order is not cancelled meanwhile.', 'p2flux-for-woocommerce' ),
			'underpaid' => __( 'P2Flux: a USDT payment for this order arrived on Tron for less than the order total. P2Flux does not count it until the rest arrives or you accept it in P2Flux; otherwise refund it. The order is not cancelled meanwhile.', 'p2flux-for-woocommerce' ),
			'possible'  => __( 'P2Flux: a USDT transfer on Tron may be this order’s payment, but P2Flux could not match it for certain. Accept it for this order in P2Flux, or refund it. The order is not cancelled meanwhile.', 'p2flux-for-woocommerce' ),
		);
		P2Flux_WC_Jobs::needs_attention( $order, $notes[ $state ] );

		return true;
	}

	/**
	 * Part of a Tron payment arrived and the payment window is still open (review 2 M3): the buyer can send the
	 * rest, so nothing is flagged yet. Only after the window closes is `underpaid` a case for a person.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $found The recovery answer.
	 * @return bool
	 */
	public static function tron_short( $order, array $found ) {
		return empty( $found['valid'] ) && 'underpaid' === (string) ( $found['order_status'] ?? '' )
			&& time() < (int) $order->get_meta( '_p2flux_expires_at' );
	}

	/**
	 * A second payment on the other network of a dual order (a Base order that also takes USDT).
	 *
	 * P2Flux counts one payment per order and answers any other `PAYMENT_ALREADY_PROCESSED` /
	 * `PAID_ON_OTHER_NETWORK`: real money in the merchant's wallet that pays nothing. Recorded for a
	 * refund exactly like a second payment on the same network; anything else found-but-invalid is ignored.
	 *
	 * An UNPAID order answered so (review M3): the API found the payment on the Base leg to be the second one, so
	 * the one that counts was made on Tron - and the Base API names only the Base transaction. The store cannot
	 * see the winning payment, so it never waits for it: the order is handed to a person once, kept from
	 * auto-cancel, and the pay page says so. Returns true then.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $intent Intent that was asked about.
	 * @param array    $found  The recovery answer.
	 * @return bool True when the order needs a person (nothing settled here).
	 */
	public static function other_network( $order, $intent, array $found ) {
		if ( 'PAID_ON_OTHER_NETWORK' !== ( $found['reason'] ?? '' ) || empty( $found['tx_hash'] ) ) {
			return false;
		}
		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh ) {
			return false;
		}
		if ( ! $fresh->is_paid() ) {
			if ( ! $fresh->get_meta( '_p2flux_other_network_unseen' ) ) {
				$fresh->update_meta_data( '_p2flux_other_network_unseen', (string) $found['tx_hash'] );
				P2Flux_WC_Jobs::needs_attention(
					$fresh,
					sprintf(
						/* translators: %s: explorer URL of the payment P2Flux reported. */
						__( 'P2Flux reports that this order was paid on the other network first, and that this payment is a second one: %s. The first payment is not visible to the store, so the order was NOT marked paid. Find it in P2Flux (or on tronscan.org), then complete the order by hand and refund the second payment.', 'p2flux-for-woocommerce' ),
						P2Flux_WC_Networks::tx_url( P2Flux_WC_Networks::BASE, (string) $fresh->get_meta( '_p2flux_env' ), (string) $found['tx_hash'] )
					)
				);
			}

			return true;
		}
		$item  = P2Flux_WC_Intents::find( $fresh, $intent );
		$other = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_order( $fresh ) ? P2Flux_WC_Networks::BASE : P2Flux_WC_Networks::TRON;
		self::settle(
			$fresh,
			$intent,
			array(
				'tx_hash' => (string) $found['tx_hash'],
				'amount'  => $item ? P2Flux_WC_Money::display( (int) $item['units'] ) : '',
				'network' => $other,
			)
		);

		return false;
	}

	/**
	 * Record a verified settlement against an order.
	 *
	 * A settlement can belong to an intent the order has moved past - the customer left the old
	 * checkout open, their wallet queued the transaction for a day. Whether it pays the order is
	 * decided by amount, never by which intent was current: money that arrived for the wrong total
	 * is real money that needs a human, not a paid order.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $intent  Intent that settled.
	 * @param array    $verdict Verification or recovery response.
	 * @return void
	 */
	public static function settle( $order, $intent, array $verdict ) {
		/*
		 * One recorder per order at a time. Verify, the status check, the mode switch and the recovery
		 * job can all reach here for the same order at once; without the lock each read is_paid() from
		 * its own copy and both completed the order (two emails, stock twice, a second payment's
		 * refund data lost). The loser simply returns: the winner is recording it right now.
		 */
		$key   = 'settle-' . $order->get_id();
		$token = P2Flux_WC_Lock::acquire( $key );
		if ( false === $token ) {
			return;
		}
		try {
			// Re-read inside the lock: the request that held it a moment ago may have just paid this order.
			$fresh = wc_get_order( $order->get_id() );
			self::settle_locked( $fresh ? $fresh : $order, $intent, $verdict );
		} finally {
			P2Flux_WC_Lock::release( $key, $token );
		}
	}

	/**
	 * Record a verified settlement against the order. Only ever called holding the order's settle lock.
	 *
	 * @param WC_Order $order   The order.
	 * @param string   $intent  The intent the settlement verified against.
	 * @param array    $verdict The API's verdict.
	 */
	private static function settle_locked( $order, $intent, array $verdict ) {
		if ( $order->is_paid() ) {
			self::flag_duplicate( $order, $intent, $verdict );
			return;
		}

		$hash        = isset( $verdict['tx_hash'] ) ? (string) $verdict['tx_hash'] : '';
		$paid_amount = isset( $verdict['amount'] ) ? (string) $verdict['amount'] : '';
		$paid_units  = '' !== $paid_amount ? P2Flux_WC_Money::to_scaled( $paid_amount ) : null;
		$environment = (string) $order->get_meta( '_p2flux_env' );
		// The network that received it: a Tron intent, or a Base intent its customer paid on Tron.
		$network     = self::network_of( $verdict );
		$coin        = P2Flux_WC_Networks::coin( $network );
		$tx_url      = P2Flux_WC_Networks::tx_url( $network, $environment, $hash );

		$classification = null === $paid_units ? 'unknown' : P2Flux_WC_Intents::classify_settlement( $order, $intent, $paid_units );

		if ( 'pays' !== $classification ) {
			/*
			 * Real money arrived that this order cannot account for. Never a paid order and never a
			 * silent write-off: it is recorded with everything needed to refund it, and a human is
			 * told - once: status polls and the recovery job see the same settlement again.
			 */
			$known = json_decode( (string) $order->get_meta( '_p2flux_unexpected_payment' ), true );
			if ( '' !== $hash && is_array( $known ) && isset( $known['tx_hash'] ) && strtolower( (string) $known['tx_hash'] ) === strtolower( $hash ) ) {
				return;
			}
			$order->update_meta_data(
				'_p2flux_unexpected_payment',
				wp_json_encode(
					array(
						'intent'  => $intent,
						'tx_hash' => $hash,
						'units'   => (int) $paid_units,
					)
				)
			);
			$order->add_order_note(
				sprintf(
					'USDT' === $coin
						/* translators: 1: amount, 2: explorer URL. */
						? __( 'P2Flux: a payment of %1$s USDT arrived for an earlier version of this order and does NOT settle it. Review before fulfilling: %2$s', 'p2flux-for-woocommerce' )
						/* translators: 1: amount, 2: explorer URL. */
						: __( 'P2Flux: a payment of %1$s USDC arrived for an earlier version of this order and does NOT settle it. Review before fulfilling: %2$s', 'p2flux-for-woocommerce' ),
					$paid_amount,
					$tx_url
				)
			);
			self::note_private( $order, $verdict );
			$order->save();
			P2Flux_WC_Logger::error( 'settlement did not match the order total', array( 'order' => $order->get_id() ) );

			return;
		}

		// A cancelled order only comes back if WE let Woo cancel it while a payment was outstanding.
		if ( 'cancelled' === $order->get_status() && ! $order->get_meta( '_p2flux_auto_cancelled' ) ) {
			$order->add_order_note( __( 'P2Flux: a payment settled for this cancelled order. It has NOT been reinstated automatically; refund it or restore the order by hand.', 'p2flux-for-woocommerce' ) );
			self::note_private( $order, $verdict );
			$order->save();

			return;
		}

		P2Flux_WC_Intents::set_status( $order, $intent, P2Flux_WC_Intents::SETTLED );

		$order->update_meta_data( '_p2flux_tx_hash', $hash );
		$order->update_meta_data( '_p2flux_settled_intent', $intent );
		$order->update_meta_data( '_p2flux_contract_version', P2Flux_WC_Client::stored_version( P2Flux_WC_Intents::find( $order, $intent ) ) );
		$order->update_meta_data( '_p2flux_paid_units', (int) $paid_units );
		// Only a dual order's answer names it (Base-only answers do not): how this payment is refunded (backend A).
		if ( is_string( $verdict['refund_reference'] ?? null ) && 1 === preg_match( P2Flux_WC_Duplicates::REFERENCE, $verdict['refund_reference'] ) ) {
			$order->update_meta_data( '_p2flux_refund_reference', $verdict['refund_reference'] );
		}
		if ( P2Flux_WC_Networks::TRON === $network ) {
			// Only for Tron: an order without it was paid on Base, as every order before 1.5.0.
			$order->update_meta_data( P2Flux_WC_Networks::PAID_META, P2Flux_WC_Networks::TRON );
			$order->update_meta_data( P2Flux_WC_Networks::TX_ID_META, P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, $hash ) );
		}
		$order->add_order_note(
			( P2Flux_WC_Networks::TRON === $network
				? sprintf(
					/* translators: 1: explorer URL. */
					__( 'P2Flux payment in USDT on Tron verified on chain. Transaction: %s', 'p2flux-for-woocommerce' ),
					$tx_url
				)
				: sprintf(
					/* translators: 1: explorer URL. */
					__( 'P2Flux payment verified on chain. Transaction: %s', 'p2flux-for-woocommerce' ),
					$tx_url
				)
			) . P2Flux_WC_Client::merchant_ref_note( isset( $verdict['merchant_ref'] ) ? $verdict['merchant_ref'] : null )
		);
		self::note_economics( $order, $verdict );
		$order->payment_complete( $hash );
		$order->save();

		self::stop_recurring_collection( $order );

		P2Flux_WC_Jobs::unschedule_order( $order->get_id() );
		P2Flux_WC_Jobs::schedule_sibling_check( $order );
	}

	/**
	 * How the network fee was paid, and what the merchant received. From the verified settlement
	 * only - never from anything the browser said.
	 *
	 * @param WC_Order $order   Order being paid.
	 * @param array    $verdict Verification or recovery response.
	 * @return void
	 */
	private static function note_economics( $order, array $verdict ) {
		if ( P2Flux_WC_Networks::TRON === self::network_of( $verdict ) ) {
			self::note_tron_economics( $order, $verdict );
			return;
		}
		$sponsored = isset( $verdict['gas_payment_mode'] ) && 'payment_token' === $verdict['gas_payment_mode'];
		$order->update_meta_data( '_p2flux_gas_mode', $sponsored ? P2Flux_WC_Sponsorship::SPONSORED : P2Flux_WC_Sponsorship::NATIVE );
		self::note_private( $order, $verdict, true );

		$accounting = isset( $verdict['accounting'] ) && is_array( $verdict['accounting'] ) ? $verdict['accounting'] : array();
		if ( ! isset( $accounting['merchant_net_units'] ) || ! ctype_digit( (string) $accounting['merchant_net_units'] ) ) {
			return;
		}
		$net = P2Flux_WC_Money::display( (int) $accounting['merchant_net_units'] );

		if ( $sponsored ) {
			$fee = isset( $accounting['network_fee_units'] ) && ctype_digit( (string) $accounting['network_fee_units'] ) ? (int) $accounting['network_fee_units'] : 0;
			$order->add_order_note(
				sprintf(
					/* translators: 1: USDC the merchant received, 2: network fee in USDC the customer paid. */
					__( 'P2Flux: the customer paid the network fee in USDC (%2$s USDC, on top of the price). You received %1$s USDC.', 'p2flux-for-woocommerce' ),
					$net,
					P2Flux_WC_Money::display( $fee )
				)
			);
			return;
		}

		// A private payment's network fee is paid by the privacy service, not by the customer in ETH.
		$private = isset( $accounting['refundable'] ) && false === $accounting['refundable'];
		$order->add_order_note(
			$private
				? sprintf(
					/* translators: 1: USDC the merchant received. */
					__( 'P2Flux: you received %1$s USDC.', 'p2flux-for-woocommerce' ),
					$net
				)
				: sprintf(
					/* translators: 1: USDC the merchant received. */
					__( 'P2Flux: the customer paid the network fee in ETH. You received %1$s USDC.', 'p2flux-for-woocommerce' ),
					$net
				)
		);
	}

	/**
	 * The network a verdict names: 'tron', or Base for every answer without one.
	 *
	 * @param array $verdict Verification or recovery response.
	 * @return string
	 */
	private static function network_of( array $verdict ) {
		return isset( $verdict['network'] ) && P2Flux_WC_Networks::TRON === $verdict['network'] ? P2Flux_WC_Networks::TRON : P2Flux_WC_Networks::BASE;
	}

	/**
	 * What a USDT payment on Tron brought the merchant. The customer paid the network fee themselves (in
	 * TRX, or with energy P2Flux lent and the merchant's payouts repay); nothing here claims otherwise.
	 *
	 * @param WC_Order $order   Order being paid.
	 * @param array    $verdict Verification or recovery response.
	 * @return void
	 */
	private static function note_tron_economics( $order, array $verdict ) {
		$order->update_meta_data( '_p2flux_gas_mode', P2Flux_WC_Sponsorship::NATIVE );
		$order->update_meta_data( '_p2flux_refundable', 'yes' );
		$accounting = isset( $verdict['accounting'] ) && is_array( $verdict['accounting'] ) ? $verdict['accounting'] : array();
		if ( ! isset( $accounting['merchant_net_units'] ) || ! ctype_digit( (string) $accounting['merchant_net_units'] ) ) {
			return;
		}
		$lent = isset( $accounting['lent_energy_units'] ) && ctype_digit( (string) $accounting['lent_energy_units'] ) ? (int) $accounting['lent_energy_units'] : 0;
		$order->add_order_note(
			$lent > 0
				? sprintf(
					/* translators: 1: USDT the merchant nets, 2: network fee in USDT. */
					__( 'P2Flux: paid in USDT on Tron. You receive %1$s USDT after fees; this includes repaying %2$s USDT of network fee P2Flux lent the customer, collected from your next payouts.', 'p2flux-for-woocommerce' ),
					P2Flux_WC_Money::display( (int) $accounting['merchant_net_units'] ),
					P2Flux_WC_Money::display( $lent )
				)
				: sprintf(
					/* translators: 1: USDT the merchant nets. */
					__( 'P2Flux: paid in USDT on Tron; the customer paid the network fee in TRX. You receive %1$s USDT after fees.', 'p2flux-for-woocommerce' ),
					P2Flux_WC_Money::display( (int) $accounting['merchant_net_units'] )
				)
		);
	}

	/**
	 * May an intent for this order offer "Pay privately with Hinkal"? Only when the merchant switched
	 * it on, on the live network (Hinkal is not on Base Sepolia, where P2Flux refuses the option), and
	 * never on a subscription or a renewal paid by hand (the setting promises one-time orders only).
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $context units, recipient, environment, mode.
	 * @return bool
	 */
	private static function offers_private( $order, array $context ) {
		$settings = get_option( 'woocommerce_p2flux_settings', array() );

		return is_array( $settings ) && isset( $settings['private_payment'] ) && 'yes' === $settings['private_payment']
			&& P2Flux_WC_Client::LIVE === $context['environment']
			&& null === P2Flux_WC_Subscriptions::for_order( $order );
	}

	/**
	 * Does an intent in this gas mode carry the private option? Sponsored intents never do (P2Flux
	 * refuses it with `gas_payment_mode: payment_token`).
	 *
	 * @param array  $context ensure_intent() context, with `private`.
	 * @param string $mode    Gas mode of the intent.
	 * @return bool
	 */
	private static function private_for( array $context, $mode ) {
		return ! empty( $context['private'] ) && P2Flux_WC_Sponsorship::SPONSORED !== $mode;
	}

	/**
	 * The create terms that depend on the gas mode: `gas_payment_mode` when sponsored, the private
	 * option when offered, and the contract version. A private (Hinkal) intent stays on v1: P2Flux
	 * refuses `private_payment` with contract_version 2 for now. The one-time fee is 1% on both.
	 *
	 * @param array  $context ensure_intent() context, with `private`.
	 * @param string $mode    Gas mode of the intent.
	 * @return array<string,string|int>
	 */
	private static function mode_terms( array $context, $mode ) {
		if ( P2Flux_WC_Sponsorship::SPONSORED === $mode ) {
			return array(
				'gas_payment_mode' => 'payment_token',
				'contract_version' => P2Flux_WC_Client::CONTRACT_VERSION,
			);
		}

		return self::private_for( $context, $mode )
			? array( 'private_payment' => 'hinkal' )
			: array( 'contract_version' => P2Flux_WC_Client::CONTRACT_VERSION );
	}

	/**
	 * Paid through a privacy service (e.g. Hinkal): the on-chain payer is its contract, not the
	 * customer, so P2Flux cannot refund it. Tells the merchant how to refund it; only the payment that
	 * settles the order sets `_p2flux_refundable` (the admin box then offers no P2Flux refund).
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $verdict  Verification or recovery response.
	 * @param bool     $settles  Whether this payment is the one that settles the order.
	 * @return void
	 */
	private static function note_private( $order, array $verdict, $settles = false ) {
		$private = isset( $verdict['accounting']['refundable'] ) && false === $verdict['accounting']['refundable'];
		if ( $settles ) {
			$order->update_meta_data( '_p2flux_refundable', $private ? 'no' : 'yes' );
		}
		if ( $private ) {
			$order->add_order_note( __( 'P2Flux: paid privately (through a privacy service such as Hinkal). P2Flux cannot refund this payment automatically: to refund, ask the customer for a wallet address and send it from your own wallet.', 'p2flux-for-woocommerce' ) );
		}
	}

	/**
	 * A verified settlement for an order that another intent has already paid.
	 *
	 * An order can hold more than one payable intent at once - the customer switched how to pay the
	 * network fee, or an older tab was still open - and both can be paid. The second payment is real
	 * money from the customer. It never completes the order a second time; it is recorded with what
	 * is needed to refund it, the intent stops being polled, and the merchant is told. The same
	 * settlement reported again (a repeated verify, a recovery that catches up) changes nothing.
	 *
	 * @param WC_Order $order   Order, already paid.
	 * @param string   $intent  Intent that settled.
	 * @param array    $verdict Verification or recovery response.
	 * @return void
	 */
	private static function flag_duplicate( $order, $intent, array $verdict ) {
		$hash = isset( $verdict['tx_hash'] ) ? (string) $verdict['tx_hash'] : '';
		// The settled intent itself only pays twice across networks (a dual order), and P2Flux names that one.
		$other_network = isset( $verdict['network'] ) && self::network_of( $verdict ) !== P2Flux_WC_Networks::of_order( $order );
		if ( '' === $hash
			|| ( (string) $intent === (string) $order->get_meta( '_p2flux_settled_intent' ) && ! $other_network )
			|| strtolower( $hash ) === strtolower( (string) $order->get_meta( '_p2flux_tx_hash' ) ) ) {
			return;
		}

		$known = json_decode( (string) $order->get_meta( '_p2flux_unexpected_payment' ), true );
		if ( is_array( $known ) && isset( $known['tx_hash'] ) && strtolower( (string) $known['tx_hash'] ) === strtolower( $hash ) ) {
			return;
		}
		// Already recorded from P2Flux's duplicates list, with its refund reference: one record per payment.
		foreach ( P2Flux_WC_Duplicates::all( $order ) as $duplicate ) {
			if ( P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) ( $duplicate['tx'] ?? '' ) ) === P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, $hash ) ) {
				return;
			}
		}

		$paid_amount = isset( $verdict['amount'] ) ? (string) $verdict['amount'] : '';
		$paid_units  = '' !== $paid_amount ? P2Flux_WC_Money::to_scaled( $paid_amount ) : null;
		$network     = self::network_of( $verdict );

		// The intent that settled the order stays settled; its second payment is recorded below.
		if ( (string) $intent !== (string) $order->get_meta( '_p2flux_settled_intent' ) ) {
			P2Flux_WC_Intents::set_status( $order, $intent, P2Flux_WC_Intents::DUPLICATE );
		}
		$order->update_meta_data(
			'_p2flux_unexpected_payment',
			wp_json_encode(
				array(
					'intent'    => $intent,
					'tx_hash'   => $hash,
					'units'     => (int) $paid_units,
					'duplicate' => true,
				) + ( P2Flux_WC_Networks::TRON === $network ? array( 'network' => P2Flux_WC_Networks::TRON ) : array() )
			)
		);
		$order->add_order_note(
			sprintf(
				P2Flux_WC_Networks::TRON === $network
					/* translators: 1: amount, 2: explorer URL. */
					? __( 'P2Flux: a second payment of %1$s USDT arrived for this order after it was already paid. It has NOT been applied to the order - refund it to the customer: %2$s', 'p2flux-for-woocommerce' )
					/* translators: 1: amount, 2: explorer URL. */
					: __( 'P2Flux: a second payment of %1$s USDC arrived for this order after it was already paid. It has NOT been applied to the order - refund it to the customer: %2$s', 'p2flux-for-woocommerce' ),
				$paid_amount,
				P2Flux_WC_Networks::tx_url( $network, (string) $order->get_meta( '_p2flux_env' ), $hash )
			)
		);
		self::note_private( $order, $verdict );
		$order->save();
		P2Flux_WC_Logger::error( 'a second payment arrived for an already-paid order', array( 'order' => $order->get_id() ) );
	}
}
