<?php
/**
 * Background work: bounded, per order, and always re-reading state before acting.
 *
 * Four jobs, and every one of them is a question rather than an instruction. A queued job carries no
 * authority - by the time it runs the order may be paid, the subscription cancelled, the customer
 * may have paid by hand - so each handler loads current state and decides again. A worker that acts
 * on what was true when it was scheduled is the mechanism behind every "why was I charged after I
 * cancelled" story.
 *
 * There is no per-minute sweep. Recovery is scheduled per order at a handful of points and then
 * stops; the daily sweep exists only as reconciliation for orders whose jobs were lost with a
 * database restore, and it schedules work rather than doing it.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Action Scheduler jobs.
 */
class P2Flux_WC_Jobs {

	const GROUP = 'p2flux';

	const RECHARGE  = 'p2flux_wc_recharge';
	const RECONCILE = 'p2flux_wc_reconcile';
	const RECOVER   = 'p2flux_wc_recover_order';
	const SWEEP     = 'p2flux_wc_sweep';

	/** When a one-time order is asked about, if its callback never arrived. */
	const RECOVERY_OFFSETS = array( 900, 3600, 21600, 86400, 172800 );

	/** After the setup's expiry, how long an unreported Tron signup waits before it is cancelled. */
	const ABANDON_AFTER = 7 * DAY_IN_SECONDS;

	/** How many times a reconciliation may look before a human is asked. */
	const MAX_RECONCILE = 12;

	/** The plugin version whose jobs were last checked by after_update(). */
	const CHECKED_OPTION = 'p2flux_wc_jobs_checked';

	/**
	 * Register the handlers.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::RECHARGE, array( __CLASS__, 'recharge' ) );
		add_action( self::RECONCILE, array( __CLASS__, 'reconcile' ) );
		add_action( self::RECOVER, array( __CLASS__, 'recover_order' ) );
		add_action( self::SWEEP, array( __CLASS__, 'sweep' ) );

		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SWEEP, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::SWEEP, array(), self::GROUP );
		}

		if ( function_exists( 'as_schedule_single_action' ) && defined( 'P2FLUX_WC_VERSION' ) && P2FLUX_WC_VERSION !== get_option( self::CHECKED_OPTION ) ) {
			update_option( self::CHECKED_OPTION, P2FLUX_WC_VERSION );
			self::after_update();
		}
	}

	/**
	 * Once per plugin version: jobs an earlier version lost or stopped making. Every reconciling order, of
	 * any age (the daily sweep looks back a week), gets a reconcile job if it has none, and native
	 * schedules get theirs.
	 *
	 * @return void
	 */
	public static function after_update() {
		$orders = wc_get_orders(
			array(
				'payment_method' => 'p2flux',
				// As the daily sweep: an order someone cancelled or refunded is theirs to decide, not a job's.
				'status'         => array( 'pending', 'on-hold', 'failed' ),
				'limit'          => 500,
				'return'         => 'ids',
				// meta_key/meta_value, not meta_query: the legacy (posts) order store drops meta_query without a word.
				'meta_key'       => '_p2flux_reconciling', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- once per plugin version.
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$spread = 0;
		foreach ( $orders as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && $order->get_meta( '_p2flux_reconciling' ) && ! $order->is_paid() && 0 === self::pending_at( self::RECONCILE, array( (int) $order_id ) ) ) {
				// Spread out: one API call each, and there may be many after a long-broken queue.
				self::schedule( 'reconcile', $order_id, 10 * $spread++ );
			}
		}

		if ( class_exists( 'P2Flux_WC_Native_Scheduler' ) ) {
			P2Flux_WC_Native_Scheduler::sweep();
		}
	}

	/**
	 * Schedule one job for one order.
	 *
	 * @param string $what     'recharge' | 'reconcile' | 'recover'.
	 * @param int    $order_id Order.
	 * @param int    $delay    Seconds from now.
	 * @return void
	 */
	public static function schedule( $what, $order_id, $delay = 0 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$hook = 'recharge' === $what ? self::RECHARGE : ( 'reconcile' === $what ? self::RECONCILE : self::RECOVER );
		$args = array( (int) $order_id );

		// One pending job per order per kind: a retry ladder that schedules itself twice halves its
		// own interval every round. But a request for SOONER wins: a day-long dunning wait must not
		// swallow the sixty-second retry a period boundary asked for.
		$when    = time() + max( 0, (int) $delay );
		$pending = self::pending_at( $hook, $args );
		if ( $pending > 0 ) {
			if ( $pending <= $when + 5 ) {
				return;
			}
			as_unschedule_all_actions( $hook, $args, self::GROUP );
		}

		as_schedule_single_action( $when, $hook, $args, self::GROUP );
	}

	/**
	 * When the earliest PENDING job of this kind runs: unix seconds, or 0 when there is none.
	 *
	 * Only pending counts. Action Scheduler's as_has_scheduled_action() and as_next_scheduled_action()
	 * also count the action that is running right now, so a job asking for its own follow-up (a
	 * reconcile still confirming, a renewal moving the schedule on) found itself and scheduled nothing.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 * @return int
	 */
	public static function pending_at( $hook, array $args ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$found = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'orderby'  => 'date',
				'order'    => 'ASC',
				'per_page' => 1,
			),
			'objects'
		);
		$action = $found ? reset( $found ) : null;
		if ( ! is_object( $action ) ) {
			return 0;
		}
		$schedule = is_callable( array( $action, 'get_schedule' ) ) ? $action->get_schedule() : null;
		$date     = $schedule && is_callable( array( $schedule, 'get_date' ) ) ? $schedule->get_date() : null;

