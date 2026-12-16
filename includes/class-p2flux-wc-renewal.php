<?php
/**
 * What a charge result means for a WooCommerce order - and nothing else.
 *
 * Pure decision logic: it reads a ChargeResult and returns what should happen. No database, no
 * network, no WooCommerce objects, so every branch is testable without a store, which matters
 * because the branches are the product. Getting `CONFIRMING` wrong emails a customer that their
 * payment failed while their money is on chain; getting `ALREADY_CHARGED` wrong marks an order paid
 * with no transaction to refund.
 *
 * Two rules run through all of it:
 *
 *   `action` classifies, `status` explains. The SDK's action is the semantic boundary the protocol
 *   guarantees, so a code this plugin has never heard of still lands in the right branch.
 *
 *   Payment proof is a transaction, not a status. CHARGED carries one. ALREADY_CHARGED and
 *   CONFIRMING do not, and both go to reconciliation instead of to payment_complete() - a period is
 *   only attributable to an order once the settlement behind it is known.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Charge outcome to order outcome.
 */
class P2Flux_WC_Renewal {

	/** Retry ladders. Bounded, because an unbounded retry is a scheduled outage. */
	const MAX_CONFIRMING  = 30;
	const MAX_TRANSIENT   = 8;
	const MAX_DUNNING     = 3;
	const MAX_RECONCILE   = 12;

	const CONFIRMING_DELAY = 60;
	const TRANSIENT_DELAY  = 900;
	const DUNNING_DELAY    = DAY_IN_SECONDS;
	const RECONCILE_DELAY  = 300;

	/**
	 * Tron: renewals held back by the network fee (or a paused relayer) are tried hourly - for at most a day, and
	 * never past the end of the billing period being collected - then a person decides.
	 */
	const MAX_FEE_WAIT   = 24;
	const FEE_WAIT_DELAY = HOUR_IN_SECONDS;
	/** Seconds before the end of the wait that the last retry must run. */
	const FEE_WAIT_MARGIN = 120;

	/**
	 * Tron answers that mean "not now, and nothing the customer can fix": the network fee, a paused relayer.
	 * RATE_LIMITED is not one: CHARGE_FAILED_* is the customer's wallet (dunning), anything else is transient.
	 */
	const TRON_WAIT_CODES = array( 'NETWORK_FEE_HIGH', 'NETWORK_FEE_ABOVE_SIGNED_MAX', 'TOKEN_FEE_ENABLED', 'RELAYER_NOT_READY' );

