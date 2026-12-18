<?php
/**
 * The store's own receiver for P2Flux's `subscription.created` webhook.
 *
 * The checkout window tells the pay page when a customer has signed a subscription - but only when
 * they finish in the window that page opened. A customer who finishes in a phone wallet's browser (or
 * on a desktop that handed over to the phone) leaves the pay page waiting, the store never gets the
 * subscription reference, and it can never collect: authorized, never charged. With this, P2Flux's
 * server tells the store's server, from any device.
 *
 * The event is only a carrier: what it brings goes through exactly the checks the pay page's own
 * hand-off goes through (P2Flux_WC_Activation::store - the API reads the reference, and its terms and
 * salt must be those of the setup THIS order created), under the same lock, so the two paths cannot
 * both activate and the first charge is collected once.
 *
 * A dual one-time order (Base, also taking USDT) that opted in hears here of a second payment
 * (`payment.duplicate`): recorded for a refund, never applied (route(), payment_event()).
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Subscription webhook.
 */
class P2Flux_WC_Webhook {

	const ENDPOINT = 'p2flux_subscription';

	/**
	 * How long before the checkout's own deadline a setup stops being offered: opening one in its last
	 * seconds leaves the customer no time to sign.
	 */
	const MARGIN = 120;

	/**
	 * Hook the endpoint.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_api_' . self::ENDPOINT, array( __CLASS__, 'receive' ) );
	}

	/**
	 * What a subscription setup for this order asks P2Flux for, beyond its terms: the webhook and the
	 * way back. Only for a store P2Flux can reach - a public https address.
	 *
	 * @param WC_Order $order The order the setup belongs to.
	 * @return array<string,string>
	 */
	public static function setup_extras( $order ) {
		$query = array(
			'wc-api' => self::ENDPOINT,
			'order'  => $order->get_id(),
			'key'    => $order->get_order_key(),
		);
		$home  = home_url( '/' );
		$host  = (string) wp_parse_url( $home, PHP_URL_HOST );
		$local = 'https' !== wp_parse_url( $home, PHP_URL_SCHEME ) || false === strpos( $host, '.' ) || 1 === preg_match( '/(^localhost$|\.local$|\.test$|\.localhost$|^[0-9.]+$)/', $host );

		/**
		 * The address P2Flux reports a signed subscription to. '' = none (the default for a store P2Flux
		 * cannot reach). A store behind a proxy, or one under test behind a relay, names its public
		 * address here; the query (`$query`) must reach `?wc-api=p2flux_subscription` unchanged.
		 *
		 * @param string   $url   Default address, or '' for a local store.
		 * @param WC_Order $order The order.
		 * @param array    $query The query the receiver needs.
		 */
		$notify = (string) apply_filters( 'p2flux_wc_subscription_webhook_url', $local ? '' : add_query_arg( $query, $home ), $order, $query );
		if ( '' === $notify || 0 !== strpos( $notify, 'https://' ) ) {
			return array();
		}

		$extras = array( 'notify_url' => $notify );
		if ( ! $local ) {
			$extras['return_url'] = $order->get_checkout_order_received_url();
		}

		return $extras;
	}

