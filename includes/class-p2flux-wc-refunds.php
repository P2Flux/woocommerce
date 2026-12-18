<?php
/**
 * Refunds: one per payment, sent from the merchant's own wallet.
 *
 * P2Flux never holds the money, so it cannot send a refund; the merchant's wallet does, and P2Flux
 * verifies that the transfer happened and matches the original settlement. Two consequences shape
 * this file.
 *
 * First, P2Flux keeps no refund history, so nothing on their side can stop a second refund. The
 * order row is the only record, which is why the refund is RESERVED before the terms are prepared:
 * a merchant who opens the refund window twice must find the second attempt already spoken for.
 *
 * Second, v1 refunds in full only. The protocol allows one partial refund - but exactly one, and a
 * merchant who refunds $5 of a $100 order to "start" has silently spent the only refund that order
 * will ever have. A full refund is the one shape that cannot surprise anyone.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * The refund flow.
 */
class P2Flux_WC_Refunds {

	const META = '_p2flux_refund';

	/** Reserved, nothing sent. */
	const RESERVED = 'reserved';
	/** The wallet broadcast a transfer. */
	const SENT = 'sent';
	/** Verified on chain and recorded in WooCommerce. */
	const REFUNDED = 'refunded';
	/** A transfer was sent that P2Flux could not match. Needs a human. */
	const MISMATCH = 'mismatch';

	/** Tron refusals that say a transfer is not this order's refund - definite, asking again changes nothing. */
	const NOT_THIS_REFUND = array( 'REFUND_TRANSACTION_MISMATCH', 'REFUND_RECORDED_ELSEWHERE', 'TRANSACTION_REVERTED', 'REFUND_AMOUNT_INVALID' );

	/** How long a reservation with no transaction stays claimed. */
	const RESERVATION_TTL = 1200;

	/** How long a wallet signature for a Tron refund may be old when it reaches the store (the API allows 5 minutes). */
	const PROOF_TTL = 240;

