<?php
/**
 * Talking to P2Flux, on the environment an order was created in.
 *
 * The environment is a property of the ORDER, never of the current settings. A merchant who tests
 * on Base Sepolia and then flips the gateway to mainnet still has test orders on the books, and a
 * capability minted by one deployment is refused by the other - so a verification, a charge or a
 * refund for an old order has to go back to the API that issued it. Passing the current setting
 * instead is how a test order becomes permanently unverifiable.
 *
 * The transport is `wp_remote_request`, always. WordPress.org rejects plugins that call curl directly,
 * and the vendored SDK ships without its curl transport for exactly that reason. It takes the SDK's
 * full signature - URL, payload, timeout, headers, method - because the Tron API reads its contract
 * by GET; a transport that dropped the method would POST there and get nothing back.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use P2FluxWC\Vendor\P2Flux\P2FluxClient;
use P2FluxWC\Vendor\P2Flux\P2FluxException;

/**
 * SDK client factory.
 */
class P2Flux_WC_Client {

	/** Base Sepolia. Faucet money, real cryptography, nothing at stake. */
	const TEST = 'test';
	/** Base Mainnet. Real USDC. */
	const LIVE = 'mainnet';

	/**
	 * How long one API call may take.
	 *
	 * A charge waits for on-chain confirmation, which the SDK documents as tens of seconds on a busy
	 * public RPC. 25 seconds sits under the 30-second `max_execution_time` that shared hosts still
	 * ship, so a slow charge fails as a timeout the plugin can retry rather than as a fatal that
	 * leaves an order half-written. A timed-out charge is safe: the next call answers
	 * ALREADY_CHARGED.
	 */
	const TIMEOUT = 25;

	/**
	 * The P2Flux contracts new payments and new subscriptions are created on (contracts v2, live on
	 * Base since 27 November 2026). What already exists keeps its own: an intent, and above all a
	 * signed subscription, is bound to the contract it was made for. Records from before 1.4.0 carry
	 * no version and are v1.
	 */
	const CONTRACT_VERSION = 2;

	/** RecurringV2 refuses a subscription under 1 USDC a period; such a new subscription stays on v1. */
	const V2_MIN_RECURRING_UNITS = 1000000;

	/**
	 * API base for an environment.
	 *
	 * @param string $environment TEST | LIVE.
	 * @return string
	 */
	public static function api_url( $environment ) {
		$url = self::LIVE === $environment ? 'https://api.p2flux.com' : 'https://api-test.p2flux.com';

		/**
		 * Filter the API base. For local development against a checkout and API on localhost.
		 *
		 * @param string $url         Default API base.
		 * @param string $environment TEST | LIVE.
		 */
		return apply_filters( 'p2flux_wc_api_url', $url, $environment );
	}

	/**
	 * The Tron API for an environment, or '' to let the SDK decide.
	 *
	 * '' is right for P2Flux's own hosts: the SDK then uses `<API base>/tron`. A store that filters
	 * `p2flux_wc_api_url` to a host of its own names the Tron API here as well, or Tron calls fail
	 * with TRON_NOT_CONFIGURED - nothing is ever sent to a guessed host.
	 *
	 * Tron calls carry subscription capabilities (bearer tokens that can trigger charges), so the filtered
	 * value is used only on this allow-list, else '' (Tron calls then fail, nothing is sent):
	 * - https:// (http:// only for localhost, 127.0.0.1 and [::1], for development), and
	 * - the host of api.p2flux.com, api-test.p2flux.com, or the Base API host this store uses
	 *   (`p2flux_wc_api_url` for the same environment).
	 *
	 * @param string $environment TEST | LIVE.
	 * @return string
	 */
	public static function tron_api_url( $environment ) {
		/**
		 * Filter the Tron API base. '' (default) = the SDK's own default for P2Flux's hosts. Only an
		 * allowed host is used (see above).
		 *
		 * @param string $url         Tron API base, or ''.
		 * @param string $environment TEST | LIVE.
		 */
		$url = trim( (string) apply_filters( 'p2flux_wc_tron_api_url', '', $environment ) );

		return '' === $url || self::allowed_tron_url( $url, $environment ) ? $url : '';
	}