	/**
	 * Create a setup, with the webhook when P2Flux takes it.
	 *
	 * An API that does not know the fields, or a webhook budget used up for today, must not stop a
	 * customer from subscribing: the setup is then made without them, and the pay page's own hand-off
	 * is what there was before.
	 *
	 * @param \P2FluxWC\Vendor\P2Flux\P2FluxClient $client Client.
	 * @param array                $terms  Setup terms.
	 * @param WC_Order             $order  The order the setup belongs to.
	 * @return array The API's answer.
	 * @throws \Exception When the setup cannot be created at all.
	 */
	public static function create_setup( $client, array $terms, $order ) {
		$extras = self::setup_extras( $order );
		$tron = P2Flux_WC_Networks::is_tron_address( $terms['recipient'] ?? null );
		if ( $tron || ! empty( $terms['tron_recipient'] ) ) {
			/* Tron (and a dual setup's Tron signup): the webhook is the only way the subscription reaches this store, so
			 * there is no setup without it (the gateway checked it can be had), and no way back (`return_url` is Base-only). */
			if ( empty( $extras['notify_url'] ) ) {
				throw new \RuntimeException( 'a Tron subscription needs the webhook' );
			}

			return $client->createSubscription( $terms + ( $tron ? array( 'notify_url' => $extras['notify_url'] ) : $extras ) );
		}
		if ( $extras ) {
			try {
				return $client->createSubscription( $terms + $extras );
			} catch ( \Exception $e ) {
				P2Flux_WC_Logger::log( 'subscription setup without the webhook', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );
			}
		}

		return $client->createSubscription( $terms );
	}

	/**
	 * What a Tron setup adds to the pending record: its network, the most a renewal's network fee may
	 * add (the buyer approves amount plus this), and how long it can be offered. A Tron setup's start is
	 * fixed when the buyer signs, so it can be offered until its token expires.
	 *
	 * @param array $setup The API's answer to createSubscription.
	 * @return array<string,mixed>
	 */
	public static function tron_setup_fields( array $setup ) {
		$expires = isset( $setup['expires_at'] ) ? (int) $setup['expires_at'] : time() + HOUR_IN_SECONDS;
		$max     = isset( $setup['max_gas_reimbursement'] ) ? P2Flux_WC_Money::to_scaled( (string) $setup['max_gas_reimbursement'] ) : null;

		return array(
			'network'     => P2Flux_WC_Networks::TRON,
			'reuse_until' => $expires - self::MARGIN,
		) + ( null !== $max ? array( 'max_fee_units' => (int) $max ) : array() );
	}

	/**
	 * Until when a stored setup may be shown again.
	 *
	 * P2Flux lets a setup be signed for about 15 minutes after it is made (its billing start is fixed
	 * then); its token lives a day. Reusing one for a day showed returning customers a checkout that
	 * could only refuse them.
	 *
	 * @param array $setup The API's answer to createSubscription.
	 * @return int Unix seconds.
	 */
	public static function reusable_until( array $setup ) {
		$token = isset( $setup['expires_at'] ) ? (int) $setup['expires_at'] : time() + DAY_IN_SECONDS;
		// An API before the signing window was published: it has always been 15 minutes on the hosted page.
		$sign = isset( $setup['checkout_valid_until'] ) ? (int) $setup['checkout_valid_until'] : time() + 15 * MINUTE_IN_SECONDS;

		return min( $token, $sign - self::MARGIN );
	}

	/**
	 * POST ?wc-api=p2flux_subscription&order=<id>&key=<order key>
	 *
	 * 2xx: taken (or nothing to do). 4xx: not from P2Flux. 5xx: try again later.
	 *
	 * @return void
	 */
	public static function receive() {
		$raw       = (string) file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_P2FLUX_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_P2FLUX_SIGNATURE'] ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a server-to-server call, authenticated by the order key and P2Flux's signature.
		$order_id = isset( $_GET['order'] ) ? absint( wp_unslash( $_GET['order'] ) ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable

		if ( strlen( $raw ) > 16384 || '' === $signature ) {
			self::answer( 400 );
		}

		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			// Not an order of this store: nothing to retry.
			self::answer( 200 );
		}

		// The signup's parent order, or the renewal order a re-authorization at new terms was started for.
		$subscription = P2Flux_WC_Subscriptions::for_order( $order );
		// Or a dual one-time order that asked to hear of a second payment (notify_duplicates). Any other order: nothing.
		$payments = ! $subscription && self::watched( $order );
		if ( ! $subscription && ! $payments ) {
			self::answer( 200 );
		}

		$environment = (string) ( $subscription ? $subscription : $order )->get_meta( '_p2flux_env' );
		$environment = '' !== $environment ? $environment : P2Flux_WC_Client::current_environment();
		$client      = P2Flux_WC_Client::for_environment( $environment );

		try {
			$kid   = preg_match( '/(?:^|,)\s*kid=([^,\s]+)/', $signature, $found ) ? $found[1] : '';
			$event = $client->verifyWebhook( $raw, $signature, array( 'keys' => self::signing_keys( $client, $environment, $kid ) ) );
		} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
			// A bad or stale signature is a refusal; an API that could not be asked for its keys is "later".
			self::answer( 'INVALID_REQUEST' === $e->action ? 400 : 503 );
		} catch ( \Throwable $e ) {
			P2Flux_WC_Logger::error( 'subscription webhook could not be verified', array( 'order' => $order->get_id(), 'error' => $e->getMessage() ) );
			self::answer( 503 );
		}

