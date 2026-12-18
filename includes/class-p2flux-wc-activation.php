<?php
/**
 * Turning a capability the browser hands back into a subscription this store can charge.
 *
 * The capability arrives from the checkout window, which means it arrives from the customer's
 * browser, which means it is a claim. A genuine capability for somebody else's cheaper plan is
 * still a genuine capability - so before anything is stored, the server reads the subscription's
 * own terms from the chain and checks them against the setup this order created. The salt is what
 * makes that check exact: two setups for the same price and period differ by nothing else.
 *
 * Storing comes before charging, always. A capability that is charged and then lost is a
 * subscription the customer is paying for and the store cannot see.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Subscription activation.
 */
class P2Flux_WC_Activation {

	/**
	 * Validate and store a capability, under the subscription lock.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param WC_Order        $order        Parent order.
	 * @param string          $capability   The p2s2 reference from the checkout.
	 * @return true|WP_Error Error codes are the bare CODEs the hosted checkout knows how to phrase; BUSY
	 *                       (the lock is held) is not a failure and is never shown to it.
	 */
	public static function store( $subscription, $order, $capability ) {
		$outcome = P2Flux_WC_Lock::with(
			P2Flux_WC_Subscriptions::lock_key( $subscription ),
			static function () use ( $subscription, $order, $capability ) {
				// Re-read inside the lock: another request may have activated this already, in which
				// case there is nothing to do and saying so is not an error.
				$fresh = P2Flux_WC_Subscriptions::load( P2Flux_WC_Subscriptions::ref( $subscription ) );
				if ( ! $fresh ) {
					return new WP_Error( 'INVALID_SUBSCRIPTION' );
				}

				$active  = P2Flux_WC_Auth_History::active( $fresh );
				$pending = P2Flux_WC_Auth_History::pending( $fresh );
				if ( ! $pending && 0 === strpos( (string) $capability, 'p2ts' ) ) {
					/* A Tron setup signed before it expired, reported after (webhook retries): the API takes a signature
					 * only while the setup is open, and the salt below still binds it to this setup. Paid at signing,
					 * so it is never dropped for being late (review H2/M1). Only a Tron setup record qualifies. */
					$late    = P2Flux_WC_Auth_History::pending( $fresh, true );
					$pending = $late && ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $late ) || P2Flux_WC_Networks::is_dual( $late ) ) ? $late : null;
				}

				/*
				 * An active authorization is only ever replaced by a setup that says, by id, which one
				 * it replaces - a re-authorization at new terms. Any other capability arriving while
				 * one is active is the same customer's double-click on the signup, and nothing to do.
				 */
				if ( $active ) {
					$replaces = $pending && isset( $pending['replaces_auth_id'] ) ? strtolower( (string) $pending['replaces_auth_id'] ) : '';
					if ( '' === $replaces || $replaces !== strtolower( (string) $active['id'] ) ) {
						return true;
					}
				}

				if ( ! $pending ) {
					return new WP_Error( 'SETUP_MISMATCH' );
				}

				$client = P2Flux_WC_Client::for_environment( $pending['environment'] );

				$tron = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $pending );
				/* P2F-DUAL-SUB-001: the Tron signup of a dual setup. Its terms are this setup's, paid to the Tron wallet, under
				 * the salt the API derives from this setup's own - checked below exactly as a Tron setup's. The network is
				 * the signup's (this capability), never the order's; period 0 was paid when signing, as on Tron. */
				$dual_tron = P2Flux_WC_Networks::is_dual( $pending ) && 0 === strpos( (string) $capability, 'p2ts' );
				if ( $dual_tron ) {
					$pending = array(
						'network'          => P2Flux_WC_Networks::TRON,
						'recipient'        => (string) $pending['tron_recipient'],
						'salt'             => P2Flux_WC_Networks::dual_tron_salt( (string) $pending['salt'] ),
						'allowance'        => 'tron',
						'contract_version' => 1,
					) + $pending;
					$tron    = true;
				}
				// A capability of the other network is not this setup's, whatever it says.
				if ( $tron !== ( 0 === strpos( (string) $capability, 'p2ts' ) ) ) {
					return new WP_Error( 'SETUP_MISMATCH' );
				}

