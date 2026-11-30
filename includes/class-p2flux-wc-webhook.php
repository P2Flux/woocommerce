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
		if ( ! $subscription ) {
			self::answer( 200 );
		}

		$environment = (string) $subscription->get_meta( '_p2flux_env' );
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

		$data = is_array( $event ) && isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		if ( ! is_array( $event ) || 'subscription.created' !== ( $event['type'] ?? '' ) || ! is_string( $data['subscription'] ?? null ) ) {
			self::answer( 200 );
		}

		$status = self::apply( $subscription, $order, $data['subscription'], is_string( $data['salt'] ?? null ) ? $data['salt'] : null );
		self::answer( $status );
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
		if ( $pending && null !== $salt && '' !== (string) ( $pending['salt'] ?? '' ) && ! hash_equals( (string) $pending['salt'], $salt ) ) {
			// Signed by P2Flux, but for another setup (an older one of this order, or somebody else's): nothing
			// to store, and no reason to ask the API about it.
			return 200;
		}
		if ( $pending ) {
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