		self::answer( is_array( $event ) ? self::route( $subscription, $order, $event, $client ) : 200 );
	}

	/**
	 * What a verified event does, and the HTTP status to answer it with.
	 *
	 * @param object|null                           $subscription The order's subscription; null for a dual one-time order.
	 * @param WC_Order                              $order        The order the webhook address names.
	 * @param array                                 $event        The verified event.
	 * @param \P2FluxWC\Vendor\P2Flux\P2FluxClient $client       Client for the order's environment.
	 * @return int
	 */
	public static function route( $subscription, $order, array $event, $client ) {
		if ( ! $subscription ) {
			return self::watched( $order ) ? self::payment_event( $order, $event, $client ) : 200;
		}
		$data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		/* A second subscription of this order's Tron setup (H, `duplicate_of` - P2Flux's signed word): never stored,
		 * never charged; recorded on the order as a refund due, with its transaction once the charge event names it. */
		if ( in_array( $event['type'] ?? '', array( 'subscription.created', 'subscription.charged' ), true ) && is_string( $data['duplicate_of'] ?? null ) ) {
			return self::duplicate_subscription( $subscription, $order, $data );
		}
		// Tron also tells the store about each charge; its first one is the period the buyer paid when signing.
		if ( 'subscription.charged' === ( $event['type'] ?? '' ) && 'tron' === ( $data['network'] ?? '' ) ) {
			return self::tron_charged( $subscription, $data );
		}
		if ( 'subscription.created' !== ( $event['type'] ?? '' ) || ! is_string( $data['subscription'] ?? null ) ) {
			return 200;
		}

		return self::apply( $subscription, $order, $data['subscription'], is_string( $data['salt'] ?? null ) ? $data['salt'] : null );
	}

	/**
	 * Did this order ask P2Flux for payment events (a dual order's `notify_duplicates`)?
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function watched( $order ) {
		foreach ( P2Flux_WC_Intents::all( $order ) as $item ) {
			if ( ! empty( $item['notify_duplicates'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A signed payment event for a dual order. `payment.duplicate` is asked again (the SDK's handleNotification:
	 * the order's recover must list that same transaction) and recorded as a refund due - never applied, never a
	 * sale. `payment.paid` only wakes the order's recovery, which verifies it. The HTTP status to answer.
	 *
	 * @param WC_Order                              $order  Order.
	 * @param array                                 $event  The verified event.
	 * @param \P2FluxWC\Vendor\P2Flux\P2FluxClient $client Client.
	 * @return int
	 */
	public static function payment_event( $order, array $event, $client ) {
		$data   = is_array( $event['data'] ?? null ) ? $event['data'] : array();
		$intent = P2Flux_WC_Intents::find( $order, (string) ( $data['intent'] ?? '' ) );
		if ( ! $intent || empty( $intent['notify_duplicates'] ) || '' === (string) ( $intent['reference'] ?? '' ) ) {
			return 200;
		}
		if ( 'payment.duplicate' === ( $event['type'] ?? '' ) ) {
			try {
				$heard = $client->handleNotification( $event, array( 'reference' => (string) $intent['reference'] ) );
			} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
				return 503; // Not final, or the other network could not be read: P2Flux sends it again.
			} catch ( \Exception $e ) {
				return 200;
			}
			if ( 'DUPLICATE_PAYMENT' === ( $heard['reason'] ?? '' ) && is_array( $heard['duplicate'] ?? null )
				&& ! P2Flux_WC_Duplicates::add( $order, (string) $intent['intent'], $heard['duplicate'] ) ) {
				return 503;
			}
		} elseif ( 'payment.paid' !== ( $event['type'] ?? '' ) ) {
			return 200;
		}
		if ( ! $order->is_paid() ) {
			P2Flux_WC_Jobs::schedule( 'recover', $order->get_id(), 0 );
		}

		return 200;
	}

	/**
	 * Record a duplicate subscription of this order's setup. The HTTP status to answer.
	 *
	 * @param object   $subscription The subscription the order belongs to.
	 * @param WC_Order $order        The signup order.
	 * @param array    $data         The event's data.
	 * @return int
	 */
	public static function duplicate_subscription( $subscription, $order, array $data ) {
		$original = strtolower( (string) $data['duplicate_of'] );
		$record   = P2Flux_WC_Auth_History::get( $subscription, $original );
		P2Flux_WC_Logger::error( 'a second subscription of one Tron setup was paid', array( 'order' => $order->get_id() ) );

		return P2Flux_WC_Duplicates::subscription(
			$order,
			array(
				'subscription_id' => $data['subscription_id'] ?? '',
				'duplicate_of'    => $original,
				'payer'           => $data['payer'] ?? null,
				'tx'              => $data['tx_id'] ?? '',
				'net'             => $data['net'] ?? null,
				'amount'          => $data['amount'] ?? null,
				'original_tx'     => is_array( $record ) ? (string) ( $record['first_tx'] ?? '' ) : '',
			)
		) ? 200 : 503;
	}

	/**
	 * P2Flux's webhook signing keys for an environment, by kid. Kept for an hour in a transient: the SDK's
	 * own cache lives for one PHP request, so without this every POST that carries a valid order key
	 * made the store ask P2Flux for its keys. A kid not seen yet (a rotation) fetches again, at most once
	 * a minute; a failed fetch keeps the keys already known.
	 *
	 * @param \P2FluxWC\Vendor\P2Flux\P2FluxClient $client      Client for the environment.
	 * @param string                               $environment P2Flux_WC_Client::TEST | LIVE.
	 * @param string                               $kid         The kid the signature names.
	 * @return array<string,string>
	 * @throws \Exception When the keys cannot be fetched and none are known.
	 */
	public static function signing_keys( $client, $environment, $kid ) {
		$name   = 'p2flux_wc_webhook_keys_' . ( P2Flux_WC_Client::LIVE === $environment ? P2Flux_WC_Client::LIVE : P2Flux_WC_Client::TEST );
		$cached = get_transient( $name );
		$known  = is_array( $cached ) && isset( $cached['keys'] ) && is_array( $cached['keys'] ) ? $cached['keys'] : array();
		if ( is_array( $cached ) && ( isset( $known[ $kid ] ) || time() - (int) $cached['at'] < MINUTE_IN_SECONDS ) ) {
			return $known;
		}

		try {
			$capabilities = $client->capabilities();
		} catch ( \Exception $e ) {
			if ( ! $known ) {
				throw $e;
			}
			set_transient( $name, array( 'keys' => $known, 'at' => time() ), HOUR_IN_SECONDS );

			return $known;
		}

		$keys = array();
		foreach ( $capabilities['webhook_signing_keys'] ?? array() as $item ) {
			if ( is_string( $item['kid'] ?? null ) && is_string( $item['public_key'] ?? null ) ) {
				$keys[ $item['kid'] ] = $item['public_key'];
			}
		}
		set_transient( $name, array( 'keys' => $keys, 'at' => time() ), HOUR_IN_SECONDS );

		return $keys;
	}

	/**
	 * Store what the event carries and collect what the order is owed. The HTTP status to answer.
	 *
	 * @param object   $subscription The subscription the order belongs to.
	 * @param WC_Order $order        The order named in the webhook address.
	 * @param string   $capability   The subscription reference the event carries.
	 * @param string   $salt         The setup salt the event carries, when it carries one.
	 * @return int
	 */
	public static function apply( $subscription, $order, $capability, $salt = null ) {
		$pending = P2Flux_WC_Auth_History::pending( $subscription );
		// Tron: an expired setup is still this order's when its signature arrives late (see P2Flux_WC_Activation).
		$replaced = self::replaced_tron_setup( $subscription, $pending ? $pending : P2Flux_WC_Auth_History::pending( $subscription, true ), $capability, $salt );
		if ( null !== $replaced ) {
			self::orphan( $order, $replaced );
			return 200;
		}
		if ( $pending && null !== $salt && '' !== (string) ( $pending['salt'] ?? '' ) && ! hash_equals( (string) $pending['salt'], $salt ) ) {
			// Signed by P2Flux, but for another setup (an older one of this order, or somebody else's): nothing
			// to store, and no reason to ask the API about it. Said in the log (never the capability): on Base this is
			// a wallet that signed a setup the pay page replaced (item H). The store never charges it.
			P2Flux_WC_Logger::error(
				'subscription event for an earlier setup of this order ignored (setup replaced): not stored, never charged by the store; the customer can revoke that approval in their wallet',
				array(
					'order'        => $order->get_id(),
					'subscription' => P2Flux_WC_Subscriptions::ref( $subscription ),
					'reason'       => 'salt mismatch',
				)
			);
			return 200;
		}
		if ( $pending || 0 === strpos( (string) $capability, 'p2ts' ) ) {
			// The same door the pay page's hand-off comes through: terms and salt of THIS order's setup, or nothing.
			$stored = P2Flux_WC_Activation::store( $subscription, $order, $capability );
			if ( is_wp_error( $stored ) ) {
				$code = $stored->get_error_code();
				P2Flux_WC_Logger::log( 'subscription webhook not applied', array( 'order' => $order->get_id(), 'code' => $code ) );
				// Somebody else is storing it right now, or the store cannot keep it yet: P2Flux sends it again.
				return in_array( $code, array( 'BUSY', 'INVALID_SUBSCRIPTION', 'ENCRYPTION_UNAVAILABLE' ), true ) ? 503 : 200;
			}
		}

		// Stored on a fresh copy under the lock: this one still predates it, and would find no authorization.
		$subscription = P2Flux_WC_Subscriptions::load( P2Flux_WC_Subscriptions::ref( $subscription ) ) ?: $subscription;

		// What this order is owed - the first payment of a signup, or the outstanding renewal a re-authorization
		// was made for - exactly as the page would ask for it. Whatever it answers, the reference is stored: an
		// approval that is not final yet is retried by the store's own schedule, not by P2Flux.
		if ( P2Flux_WC_Auth_History::active( $subscription ) && ! $order->is_paid() ) {
			$outcome = P2Flux_WC_Charger::collect( P2Flux_WC_Subscriptions::ref( $subscription ), $order->get_id() );
			if ( 'busy' === $outcome['status'] ) {
				// Another request is charging; if it dies before deciding, this retry still collects.
				P2Flux_WC_Jobs::schedule( 'recharge', $order->get_id(), 60 );
			}
		}

		return 200;
	}

	/**
	 * A Tron subscription signed from a setup of this order that a newer one replaced (the customer signed an old
	 * window): signed by P2Flux for this order's address, but neither the pending setup nor any authorization of
	 * this subscription. On Tron that signature paid the first period, so it is never dropped silently (review L6).
	 *
	 * @param object     $subscription Subscription.
	 * @param array|null $pending      Pending setup.
	 * @param string     $capability   Capability the event carries.
	 * @param string     $salt         Setup salt the event carries, if any (Tron's event names none: the capability's
	 *                                 readable terms do).
	 * @return string|null The replaced setup's salt, or null.
	 */
	private static function replaced_tron_setup( $subscription, $pending, $capability, $salt ) {
		if ( 0 !== strpos( (string) $capability, 'p2ts' ) ) {
			return null;
		}
		$parts   = explode( '.', (string) $capability );
		$json    = isset( $parts[2] ) ? base64_decode( strtr( $parts[2], '-_', '+/' ), true ) : false;
		$payload = is_string( $json ) ? json_decode( $json, true ) : null;
		$payload = is_array( $payload ) ? $payload : array();
		if ( null === $salt || '' === (string) $salt ) {
			$salt = is_string( $payload['salt'] ?? null ) ? $payload['salt'] : '';
		}
		$salt = strtolower( (string) $salt );
		// A dual setup's Tron signup carries the salt derived from the setup's own (P2F-DUAL-SUB-001): salt_names() knows both.
		if ( '' === $salt || ( $pending && P2Flux_WC_Networks::salt_names( $pending, $salt ) ) ) {
			return null;
		}
		$known = null; // The terms this subscription was set up with: its pending setup, else its newest record.
		foreach ( P2Flux_WC_Auth_History::all( $subscription ) as $record ) {
			if ( is_array( $record ) && P2Flux_WC_Networks::salt_names( $record, $salt ) ) {
				return null;
			}
			$known = is_array( $record ) ? $record : $known;
		}
		$known = $pending ? $pending : $known;
		/* Only a setup of THIS store, for these terms, is an older window of this order (review 2 L2): it pays this
		 * store's Tron address the same amount every same period. Anything else is not ours to report. */
		$recipient = is_array( $known ) ? P2Flux_WC_Networks::tron_hex( (string) ( ! empty( $known['tron_recipient'] ) ? $known['tron_recipient'] : ( $known['recipient'] ?? '' ) ) ) : '';
		if ( '' === $recipient || strtolower( (string) ( $payload['recipient'] ?? '' ) ) !== $recipient
			|| (string) ( $payload['amount'] ?? '' ) !== (string) (int) ( $known['units'] ?? 0 )
			|| (int) ( $payload['period'] ?? 0 ) !== (int) ( $known['period'] ?? -1 ) ) {
			return null;
		}

		return $salt;
	}

	/**
	 * Say once on the order that a replaced Tron setup was signed (and paid), and hand it to a person.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $salt  The setup's salt.
	 * @return void
	 */
	private static function orphan( $order, $salt ) {
		P2Flux_WC_Logger::error( 'a replaced Tron subscription setup was signed', array( 'order' => $order->get_id() ) );
		if ( strtolower( (string) $order->get_meta( '_p2flux_orphan_setup' ) ) === strtolower( (string) $salt ) ) {
			return;
		}
		$order->update_meta_data( '_p2flux_orphan_setup', strtolower( (string) $salt ) );
		$order->delete_meta_data( '_p2flux_needs_attention' );
		P2Flux_WC_Jobs::needs_attention( $order, __( 'P2Flux: the customer signed a USDT subscription from an older checkout window of this order, which a newer one had replaced. It was not stored, but on Tron signing paid the first period. Check the customer’s payments in P2Flux or on tronscan.org and refund the extra one from your Tron wallet; the customer can stop that subscription from their wallet.', 'p2flux-for-woocommerce' ) );
	}

	/**
	 * A Tron `subscription.charged` event: keep the transaction, and settle an order waiting on it.
	 *
	 * The event is signed by P2Flux, but it is still only a pointer: nothing is paid from it. The charger
	 * settles a Tron period from the subscription's status on chain; this only names the transaction
	 * and wakes whoever waits. The HTTP status to answer.
	 *
	 * @param object $subscription The subscription the webhook address names.
	 * @param array  $data         The event's data.
	 * @return int
	 */
	public static function tron_charged( $subscription, array $data ) {
		$auth_id = is_string( $data['subscription_id'] ?? null ) ? strtolower( $data['subscription_id'] ) : '';
		$period  = isset( $data['period_index'] ) && is_int( $data['period_index'] ) ? $data['period_index'] : -1;
		$tx      = P2Flux_WC_Networks::tx_id( P2Flux_WC_Networks::TRON, (string) ( $data['tx_id'] ?? '' ) );
		$record  = '' !== $auth_id ? P2Flux_WC_Auth_History::get( $subscription, $auth_id ) : null;
		if ( ! $record ) {
			/* `subscription.created` comes first; until it is stored, ask P2Flux to send this again - but only while a
			 * setup of this subscription could still become it (period 0, within a day of the setup's expiry). Anything
			 * else is answered 2xx and logged, so P2Flux stops retrying an event no record here will ever match. */
			$pending = P2Flux_WC_Auth_History::pending( $subscription, true );
			if ( 0 === $period && $pending && time() < (int) ( $pending['expires'] ?? 0 ) + DAY_IN_SECONDS ) {
				return 503;
			}
			P2Flux_WC_Logger::log( 'Tron charge event for an unknown subscription ignored', array( 'period' => $period ) );

			return 200;
		}
		if ( $period < 0 || '' === $tx ) {
			return 200;
		}
		if ( 0 === $period && empty( $record['first_tx'] ) ) {
			P2Flux_WC_Auth_History::annotate( $subscription, $auth_id, array( 'first_tx' => $tx ) );
		}

		$row      = P2Flux_WC_Periods::get( $auth_id, $period );
		$order_id = $row ? (int) $row['order_id'] : ( 0 === $period && ! empty( $record['activated_order'] ) ? (int) $record['activated_order'] : 0 );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return 200;
		}
		if ( $order->is_paid() ) {
			// Paid from the chain's status before the transaction was known: name it now.
			if ( '' === (string) $order->get_meta( '_p2flux_tx_hash' ) && (int) $order->get_meta( '_p2flux_period_index' ) === $period
				&& strtolower( (string) $order->get_meta( '_p2flux_auth_id' ) ) === $auth_id ) {
				$order->update_meta_data( '_p2flux_tx_hash', '0x' . $tx );
				$order->update_meta_data( P2Flux_WC_Networks::TX_ID_META, $tx );
				$order->add_order_note(
					sprintf(
						/* translators: 1: transaction URL. */
						__( 'P2Flux: transaction of this billing period: %s', 'p2flux-for-woocommerce' ),
						P2Flux_WC_Networks::tx_url( P2Flux_WC_Networks::TRON, (string) ( $record['environment'] ?? '' ), $tx )
					)
				);
				$order->save();
				if ( $row ) {
					P2Flux_WC_Periods::set_state( $auth_id, $period, P2Flux_WC_Periods::SETTLED, array( 'tx_hash' => '0x' . $tx ) );
				}
			}

			return 200;
		}
		// Waiting on this period: settle it now rather than at the next scheduled look.
		if ( $order->get_meta( '_p2flux_reconciling' ) ) {
			P2Flux_WC_Jobs::schedule( 'reconcile', $order->get_id(), 0 );
		} elseif ( 0 === $period ) {
			P2Flux_WC_Jobs::schedule( 'recharge', $order->get_id(), 0 );
		}

		return 200;
	}

	/**
	 * Answer and stop.
	 *
	 * @param int $status HTTP status.
	 * @return void
	 */
	private static function answer( $status ) {
		status_header( $status );
		nocache_headers();
		exit;
	}
}