	/**
	 * Reserve this order's refund and get the terms for it.
	 *
	 * A USDT payment on Tron (a push payment, `p2t2`) is refunded only by its seller: the Tron API prepares
	 * it for a merchant token of the receiving wallet. The store keeps no such token. The merchant signs a
	 * message with that wallet in TronLink, in their own browser (it moves nothing); the store exchanges the
	 * signature for a token for this one request and forgets it. wallet_request() gives the message.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $proof For a Tron refund: wallet, signature, issued_at (TronLink signMessageV2).
	 * @return array<string,mixed>|WP_Error
	 */
	public static function prepare( $order, array $proof = array() ) {
		$state = self::state( $order );
		if ( in_array( $state['status'], array( self::REFUNDED, self::SENT ), true ) ) {
			return new WP_Error( 'p2flux_refunded', __( 'This payment has already been refunded, or a refund is already on its way.', 'p2flux-for-woocommerce' ) );
		}
		if ( self::MISMATCH === $state['status'] ) {
			// A transfer went out that could not be matched. A second token would let a second one
			// go out; a person sorts the first before anything else is sent.
			return new WP_Error( 'p2flux_mismatch_open', __( 'A refund transfer for this order could not be matched to the payment. Re-check it before sending another; nothing more can be prepared until then.', 'p2flux-for-woocommerce' ) );
		}
		if ( self::RESERVED === $state['status'] && ( time() - (int) $state['ts'] ) < self::RESERVATION_TTL ) {
			return new WP_Error( 'p2flux_reserved', __( 'A refund for this order was started a moment ago. Finish that one, or wait twenty minutes and try again.', 'p2flux-for-woocommerce' ) );
		}
		if ( $order->get_total_refunded() > 0 ) {
			return new WP_Error( 'p2flux_already_refunded', __( 'This order already has a refund recorded in WooCommerce.', 'p2flux-for-woocommerce' ) );
		}

		$original = self::original( $order );
		if ( is_wp_error( $original ) ) {
			return $original;
		}

		$amount = (int) $order->get_meta( '_p2flux_paid_units' );
		if ( $amount < 1 ) {
			return new WP_Error( 'p2flux_amount', __( 'The amount this order paid in USDC is not recorded, so it cannot be refunded automatically.', 'p2flux-for-woocommerce' ) );
		}
		$wallet      = self::needs_wallet( $original );
		$tron_refund = $wallet || 0 === strpos( (string) ( $original['intent'] ?? '' ), 'p2t' );
		$problem     = $wallet ? self::proof_problem( $order, $proof, self::tron_wallet( $order ) ) : null;
		if ( null !== $problem ) {
			return $problem;
		}

		// Reserve first. Preparing terms (and, on Tron, getting the token) are network calls, and a second
		// click during them would otherwise produce a second perfectly valid refund token.
		self::set_state( $order, self::RESERVED, array( 'units' => $amount ) );

		$extra = array();
		if ( $wallet ) {
			$token = self::merchant_token( $order, $proof );
			if ( is_wp_error( $token ) ) {
				self::clear( $order );
				return $token;
			}
			// For this client only: never stored, never logged.
			$extra = array( 'merchantToken' => $token );
		}

		$client = P2Flux_WC_Client::for_object( $order, $extra );
		unset( $extra, $token );

		try {
			$prepared = $client->prepareRefund( $original, (string) $amount );
		} catch ( \Exception $e ) {
			// Nothing was sent, so the reservation would only block a legitimate retry.
			self::clear( $order );
			P2Flux_WC_Logger::error( 'could not prepare a refund', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );

			if ( $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException && 'MERCHANT_TOKEN_REQUIRED' === ( $e->raw['reason'] ?? '' ) ) {
				return new WP_Error( 'p2flux_tron_wallet', __( 'P2Flux did not accept the wallet signature for this refund. Nothing was sent. Sign again with the Tron wallet this order was paid to.', 'p2flux-for-woocommerce' ) );
			}
			$by_hand = self::reference_unsupported( $e, $original );
			if ( null !== $by_hand ) {
				return $by_hand;
			}

			// P2Flux holds one open refund per payment (another amount, another screen): shown, never prepared around.
			$open = self::in_progress( $e, $tron_refund ? 'USDT' : 'USDC' );
			if ( null !== $open ) {
				return $open;
			}

			// Paid through a privacy service (Hinkal): a refund to the payer would be lost, and retrying never helps.
			if ( $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException && 'REFUND_PAYER_UNSUPPORTED' === $e->status ) {
				return new WP_Error( 'p2flux_payer_unsupported', __( 'This order was paid through a privacy service, so P2Flux cannot send a refund back to the payer. Nothing was sent. Ask the customer for a wallet address and refund it from your own wallet.', 'p2flux-for-woocommerce' ) );
			}

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not prepare this refund. Nothing was sent; please try again.', 'p2flux-for-woocommerce' ) );
		}

		$environment = (string) $order->get_meta( '_p2flux_env' );

		if ( empty( $prepared['refund_token'] ) ) {
			self::clear( $order );

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux did not return a refund session. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}

		// The same hosted page serves both networks; it reads the network from the token.
		return array(
			'url'   => P2Flux_WC_Client::checkout_url( $environment ) . '/#/refund/' . rawurlencode( (string) $prepared['refund_token'] ),
			'units' => $amount,
		) + ( $tron_refund ? array( 'network' => P2Flux_WC_Networks::TRON ) : array() );
	}

	/**
	 * Does refunding this payment need the merchant's Tron wallet to sign? A Tron push payment (`p2t2`, every
	 * Tron one-time payment the API takes since the vault path was retired) does; the older vault intents
	 * (`p2t1`) do not.
	 *
	 * @param array $original What original() returned.
	 * @return bool
	 */
	public static function needs_wallet( array $original ) {
		$intent = (string) ( $original['intent'] ?? '' );

		// A Base order's USDT payment, named by its `tron:` refund reference: the Base API asks the Tron wallet's token too.
		return ( 0 === strpos( $intent, 'p2t' ) && 0 !== strpos( $intent, 'p2t1.' ) )
			|| 0 === strpos( (string) ( $original['refund_reference'] ?? '' ), 'tron:' );
	}