				try {
					$status = $client->status( $capability );
				} catch ( \Exception $e ) {
					P2Flux_WC_Logger::log( 'could not read a returned subscription', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );

					return new WP_Error( 'INVALID_SUBSCRIPTION' );
				}
				if ( $tron ) {
					$status['terms'] = self::tron_terms( $status, $capability );
				}

				$mismatch = self::terms_mismatch( $status, $pending );
				if ( null !== $mismatch ) {
					P2Flux_WC_Logger::error( 'a returned capability did not match this checkout', array( 'order' => $order->get_id(), 'reason' => $mismatch ) );

					return new WP_Error( $mismatch );
				}

				$sealed = P2Flux_WC_Crypto::encrypt( $capability );
				if ( null === $sealed ) {
					// No key means no safe place to put it. Refusing loses the authorization; storing
					// it in the clear would put a standing payment permission in the database.
					return new WP_Error( 'ENCRYPTION_UNAVAILABLE' );
				}

				$terms = $status['terms'];

				$record = array(
						'id'          => (string) $status['subscription_id'],
						'cap'         => $sealed,
						'environment' => $pending['environment'],
						'recipient'   => P2Flux_WC_Networks::normalize( $terms['recipient'] ),
						'units'       => (int) $terms['amount_units'],
						'period'      => (int) $terms['period'],
						'start'       => (int) $terms['start'],
						'end'         => (int) $terms['end'],
						'salt'        => (string) $terms['salt'],
						'activated_order' => $order->get_id(),
						'allowance'   => isset( $pending['allowance'] ) ? (string) $pending['allowance'] : 'unlimited',
						// Fixed by the signature: renewals and refunds of this authorization stay on it.
						'contract_version' => P2Flux_WC_Client::stored_version( $pending ),
				);
				if ( $tron ) {
					// Renewed on Tron for its whole life; the most a renewal's network fee may add, as signed.
					$record['network'] = P2Flux_WC_Networks::TRON;
					if ( isset( $terms['max_fee_units'] ) ) {
						$record['max_fee_units'] = (int) $terms['max_fee_units'];
					}
				}
				P2Flux_WC_Auth_History::activate( $fresh, $record, isset( $pending['replaces_auth_id'] ) ? $pending['replaces_auth_id'] : null );

				// What renewals are checked against from now on.
				$fresh->update_meta_data( '_p2flux_units', (int) $terms['amount_units'] );
				$fresh->update_meta_data( '_p2flux_period', (int) $terms['period'] );
				if ( $dual_tron ) {
					// From here this is a Tron subscription, renewed on Tron; the order was paid on Tron when signing.
					foreach ( array( $fresh, $order ) as $item ) {
						$item->update_meta_data( P2Flux_WC_Networks::PAID_META, P2Flux_WC_Networks::TRON );
						$item->update_meta_data( '_p2flux_recipient', $record['recipient'] );
					}
				}
				if ( $order->get_meta( P2Flux_WC_Networks::DUAL_META ) ) {
					$order->delete_meta_data( P2Flux_WC_Networks::DUAL_META ); // Its network is known now.
					$order->save();
				}
				$fresh->save();

				P2Flux_WC_Collection::set( $fresh, P2Flux_WC_Collection::NORMAL, array( 'renewal_order_id' => $order->get_id() ) );
				P2Flux_WC_Subscriptions::after_activated( $fresh, $status );

