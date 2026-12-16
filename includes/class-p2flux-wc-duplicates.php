<?php
/**
 * Money an order received twice: a duplicate payment of a dual order (P2Flux backend items B and E), and a second
 * subscription signed from one Tron setup (item H).
 *
 * P2Flux counts ONE payment per order - the first final one, on either network - and lists every other payment the
 * order received in `duplicates`, each with its own refund reference. A duplicate is never a sale. It is recorded
 * here, apart from the order's status, totals and WooCommerce refunds; the order says "Duplicate payment received -
 * refund due" until each one is refunded; and each is refunded by its own reference, without touching the order's
 * own payment. One open refund per duplicate, like the order's own refund (P2Flux_WC_Refunds).
 *
 * A duplicate SUBSCRIPTION (two wallets paid one Tron setup) is never stored as an authorization and never charged
 * (P2Flux refuses its charges too). The Tron API has no refund for subscription payments, so it is refunded from the
 * merchant's Tron wallet by hand and recorded here with its transaction ("Record refund").
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Duplicate payments and subscriptions of one order.
 */
class P2Flux_WC_Duplicates {

	/** The order's duplicates: JSON object, keyed by refund reference (or `sub:<id>`, or `manual:<network>:<tx>`). */
	const META = '_p2flux_duplicates';

	/** 1 while any duplicate is not refunded: the admin's "refund due" flag. Absent otherwise. */
	const FLAG = '_p2flux_duplicate_due';

	const DUE      = 'due';
	const RESERVED = 'reserved';
	const SENT     = 'sent';
	const REFUNDED = 'refunded';
	const MISMATCH = 'mismatch';

	/** A refund reference as P2Flux writes it. */
	const REFERENCE = '/^(base:0x|tron:)[0-9a-f]{64}$/D';