	/**
	 * Is a filtered Tron API base on the allow-list? See tron_api_url().
	 *
	 * @param string $url         Filtered Tron API base.
	 * @param string $environment TEST | LIVE.
	 * @return bool
	 */
	private static function allowed_tron_url( $url, $environment ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$local  = in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $local ) ) {
			return false;
		}
		$base = strtolower( (string) wp_parse_url( (string) self::api_url( $environment ), PHP_URL_HOST ) );

		return in_array( $host, array( 'api.p2flux.com', 'api-test.p2flux.com', $base ), true );
	}

	/**
	 * Hosted checkout base for an environment.
	 *
	 * @param string $environment TEST | LIVE.
	 * @return string
	 */
	public static function checkout_url( $environment ) {
		$url = self::LIVE === $environment ? 'https://pay.p2flux.com' : 'https://pay-test.p2flux.com';

		/**
		 * Filter the hosted checkout base.
		 *
		 * @param string $url         Default checkout base.
		 * @param string $environment TEST | LIVE.
		 */
		return apply_filters( 'p2flux_wc_checkout_url', $url, $environment );
	}

	/**
	 * Block explorer base, for order notes a human can follow.
	 *
	 * @param string $environment TEST | LIVE.
	 * @return string
	 */
	public static function explorer_url( $environment ) {
		return self::LIVE === $environment ? 'https://basescan.org' : 'https://sepolia.basescan.org';
	}

	/**
	 * A client for one environment.
	 *
	 * @param string $environment TEST | LIVE.
	 * @param int    $timeout     Seconds one call may take. Only the capabilities lookup shortens it.
	 * @param array  $extra       More SDK options for this one client (a Tron refund's merchantToken). Never stored.
	 * @return P2FluxClient
	 */
	public static function for_environment( $environment, $timeout = self::TIMEOUT, array $extra = array() ) {
		$environment = self::LIVE === $environment ? self::LIVE : self::TEST;

		$options = array(
			'apiUrl'    => self::api_url( $environment ),
			'timeout'   => (int) $timeout,
			'transport' => self::transport(),
		);
		$tron    = self::tron_api_url( $environment );
		if ( '' !== $tron ) {
			$options['tronApiUrl'] = $tron;
		}

		return new P2FluxClient( $extra + $options );
	}

	/**
	 * A client for whatever environment an order was created in.
	 *
	 * @param WC_Order|WC_Subscription $object Order or subscription.
	 * @param array                    $extra  More SDK options for this one client.
	 * @return P2FluxClient
	 */
	public static function for_object( $object, array $extra = array() ) {
		$stored = $object ? (string) $object->get_meta( '_p2flux_env' ) : '';

		return self::for_environment( '' !== $stored ? $stored : self::current_environment(), self::TIMEOUT, $extra );
	}

	/**
	 * The environment new payments are created in.
	 *
	 * @return string
	 */
	public static function current_environment() {
		$settings = get_option( 'woocommerce_p2flux_settings', array() );

		return ( isset( $settings['environment'] ) && self::LIVE === $settings['environment'] ) ? self::LIVE : self::TEST;
	}

	/**
	 * The `contract_version` term for a NEW subscription setup of this amount: contracts v2 from
	 * 1 USDC a period, else nothing (v1, exactly what 1.3 sent).
	 *
	 * @param int $units Amount per period in micro-USDC.
	 * @return array<string,int>
	 */
	public static function setup_version_term( $units ) {
		return (int) $units >= self::V2_MIN_RECURRING_UNITS ? array( 'contract_version' => self::CONTRACT_VERSION ) : array();
	}

	/**
	 * The contract version an API answer (a created payment or subscription setup) was made on. Only
	 * v2 answers name one.
	 *
	 * @param mixed $answer Decoded answer.
	 * @return int 1 | 2.
	 */
	public static function version_of( $answer ) {
		return is_array( $answer ) && isset( $answer['contract_version'] ) && 2 === (int) $answer['contract_version'] ? 2 : 1;
	}

	/**
	 * The contract version of a stored record (an intent, a setup, an authorization). Records written
	 * before 1.4.0 have none: they are v1.
	 *
	 * @param mixed $record Stored record.
	 * @return int 1 | 2.
	 */
	public static function stored_version( $record ) {
		return is_array( $record ) && isset( $record['contract_version'] ) && 2 === (int) $record['contract_version'] ? 2 : 1;
	}

	/**
	 * The WordPress HTTP transport the SDK calls.
	 *
	 * @return callable
	 */
	public static function transport() {
		/**
		 * Filter the transport. Tests replace it with a stub; nothing else should.
		 *
		 * @param callable|null $transport Replacement transport.
		 */
		$override = apply_filters( 'p2flux_wc_transport', null );

		return self::merchant_ref_fallback( self::contract_v2_fallback( is_callable( $override ) ? $override : self::wp_transport() ) );
	}

	/**
	 * What P2Flux accepts as a merchant_ref. A value that does not match is left out, never altered.
	 */
	const MERCHANT_REF = '~^[A-Za-z0-9._:/#-]{1,64}$~D';

	/**
	 * The order number as P2Flux's merchant_ref, or null when it cannot be sent as is.
	 *
	 * @param WC_Order $order Order (a renewal order for a renewal charge).
	 * @return string|null
	 */
	public static function merchant_ref( $order ) {
		$number = trim( (string) $order->get_order_number() );

		return 1 === preg_match( self::MERCHANT_REF, $number ) ? $number : null;
	}

	/**
	 * " Merchant reference: X." when the API echoed a valid one, else ''. For order notes.
	 *
	 * @param mixed $ref merchant_ref from a verified answer.
	 * @return string
	 */
	public static function merchant_ref_note( $ref ) {
		return is_string( $ref ) && 1 === preg_match( self::MERCHANT_REF, $ref )
			/* translators: %s: the order number P2Flux recorded with the payment. */
			? ' ' . sprintf( __( 'Merchant reference: %s.', 'p2flux-for-woocommerce' ), $ref )
			: '';
	}

	/**
	 * An API older than merchant_ref refuses the unknown field (400 INVALID_REQUEST, without naming
	 * it) and exposes no flag that says it is supported. So a request carrying merchant_ref that is
	 * refused that way is sent once more without it: a 400 created nothing, and a request that was
	 * wrong for another reason is refused again. The newer API accepts it the first time.
	 *
	 * When the resend succeeds (2xx), that API (per host, so test and live apart) is remembered for an
	 * hour as one without merchant_ref, and it is left out meanwhile - one request per payment, not two.
	 *
	 * @param callable $send Transport.
	 * @return callable
	 */
	private static function merchant_ref_fallback( callable $send ) {
		return static function ( $url, $payload, $timeout, $headers = array(), $method = 'POST' ) use ( $send ) {
			$memo    = 'p2flux_wc_no_mr_' . md5( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
			$has_ref = is_array( $payload ) && isset( $payload['merchant_ref'] );
			if ( $has_ref && get_transient( $memo ) ) {
				unset( $payload['merchant_ref'] );
				$has_ref = false;
			}
			$answer = $send( $url, $payload, $timeout, $headers, $method );
			if ( $has_ref && 400 === (int) $answer[0]
				&& isset( $answer[1]['error'] ) && 'INVALID_REQUEST' === $answer[1]['error'] ) {
				unset( $payload['merchant_ref'] );
				$answer = $send( $url, $payload, $timeout, $headers, $method );
				// Only a success proves the API lacks merchant_ref; a 5xx proves nothing.
				$status = (int) $answer[0];
				if ( $status >= 200 && $status < 300 ) {
					set_transient( $memo, 1, HOUR_IN_SECONDS );
				}
			}

			return $answer;
		};
	}

	/**
	 * A deployment without contracts v2 refuses `contract_version: 2` (400, reason
	 * CONTRACTS_V2_UNAVAILABLE) and created nothing; the request is sent once more on v1, so a
	 * customer can still pay. The answer then names no version, and the record says v1.
	 *
	 * @param callable $send Transport.
	 * @return callable
	 */
	private static function contract_v2_fallback( callable $send ) {
		return static function ( $url, $payload, $timeout, $headers = array(), $method = 'POST' ) use ( $send ) {
			$answer = $send( $url, $payload, $timeout, $headers, $method );
			if ( is_array( $payload ) && isset( $payload['contract_version'] ) && 2 === (int) $payload['contract_version']
				&& 400 === (int) $answer[0] && isset( $answer[1]['reason'] ) && 'CONTRACTS_V2_UNAVAILABLE' === $answer[1]['reason'] ) {
				unset( $payload['contract_version'] );
				$answer = $send( $url, $payload, $timeout, $headers, $method );
			}

			return $answer;
		};
	}

	/**
	 * wp_remote_request as an SDK transport: ($url, $payload, $timeout, $headers, $method).
	 *
	 * The SDK passes headers (a merchant token, a partner key) fourth and the method fifth; both are
	 * sent as given. A GET carries no body. Before 1.5.0 this was wp_remote_post with three arguments,
	 * and a Base call still arrives exactly that way: POST, JSON, the same timeout.
	 *
	 * @return callable
	 */
	private static function wp_transport() {
		return static function ( $url, $payload, $timeout, $headers = array(), $method = 'POST' ) {
			$method = 'GET' === strtoupper( (string) $method ) ? 'GET' : 'POST';
			$args   = array(
				'method'  => $method,
				'headers' => array_merge( is_array( $headers ) ? $headers : array(), array( 'Content-Type' => 'application/json' ) ),
				// WordPress defaults to five seconds, which would abandon most charges while
				// they are still confirming - and the SDK's own timeout would never apply.
				'timeout' => (int) $timeout,
			);
			if ( 'POST' === $method ) {
				$args['body'] = wp_json_encode( empty( $payload ) ? (object) array() : $payload );
			}
			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				/*
				 * The request never reached the API, so nothing is known about whether the charge
				 * landed. NETWORK_ERROR is RETRY_LATER, never a decline: treating an unreachable
				 * API as a failed payment is how a subscription that just paid gets cancelled.
				 */
				throw new P2FluxException( 'NETWORK_ERROR', 'RETRY_LATER', array( 'detail' => esc_html( $response->get_error_message() ) ) );
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $body ) ? $body : array() );
		};
	}
}