	/**
	 * The store's Tron wallet that received this order's USDT: the order's own address on a Tron order, the Tron
	 * wallet of the Base intent that took USDT on a dual order. '' when none is recorded.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function tron_wallet( $order ) {
		$wallet = (string) $order->get_meta( '_p2flux_recipient' );
		if ( P2Flux_WC_Networks::valid_tron_address( $wallet ) ) {
			return $wallet;
		}
		$intent = P2Flux_WC_Intents::find( $order, (string) $order->get_meta( '_p2flux_settled_intent' ) );
		foreach ( $intent ? array( $intent ) : P2Flux_WC_Intents::all( $order ) as $item ) {
			if ( P2Flux_WC_Networks::valid_tron_address( (string) ( $item['tron_recipient'] ?? '' ) ) ) {
				return (string) $item['tron_recipient'];
			}
		}

		return '';
	}

	/**
	 * A P2Flux API from before refund references (Dec 2026) refuses the field as INVALID_REQUEST: retrying never
	 * helps, so the admin is told to refund by hand, as this plugin said before. Null for anything else.
	 *
	 * @param \Throwable $e        What prepareRefund() threw.
	 * @param array      $original What was asked about.
	 * @return WP_Error|null
	 */
	public static function reference_unsupported( $e, array $original ) {
		if ( empty( $original['refund_reference'] ) || ! $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException || 'INVALID_REQUEST' !== $e->status ) {
			return null;
		}

		return new WP_Error( 'p2flux_by_hand', __( 'P2Flux cannot refund this payment automatically yet. Nothing was sent. Refund it from your own wallet to the customer’s wallet, then record the refund by hand.', 'p2flux-for-woocommerce' ) );
	}

	/**
	 * A REFUND_IN_PROGRESS from P2Flux as a sentence for the admin: the open refund's amount, whether a refund page
	 * is sending it, and until when. Null for any other error.
	 *
	 * @param \Throwable $e    What prepareRefund() threw.
	 * @param string     $coin USDC | USDT.
	 * @return WP_Error|null
	 */
	public static function in_progress( $e, $coin ) {
		$open = \P2FluxWC\Vendor\P2Flux\P2FluxClient::refundInProgress( $e );
		if ( null === $open ) {
			return null;
		}
		$amount = isset( $open['refund_amount_units'] ) && ctype_digit( $open['refund_amount_units'] ) ? P2Flux_WC_Money::display( (int) $open['refund_amount_units'] ) . ' ' . $coin : '?';
		$until  = isset( $open['expires_at'] ) ? gmdate( 'Y-m-d H:i', max( (int) $open['expires_at'], (int) ( $open['reconcile_after'] ?? 0 ) ) ) . ' UTC' : '?';
		$sent   = isset( $open['refund_tx_id'] ) ? ' ' . sprintf(
			/* translators: %s: transaction id. */
			__( 'A transfer for it was already seen: %s. Record it with “Verify refund”, never send another.', 'p2flux-for-woocommerce' ),
			$open['refund_tx_id']
		) : '';

		return new WP_Error(
			'p2flux_refund_in_progress',
			sprintf(
				$open['reserved']
					/* translators: 1: amount and coin, 2: date and time. */
					? __( 'P2Flux already has an open refund of %1$s for this payment, and a refund page is sending it. Nothing new was prepared and nothing was sent. Wait for it to finish (at the latest %2$s), then check again.', 'p2flux-for-woocommerce' )
					/* translators: 1: amount and coin, 2: date and time. */
					: __( 'P2Flux already has an open refund of %1$s for this payment (prepared elsewhere, not sent yet). Nothing new was prepared and nothing was sent. Finish that one, or try again after %2$s.', 'p2flux-for-woocommerce' ),
				$amount,
				$until
			) . $sent
		);
	}

	/**
	 * What the merchant's Tron wallet signs to refund this order: the API's merchant-token message for the
	 * wallet the order was paid to. Moves nothing and approves nothing; its signature is good for minutes.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>|WP_Error wallet, message, issued_at.
	 */
	public static function wallet_request( $order ) {
		$original = self::original( $order );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		if ( ! self::needs_wallet( $original ) ) {
			return new WP_Error( 'p2flux_no_wallet_needed', __( 'This refund needs no wallet signature.', 'p2flux-for-woocommerce' ) );
		}

		return self::wallet_message( $order, self::tron_wallet( $order ) );
	}