		// A pending job without a date runs as soon as possible.
		return $date ? max( 1, (int) $date->getTimestamp() ) : 1;
	}

	/**
	 * Drop every pending job for an order.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function unschedule_order( $order_id ) {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		foreach ( array( self::RECHARGE, self::RECONCILE, self::RECOVER ) as $hook ) {
			as_unschedule_all_actions( $hook, array( (int) $order_id ), self::GROUP );
		}
	}

	/**
	 * Drop every pending job for every order of a subscription.
	 *
	 * Called when a subscription is cancelled or suspended, so a retry queued minutes ago cannot
	 * fire against a decision a human has since made.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return void
	 */
	public static function unschedule_subscription( $subscription ) {
		foreach ( $subscription->get_related_orders( 'ids' ) as $order_id ) {
			self::unschedule_order( $order_id );
		}

		P2Flux_WC_Subscriptions::unschedule( $subscription );
	}

	/**
	 * Try a renewal charge again.
	 *
	 * @param int $order_id Renewal order.
	 * @return void
	 */
	public static function recharge( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() || $order->get_meta( '_p2flux_manual_paid' ) ) {
			return;
		}

		// A renewal order, or a parent order whose first charge is being retried.
		$subscription = self::subscription_for( $order );
		if ( ! $subscription ) {
			return;
		}

		$outcome = P2Flux_WC_Charger::collect( P2Flux_WC_Subscriptions::ref( $subscription ), $order->get_id() );

		if ( 'busy' === $outcome['status'] ) {
			// Another worker holds the lock. Come back after it has finished rather than waiting.
			self::schedule( 'recharge', $order_id, 60 );
		}
	}

	/**
	 * Find the settlement behind a period the contract says was collected.
	 *
	 * This is what stands between `ALREADY_CHARGED` and an order that is paid but unattributable.
	 * Until the exact transaction is known the order stays unpaid, because a payment nobody can
	 * point at cannot be audited or refunded.
	 *
	 * @param int $order_id Order awaiting reconciliation.
	 * @return void
	 */
	public static function reconcile( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}

		$auth_id = (string) $order->get_meta( '_p2flux_auth_id' );
		$period  = $order->get_meta( '_p2flux_period_index' );
		if ( '' === $auth_id || '' === $period ) {
			return;
		}
		$period = (int) $period;

		$subscription = self::subscription_for( $order );
		if ( ! $subscription ) {
			return;
		}

		// Ownership first: a settlement pays the order that owns its period, and no other.
		if ( ! P2Flux_WC_Periods::owned_by( $auth_id, $period, $order->get_id() ) ) {
			P2Flux_WC_Logger::error( 'reconciliation stopped: another order owns this period', array( 'order' => $order_id, 'period' => $period ) );
			return;
		}

		$capability = P2Flux_WC_Auth_History::capability( $subscription, $auth_id );
		$record     = P2Flux_WC_Auth_History::get( $subscription, $auth_id );
		if ( null === $capability || null === $record ) {
			return;
		}

		$attempts = P2Flux_WC_Collection::bump( $subscription, 'reconcile' );
		$client   = P2Flux_WC_Client::for_environment( isset( $record['environment'] ) ? $record['environment'] : P2Flux_WC_Client::current_environment() );
		$hint     = P2Flux_WC_Charger::hint_for( $order, $period );

		if ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $record ) ) {
			self::reconcile_tron( $order, $subscription, $record, $period, $client, $capability, $attempts );
			return;
		}

		try {
			$found = $client->recoverCharge( $capability, $period, $hint );
		} catch ( \Exception $e ) {
			// RECOVERY_UNAVAILABLE, an unreachable API: all retryable, none of them a verdict.
			P2Flux_WC_Logger::log( 'settlement recovery unavailable', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
			if ( $attempts < self::MAX_RECONCILE ) {
				self::schedule( 'reconcile', $order_id, HOUR_IN_SECONDS );
			} else {
				self::needs_attention( $order, __( 'P2Flux: this period was collected but its transaction could not be recovered automatically. Use the P2Flux box on this order to try again.', 'p2flux-for-woocommerce' ) );
			}
			return;
		}
		unset( $capability );

		if ( empty( $found['found'] ) ) {
			/*
			 * The contract said this period was collected and its own log has no settlement for it.
			 * Suspicious rather than impossible - a boundary the clock disagreed about, a period
			 * that was skipped - so it is retried a bounded number of times and then handed to a
			 * human, never resolved by guessing.
			 */
			if ( $attempts < self::MAX_RECONCILE ) {
				self::schedule( 'reconcile', $order_id, self::backoff( $attempts ) );
			} else {
				self::needs_attention( $order, __( 'P2Flux: no settlement could be found for this billing period. Please check the subscription before treating this renewal as paid.', 'p2flux-for-woocommerce' ) );
			}
			return;
		}

		$mismatch = self::settlement_mismatch( $found, $record, $auth_id, $period );
		if ( null !== $mismatch ) {
			// Never mutate payment state on a settlement that contradicts the order it claims to
			// pay: that is how one payment ends up marking the wrong order paid.
			$order->update_meta_data( '_p2flux_recover_mismatch', $mismatch );
			$order->save();
			/* translators: %s: mismatch reason. */
			self::needs_attention( $order, sprintf( __( 'P2Flux: a recovered settlement did not match this order (%s). Nothing was changed.', 'p2flux-for-woocommerce' ), $mismatch ) );
			P2Flux_WC_Logger::error( 'recovered settlement mismatch', array( 'order' => $order_id, 'reason' => $mismatch ) );
			return;
		}

		P2Flux_WC_Periods::set_state( $auth_id, $period, P2Flux_WC_Periods::SETTLED, array( 'tx_hash' => $found['tx_hash'] ) );
		// No merchant_ref here: recoverCharge() cannot send one, so the API echoes the subscription's own
		// (the signup order's number), which is not this renewal's.
		P2Flux_WC_Charger::mark_paid( $order, $record, $period, (string) $found['tx_hash'], null );
		P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::NORMAL, array( 'renewal_order_id' => 0 ) );
	}

	/**
	 * Reconcile a Tron period. Tron has no settlement search: the subscription's status on chain says
	 * whether the period was collected, and the transaction is the one the charge named (or the webhook
	 * reported). A period the chain shows uncollected after a while was not collected - the charge
	 * failed on chain - and is handed back to the charger: the contract collects a period at most once,
	 * so a second attempt can never take it twice.
	 *
	 * @param WC_Order $order        Order.
	 * @param object   $subscription Subscription.
	 * @param array    $record       Authorization record.
	 * @param int      $period       Period index.
	 * @param object   $client       Client.
	 * @param string   $capability   Decrypted capability.
	 * @param int      $attempts     Reconcile attempts so far, this one included.
	 * @return void
	 */
	private static function reconcile_tron( $order, $subscription, array $record, $period, $client, $capability, $attempts ) {
		$order_id = $order->get_id();
		try {
			$status = $client->status( $capability );
		} catch ( \Exception $e ) {
			P2Flux_WC_Logger::log( 'tron status unavailable', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
			if ( $attempts < self::MAX_RECONCILE ) {
				self::schedule( 'reconcile', $order_id, self::backoff( $attempts ) );
			} else {
				self::needs_attention( $order, __( 'P2Flux: this USDT billing period could not be checked on Tron. Use the P2Flux box on this order to try again.', 'p2flux-for-woocommerce' ) );
			}
			return;
		}

		$auth_id = (string) $record['id'];
		$last    = isset( $status['last_charged_period'] ) && is_numeric( $status['last_charged_period'] ) ? (int) $status['last_charged_period'] : null;
		/*
		 * The chain keeps only the last period collected, not each one, and renewals never catch up: period N can be
		 * uncollected while N+1 was collected. So a period counts as paid only when it IS the last one collected (or
		 * period 0, which is paid at signing). A later period collected proves nothing about this one: a person decides.
		 */
		if ( null !== $last && $last > (int) $period && (int) $period > 0 ) {
			$order->delete_meta_data( '_p2flux_reconciling' );
			$order->save();
			self::needs_attention(
				$order,
				sprintf(
					/* translators: 1: this billing period, 2: the last period collected. */
					__( 'P2Flux: Tron shows a later billing period (%2$d) collected, but cannot prove that this one (%1$d) was. The order was NOT marked paid. Check the subscription’s transactions on tronscan.org before treating it as paid.', 'p2flux-for-woocommerce' ),
					(int) $period,
					$last
				)
			);
			return;
		}
		if ( null !== $last && ( $last === (int) $period || ( 0 === (int) $period && $last >= 0 ) ) ) {
			$row = P2Flux_WC_Periods::get( $auth_id, $period );
			$tx  = $row && ! empty( $row['tx_hash'] ) ? (string) $row['tx_hash'] : ( 0 === (int) $period && ! empty( $record['first_tx'] ) ? '0x' . $record['first_tx'] : '' );
			P2Flux_WC_Periods::set_state( $auth_id, $period, P2Flux_WC_Periods::SETTLED, '' !== $tx ? array( 'tx_hash' => $tx ) : array() );
			P2Flux_WC_Charger::mark_paid( $order, $record, $period, $tx, null );
			P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::NORMAL, array( 'renewal_order_id' => 0 ) );
			return;
		}

		// A charge that is still settling is minutes on Tron; three looks is well past that.
		if ( (int) $period > 0 && $attempts >= 3 ) {
			P2Flux_WC_Periods::set_state( $auth_id, $period, P2Flux_WC_Periods::CLAIMED );
			$order->delete_meta_data( '_p2flux_reconciling' );
			$order->add_order_note( __( 'P2Flux: the USDT charge for this billing period did not complete on Tron. Nothing was collected; the renewal is tried again.', 'p2flux-for-woocommerce' ) );
			$order->save();
			P2Flux_WC_Collection::reset( $subscription, 'reconcile' );
			self::schedule( 'recharge', $order_id, P2Flux_WC_Renewal::CONFIRMING_DELAY );
			return;
		}
		if ( $attempts < self::MAX_RECONCILE ) {
			self::schedule( 'reconcile', $order_id, self::backoff( $attempts ) );
		} else {
			self::needs_attention( $order, __( 'P2Flux: Tron does not show this billing period as paid. Please check the subscription before treating this order as paid.', 'p2flux-for-woocommerce' ) );
		}
	}

	/**
	 * A Tron subscription signup whose setup expired and that P2Flux never confirmed: the customer may have paid
	 * the first period (it is paid when signing) and the store was never told. Said on the order once and handed
	 * to a person (the admin notice lists it); never cancelled automatically. True when the order is such a signup.
	 *
	 * @param WC_Order $order Unpaid order.
	 * @return bool
	 */
	public static function flag_tron_signup( $order ) {
		// A dual signup (P2F-DUAL-SUB-001) too: until its event arrives, a Tron signup paid when signing is possible.
		if ( $order->is_paid() || ( P2Flux_WC_Networks::TRON !== (string) $order->get_meta( P2Flux_WC_Networks::PAID_META ) && ! $order->get_meta( P2Flux_WC_Networks::DUAL_META ) ) ) {
			return false;
		}
		$expires = (int) $order->get_meta( '_p2flux_expires_at' );
		if ( ! $expires || time() < $expires ) {
			return false;
		}
		$subscription = P2Flux_WC_Subscriptions::for_order( $order );
		if ( ! $subscription || P2Flux_WC_Auth_History::active( $subscription ) ) {
			return false;
		}
		if ( ! $order->get_meta( '_p2flux_setup_unconfirmed' ) ) {
			$order->update_meta_data( '_p2flux_setup_unconfirmed', time() );
			$order->save();
			self::needs_attention( $order, __( 'P2Flux: this USDT subscription signup expired and P2Flux never reported it. A customer who signed it paid the first period at once, so this order is kept for a week before it is cancelled. If the customer says they paid, use “Check again” in the P2Flux box, or find the payment in P2Flux; otherwise cancel the order.', 'p2flux-for-woocommerce' ) );
		}

		return true;
	}

	/**
	 * A Tron signup still unreported a week after its setup expired, and nothing else for a person on it (review 2
	 * L4): abandoned. The store cannot read a signed setup itself, so a week is the bound.
	 *
	 * @param WC_Order $order Unpaid order.
	 * @return bool
	 */
	public static function abandoned_tron_signup( $order ) {
		if ( ! self::flag_tron_signup( $order ) || time() < (int) $order->get_meta( '_p2flux_expires_at' ) + self::ABANDON_AFTER ) {
			return false;
		}
		foreach ( array( '_p2flux_orphan_setup', '_p2flux_tron_unsettled', '_p2flux_other_network_unseen', '_p2flux_period_passed', '_p2flux_setup_paid' ) as $other ) {
			if ( $order->get_meta( $other ) ) {
				return false;
			}
		}
		// Last, so it is asked once per order about to be cancelled: did P2Flux see this signup paid (backend D)?
		$outcome = self::setup_outcome( $order );
		if ( null === $outcome ) {
			return false; // Not knowing is not "not paid": asked again at the next look.
		}
		if ( ! empty( $outcome['subscribed'] ) ) {
			self::paid_unreported( $order, $outcome );
			return false;
		}

		return true;
	}

	/**
	 * What P2Flux says became of this order's Tron setup, by its setup token (backend D, read only, no merchant
	 * token). Duplicate subscriptions it lists are recorded for a refund on the way. It never returns the
	 * subscription's capability: that comes only with `subscription.created` (redeliver_tron_signup()).
	 *
	 * @param WC_Order    $order        The signup order.
	 * @param object|null $subscription Its subscription, when the caller has it.
	 * @return array<string,mixed>|null The answer; array() when there is nothing to ask or the API cannot say (no Tron
	 *                                  setup, an API without the read, a setup it refuses); null when it could not
	 *                                  be asked just now.
	 */
	public static function setup_outcome( $order, $subscription = null ) {
		$subscription = $subscription ? $subscription : P2Flux_WC_Subscriptions::for_order( $order );
		$pending      = $subscription ? P2Flux_WC_Auth_History::pending( $subscription, true ) : null;
		$token        = self::tron_setup_token( $pending );
		if ( '' === $token ) {
			return array();
		}
		$dual = P2Flux_WC_Networks::is_dual( $pending );
		try {
			$outcome = P2Flux_WC_Client::for_environment( (string) $pending['environment'] )->subscriptionBySetup( $token );
		} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
			P2Flux_WC_Logger::log( 'tron setup outcome unavailable', array( 'order' => $order->get_id(), 'error' => $e->status ) );

			// A dual setup's Tron side is asked only because a paid signup is possible: an answer that is not one is unknown.
			return $dual || in_array( $e->status, array( 'NETWORK_ERROR', 'RPC_ERROR', 'RATE_LIMITED', 'INTERNAL_ERROR' ), true ) ? null : array();
		} catch ( \Exception $e ) {
			return $dual ? null : array();
		}
		$original = is_array( $outcome['first_charge'] ?? null ) ? $outcome['first_charge'] : array();
		foreach ( is_array( $outcome['duplicates'] ?? null ) ? $outcome['duplicates'] : array() as $duplicate ) {
			$first = is_array( $duplicate['first_charge'] ?? null ) ? $duplicate['first_charge'] : array();
			if ( is_array( $duplicate ) && 'pending' !== ( $duplicate['state'] ?? '' ) ) {
				P2Flux_WC_Duplicates::subscription(
					$order,
					array(
						'subscription_id' => $duplicate['subscription_id'] ?? '',
						'duplicate_of'    => $duplicate['duplicate_of'] ?? ( $outcome['subscription_id'] ?? '' ),
						'payer'           => $duplicate['payer'] ?? null,
						'tx'              => $first['tx_id'] ?? '',
						'net'             => $first['net'] ?? null,
						'amount'          => $first['amount'] ?? null,
						'original_tx'     => $original['tx_id'] ?? '',
					)
				);
			}
		}

		return $outcome;
	}

	/**
	 * May this order get a NEW Tron setup in place of its earlier one? Never while the earlier one is already PAID
	 * (its details lost on the way): a replacement would charge the customer twice (senior round 2, item 2). A
	 * customer who switched wallets before paying gets the new setup. Not knowing is not "unpaid": try later.
	 *
	 * @param WC_Order $order        The signup order.
	 * @param object   $subscription Its subscription.
	 * @return true|WP_Error
	 */
	public static function may_replace_tron_setup( $order, $subscription ) {
		$earlier = P2Flux_WC_Auth_History::pending( $subscription, true );
		if ( '' === self::tron_setup_token( $earlier ) ) {
			return true;
		}
		$outcome = self::setup_outcome( $order, $subscription );
		if ( null === $outcome ) {
			return new WP_Error( 'p2flux_unavailable', __( 'P2Flux could not be reached. Please try again in a moment.', 'p2flux-for-woocommerce' ) );
		}
		if ( ! empty( $outcome['subscribed'] ) ) {
			self::paid_unreported( $order, $outcome );

			return new WP_Error( 'p2flux_already_subscribed', __( 'Your subscription for this order is already paid. The store is activating it - do not pay again.', 'p2flux-for-woocommerce' ) );
		}

		return true;
	}

	/**
	 * Base item H: a Base setup is taken by the first wallet that signs it (the same wallet again gets its own
	 * subscription back; another wallet gets SETUP_ALREADY_USED / SETUP_USED_BY_OTHER_WALLET, and the hosted page sends
	 * the customer back to the store). The pay page re-offers its order's setup for about 15 minutes, so a customer
	 * whose wallet window closed without a result asks for a fresh one here before the next window opens.
	 *
	 * Never a second charge for an order that is paid or already authorized: those get no new setup. A new setup
	 * replaces the pending one, so the store keeps one subscription per order (Activation stores only a capability
	 * of the pending setup, and only while none is active); an earlier wallet's signature whose hand-off arrives
	 * later is then not stored and never charged (Base subscriptions are charged only by this store).
	 *
	 * @param WC_Order $order        The signup order.
	 * @param object   $subscription Its subscription (or null).
	 * @return string|WP_Error 'fresh' (make a new setup), 'keep' (a Tron setup: its own reservation rules,
	 *                         may_replace_tron_setup()), 'collect' (authorized: collect the first payment).
	 */
	public static function base_retry( $order, $subscription ) {
		if ( ! $subscription ) {
			return new WP_Error( 'p2flux_setup', __( 'This authorization link has expired. Please start the subscription again from the checkout.', 'p2flux-for-woocommerce' ) );
		}
		if ( P2Flux_WC_Auth_History::active( $subscription ) ) {
			return 'collect';
		}
		if ( P2Flux_WC_Charger::settled( $order ) ) {
			return new WP_Error( 'p2flux_paid', __( 'This order is already paid. Do not pay again.', 'p2flux-for-woocommerce' ) );
		}
		// What the charger would refuse is never offered a new signature: a cancelled order or subscription, another method.
		if ( ! $order->needs_payment() || 'p2flux' !== $order->get_payment_method()
			|| true !== P2Flux_WC_Collection::may_charge( $subscription->get_status(), P2Flux_WC_Collection::get( $subscription ) ) ) {
			return new WP_Error( 'p2flux_closed', __( 'This order can no longer be paid here. Please start again from the checkout.', 'p2flux-for-woocommerce' ) );
		}
		$pending = P2Flux_WC_Auth_History::pending( $subscription, true );

		// A dual setup (P2F-DUAL-SUB-001) keeps Tron's rules: never a fresh one while the old one may still be paid.
		return $pending && ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $pending ) || P2Flux_WC_Networks::is_dual( $pending ) ) ? 'keep' : 'fresh';
	}

	/**
	 * The Tron setup token P2Flux answers about a pending setup's Tron signup: a Tron setup's own, or the Tron side
	 * of a dual one (P2F-DUAL-SUB-001). '' when the setup has no Tron signup.
	 *
	 * @param mixed $pending Pending setup record.
	 * @return string
	 */
	public static function tron_setup_token( $pending ) {
		if ( ! is_array( $pending ) ) {
			return '';
		}
		$token = P2Flux_WC_Networks::is_dual( $pending ) ? (string) ( $pending['tron_setup_token'] ?? '' )
			: ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $pending ) ? (string) $pending['setup_token'] : '' );

		return 0 === strpos( $token, 'p2tsetup' ) ? $token : '';
	}

	/**
	 * P2Flux reports a Tron signup paid whose `subscription.created` never reached the store: said once on the
	 * order, kept from cancellation, handed to a person. The store cannot renew it until the event arrives
	 * ("Request the details again" in the P2Flux box: redeliver_tron_signup()).
	 *
	 * @param WC_Order $order   The signup order.
	 * @param array    $outcome setup_outcome()'s answer.
	 * @return void
	 */
	public static function paid_unreported( $order, array $outcome ) {
		if ( $order->get_meta( '_p2flux_setup_paid' ) ) {
			return;
		}
		$first = is_array( $outcome['first_charge'] ?? null ) ? $outcome['first_charge'] : array();
		$tx    = P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) ( $first['tx_id'] ?? '' ) );
		$order->update_meta_data( '_p2flux_setup_paid', (string) ( $outcome['subscription_id'] ?? '1' ) );
		$order->delete_meta_data( '_p2flux_needs_attention' ); // A new fact is said again.
		self::needs_attention(
			$order,
			sprintf(
				/* translators: 1: subscription id, 2: explorer URL of the first payment or "?". */
				__( 'P2Flux: this USDT subscription signup is PAID (subscription %1$s, first payment %2$s), but its details never reached the store, so it cannot renew it yet. Use “Request the details again” in the P2Flux box (TronLink signs with the store’s Tron wallet; it moves nothing): the order is completed when they arrive. Never ask the customer to pay again. The order is not cancelled.', 'p2flux-for-woocommerce' ),
				(string) ( $outcome['subscription_id'] ?? '?' ),
				'' !== $tx ? P2Flux_WC_Networks::tx_url( P2Flux_WC_Networks::TRON, (string) $order->get_meta( '_p2flux_env' ), $tx ) : '?'
			)
		);
	}

	/**
	 * Ask P2Flux to send this signup's `subscription.created` again (backend D) - the same event, also after its
	 * retries ran out; never a new subscription. Needs the store's Tron wallet to sign (merchant token, one request).
	 * The answer, for the admin.
	 *
	 * @param WC_Order $order The signup order.
	 * @param array    $proof wallet, signature, issued_at (TronLink signMessageV2).
	 * @return string|WP_Error
	 */
	public static function redeliver_tron_signup( $order, array $proof ) {
		$subscription = P2Flux_WC_Subscriptions::for_order( $order );
		$pending      = $subscription ? P2Flux_WC_Auth_History::pending( $subscription, true ) : null;
		if ( '' === self::tron_setup_token( $pending ) ) {
			return new WP_Error( 'p2flux_no_setup', __( 'This order has no USDT subscription signup to ask about.', 'p2flux-for-woocommerce' ) );
		}
		$problem = P2Flux_WC_Refunds::proof_problem( $order, $proof, P2Flux_WC_Refunds::tron_wallet( $order ) );
		if ( null !== $problem ) {
			return $problem;
		}
		$token = P2Flux_WC_Refunds::merchant_token( $order, $proof );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$client = P2Flux_WC_Client::for_environment( (string) $pending['environment'], P2Flux_WC_Client::TIMEOUT, array( 'merchantToken' => $token ) );
		unset( $token );
		try {
			$client->redeliverSubscriptionCreated( self::tron_setup_token( $pending ) );
		} catch ( \Exception $e ) {
			$reason = $e instanceof \P2FluxWC\Vendor\P2Flux\P2FluxException ? (string) ( $e->raw['reason'] ?? $e->status ) : '';
			P2Flux_WC_Logger::log( 'tron signup redelivery refused', array( 'order' => $order->get_id(), 'reason' => $reason ) );
			$why = array(
				'NOT_SUBSCRIBED'          => __( 'P2Flux has no paid and confirmed subscription for this signup (yet). Nothing to send.', 'p2flux-for-woocommerce' ),
				'MERCHANT_TOKEN_REQUIRED' => __( 'P2Flux did not accept the wallet signature. Sign again with the Tron wallet this order was paid to.', 'p2flux-for-woocommerce' ),
				'NO_NOTIFY_URL'           => __( 'This signup was made without the store’s webhook address, so P2Flux has nowhere to send it.', 'p2flux-for-woocommerce' ),
				'RATE_LIMITED'            => __( 'P2Flux sent it several times this hour already. Try again later.', 'p2flux-for-woocommerce' ),
			);

			return new WP_Error( 'p2flux_redeliver', $why[ $reason ] ?? __( 'P2Flux could not be asked just now. Try again in a minute.', 'p2flux-for-woocommerce' ) );
		}

		return __( 'P2Flux is sending the subscription details again. The order is completed when they arrive (usually within a minute): reload this page.', 'p2flux-for-woocommerce' );
	}

	/**
	 * Cancel an abandoned Tron signup, saying why on the order. Marked as ours, like every cancellation by this plugin.
	 *
	 * @param WC_Order $order  Order.
	 * @param bool     $status Also set the status (false where WooCommerce cancels it itself).
	 * @return void
	 */
	public static function cancel_tron_signup( $order, $status = true ) {
		$order->update_meta_data( '_p2flux_auto_cancelled', 1 );
		$order->add_order_note( __( 'P2Flux: no USDT subscription was reported for this signup a week after it expired, so the order is cancelled. If the customer shows a payment later, find it in P2Flux or on tronscan.org and refund it or restore the order by hand.', 'p2flux-for-woocommerce' ) );
		$order->save();
		if ( $status ) {
			$order->update_status( 'cancelled' );
		}
	}

	/**
	 * "Check again" on a Tron signup P2Flux never reported. The answer, for the admin.
	 *
	 * The store learns of a Tron subscription only from P2Flux's webhook. If it has arrived since, the first
	 * period is settled now (from the chain's status, never charged). If not, there is nothing more the store
	 * can read: P2Flux has no store-side lookup of a signed setup yet.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function check_tron_signup( $order ) {
		$subscription = P2Flux_WC_Subscriptions::for_order( $order );
		if ( $order->is_paid() ) {
			return __( 'This order is paid.', 'p2flux-for-woocommerce' );
		}
		if ( $subscription && P2Flux_WC_Auth_History::active( $subscription ) ) {
			$outcome = P2Flux_WC_Charger::collect( P2Flux_WC_Subscriptions::ref( $subscription ), $order->get_id() );
			$fresh   = wc_get_order( $order->get_id() );
			if ( $fresh && $fresh->is_paid() ) {
				return __( 'P2Flux has reported the subscription and its first payment: the order is paid.', 'p2flux-for-woocommerce' );
			}

			return sprintf(
				/* translators: %s: status code. */
				__( 'P2Flux has reported the subscription, but its first payment is not settled yet (%s). Check again in a few minutes.', 'p2flux-for-woocommerce' ),
				(string) $outcome['code']
			);
		}

		$outcome = self::setup_outcome( $order, $subscription );
		if ( null === $outcome ) {
			return __( 'P2Flux could not be asked just now. Try again in a minute.', 'p2flux-for-woocommerce' );
		}
		if ( ! empty( $outcome['subscribed'] ) ) {
			self::paid_unreported( $order, $outcome );

			return __( 'P2Flux reports this signup PAID, but its details never reached the store. Use “Request the details again” below; never ask the customer to pay again.', 'p2flux-for-woocommerce' );
		}
		if ( 'none' === ( $outcome['state'] ?? '' ) ) {
			return __( 'P2Flux reports that this signup was not signed (yet). Nothing was paid.', 'p2flux-for-woocommerce' );
		}
		if ( 'pending' === ( $outcome['state'] ?? '' ) ) {
			return __( 'P2Flux reports this signup signed, but its first payment is not seen (or not confirmed) yet. Check again later; nothing to do now.', 'p2flux-for-woocommerce' );
		}

		return __( 'P2Flux has still not reported this signup. If the customer says they paid, ask for the transaction and look it up on tronscan.org; refund it from your Tron wallet or set the order up by hand. Otherwise cancel the order.', 'p2flux-for-woocommerce' );
	}

	/**
	 * Ask whether a one-time payment landed after all.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function recover_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		/*
		 * A paid order is only asked about again when another of its intents could still settle
		 * (schedule_sibling_check). Anything found then is a second payment, which settle() records
		 * for a refund and never applies - so every open sibling is asked, not just the first.
		 */
		$paid = $order->is_paid();

		// A deliberately cancelled order is not a lost payment. Only one this plugin let Woo cancel
		// while a payment was outstanding may come back to life.
		if ( ! $paid && 'cancelled' === $order->get_status() && ! $order->get_meta( '_p2flux_auto_cancelled' ) ) {
			return;
		}

		$client = P2Flux_WC_Client::for_object( $order );

		foreach ( P2Flux_WC_Intents::recoverable( $order ) as $intent ) {
			try {
				$found = $client->recoverPayment( $intent['intent'] );
			} catch ( \Exception $e ) {
				P2Flux_WC_Logger::log( 'payment recovery unavailable', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
				continue;
			}
			P2Flux_WC_Payments::observe( $order, $intent['intent'], $found );

			if ( ! empty( $found['found'] ) && empty( $found['valid'] ) ) {
				P2Flux_WC_Payments::other_network( $order, $intent['intent'], $found );
			}
			if ( ! $paid ) {
				P2Flux_WC_Payments::tron_unsettled( $order, $found );
			}
			if ( empty( $found['found'] ) || empty( $found['valid'] ) ) {
				continue;
			}

			P2Flux_WC_Payments::settle( $order, $intent['intent'], $found );
			if ( ! $paid ) {
				return;
			}
		}
	}

	/**
	 * Reconciliation of last resort.
	 *
	 * Not the primary mechanism - per-order jobs are - but a store restored from a backup loses its
	 * Action Scheduler queue while keeping its orders, and those orders should still resolve.
	 *
	 * @return void
	 */
	public static function sweep() {
		$orders = wc_get_orders(
			array(
				'payment_method' => 'p2flux',
				'status'         => array( 'pending', 'on-hold', 'failed' ),
				'date_created'   => '>' . ( time() - 7 * DAY_IN_SECONDS ),
				'limit'          => 50,
				'return'         => 'ids',
				// Unreported Tron signups have their own pass below: they never take the places of recoverable orders.
				'meta_key'       => '_p2flux_setup_unconfirmed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- meta_query is dropped by the legacy order store.
				'meta_compare'   => 'NOT EXISTS',
			)
		);

		// Unreported Tron signups: cancelled a week after expiry (the window above would lose them by then).
		$signups = wc_get_orders(
			array(
				'payment_method' => 'p2flux',
				'status'         => array( 'pending', 'on-hold', 'failed' ),
				'limit'          => 50,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'return'         => 'ids',
				'meta_key'       => '_p2flux_setup_unconfirmed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- meta_query is dropped by the legacy order store.
				'meta_compare'   => 'EXISTS',
			)
		);
		foreach ( $signups as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			if ( self::abandoned_tron_signup( $order ) ) {
				self::cancel_tron_signup( $order );
			} elseif ( ! self::flag_tron_signup( $order ) ) {
				$orders[] = $order_id; // Reported since (or paid): handled like any other order below.
			}
		}

		foreach ( $orders as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}

			if ( $order->get_meta( '_p2flux_reconciling' ) ) {
				self::schedule( 'reconcile', $order_id, 0 );
				continue;
			}
			// A Tron signup P2Flux never confirmed: told to a person even where WooCommerce never cancels unpaid orders.
			if ( self::flag_tron_signup( $order ) ) {
				continue;
			}
			$retry = self::lost_retry( $order );
			if ( null !== $retry ) {
				self::schedule( 'recharge', $order_id, $retry );
				continue;
			}
			if ( 'failed' !== $order->get_status() && ! empty( P2Flux_WC_Intents::recoverable( $order ) ) ) {
				self::schedule( 'recover', $order_id, 0 );
			}
		}

		/*
		 * A period left CHARGING is a request whose worker died before the answer came back: the
		 * money may have moved. Older than any lease could last, it is handed to reconciliation,
		 * which asks the chain for the exact settlement and pays the order only if one exists.
		 */
		foreach ( P2Flux_WC_Periods::stale_charging( time() - 2 * P2Flux_WC_Lock::TTL ) as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( ! $order || $order->is_paid() ) {
				continue;
			}
			P2Flux_WC_Periods::set_state( $row['auth_id'], (int) $row['period_index'], P2Flux_WC_Periods::RECONCILING );
			$order->update_meta_data( '_p2flux_reconciling', 1 );
			$order->update_meta_data( '_p2flux_auth_id', $row['auth_id'] );
			$order->update_meta_data( '_p2flux_period_index', (int) $row['period_index'] );
			$order->add_order_note( __( 'P2Flux: a charge for this period was sent but its answer was never recorded. Checking the chain for the settlement before deciding anything.', 'p2flux-for-woocommerce' ) );
			$order->save();
			self::schedule( 'reconcile', $order->get_id(), 0 );
		}

		// Native subscriptions: signups whose window closed, schedules that lost their job.
		if ( class_exists( 'P2Flux_WC_Native_Scheduler' ) ) {
			P2Flux_WC_Native_Scheduler::sweep();
		}
	}

	/**
	 * A WooCommerce Subscriptions order whose retry job was lost: seconds until the retry, or null when
	 * none is owed. Daily balance retries (dunning) keep their day; a transient retry runs now. The
	 * charger decides again either way, and its own ladders stay bounded.
	 *
	 * @param WC_Order $order An unpaid order of the last week.
	 * @return int|null
	 */
	private static function lost_retry( $order ) {
		$subscription = P2Flux_WC_Subscriptions::for_order( $order );
		if ( ! $subscription || P2Flux_WC_Subscriptions::is_native( $subscription ) || ! in_array( $subscription->get_status(), array( 'active', 'on-hold' ), true )
			|| $order->is_paid() || '' === (string) $order->get_meta( '_p2flux_charge_attempts' ) || self::pending_at( self::RECHARGE, array( (int) $order->get_id() ) ) > 0 ) {
			return null;
		}

		$collection = P2Flux_WC_Collection::get( $subscription );
		if ( P2Flux_WC_Collection::DUNNING === $collection['state'] ) {
			$owed = (int) $collection['renewal_order_id'] === (int) $order->get_id() && 'INSUFFICIENT_BALANCE' === $collection['reason']
				&& P2Flux_WC_Collection::attempts( $subscription, 'dunning' ) < P2Flux_WC_Renewal::MAX_DUNNING;

			return $owed ? max( 0, (int) $collection['since'] + P2Flux_WC_Renewal::DUNNING_DELAY - time() ) : null;
		}

		return P2Flux_WC_Collection::NORMAL === $collection['state'] && 'pending' === $order->get_status() ? 0 : null;
	}

	/**
	 * After an order is paid, look once more at any other intent it still holds.
	 *
	 * Paying unschedules the order's recovery ladder, so without this a second payment on a sibling
	 * intent would never be noticed. One check, after the last sibling can no longer start a payment.
	 *
	 * @param WC_Order $order Paid order.
	 * @return void
	 */
	public static function schedule_sibling_check( $order ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$latest = 0;
		foreach ( P2Flux_WC_Intents::recoverable( $order ) as $intent ) {
			$latest = max( $latest, (int) $intent['expires'] );
		}
		if ( $latest > 0 ) {
			as_schedule_single_action( max( time(), $latest ) + 900, self::RECOVER, array( (int) $order->get_id() ), self::GROUP );
		}
	}

	/**
	 * Is anything running the plugin's background jobs?
	 *
	 * Recovery of a payment whose browser closed, renewals and the daily sweep all run from Action
	 * Scheduler, which runs from WP-Cron or a server cron. A job more than two hours past its time
	 * means nothing is running them. Only that is measured - never DISABLE_WP_CRON, which a store with
	 * a real server cron sets on purpose.
	 *
	 * @return string '' when healthy, 'missing' without Action Scheduler, 'late' with overdue jobs.
	 */
	public static function health() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return 'missing';
		}

		$late = as_get_scheduled_actions(
			array(
				'group'        => self::GROUP,
				'status'       => 'pending',
				'date'         => time() - 2 * HOUR_IN_SECONDS,
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);

		return empty( $late ) ? '' : 'late';
	}

	/**
	 * Schedule the whole recovery ladder for a one-time order.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function schedule_recovery( $order_id ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		foreach ( self::RECOVERY_OFFSETS as $offset ) {
			as_schedule_single_action( time() + $offset, self::RECOVER, array( (int) $order_id ), self::GROUP );
		}
	}

	/**
	 * Does a recovered settlement describe this order?
	 *
	 * @param array  $found   Recovery response.
	 * @param array  $record  Authorization record.
	 * @param string $auth_id Expected subscription id.
	 * @param int    $period  Expected period.
	 * @return string|null Mismatch reason, or null.
	 */
	private static function settlement_mismatch( array $found, array $record, $auth_id, $period ) {
		if ( isset( $found['subscription_id'] ) && strtolower( (string) $found['subscription_id'] ) !== strtolower( (string) $auth_id ) ) {
			return 'subscription';
		}
		if ( isset( $found['period_index'] ) && (int) $found['period_index'] !== (int) $period ) {
			return 'period';
		}
		if ( isset( $found['recipient'], $record['recipient'] ) && strtolower( (string) $found['recipient'] ) !== strtolower( (string) $record['recipient'] ) ) {
			return 'recipient';
		}
		if ( isset( $found['amount_units'], $record['units'] ) && (int) $found['amount_units'] !== (int) $record['units'] ) {
			return 'amount';
		}
		if ( empty( $found['tx_hash'] ) ) {
			return 'no_transaction';
		}

		return null;
	}

	/**
	 * Flag an order for a human, once.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  What to say.
	 * @return void
	 */
	public static function needs_attention( $order, $note ) {
		if ( $order->get_meta( '_p2flux_needs_attention' ) ) {
			return;
		}

		$order->update_meta_data( '_p2flux_needs_attention', 1 );
		$order->add_order_note( $note );
		$order->save();
	}

	/**
	 * Slower each time, so a stubborn reconciliation stops costing an API call a minute.
	 *
	 * @param int $attempts Attempts so far.
	 * @return int Seconds.
	 */
	private static function backoff( $attempts ) {
		$ladder = array( 300, 900, 3600, 21600, 86400 );
		$index  = min( max( 0, $attempts - 1 ), count( $ladder ) - 1 );

		return $ladder[ $index ];
	}

	/**
	 * The subscription an order belongs to, parent or renewal.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Subscription|null
	 */
	private static function subscription_for( $order ) {
		return P2Flux_WC_Subscriptions::for_order( $order );
	}
}