	/**
	 * The order's duplicates.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,array<string,mixed>>
	 */
	public static function all( $order ) {
		$stored = json_decode( (string) $order->get_meta( self::META ), true );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Record the duplicates a verify or recover answer lists. Nothing at all for an answer without the list (every
	 * Base-only order): no meta, no note.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $intent The intent the answer is about.
	 * @param array    $answer verifyPayment() / recoverPayment() answer.
	 * @return void
	 */
	public static function record( $order, $intent, array $answer ) {
		if ( empty( $answer['duplicates'] ) || ! is_array( $answer['duplicates'] ) ) {
			return;
		}
		foreach ( $answer['duplicates'] as $duplicate ) {
			if ( is_array( $duplicate ) ) {
				self::add( $order, $intent, $duplicate );
			}
		}
	}

	/**
	 * One duplicate payment, as P2Flux lists it (`network`, `tx_id`, `amount`, `amount_units`, `at`,
	 * `refund_reference`, `coin_change`). Recorded once; never the order's own payment.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $intent    The intent it was paid for.
	 * @param array    $duplicate The list entry.
	 * @return bool False only when another request holds the order's duplicates right now (ask again).
	 */
	public static function add( $order, $intent, array $duplicate ) {
		$network = P2Flux_WC_Networks::TRON === ( $duplicate['network'] ?? '' ) ? P2Flux_WC_Networks::TRON : P2Flux_WC_Networks::BASE;
		$tx      = P2Flux_WC_Networks::tx_id( $network, (string) ( $duplicate['tx_id'] ?? $duplicate['tx_hash'] ?? '' ) );
		if ( '' === $tx ) {
			return true;
		}
		$reference = is_string( $duplicate['refund_reference'] ?? null ) && 1 === preg_match( self::REFERENCE, $duplicate['refund_reference'] ) ? $duplicate['refund_reference'] : '';
		$own       = P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) $order->get_meta( '_p2flux_tx_hash' ) );
		// The payment that settled the order is never its own duplicate, whatever an answer says.
		if ( ( '' !== $reference && (string) $order->get_meta( '_p2flux_refund_reference' ) === $reference ) || ( '' !== $own && P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, $tx ) === $own ) ) {
			return true;
		}
		if ( is_string( $duplicate['amount_units'] ?? null ) && ctype_digit( $duplicate['amount_units'] ) ) {
			$units = (int) $duplicate['amount_units'];
		} else {
			$units = is_string( $duplicate['amount'] ?? null ) ? (int) P2Flux_WC_Money::to_scaled( $duplicate['amount'] ) : 0;
		}

		$entry = array(
			'kind'    => 'payment',
			'network' => $network,
			'tx'      => $tx,
			'units'   => $units,
			'intent'  => (string) $intent,
			'at'      => (int) ( $duplicate['at'] ?? 0 ),
			'status'  => self::DUE,
		) + ( '' !== $reference ? array( 'refund_reference' => $reference ) : array() )
			+ ( ! empty( $duplicate['coin_change'] ) ? array( 'coin_change' => true ) : array() );

		$coin = P2Flux_WC_Networks::coin( $network );
		$note = sprintf(
			/* translators: 1: amount, 2: USDC or USDT, 3: explorer URL. */
			__( 'P2Flux: Duplicate payment received - refund due. A second payment of %1$s %2$s arrived for this order after it was paid: %3$s. It is not part of the order: the order’s status and totals are unchanged and it is not counted as a sale.', 'p2flux-for-woocommerce' ),
			P2Flux_WC_Money::display( $units ),
			$coin,
			P2Flux_WC_Networks::tx_url( $network, (string) $order->get_meta( '_p2flux_env' ), $tx )
		) . ' ' . ( '' !== $reference
			? sprintf(
				/* translators: %s: refund reference. */
				__( 'Refund it with “Refund duplicate” in the P2Flux box (refund reference %s).', 'p2flux-for-woocommerce' ),
				$reference
			)
			: __( 'P2Flux cannot refund this one (it arrived through a coin change): send it back from your own wallet, then record the refund in the P2Flux box.', 'p2flux-for-woocommerce' ) );

		return self::put( $order, '' !== $reference ? $reference : 'manual:' . $network . ':' . $tx, $entry, $note );
	}

	/**
	 * A second subscription of one Tron setup (`duplicate_of`): from its `subscription.created` /
	 * `subscription.charged` events or from the setup's outcome. Merged on the subscription id: what one source does
	 * not know (the transaction, what was received), another fills in. Never activated, never charged.
	 *
	 * @param WC_Order $order Order the setup belongs to.
	 * @param array    $data  subscription_id, duplicate_of, and when known payer, tx (Tron id), net (USDT, decimal),
	 *                        amount, original_tx.
	 * @return bool False only when another request holds the order's duplicates right now.
	 */
	public static function subscription( $order, array $data ) {
		$id = is_string( $data['subscription_id'] ?? null ) ? strtolower( $data['subscription_id'] ) : '';
		if ( 1 !== preg_match( '/^0x[0-9a-f]{64}$/D', $id ) ) {
			return true;
		}
		$entry = array_filter(
			array(
				'kind'            => 'subscription',
				'network'         => P2Flux_WC_Networks::TRON,
				'subscription_id' => $id,
				'duplicate_of'    => is_string( $data['duplicate_of'] ?? null ) ? strtolower( $data['duplicate_of'] ) : '',
				'payer'           => is_string( $data['payer'] ?? null ) ? $data['payer'] : '',
				'tx'              => P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) ( $data['tx'] ?? '' ) ),
				'original_tx'     => P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) ( $data['original_tx'] ?? '' ) ),
				// What the merchant actually received (after the P2Flux fee), and what the buyer paid.
				'units'           => is_string( $data['net'] ?? null ) ? (int) P2Flux_WC_Money::to_scaled( $data['net'] ) : 0,
				'paid_units'      => is_string( $data['amount'] ?? null ) ? (int) P2Flux_WC_Money::to_scaled( $data['amount'] ) : 0,
			)
		) + array( 'status' => self::DUE );

		$note = sprintf(
			/* translators: 1: duplicate subscription id, 2: original subscription id. */
			__( 'P2Flux: Duplicate payment received - refund due. A second USDT subscription (%1$s) was paid from this order’s signup, which had already made subscription %2$s. It was NOT stored and is never charged (P2Flux refuses it too). P2Flux cannot refund a Tron subscription payment: send its first payment back from your Tron wallet, then record the refund in the P2Flux box. Its transaction and the amount you received are in the P2Flux box.', 'p2flux-for-woocommerce' ),
			$id,
			'' !== ( $entry['duplicate_of'] ?? '' ) ? $entry['duplicate_of'] : '?'
		);

		return self::put( $order, 'sub:' . $id, $entry, $note, true );
	}

	/**
	 * Is any duplicate of this order still to refund?
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function due( $order ) {
		foreach ( self::all( $order ) as $entry ) {
			if ( self::REFUNDED !== ( $entry['status'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Refund one duplicate payment by its refund reference: reserve it, then get the hosted refund page.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   The duplicate's refund reference.
	 * @param array    $proof A `tron:` one: wallet, signature, issued_at (TronLink signMessageV2).
	 * @return array<string,mixed>|WP_Error url, units.
	 */
	public static function prepare( $order, $key, array $proof = array() ) {
		$entry = self::all( $order )[ $key ] ?? null;
		if ( ! is_array( $entry ) || empty( $entry['refund_reference'] ) ) {
			return new WP_Error( 'p2flux_duplicate_unknown', __( 'P2Flux cannot refund this duplicate by itself. Nothing was sent.', 'p2flux-for-woocommerce' ) );
		}
		$original = array(
			'intent'           => (string) $entry['intent'],
			'refund_reference' => (string) $entry['refund_reference'],
		);
		$wallet   = P2Flux_WC_Refunds::needs_wallet( $original );
		$problem  = $wallet ? P2Flux_WC_Refunds::proof_problem( $order, $proof, P2Flux_WC_Refunds::tron_wallet( $order ) ) : null;
		if ( null !== $problem ) {
			return $problem;
		}
		if ( (int) $entry['units'] < 1 ) {
			return new WP_Error( 'p2flux_amount', __( 'The amount of this duplicate is not recorded, so it cannot be refunded automatically.', 'p2flux-for-woocommerce' ) );
		}

		// Reserved before any call: a second click (or screen) meanwhile finds it spoken for.
		$reserved = P2Flux_WC_Lock::with(
			self::lock( $order ),
			static function () use ( $order, $key ) {
				$fresh = wc_get_order( $order->get_id() );
				$now   = self::all( $fresh ? $fresh : $order )[ $key ] ?? array();
				$state = (string) ( $now['status'] ?? '' );
				if ( in_array( $state, array( self::REFUNDED, self::SENT ), true ) ) {
					return new WP_Error( 'p2flux_refunded', __( 'This duplicate has already been refunded, or a refund is already on its way.', 'p2flux-for-woocommerce' ) );
				}
				if ( self::MISMATCH === $state ) {
					return new WP_Error( 'p2flux_mismatch_open', __( 'A refund transfer for this duplicate could not be matched. Re-check it before sending another; nothing more can be prepared until then.', 'p2flux-for-woocommerce' ) );
				}
				if ( self::RESERVED === $state && time() - (int) ( $now['ts'] ?? 0 ) < P2Flux_WC_Refunds::RESERVATION_TTL ) {
					return new WP_Error( 'p2flux_reserved', __( 'A refund for this duplicate was started a moment ago. Finish that one, or wait twenty minutes and try again.', 'p2flux-for-woocommerce' ) );
				}
				self::write( $fresh ? $fresh : $order, $key, array( 'status' => self::RESERVED ) );

				return true;
			}
		);
		if ( true !== $reserved ) {
			return is_wp_error( $reserved ) ? $reserved : new WP_Error( 'p2flux_reserved', __( 'A refund for this duplicate was started a moment ago. Finish that one, or wait twenty minutes and try again.', 'p2flux-for-woocommerce' ) );
		}

		$extra = array();
		if ( $wallet ) {
			$token = P2Flux_WC_Refunds::merchant_token( $order, $proof );
			if ( is_wp_error( $token ) ) {
				self::release( $order, $key );
				return $token;
			}
			$extra = array( 'merchantToken' => $token ); // This client only: never stored, never logged.
		}
		$client = P2Flux_WC_Client::for_object( $order, $extra );
		unset( $extra, $token );

		try {
			$prepared = $client->prepareRefund( $original, (string) (int) $entry['units'] );
		} catch ( \Exception $e ) {
			self::release( $order, $key ); // Nothing was sent.
			P2Flux_WC_Logger::error( 'could not prepare a duplicate refund', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );
			$open = P2Flux_WC_Refunds::in_progress( $e, P2Flux_WC_Networks::coin( (string) $entry['network'] ) );
			if ( null !== $open ) {
				return $open;
			}
			if ( $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException && 'MERCHANT_TOKEN_REQUIRED' === ( $e->raw['reason'] ?? '' ) ) {
				return new WP_Error( 'p2flux_tron_wallet', __( 'P2Flux did not accept the wallet signature for this refund. Nothing was sent. Sign again with the Tron wallet this order was paid to.', 'p2flux-for-woocommerce' ) );
			}
			$by_hand = P2Flux_WC_Refunds::reference_unsupported( $e, $original );
			if ( null !== $by_hand ) {
				return $by_hand;
			}

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not prepare this refund. Nothing was sent; please try again.', 'p2flux-for-woocommerce' ) );
		}
		if ( empty( $prepared['refund_token'] ) ) {
			self::release( $order, $key );

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux did not return a refund session. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}

		return array(
			'url'   => P2Flux_WC_Client::checkout_url( (string) $order->get_meta( '_p2flux_env' ) ) . '/#/refund/' . rawurlencode( (string) $prepared['refund_token'] ),
			'units' => (int) $entry['units'],
		);
	}

	/**
	 * Confirm a duplicate's refund transfer with P2Flux and record it on the duplicate - never as a WooCommerce
	 * refund (the duplicate was never part of the order's total).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   The duplicate's refund reference.
	 * @param string   $hash  The refund transaction the page reported, or '' to re-check the stored one.
	 * @return array<string,mixed>|WP_Error status refunded|confirming.
	 */
	public static function verify( $order, $key, $hash = '' ) {
		$entry = self::all( $order )[ $key ] ?? null;
		if ( ! is_array( $entry ) || empty( $entry['refund_reference'] ) ) {
			return new WP_Error( 'p2flux_duplicate_unknown', __( 'P2Flux cannot refund this duplicate by itself. Nothing was sent.', 'p2flux-for-woocommerce' ) );
		}
		$hash = '' !== $hash ? $hash : (string) ( $entry['refund_tx'] ?? '' );
		$hash = P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::BASE, $hash ); // 0x form, as the order's own refund.
		if ( '' === $hash ) {
			return new WP_Error( 'p2flux_no_tx', __( 'No refund transaction has been recorded for this duplicate yet.', 'p2flux-for-woocommerce' ) );
		}
		if ( self::REFUNDED === ( $entry['status'] ?? '' ) ) {
			return array( 'status' => self::REFUNDED, 'tx_hash' => (string) $entry['refund_tx'] );
		}
		// Kept before asking: if this request dies, Re-check knows which transfer to ask about.
		self::update( $order, $key, array( 'status' => self::SENT, 'refund_tx' => $hash ) );

		$original = array(
			'intent'           => (string) $entry['intent'],
			'refund_reference' => (string) $entry['refund_reference'],
		);
		try {
			$verdict = P2Flux_WC_Client::for_object( $order )->verifyRefund( $original, (string) (int) $entry['units'], $hash );
		} catch ( \Exception $e ) {
			$code = $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException ? $e->status : '';
			if ( in_array( $code, P2Flux_WC_Refunds::NOT_THIS_REFUND, true ) ) {
				return self::mismatch( $order, $key, $code );
			}

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not confirm this refund yet. The transfer has been recorded; use Re-check in a moment.', 'p2flux-for-woocommerce' ) );
		}
		$code = (string) ( $verdict['error'] ?? $verdict['code'] ?? '' );
		if ( 'REFUND_CONFIRMING' === $code || 'CONFIRMING' === ( $verdict['status'] ?? '' ) ) {
			return array( 'status' => 'confirming', 'tx_hash' => $hash );
		}
		if ( 'REFUNDED' !== ( $verdict['status'] ?? '' ) ) {
			return self::mismatch( $order, $key, $code );
		}

		self::locked(
			$order,
			static function ( $fresh ) use ( $key, $entry, $hash ) {
				if ( self::REFUNDED === ( self::all( $fresh )[ $key ]['status'] ?? '' ) ) {
					return;
				}
				self::write( $fresh, $key, array( 'status' => self::REFUNDED, 'refund_tx' => $hash ) );
				$fresh->add_order_note(
					sprintf(
						/* translators: 1: amount, 2: USDC or USDT, 3: refund reference, 4: explorer URL. */
						__( 'P2Flux: the duplicate payment of %1$s %2$s (%3$s) was refunded, verified on chain: %4$s. The order itself is unchanged.', 'p2flux-for-woocommerce' ),
						P2Flux_WC_Money::display( (int) $entry['units'] ),
						P2Flux_WC_Networks::coin( (string) $entry['network'] ),
						(string) $entry['refund_reference'],
						P2Flux_WC_Networks::tx_url( (string) $entry['network'], (string) $fresh->get_meta( '_p2flux_env' ), $hash )
					)
				);
				$fresh->save();
			}
		);

		return array( 'status' => self::REFUNDED, 'tx_hash' => $hash );
	}

	/**
	 * Record a refund the merchant sent by hand for a duplicate P2Flux cannot refund (a duplicate subscription's first
	 * payment, a coin change). P2Flux cannot check it: the note says who recorded it and that it was not verified.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   The duplicate.
	 * @param string   $tx    The refund transaction.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function record_manual( $order, $key, $tx ) {
		$entry = self::all( $order )[ $key ] ?? null;
		if ( ! is_array( $entry ) || ! empty( $entry['refund_reference'] ) ) {
			return new WP_Error( 'p2flux_duplicate_unknown', __( 'Refund this duplicate with “Refund duplicate”: P2Flux checks that refund on chain.', 'p2flux-for-woocommerce' ) );
		}
		$network = (string) $entry['network'];
		$tx      = P2Flux_WC_Networks::tx_id( $network, $tx );
		if ( '' === $tx ) {
			return new WP_Error( 'p2flux_no_tx', __( 'That is not a transaction id.', 'p2flux-for-woocommerce' ) );
		}
		self::locked(
			$order,
			static function ( $fresh ) use ( $key, $entry, $network, $tx ) {
				if ( self::REFUNDED === ( self::all( $fresh )[ $key ]['status'] ?? '' ) ) {
					return;
				}
				self::write( $fresh, $key, array( 'status' => self::REFUNDED, 'refund_tx' => $tx, 'manual' => true ) );
				$fresh->add_order_note(
					sprintf(
						/* translators: 1: what was refunded, 2: explorer URL. */
						__( 'P2Flux: a refund of the duplicate %1$s was recorded by hand: %2$s. P2Flux did not check this transfer.', 'p2flux-for-woocommerce' ),
						'subscription' === ( $entry['kind'] ?? '' ) ? (string) $entry['subscription_id'] : (string) $entry['tx'],
						P2Flux_WC_Networks::tx_url( $network, (string) $fresh->get_meta( '_p2flux_env' ), $tx )
					),
					0,
					true
				);
				$fresh->save();
			}
		);

		return array( 'status' => self::REFUNDED );
	}

	/**
	 * A refund transfer P2Flux could not match to the duplicate: kept for a person, never recorded as a refund.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   The duplicate.
	 * @param string   $code  Protocol code.
	 * @return WP_Error
	 */
	private static function mismatch( $order, $key, $code ) {
		self::locked(
			$order,
			static function ( $fresh ) use ( $key, $code ) {
				self::write( $fresh, $key, array( 'status' => self::MISMATCH ) );
				$fresh->add_order_note(
					sprintf(
						/* translators: 1: refund reference, 2: protocol error code. */
						__( 'P2Flux could not match the refund transfer of the duplicate %1$s to that payment (%2$s). It has NOT been recorded as refunded.', 'p2flux-for-woocommerce' ),
						$key,
						'' !== $code ? $code : 'UNKNOWN'
					)
				);
				$fresh->save();
			}
		);

		return new WP_Error( 'p2flux_mismatch', __( 'That transfer does not match the duplicate payment. Nothing was recorded.', 'p2flux-for-woocommerce' ) );
	}

	/**
	 * A reservation that never became a transfer: the duplicate is due again.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   The duplicate.
	 * @return void
	 */
	private static function release( $order, $key ) {
		self::update( $order, $key, array( 'status' => self::DUE ) );
	}

	/**
	 * write(), under the duplicates lock, on the order read again: a duplicate a webhook adds meanwhile (put()) is
	 * never overwritten by this request's older copy (review 45 L4).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $key    The duplicate.
	 * @param array    $fields New values.
	 * @return void
	 */
	private static function update( $order, $key, array $fields ) {
		self::locked(
			$order,
			static function ( $fresh ) use ( $key, $fields ) {
				self::write( $fresh, $key, $fields );
			}
		);
	}

	/**
	 * Run $work( $fresh_order ) under the duplicates lock. The lock never blocks, and its holders (put(), a
	 * reservation) are short, so this asks again for up to two seconds.
	 *
	 * @param WC_Order $order Order.
	 * @param callable $work  Receives the order, read again.
	 * @return void
	 */
	private static function locked( $order, $work ) {
		$run = static function () use ( $order, $work ) {
			$fresh = wc_get_order( $order->get_id() );
			$work( $fresh ? $fresh : $order );

			return true;
		};
		for ( $try = 0; $try < 20; $try++ ) {
			if ( false !== P2Flux_WC_Lock::with( self::lock( $order ), $run ) ) {
				return;
			}
			usleep( 100000 );
		}
		// shortcut: a lock held over 2 s (a dead process; it lapses after Lock::TTL) - still written, on a fresh read.
		$run();
	}

	/**
	 * Add a duplicate once, under the order's duplicates lock, saying so on the order. With $merge, a known one gets
	 * the fields it lacked (a transaction learnt later), silently.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Key.
	 * @param array    $entry The record.
	 * @param string   $note  What the order says when it is new.
	 * @param bool     $merge Fill a known one's missing fields.
	 * @return bool False when the lock is held.
	 */
	private static function put( $order, $key, array $entry, $note, $merge = false ) {
		$done = P2Flux_WC_Lock::with(
			self::lock( $order ),
			static function () use ( $order, $key, $entry, $note, $merge ) {
				$fresh = wc_get_order( $order->get_id() );
				$fresh = $fresh ? $fresh : $order;
				$all   = self::all( $fresh );
				if ( isset( $all[ $key ] ) ) {
					$missing = $merge ? array_diff_key( $entry, $all[ $key ] ) : array();
					if ( $missing ) {
						self::write( $fresh, $key, $missing );
					}

					return true;
				}
				self::write( $fresh, $key, $entry + array( 'found' => time() ) );
				$fresh->add_order_note( $note );
				$fresh->save();
				P2Flux_WC_Logger::error( 'a duplicate payment arrived for an order', array( 'order' => $fresh->get_id() ) );

				return true;
			}
		);

		return false !== $done;
	}

	/**
	 * Change one duplicate's fields and keep the "refund due" flag in step.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $key    The duplicate.
	 * @param array    $fields New values.
	 * @return void
	 */
	private static function write( $order, $key, array $fields ) {
		$all         = self::all( $order );
		$all[ $key ] = array_merge( $all[ $key ] ?? array(), $fields, array( 'ts' => time() ) );
		$order->update_meta_data( self::META, wp_json_encode( $all ) );
		if ( self::due( $order ) ) {
			$order->update_meta_data( self::FLAG, 1 );
		} else {
			$order->delete_meta_data( self::FLAG );
		}
		$order->save();
	}

	/**
	 * The lock key for an order's duplicates.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function lock( $order ) {
		return 'dup-' . $order->get_id();
	}
}