	/**
	 * The merchant-token message for one of the store's Tron wallets, for TronLink to sign (moves nothing).
	 *
	 * @param WC_Order $order  Order (its environment).
	 * @param string   $wallet The Tron wallet that must sign.
	 * @return array<string,mixed>|WP_Error wallet, message, issued_at.
	 */
	public static function wallet_message( $order, $wallet ) {
		if ( ! P2Flux_WC_Networks::valid_tron_address( $wallet ) ) {
			return new WP_Error( 'p2flux_no_wallet', __( 'The Tron wallet this order was paid to is not recorded, so it cannot be refunded automatically.', 'p2flux-for-woocommerce' ) );
		}
		$environment = (string) $order->get_meta( '_p2flux_env' );
		try {
			$chain = P2Flux_WC_Client::for_object( $order )->capabilities( P2Flux_WC_Networks::TRON );
		} catch ( \Exception $e ) {
			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Nothing was sent; please try again.', 'p2flux-for-woocommerce' ) );
		}
		if ( ! isset( $chain['chain_id'] ) || ! is_int( $chain['chain_id'] ) ) {
			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Nothing was sent; please try again.', 'p2flux-for-woocommerce' ) );
		}
		$issued = time();
		$tron   = P2Flux_WC_Client::tron_api_url( $environment );

		return array(
			'wallet'    => $wallet,
			'issued_at' => $issued,
			'message'   => \P2FluxWC\Vendor\P2Flux\P2FluxClient::tronMerchantTokenMessage( $chain['chain_id'], $wallet, $issued, '' !== $tron ? $tron : P2Flux_WC_Client::api_url( $environment ) ),
		);
	}

	/**
	 * Why a wallet proof cannot be used, before any call: no signature, another wallet, too old, malformed.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $proof  wallet, signature, issued_at.
	 * @param string   $wallet_expected The Tron wallet that must have signed.
	 * @return WP_Error|null
	 */
	public static function proof_problem( $order, array $proof, $wallet_expected ) {
		$wallet    = (string) ( $proof['wallet'] ?? '' );
		$signature = (string) ( $proof['signature'] ?? '' );
		$issued    = (int) ( $proof['issued_at'] ?? 0 );
		if ( '' === $signature || $issued < 1 ) {
			return new WP_Error( 'p2flux_tron_wallet', __( 'A USDT refund on Tron is sent from your Tron wallet: sign with it in TronLink to prepare the refund. Nothing was sent.', 'p2flux-for-woocommerce' ) );
		}
		// The wallet the order was paid to, exactly (base58 is case-sensitive), and a fresh signature.
		if ( '' === (string) $wallet_expected || $wallet !== (string) $wallet_expected || abs( time() - $issued ) > self::PROOF_TTL || 1 !== preg_match( '/^(0x)?[0-9a-fA-F]{130}$/D', $signature ) ) {
			return new WP_Error( 'p2flux_tron_wallet', __( 'That signature is not from the Tron wallet this order was paid to, or it is too old. Nothing was sent; sign again.', 'p2flux-for-woocommerce' ) );
		}

		return null;
	}

	/**
	 * A merchant token for the wallet this order was paid to, from the merchant's signature. For one request.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $proof wallet, signature, issued_at.
	 * @return string|WP_Error
	 */
	public static function merchant_token( $order, array $proof ) {
		$wallet    = (string) ( $proof['wallet'] ?? '' );
		$signature = (string) ( $proof['signature'] ?? '' );
		$issued    = (int) ( $proof['issued_at'] ?? 0 );
		try {
			$issued_token = P2Flux_WC_Client::for_object( $order )->createMerchantToken(
				array(
					'wallet'    => $wallet,
					'signature' => $signature,
					'issued_at' => $issued,
				)
			);
		} catch ( \Exception $e ) {
			P2Flux_WC_Logger::error( 'tron merchant token refused', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );

			return new WP_Error( 'p2flux_tron_wallet', __( 'P2Flux did not accept the wallet signature for this refund. Nothing was sent. Sign again with the Tron wallet this order was paid to.', 'p2flux-for-woocommerce' ) );
		}

		return is_string( $issued_token['merchant_token'] ?? null ) && '' !== $issued_token['merchant_token']
			? $issued_token['merchant_token']
			: new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not prepare this refund. Nothing was sent; please try again.', 'p2flux-for-woocommerce' ) );
	}