	/**
	 * Decide what one charge result means.
	 *
	 * @param object $result     ChargeResult from the SDK.
	 * @param array  $attempts   Counters so far: confirming, transient, dunning, reconcile.
	 * @param int    $wait_until Tron: when waiting on the network fee must stop (unix time: a day after the first
	 *                           wait, or the end of the period being collected, whichever is first). 0 = a day.
	 * @return array<string,mixed> {
	 *     @type string      $outcome      paid|reconcile|pending|failed|cancel|conflict.
	 *     @type string|null $order_status Woo status to set, or null to leave it alone.
	 *     @type string|null $collection   Collection state to move to, or null.
	 *     @type string|null $schedule     Job to schedule: recharge|reconcile, or null.
	 *     @type int         $delay        Seconds until that job.
	 *     @type string      $note         Order note. Never contains a capability.
	 *     @type bool        $notify       Whether the customer should hear about it.
	 *     @type string      $counter      Which attempt counter this outcome belongs to.
	 * }
	 */
	public static function decide( $result, array $attempts = array(), $wait_until = 0 ) {
		$status = isset( $result->status ) ? (string) $result->status : 'INTERNAL_ERROR';
		$action = isset( $result->action ) ? (string) $result->action : 'RETRY_LATER';
		$hash   = isset( $result->txHash ) ? (string) $result->txHash : '';

		$count = static function ( $kind ) use ( $attempts ) {
			return isset( $attempts[ $kind ] ) ? (int) $attempts[ $kind ] : 0;
		};
		$tron = isset( $result->network ) && 'tron' === $result->network;
		$coin = $tron ? 'USDT' : 'USDC';

		/*
		 * Tron's network fee is paid out of the renewal, up to the maximum the customer signed. When the
		 * energy costs more than that right now - or P2Flux's relayer is paused or out of energy - nothing
		 * was sent and nothing is wrong with the customer's wallet. Signing again would sign the same
		 * maximum, so NETWORK_FEE_ABOVE_SIGNED_MAX waits too. Hourly for a day, without a customer email;
		 * then the order fails and a person decides (the customer can still pay it by hand).
		 */
		$reason = isset( $result->raw['reason'] ) && is_string( $result->raw['reason'] ) ? $result->raw['reason'] : '';
		if ( $tron && 'RATE_LIMITED' === $status && 0 === strpos( $reason, 'CHARGE_FAILED_' ) ) {
			/*
			 * The last charge of this customer's wallet failed on chain (CHARGE_FAILED_ON_CHAIN, CHARGE_FAILED_TWICE): the
			 * USDT or its approval was gone. The customer's to fix, so they hear about it, as a short wallet on Base does.
			 */
			$tries = $count( 'dunning' );

			return self::outcome(
				array(
					'outcome'      => 'failed',
					'order_status' => 'failed',
					'collection'   => P2Flux_WC_Collection::DUNNING,
					'schedule'     => $tries < self::MAX_DUNNING ? 'recharge' : null,
					'delay'        => self::DUNNING_DELAY,
					'counter'      => 'dunning',
					'note'         => sprintf( 'The last USDT charge of the customer\'s wallet failed on Tron (%s): the wallet did not hold enough USDT, or its approval no longer covered the renewal. Retrying daily while the customer fixes it.', $reason ),
					'notify'       => true,
				)
			);
		}

		if ( $tron && in_array( $status, self::TRON_WAIT_CODES, true ) ) {
			// The last retry runs at least FEE_WAIT_MARGIN before the deadline (the period's end): cron can be late.
			$left = ( $wait_until > 0 ? $wait_until - time() : DAY_IN_SECONDS ) - self::FEE_WAIT_MARGIN;
			if ( $count( 'fee_wait' ) >= self::MAX_FEE_WAIT || $left < 60 ) {
				return self::outcome(
					array(
						'outcome'      => 'failed',
						'order_status' => 'failed',
						'note'         => sprintf( 'P2Flux could not collect this USDT renewal on Tron before its billing period ended, or within a day (%s): the network fee stayed above what the subscription allows, or P2Flux paused renewals. Nothing was charged. Retry it from the order, or ask the customer to pay it by hand.', $status ),
						'admin'        => true,
					)
				);
			}
			$after = isset( $result->raw['retry_after'] ) && is_numeric( $result->raw['retry_after'] ) ? (int) $result->raw['retry_after'] : self::FEE_WAIT_DELAY;

			return self::outcome(
				array(
					'outcome'  => 'pending',
					'schedule' => 'recharge',
					// Never past the end of the wait: a retry in the next period would collect the next period.
					'delay'    => min( $left, DAY_IN_SECONDS, max( 60, $after ) ),
					'counter'  => 'fee_wait',
					'note'     => in_array( $status, array( 'NETWORK_FEE_HIGH', 'NETWORK_FEE_ABOVE_SIGNED_MAX' ), true )
						? 'The Tron network fee for this renewal is above the most the subscription allows right now. Nothing was charged; P2Flux tries again when it falls.'
						: sprintf( 'P2Flux could not collect this USDT renewal right now (%s). Nothing was charged; retrying.', $status ),
				)
			);
		}

		if ( 'SUCCESS' === $action ) {
			/*
			 * CHARGED with a transaction is the only result that pays an order outright. Everything
			 * else that "succeeded" - a retry answered ALREADY_CHARGED, a charge that has not
			 * settled - proves the PERIOD was collected without naming the settlement, and an order
			 * paid without one cannot be attributed, audited or refunded. Those go to
			 * reconciliation, which recovers the exact transaction and pays the order then.
			 */
			if ( '' !== $hash && 'CHARGED' === $status ) {
				return self::outcome(
					array(
						'outcome' => 'paid',
						'note'    => 'P2Flux collected this period.',
					)
				);
			}

			return self::outcome(
				array(
					'outcome'  => 'reconcile',
					'schedule' => 'reconcile',
					'delay'    => 0,
					'counter'  => 'reconcile',
					'note'     => 'P2Flux reports this period as already collected. Recovering the transaction before marking the order paid.',
				)
			);
		}

		if ( 'WAIT' === $action ) {
			// On chain, not settled deep enough to act on. Never a failure, never a second charge,
			// and emphatically never a customer email.
			if ( $count( 'confirming' ) >= self::MAX_CONFIRMING ) {
				return self::outcome(
					array(
						'outcome' => 'reconcile',
						'schedule' => 'reconcile',
						'delay'    => self::TRANSIENT_DELAY,
						'counter'  => 'reconcile',
						'note'     => 'The charge is taking unusually long to settle. Still reconciling; no second charge will be sent.',
					)
				);
			}

			return self::outcome(
				array(
					'outcome'  => 'reconcile',
					'schedule' => 'reconcile',
					'delay'    => self::CONFIRMING_DELAY,
					'counter'  => 'confirming',
					'note'     => '' !== $hash
						? sprintf( 'P2Flux charge %s is confirming on chain.', $hash )
						: 'The P2Flux charge is confirming on chain.',
				)
			);
		}

		if ( 'CUSTOMER_ACTION_REQUIRED' === $action ) {
			if ( 'INSUFFICIENT_BALANCE' === $status ) {
				$tries = $count( 'dunning' );

				return self::outcome(
					array(
						'outcome'      => 'failed',
						'order_status' => 'failed',
						'collection'   => P2Flux_WC_Collection::DUNNING,
						'schedule'     => $tries < self::MAX_DUNNING ? 'recharge' : null,
						'delay'        => self::DUNNING_DELAY,
						'counter'      => 'dunning',
						'note'         => sprintf( 'The wallet does not hold enough %s for this renewal. Retrying daily while the customer tops up.', $coin ),
						'notify'       => true,
					)
				);
			}

			if ( 'INSUFFICIENT_ALLOWANCE' === $status && $tron ) {
				// No hosted page restores a Tron approval: the customer subscribes again (or approves USDT again in their wallet).
				return self::outcome(
					array(
						'outcome'      => 'failed',
						'order_status' => 'failed',
						'collection'   => P2Flux_WC_Collection::REAUTH_REQUIRED,
						'note'         => 'The wallet’s USDT approval no longer covers this renewal (the amount plus the network fee). The customer must authorize again before the charge can be collected.',
						'notify'       => true,
					)
				);
			}

			if ( 'INSUFFICIENT_ALLOWANCE' === $status ) {
				// Retrying cannot fix this one: the customer has to approve again. Scheduling a
				// retry would only produce the same failure on a timer.
				return self::outcome(
					array(
						'outcome'      => 'failed',
						'order_status' => 'failed',
						'collection'   => P2Flux_WC_Collection::DUNNING,
						'note'         => 'The wallet’s USDC approval no longer covers this renewal. The customer must restore it before the charge can be collected.',
						'notify'       => true,
					)
				);
			}

			// Anything else the customer alone can fix - a smart-account validator too expensive to
			// run, say. The authorization has to be replaced, so no retry is scheduled.
			return self::outcome(
				array(
					'outcome'      => 'failed',
					'order_status' => 'failed',
					'collection'   => P2Flux_WC_Collection::REAUTH_REQUIRED,
					'note'         => sprintf( 'P2Flux could not collect (%s). The customer needs to authorize again.', $status ),
					'notify'       => true,
				)
			);
		}

		if ( 'STOP_SUBSCRIPTION' === $action ) {
			return self::outcome(
				array(
					'outcome'      => 'cancel',
					'order_status' => 'cancelled',
					'collection'   => P2Flux_WC_Collection::CANCELLED,
					'note'         => 'PERMISSION_REVOKED' === $status && 'DUPLICATE_SETUP_USE' === ( $result->reason ?? null )
						// Tron (H): a second subscription of one signup. Never renewed; its first payment is the merchant's to refund.
						? 'P2Flux refused this charge: this authorization is a second subscription paid from one signup (duplicate of ' . ( $result->duplicateOf ?? '?' ) . '). It is never charged again. Refund its first payment from your Tron wallet.'
						: ( 'PERMISSION_REVOKED' === $status
						? 'The customer revoked this authorization on chain. No further charges are possible.'
						: ( 'PAYER_SANCTIONED' === $status
							? 'P2Flux cannot process payments from this customer\'s wallet (sanctions screening). No transaction was submitted and no further charges will be attempted.'
							: 'The authorization has expired. No further charges are possible.' ) ),
					'notify'       => true,
				)
			);
		}

		if ( 'INVALID_REQUEST' === $action ) {
			/*
			 * Deterministic. The stored reference is wrong for this deployment, or the request was
			 * malformed - repeating it produces the same answer forever, so nothing is scheduled and
			 * a human is told instead.
			 */
			return self::outcome(
				array(
					'outcome'      => 'failed',
					'order_status' => 'failed',
					'collection'   => P2Flux_WC_Collection::REAUTH_REQUIRED,
					'note'         => 'RECIPIENT_SANCTIONED' === $status
						? 'P2Flux cannot send payments to this store\'s receiving wallet: it is on the U.S. OFAC sanctions list. No transaction was submitted. Check the wallet in the P2Flux settings.'
						: ( 'AMOUNT_BELOW_FEES' === $status
							? 'P2Flux refused this charge: at the current P2Flux fee rates the subscription amount no longer covers the fees. No transaction was submitted, and none will be until the subscription price is raised; the customer then authorizes the new amount from their account.'
							: sprintf( 'P2Flux refused this charge as invalid (%s). Retrying cannot fix it.', $status ) ),
					'admin'        => true,
				)
			);
		}

		// RETRY_LATER, and anything unknown, which the SDK maps here on purpose.
		if ( 'NOT_DUE' === $status ) {
			// The period this renewal belongs to has not opened yet: Woo's calendar month ran ahead
			// of the contract's fixed period. Wait for the boundary rather than hammering it.
			$next = isset( $result->nextPeriodAt ) ? strtotime( (string) $result->nextPeriodAt ) : false;
			$wait = $next ? max( 60, $next - time() + 60 ) : self::TRANSIENT_DELAY;

			return self::outcome(
				array(
					'outcome'  => 'pending',
					'schedule' => 'recharge',
					'delay'    => $wait,
					'counter'  => 'transient',
					'note'     => 'Not yet due on chain; the charge is scheduled for the start of the next billing period.',
				)
			);
		}

		if ( $count( 'transient' ) >= self::MAX_TRANSIENT ) {
			return self::outcome(
				array(
					'outcome'      => 'failed',
					'order_status' => 'failed',
					'note'         => sprintf( 'P2Flux could not be reached for this renewal (%s) after repeated attempts.', $status ),
					'admin'        => true,
				)
			);
		}

		return self::outcome(
			array(
				'outcome'  => 'pending',
				'schedule' => 'recharge',
				'delay'    => self::TRANSIENT_DELAY,
				'counter'  => 'transient',
				'note'     => sprintf( 'P2Flux could not collect right now (%s). Retrying; the customer has not been charged.', $status ),
			)
		);
	}

	/**
	 * Fill in the parts of a decision the branches do not care about.
	 *
	 * @param array<string,mixed> $decision Partial decision.
	 * @return array<string,mixed>
	 */
	private static function outcome( array $decision ) {
		return array_merge(
			array(
				'outcome'      => 'pending',
				'order_status' => null,
				'collection'   => null,
				'schedule'     => null,
				'delay'        => 0,
				'counter'      => '',
				'note'         => '',
				'notify'       => false,
				'admin'        => false,
			),
			$decision
		);
	}
}