				return true;
			}
		);

		if ( false === $outcome ) {
			// Another request holds the lock - the same customer's double-click, or the webhook storing this
			// signature right now. Not a failure: the caller asks again.
			return new WP_Error( 'BUSY' );
		}

		return $outcome;
	}

	/**
	 * Does this capability describe the subscription this order set up?
	 *
	 * @param array $status  Response from /v1/subscriptions/status.
	 * @param array $pending The setup this order created.
	 * @return string|null A bare CODE the checkout knows, or null when everything matches.
	 */
	private static function terms_mismatch( array $status, array $pending ) {
		if ( empty( $status['terms'] ) || empty( $status['subscription_id'] ) ) {
			return 'INVALID_SUBSCRIPTION';
		}

		$terms = $status['terms'];

		// The salt is the exact one: price and period can coincide between two setups, this cannot.
		if ( isset( $pending['salt'] ) && '' !== $pending['salt'] && strtolower( (string) $terms['salt'] ) !== strtolower( (string) $pending['salt'] ) ) {
			return 'SETUP_MISMATCH';
		}
		if ( (int) $terms['amount_units'] !== (int) $pending['units'] ) {
			return 'AMOUNT_MISMATCH';
		}
		// A Tron address is compared exactly: base58 is case-sensitive.
		if ( ! P2Flux_WC_Networks::same_address( $terms['recipient'], $pending['recipient'] ) ) {
			return 'RECIPIENT_MISMATCH';
		}
		if ( (int) $terms['period'] !== (int) $pending['period'] ) {
			return 'PERIOD_MISMATCH';
		}

		return null;
	}

	/**
	 * A Tron subscription's terms, in the shape Base's status gives them.
	 *
	 * Tron's status has no `terms`: the salt, amount, period, start and end are inside the capability,
	 * which the API signed and has just accepted as its own (the status call); the payout wallet is the
	 * one the API read for it. Missing parts make the terms incomplete, and terms_mismatch() refuses them.
	 *
	 * @param array  $status     Tron status.
	 * @param string $capability The p2ts1 capability.
	 * @return array<string,mixed>
	 */
	private static function tron_terms( array $status, $capability ) {
		$parts   = explode( '.', (string) $capability );
		$json    = isset( $parts[2] ) ? base64_decode( strtr( $parts[2], '-_', '+/' ), true ) : false;
		$payload = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $payload ) || ! isset( $payload['salt'], $payload['amount'], $payload['period'], $payload['start'] ) || ! is_string( $status['recipient'] ?? null ) ) {
			return array();
		}

		return array(
			'salt'          => strtolower( (string) $payload['salt'] ),
			'amount_units'  => (string) $payload['amount'],
			'recipient'     => (string) $status['recipient'],
			'period'        => (int) $payload['period'],
			'start'         => (int) $payload['start'],
			'end'           => isset( $payload['end'] ) ? (int) $payload['end'] : 0,
			'max_fee_units' => isset( $payload['max_gas'] ) ? (int) $payload['max_gas'] : null,
		);
	}

	/**
	 * Translate a charge outcome into what the pay screen should do next.
	 *
	 * The screen's job after this is to answer the still-open checkout window, which is waiting to
	 * be told whether the first charge worked. Only failures the store will not quietly recover from
	 * are reported: a transient error is our problem, and telling the buyer their payment failed
	 * while a retry is pending would be a lie with a refund request attached.
	 *
	 * @param array    $outcome From the charger.
	 * @param WC_Order $order   Parent order.
	 * @return array<string,mixed>
	 */
	public static function to_page_result( array $outcome, $order ) {
		$fresh = wc_get_order( $order->get_id() );

		switch ( $outcome['status'] ) {
			case 'charged':
				return array(
					'status'   => 'finalized',
					'tx_hash'  => $outcome['tx_hash'],
					'redirect' => $fresh ? $fresh->get_checkout_order_received_url() : '',
				);

			case 'reconciling':
				// Collected, settlement not yet known. Keep the buyer on the page; the order is paid
				// the moment reconciliation proves the transaction.
				return array( 'status' => 'confirming' );

			case 'failed':
			case 'cancelled':
				return array(
					'status' => 'failed',
					'code'   => $outcome['code'],
				);

			case 'refused':
				if ( 'ALREADY_PAID' === $outcome['code'] ) {
					return array(
						'status'   => 'finalized',
						'tx_hash'  => $fresh ? (string) $fresh->get_meta( '_p2flux_tx_hash' ) : '',
						'redirect' => $fresh ? $fresh->get_checkout_order_received_url() : '',
					);
				}

				return array(
					'status' => 'failed',
					'code'   => $outcome['code'],
				);

			default:
				// Pending or busy: we keep trying in the background and say so, without telling the
				// checkout window anything it would turn into a failure message.
				return array( 'status' => 'pending' );
		}
	}
}