	/**
	 * Confirm a refund transfer and record it in WooCommerce.
	 *
	 * The order is deliberate: P2Flux verifies against the chain first, and only a verified refund
	 * becomes a WooCommerce refund. A store that books the refund first and verifies later has a
	 * refunded order and, sometimes, no refund.
	 *
	 * A transaction id the merchant PASTED (a Tron refund sent by hand) is only a question: nothing is written
	 * until P2Flux says REFUNDED, and a definite "not this refund" leaves the order as it was (review 2 M2) - a
	 * typo must never lock the order's refund.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $hash   Refund transaction, or '' to re-check the stored one.
	 * @param bool     $pasted Typed in by the merchant, not reported by the refund page.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function verify( $order, $hash = '', $pasted = false ) {
		$pasted = $pasted && '' !== $hash;
		$state = self::state( $order );
		$hash  = '' !== $hash ? $hash : (string) $state['refund_tx_hash'];
		// Tron's refund page reports its transaction without 0x; it is kept in the 0x form like every other.
		if ( 1 === preg_match( '/^[0-9a-fA-F]{64}$/D', $hash ) ) {
			$hash = '0x' . strtolower( $hash );
		}

		if ( '' === $hash ) {
			return new WP_Error( 'p2flux_no_tx', __( 'No refund transaction has been recorded for this order yet.', 'p2flux-for-woocommerce' ) );
		}
		if ( self::REFUNDED === $state['status'] ) {
			return array(
				'status'  => self::REFUNDED,
				'tx_hash' => $hash,
			);
		}

		$original = self::original( $order );
		if ( is_wp_error( $original ) ) {
			return $original;
		}

		// Remember the hash before verifying: if this request dies, the "Re-check" button needs to
		// know which transfer to ask about rather than offering to send another.
		if ( ! $pasted ) {
			self::set_state( $order, self::SENT, array( 'refund_tx_hash' => $hash, 'units' => (int) $state['units'] ) );
		}

		$client = P2Flux_WC_Client::for_object( $order );
		$units  = (int) $state['units'] > 0 ? (int) $state['units'] : (int) $order->get_meta( '_p2flux_paid_units' );
		$tron   = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_order( $order );

		try {
			$verdict = $client->verifyRefund( $original, (string) $units, $hash );
		} catch ( \Exception $e ) {
			$code = $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException ? $e->status : '';
			if ( $tron && in_array( $code, self::NOT_THIS_REFUND, true ) ) {
				if ( $pasted ) {
					return new WP_Error( 'p2flux_not_this_refund', __( 'That transaction is not this order’s refund (another amount, another payment, or it failed). Nothing was recorded. Check the transaction id.', 'p2flux-for-woocommerce' ) );
				}

				return self::mismatch( $order, $hash, $units, $code );
			}
			if ( $pasted ) {
				return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not check that transaction right now. Nothing was recorded; try again in a moment.', 'p2flux-for-woocommerce' ) );
			}

			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not confirm this refund yet. The transfer has been recorded; use Re-check in a moment.', 'p2flux-for-woocommerce' ) );
		}

		$status = isset( $verdict['status'] ) ? (string) $verdict['status'] : '';
		$code   = isset( $verdict['error'] ) ? (string) $verdict['error'] : ( isset( $verdict['code'] ) ? (string) $verdict['code'] : '' );

		if ( 'REFUND_CONFIRMING' === $code ) {
			return array(
				'status'  => 'confirming',
				'tx_hash' => $hash,
			);
		}

		if ( 'REFUNDED' !== $status && $pasted ) {
			return new WP_Error( 'p2flux_not_this_refund', __( 'That transaction is not this order’s refund (another amount, another payment, or it failed). Nothing was recorded. Check the transaction id.', 'p2flux-for-woocommerce' ) );
		}
		if ( 'REFUNDED' !== $status ) {
			return self::mismatch( $order, $hash, $units, $code );
		}

		// Verified. Book it exactly once: a second verification of the same transfer - two admins,
		// a double click - must not create a second WooCommerce refund for one USDC transfer. The
		// re-read and the booking are one step, under the order's refund lock.
		$booked = P2Flux_WC_Lock::with(
			'refund-' . $order->get_id(),
			static function () use ( $order, $hash, $units ) {
				$fresh = wc_get_order( $order->get_id() );
				if ( ! $fresh || self::REFUNDED === self::state( $fresh )['status'] || $fresh->get_total_refunded() > 0 ) {
					return true;
				}

				$network = P2Flux_WC_Networks::of_order( $order );

				wc_create_refund(
					array(
						'order_id' => $order->get_id(),
						'amount'   => $order->get_total(),
						'reason'   => sprintf(
							P2Flux_WC_Networks::TRON === $network
								/* translators: %s: transaction URL. */
								? __( 'Refunded in USDT via P2Flux: %s', 'p2flux-for-woocommerce' )
								/* translators: %s: transaction URL. */
								: __( 'Refunded in USDC via P2Flux: %s', 'p2flux-for-woocommerce' ),
							P2Flux_WC_Networks::tx_url( $network, (string) $order->get_meta( '_p2flux_env' ), $hash )
						),
						// The money already moved, from the merchant's own wallet. Asking the gateway to
						// send it would either fail or send it twice.
						'refund_payment' => false,
					)
				);

				self::set_state( $order, self::REFUNDED, array( 'refund_tx_hash' => $hash, 'units' => $units ) );

				return true;
			}
		);

		// Another request is booking it right now: the page asks again and finds it refunded.
		return array(
			'status'  => false === $booked ? 'confirming' : self::REFUNDED,
			'tx_hash' => $hash,
		);
	}

	/**
	 * A transfer P2Flux could not match to the payment: kept for a person, never recorded as a refund.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $hash  The transfer.
	 * @param int      $units Refund amount.
	 * @param string   $code  Protocol code.
	 * @return WP_Error
	 */
	private static function mismatch( $order, $hash, $units, $code ) {
		self::set_state( $order, self::MISMATCH, array( 'refund_tx_hash' => $hash, 'units' => $units ) );
		$order->add_order_note(
			sprintf(
				/* translators: 1: protocol error code. */
				__( 'P2Flux could not match this refund transfer to the original payment (%s). It has NOT been recorded as a refund.', 'p2flux-for-woocommerce' ),
				'' !== $code ? $code : 'UNKNOWN'
			)
		);
		$order->save();

		return new WP_Error( 'p2flux_mismatch', __( 'That transfer does not match the original payment. Nothing was recorded.', 'p2flux-for-woocommerce' ) );
	}

	/**
	 * What P2Flux needs to identify the payment being refunded.
	 *
	 * For a subscription charge this is the authorization that collected it - the one recorded on
	 * the order, never whichever is current, because a customer may have re-authorized since.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function original( $order ) {
		$hash = (string) $order->get_meta( '_p2flux_tx_hash' );
		if ( '' === $hash ) {
			return new WP_Error(
				'p2flux_no_settlement',
				__( 'This order’s settlement transaction is not known yet, so there is nothing to refund against. Use “Recover transaction” first.', 'p2flux-for-woocommerce' )
			);
		}

		$auth_id = (string) $order->get_meta( '_p2flux_auth_id' );
		$why_not = self::tron_unsupported( $order );
		if ( null !== $why_not ) {
			return $why_not;
		}

		if ( '' !== $auth_id ) {
			$subscription = self::subscription_for( $order );
			if ( ! $subscription ) {
				return new WP_Error( 'p2flux_no_subscription', __( 'The subscription this payment belongs to could not be found.', 'p2flux-for-woocommerce' ) );
			}

			$capability = P2Flux_WC_Auth_History::capability( $subscription, $auth_id );
			if ( null === $capability ) {
				return new WP_Error( 'p2flux_no_capability', __( 'The authorization that collected this payment could not be read.', 'p2flux-for-woocommerce' ) );
			}

			return array(
				'subscription' => $capability,
				'tx_hash'      => $hash,
				'period_index' => (int) $order->get_meta( '_p2flux_period_index' ),
			);
		}

		$intent = (string) $order->get_meta( '_p2flux_settled_intent' );
		if ( '' === $intent ) {
			return new WP_Error( 'p2flux_no_intent', __( 'The payment intent that settled this order is not recorded.', 'p2flux-for-woocommerce' ) );
		}

		// A Base order paid in USDT on Tron (backend A): named by its refund reference, refunded through the Base API.
		if ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_order( $order ) && 0 !== strpos( $intent, 'p2t' ) ) {
			$reference = self::refund_reference( $order );
			if ( '' === $reference ) {
				return new WP_Error( 'p2flux_tron_dual_refund', __( 'The USDT payment of this order is not recorded well enough to refund it through P2Flux. Nothing was sent. Refund it from your own Tron wallet to the customer’s wallet, then record the refund in WooCommerce by hand.', 'p2flux-for-woocommerce' ) );
			}

			return array(
				'intent'           => $intent,
				'refund_reference' => $reference,
			);
		}

		return array(
			'intent'  => $intent,
			'tx_hash' => $hash,
		);
	}

	/**
	 * The refund reference of the payment that settled this order: as P2Flux gave it, else built from the
	 * Tron transaction (`tron:<id>`, an order settled before the API named it). P2Flux checks it against its own
	 * records of the order before preparing anything. '' when neither exists.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function refund_reference( $order ) {
		$stored = (string) $order->get_meta( '_p2flux_refund_reference' );
		if ( 1 === preg_match( '/^(base:0x|tron:)[0-9a-f]{64}$/D', $stored ) ) {
			return $stored;
		}
		$tx = P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) $order->get_meta( P2Flux_WC_Networks::TX_ID_META ) );

		return P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_order( $order ) && '' !== $tx ? 'tron:' . $tx : '';
	}

	/**
	 * Why P2Flux cannot refund this USDT payment yet, or null when it can (or the order is not Tron).
	 *
	 * A subscription charge on Tron: the Tron API has no refund for subscription payments (Base has one - a
	 * parity gap, reported). Nothing is reserved and nothing is recorded: the merchant refunds from their Tron
	 * wallet, and records it in WooCommerce by hand. (A Base order paid in USDT is refunded through the Base API
	 * by its refund reference since backend A.)
	 *
	 * @param WC_Order $order Order.
	 * @return WP_Error|null
	 */
	public static function tron_unsupported( $order ) {
		if ( P2Flux_WC_Networks::TRON !== P2Flux_WC_Networks::of_order( $order ) ) {
			return null;
		}
		if ( '' !== (string) $order->get_meta( '_p2flux_auth_id' ) ) {
			return new WP_Error( 'p2flux_tron_subscription_refund', __( 'P2Flux cannot refund a USDT subscription payment on Tron yet. Nothing was sent. Refund it from your own Tron wallet to the customer’s wallet, then record the refund in WooCommerce by hand.', 'p2flux-for-woocommerce' ) );
		}
		return null;
	}

	/**
	 * Current refund state for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>
	 */
	public static function state( $order ) {
		$stored = $order->get_meta( self::META );
		if ( is_string( $stored ) && '' !== $stored ) {
			$stored = json_decode( $stored, true );
		}

		return array_merge(
			array(
				'status'         => '',
				'units'          => 0,
				'refund_tx_hash' => '',
				'ts'             => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Write refund state.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status New status.
	 * @param array    $extra  units, refund_tx_hash.
	 * @return void
	 */
	private static function set_state( $order, $status, array $extra = array() ) {
		$state = array_merge(
			self::state( $order ),
			$extra,
			array(
				'status' => $status,
				'ts'     => time(),
			)
		);

		$order->update_meta_data( self::META, wp_json_encode( $state ) );
		$order->save();
	}

	/**
	 * Drop a reservation that never became a transfer.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function clear( $order ) {
		$order->delete_meta_data( self::META );
		$order->save();
	}

	/**
	 * The subscription an order belongs to.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Subscription|null
	 */
	private static function subscription_for( $order ) {
		return P2Flux_WC_Subscriptions::for_order( $order );
	}
}
