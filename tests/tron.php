<?php
/**
 * USDT on Tron, and what must not change for a Base-only store: against a stub P2Flux API.
 *
 *   php tests/tron.php
 *
 * Covers the WordPress transport (method and headers), the network settings, a store upgraded from
 * 1.4.0 (its options, order meta and subscription meta read and behave exactly as before), Tron and
 * dual one-time payments, refunds, and Tron subscriptions (activation, period 0, renewals, the
 * network-fee waits, reconciliation and the webhook).
 *
 * @package P2Flux_For_WooCommerce
 */

require __DIR__ . '/fakes.php';
require __DIR__ . '/../includes/vendor/p2flux/P2FluxException.php';
require __DIR__ . '/../includes/vendor/p2flux/ChargeResult.php';
require __DIR__ . '/../includes/vendor/p2flux/P2FluxClient.php';
require __DIR__ . '/../includes/class-p2flux-wc-money.php';
require __DIR__ . '/../includes/class-p2flux-wc-networks.php';
require __DIR__ . '/../includes/class-p2flux-wc-crypto.php';
require __DIR__ . '/../includes/class-p2flux-wc-logger.php';
require __DIR__ . '/../includes/class-p2flux-wc-client.php';
require __DIR__ . '/../includes/class-p2flux-wc-collection.php';
require __DIR__ . '/../includes/class-p2flux-wc-auth-history.php';
require __DIR__ . '/../includes/class-p2flux-wc-renewal.php';
require __DIR__ . '/../includes/class-p2flux-wc-subscriptions.php';
require __DIR__ . '/../includes/class-p2flux-wc-charger.php';
require __DIR__ . '/../includes/class-p2flux-wc-jobs.php';
require __DIR__ . '/../includes/class-p2flux-wc-intents.php';
require __DIR__ . '/../includes/class-p2flux-wc-sponsorship.php';
require __DIR__ . '/../includes/class-p2flux-wc-checkout-page.php';
require __DIR__ . '/../includes/class-p2flux-wc-refunds.php';
require __DIR__ . '/../includes/class-p2flux-wc-payments.php';
require __DIR__ . '/../includes/class-p2flux-wc-activation.php';
require __DIR__ . '/../includes/class-p2flux-wc-webhook.php';
require __DIR__ . '/../includes/class-p2flux-wc-ajax.php';
require __DIR__ . '/../includes/class-p2flux-wc-lifecycle.php';
require __DIR__ . '/../includes/class-p2flux-wc-admin.php';

$failures = 0;
$checks   = 0;

function check( $label, $condition, $detail = '' ) {
	global $failures, $checks;
	$checks++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$failures++;
	echo "  FAIL  {$label}  {$detail}\n";
}

/** The gateway's period helper, which the charger consults. The real class needs WooCommerce. */
class P2Flux_WC_Gateway {
	public static function billing_period( $subscription ) {
		// As the real one in test mode: `p2flux_wc_period_seconds` gives the 60-second periods of a Nile walk.
		return (int) apply_filters( 'p2flux_wc_period_seconds', P2Flux_WC_Money::period_seconds( $subscription->get_billing_period(), $subscription->get_billing_interval() ), $subscription );
	}
	public static function valid_recipient( $address ) {
		return P2Flux_WC_Networks::valid_base_address( $address );
	}
}

// --- the WordPress HTTP API, recorded ------------------------------------------------------------

$GLOBALS['wp_http'] = array();
function wp_remote_request( $url, $args ) {
	$GLOBALS['wp_http'][] = array( 'url' => $url, 'args' => $args );
	if ( ! empty( $GLOBALS['wp_http_fail'] ) ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
	}
	$path = wp_parse_url_path( $url );
	$body = isset( $GLOBALS['wp_http_answers'][ $path ] ) ? $GLOBALS['wp_http_answers'][ $path ] : array();
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'];
}
function esc_html__( $text, $domain = '' ) {
	unset( $domain );
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr__( $text, $domain = '' ) {
	unset( $domain );
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function home_url( $path = '' ) {
	return $GLOBALS['home'] . ltrim( $path, '/' );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function add_query_arg( array $query, $url ) {
	return $url . '?' . http_build_query( $query );
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}
function wp_unslash( $value ) {
	return $value;
}
function absint( $value ) {
	return abs( (int) $value );
}
/** wp_send_json_* end the request; here they throw, so a test can read what was sent. */
class P2Flux_Test_Json extends Exception {
	/** @var bool */
	public $success;
	/** @var mixed */
	public $data;

	public function __construct( $success, $data ) {
		parent::__construct( 'json' );
		$this->success = $success;
		$this->data    = $data;
	}
}
function check_ajax_referer( $action, $field ) {
	unset( $action, $field );
	return 1;
}
function wp_send_json_success( $data = null ) {
	throw new P2Flux_Test_Json( true, $data );
}
function wp_send_json_error( $data = null, $status = null ) {
	unset( $status );
	throw new P2Flux_Test_Json( false, $data );
}
/** Run one AJAX handler and return what it sent. */
function ajax( $handler, array $post ) {
	$_POST = $post;
	try {
		call_user_func( array( 'P2Flux_WC_Ajax', $handler ) );
	} catch ( P2Flux_Test_Json $sent ) {
		return array( 'success' => $sent->success, 'data' => $sent->data );
	}
	return array( 'success' => null, 'data' => null );
}
$GLOBALS['wc_refunds'] = array();
function wc_create_refund( $args ) {
	$GLOBALS['wc_refunds'][] = $args;
	return (object) $args;
}
$GLOBALS['home'] = 'https://shop.example/';

class P2Flux_Suite_Order extends P2Flux_Test_Order {
	public function get_order_key() {
		return 'wc_order_key_' . $this->get_id();
	}
}

const BASE_WALLET = '0x9b710c4cc6a63fc0728748af852e2183fb936262';
const TRON_WALLET = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';
const TRON_PRICE  = 12990000;

function tx( $n ) {
	return str_pad( dechex( $n ), 64, '0', STR_PAD_LEFT );
}
function new_order( $id ) {
	$GLOBALS['p2flux_test_scheduled'] = array();
	return p2flux_test_register_order( new P2Flux_Suite_Order( $id, 'pending' ) );
}
function settings( array $more = array() ) {
	update_option( 'woocommerce_p2flux_settings', $more + array( 'environment' => 'test', 'sponsored' => 'no', 'recipient' => BASE_WALLET ) );
	return get_option( 'woocommerce_p2flux_settings' );
}
function scheduled( $order_id, $hook ) {
	return array_values( array_filter( $GLOBALS['p2flux_test_scheduled'], static function ( $job ) use ( $order_id, $hook ) {
		return $job['order'] === $order_id && $job['hook'] === $hook;
	} ) );
}
/** A Tron capability as the API signs it: the terms readable in its third part. */
function tron_capability( array $terms ) {
	return 'p2ts1.k1.' . rtrim( strtr( base64_encode( json_encode( $terms ) ), '+/', '-_' ), '=' ) . '.mac';
}

// =================================================================================================
echo "\nthe transport: wp_remote_request with the SDK's method and headers\n";

$GLOBALS['wp_http_answers'] = array(
	'/tron/v1/capabilities'  => array( 'operations' => array( 'subscription' => array( 'contract' => 'TContract' ) ) ),
	'/tron/v1/subscriptions' => array( 'network' => 'tron', 'setup' => 'p2tsetup1.k1.' . rtrim( base64_encode( json_encode( array( 'salt' => '0x' . str_repeat( 'aa', 32 ) ) ) ), '=' ) . '.mac', 'max_gas_reimbursement' => '5', 'expires_at' => time() + 3600 ),
	'/v1/payments'           => array( 'intent' => 'p2f1.k1.x.mac', 'expires_at' => time() + 3600 ),
);
$client = P2Flux_WC_Client::for_environment( 'test' );
$setup  = $client->createSubscription( array( 'recipient' => TRON_WALLET, 'amount' => '10.00', 'period' => 86400, 'notify_url' => 'https://shop.example/hook' ) );
$get    = array_values( array_filter( $GLOBALS['wp_http'], static function ( $r ) { return 'GET' === $r['args']['method']; } ) );
$post   = array_values( array_filter( $GLOBALS['wp_http'], static function ( $r ) { return 'POST' === $r['args']['method']; } ) );
check( 'a Tron call that reads with GET is not refused as TRANSPORT_TOO_OLD', isset( $setup['setup_token'] ) && '' !== $setup['setup_token'] );
check( 'the GET goes out as a GET, to the Tron API, with no body', 1 === count( $get ) && 'https://api-test.p2flux.com/tron/v1/capabilities' === $get[0]['url'] && ! isset( $get[0]['args']['body'] ) );
check( 'the POST carries JSON and the timeout', 1 === count( $post ) && 'application/json' === $post[0]['args']['headers']['Content-Type'] && '10.00' === json_decode( $post[0]['args']['body'], true )['amount'] && $post[0]['args']['timeout'] > 5 );

$GLOBALS['wp_http'] = array();
$client->createPayment( array( 'recipient' => BASE_WALLET, 'amount' => '1.00' ) );
check( 'a Base call is the same POST it always was (method, JSON, body)', 1 === count( $GLOBALS['wp_http'] ) && 'POST' === $GLOBALS['wp_http'][0]['args']['method'] && 'https://api-test.p2flux.com/v1/payments' === $GLOBALS['wp_http'][0]['url'] && array( 'recipient' => BASE_WALLET, 'amount' => '1.00' ) === json_decode( $GLOBALS['wp_http'][0]['args']['body'], true ) );

$send = P2Flux_WC_Client::transport();
$GLOBALS['wp_http'] = array();
$send( 'https://api-test.p2flux.com/tron/v1/refunds/prepare', array( 'a' => 1 ), 15, array( 'Authorization' => 'Bearer t' ), 'POST' );
check( 'headers the SDK passes are sent (a merchant token)', 'Bearer t' === ( $GLOBALS['wp_http'][0]['args']['headers']['Authorization'] ?? '' ) );
$send( 'https://x.test/v1/ping', array(), 15, array(), 'DELETE' );
check( 'an unknown method is sent as POST, never as something else', 'POST' === $GLOBALS['wp_http'][1]['args']['method'] );
$GLOBALS['wp_http_fail'] = true;
try {
	$send( 'https://x.test/v1/ping', array(), 15 );
	check( 'an unreachable API is NETWORK_ERROR / RETRY_LATER', false );
} catch ( \P2FluxWC\Vendor\P2Flux\P2FluxException $e ) {
	check( 'an unreachable API is NETWORK_ERROR / RETRY_LATER', 'NETWORK_ERROR' === $e->status && 'RETRY_LATER' === $e->action );
}
$GLOBALS['wp_http_fail'] = false;

// The Tron API filter: https and an allowed host only (Tron calls carry capabilities).
p2flux_test_filter( 'p2flux_wc_api_url', static function () { return 'https://api.mine.example'; } );
$tron_url = 'https://api.mine.example/tron';
p2flux_test_filter( 'p2flux_wc_tron_api_url', static function () use ( &$tron_url ) { return $tron_url; } );
$GLOBALS['wp_http'] = array();
P2Flux_WC_Client::for_environment( 'test' )->createPayment( array( 'recipient' => TRON_WALLET, 'amount' => '2.00' ) );
check( 'a store with its own API names the Tron API through the filter (same host)', 0 === strpos( $GLOBALS['wp_http'][0]['url'] ?? '', 'https://api.mine.example/tron/' ) );
foreach ( array( 'http://api.mine.example/tron' => 'plain http', 'https://evil.example/tron' => 'another host', 'https://api.mine.example.evil.example/tron' => 'a look-alike host', 'ftp://api.mine.example/tron' => 'another scheme' ) as $tron_url => $why ) {
	check( "the Tron API filter is refused for {$why}", '' === P2Flux_WC_Client::tron_api_url( 'test' ) );
}
$tron_url = 'https://api-test.p2flux.com/tron';
check( 'P2Flux\'s own host stays allowed', $tron_url === P2Flux_WC_Client::tron_api_url( 'test' ) );
$GLOBALS['wp_http'] = array();
$tron_url = 'https://evil.example/tron';
try {
	P2Flux_WC_Client::for_environment( 'test' )->createPayment( array( 'recipient' => TRON_WALLET, 'amount' => '2.00' ) );
	check( 'a refused Tron host gets nothing: the call fails before sending', false );
} catch ( \Exception $e ) {
	check( 'a refused Tron host gets nothing: the call fails before sending', 0 === count( $GLOBALS['wp_http'] ) );
}
p2flux_test_filter( 'p2flux_wc_api_url', static function () { return 'http://localhost:8080'; } );
$tron_url = 'http://localhost:8080/tron';
check( 'plain http only for a local development API', $tron_url === P2Flux_WC_Client::tron_api_url( 'test' ) );
unset( $GLOBALS['p2flux_test_filters']['p2flux_wc_tron_api_url'], $GLOBALS['p2flux_test_filters']['p2flux_wc_api_url'] );

// From here on the stub API answers.
p2flux_test_filter( 'p2flux_wc_transport', static function () {
	return p2flux_test_transport();
} );

// =================================================================================================
echo "\nsettings: networks and wallets\n";

check( 'a real Tron address passes', P2Flux_WC_Networks::valid_tron_address( TRON_WALLET ) );
check( 'one changed letter fails the checksum', ! P2Flux_WC_Networks::valid_tron_address( 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8' ) );
check( 'a lowercased Tron address is not the same address', ! P2Flux_WC_Networks::valid_tron_address( strtolower( TRON_WALLET ) ) );
check( 'the Tron zero address is refused', ! P2Flux_WC_Networks::valid_tron_address( 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb' ) );
check( 'a 0x address is not a Tron address', ! P2Flux_WC_Networks::valid_tron_address( BASE_WALLET ) );
check( '1.4.0 settings (no networks key) take Base only', array( 'base' ) === P2Flux_WC_Networks::enabled( array( 'recipient' => BASE_WALLET ) ) );
check( '1.4.0 settings with an invalid wallet take nothing', array() === P2Flux_WC_Networks::enabled( array( 'recipient' => '0x123' ) ) );
check( 'Tron only needs no Base wallet', array( 'tron' ) === P2Flux_WC_Networks::enabled( array( 'networks' => 'tron', 'tron_recipient' => TRON_WALLET ) ) );
check( 'Tron only ignores a Base wallet that is set', array( 'tron' ) === P2Flux_WC_Networks::enabled( array( 'networks' => 'tron', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET ) ) );
check( 'both, with both wallets', array( 'base', 'tron' ) === P2Flux_WC_Networks::enabled( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET ) ) );
check( 'both, with a mistyped Tron wallet, offers Base only', array( 'base' ) === P2Flux_WC_Networks::enabled( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8' ) ) );
check( 'a Tron address is stored exactly, a 0x one lowercased', TRON_WALLET === P2Flux_WC_Networks::normalize( TRON_WALLET ) && strtolower( '0xAbC' ) === P2Flux_WC_Networks::normalize( '0xAbC' ) );
check( 'Tron transactions link to tronscan (Nile in test)', 'https://nile.tronscan.org/#/transaction/' . tx( 7 ) === P2Flux_WC_Networks::tx_url( 'tron', 'test', '0x' . tx( 7 ) ) && 0 === strpos( P2Flux_WC_Networks::tx_url( 'tron', 'mainnet', tx( 7 ) ), 'https://tronscan.org/' ) );
check( 'Base transactions link where they always did', P2Flux_WC_Client::explorer_url( 'test' ) . '/tx/0x' . tx( 7 ) === P2Flux_WC_Networks::tx_url( 'base', 'test', '0x' . tx( 7 ) ) );

// =================================================================================================
echo "\nupgrade from 1.4.0: options, order meta and subscription meta behave as before\n";

// 1.4.0 stored settings: no `networks`, no `tron_recipient`.
$v14 = settings();
$order = new_order( 801 );
p2flux_test_respond( '/v1/payments', array( 'intent' => 'p2f1.k1.base-801.mac', 'reference' => '0x' . str_repeat( 'cd', 32 ), 'expires_at' => time() + 3600 ) );
p2flux_test_reset_calls();
$context = P2Flux_WC_Networks::one_time_context( $order, $v14, TRON_PRICE, '1', 'test' );
$intent  = P2Flux_WC_Payments::ensure_intent( $order, $context );
$sent    = p2flux_test_calls( '/v1/payments' );
check( 'the context is the 1.4.0 one (no network, no Tron wallet)', array( 'units' => TRON_PRICE, 'recipient' => BASE_WALLET, 'environment' => 'test', 'rate' => '1' ) === $context );
check( 'the create request is the 1.4.0 request', 1 === count( $sent ) && array( 'recipient', 'amount', 'merchant_ref', 'contract_version' ) === array_keys( $sent[0]['payload'] ) );
check( 'nothing went to the Tron API', 0 === count( array_filter( $GLOBALS['p2flux_test_calls'], static function ( $c ) { return 0 === strpos( $c['path'], '/tron/' ); } ) ) );
$item = P2Flux_WC_Intents::find( $order, $intent['intent'] );
check( 'the ledger record has no new fields', ! array_key_exists( 'network', $item ) && ! array_key_exists( 'tron_recipient', $item ) );

// An order minted by 1.4.0: its intent is reused, not re-minted.
$old = new_order( 802 );
$old->update_meta_data( '_p2flux_env', 'test' );
$old->update_meta_data( '_p2flux_units', TRON_PRICE );
P2Flux_WC_Intents::add( $old, array( 'intent' => 'p2f1.k1.old.mac', 'reference' => '0x01', 'units' => TRON_PRICE, 'recipient' => BASE_WALLET, 'environment' => 'test', 'expires' => time() + 3600, 'mode' => 'native', 'private' => false, 'contract_version' => 2 ) );
p2flux_test_reset_calls();
$again = P2Flux_WC_Payments::ensure_intent( $old, P2Flux_WC_Networks::one_time_context( $old, $v14, TRON_PRICE, '1', 'test' ) );
check( 'a 1.4.0 intent still describes its order after the upgrade', 'p2f1.k1.old.mac' === $again['intent'] && 0 === count( p2flux_test_calls( '/v1/payments' ) ) );

// Settling a Base payment: the same meta and the same note as 1.4.0.
P2Flux_WC_Payments::settle( $old, 'p2f1.k1.old.mac', array( 'valid' => true, 'tx_hash' => '0x' . tx( 802 ), 'amount' => '12.99' ) );
check( 'a Base settlement pays the order', $old->is_paid() && '0x' . tx( 802 ) === $old->get_meta( '_p2flux_tx_hash' ) );
check( 'and writes no network meta', '' === (string) $old->get_meta( '_p2flux_network' ) && '' === (string) $old->get_meta( '_p2flux_tx_id' ) );
check( 'the note is the 1.4.0 note', in_array( 'P2Flux payment verified on chain. Transaction: ' . P2Flux_WC_Client::explorer_url( 'test' ) . '/tx/0x' . tx( 802 ), $old->notes, true ) );
check( 'an order without network meta reads as Base', 'base' === P2Flux_WC_Networks::of_order( $old ) );

// A 1.4.0 subscription: its authorization record has no network; renewals go to the Base API.
$GLOBALS['p2flux_test_periods'] = array();
$sub     = p2flux_test_register_subscription( new P2Flux_Test_Subscription( 810, 'active' ) );
$renewal = p2flux_test_register_order( new P2Flux_Test_Order( 1810, 'pending' ) );
$sub->related = array( 1810 );
$sub->update_meta_data( '_p2flux_env', 'test' );
$sub->update_meta_data( '_p2flux_rate', '1' );
P2Flux_WC_Auth_History::activate( $sub, array( 'id' => '0x' . str_repeat( 'ab', 32 ), 'cap' => P2Flux_WC_Crypto::encrypt( 'p2s2.capability' ), 'environment' => 'test', 'recipient' => BASE_WALLET, 'units' => 12990000, 'period' => 2419200, 'start' => time() - 2419200, 'salt' => '7', 'allowance' => 'unlimited', 'contract_version' => 2 ) );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'tx_hash' => '0x' . tx( 810 ), 'period_index' => 1 ) );
$outcome = P2Flux_WC_Charger::collect( 810, 1810 );
check( 'a 1.4.0 authorization renews on Base', 'charged' === $outcome['status'] && 1 === count( p2flux_test_calls( '/v1/charges' ) ) && 'p2s2.capability' === p2flux_test_calls( '/v1/charges' )[0]['payload']['subscription'] );
check( 'with the 1.4.0 note and no network meta', in_array( 'P2Flux collected this billing period. Transaction: ' . P2Flux_WC_Client::explorer_url( 'test' ) . '/tx/0x' . tx( 810 ) . ' Order reference sent to P2Flux: 1810.', $renewal->notes, true ) || ( 0 === strpos( $renewal->notes[0], 'P2Flux collected this billing period. Transaction: ' . P2Flux_WC_Client::explorer_url( 'test' ) . '/tx/0x' . tx( 810 ) ) && '' === (string) $renewal->get_meta( '_p2flux_network' ) ) );

// Base answers about the network fee or a paused relayer keep their 1.4.0 meaning.
$base_wait = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'RELAYER_NOT_READY' ) ) );
check( 'RELAYER_NOT_READY on Base is still a transient retry', 'pending' === $base_wait['outcome'] && 'transient' === $base_wait['counter'] && P2Flux_WC_Renewal::TRANSIENT_DELAY === $base_wait['delay'] );
$base_short = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'INSUFFICIENT_ALLOWANCE' ) ) );
check( 'INSUFFICIENT_ALLOWANCE on Base is still dunning (restore), not re-authorization', P2Flux_WC_Collection::DUNNING === $base_short['collection'] );

// =================================================================================================
echo "\none-time: a Tron-only store\n";

$tron_only = settings( array( 'networks' => 'tron', 'tron_recipient' => TRON_WALLET, 'recipient' => '' ) );
$order     = new_order( 820 );
p2flux_test_respond( '/tron/v1/payments', array( 'network' => 'tron', 'intent' => 'p2t2.k1.tron-820.mac', 'reference' => '0x' . str_repeat( 'ef', 32 ), 'expires_at' => time() + 3600 ) );
p2flux_test_reset_calls();
$context = P2Flux_WC_Networks::one_time_context( $order, $tron_only, TRON_PRICE, '1', 'test' );
$intent  = P2Flux_WC_Payments::ensure_intent( $order, $context );
$sent    = p2flux_test_calls( '/tron/v1/payments' );
check( 'a Tron intent is created on the Tron API', is_array( $intent ) && 'p2t2.k1.tron-820.mac' === $intent['intent'] && 1 === count( $sent ) && 0 === count( p2flux_test_calls( '/v1/payments' ) ) );
check( 'to the Tron wallet, exactly as typed', TRON_WALLET === $sent[0]['payload']['recipient'] );
check( 'with no Base-only option', ! array_intersect( array( 'gas_payment_mode', 'contract_version', 'private_payment', 'tron_recipient' ), array_keys( $sent[0]['payload'] ) ) );
check( 'the ledger says Tron', 'tron' === P2Flux_WC_Intents::find( $order, $intent['intent'] )['network'] && TRON_WALLET === $order->get_meta( '_p2flux_recipient' ) );
$small = P2Flux_WC_Networks::one_time_context( new_order( 821 ), $tron_only, 990000, '1', 'test' );
check( 'under 1 USDT is refused with a sentence', is_wp_error( $small ) && 'p2flux_bounds' === $small->get_error_code() );
p2flux_test_reset_calls();
$again = P2Flux_WC_Payments::ensure_intent( $order, $context );
check( 'a reload reuses the Tron intent', $again['intent'] === $intent['intent'] && 0 === count( p2flux_test_calls( '/tron/v1/payments' ) ) );
$switch = P2Flux_WC_Payments::switch_mode( $order, P2Flux_WC_Sponsorship::SPONSORED );
check( 'a Tron intent has no network-fee mode to switch', is_wp_error( $switch ) );

// The customer paid; the page finds it by asking (the Tron window sends the page nothing).
$_POST = array();
p2flux_test_respond( '/tron/v1/payments/verify', array( 'valid' => true, 'network' => 'tron', 'tx_id' => tx( 820 ), 'reference' => '0x' . str_repeat( 'ef', 32 ), 'amount' => '12.99', 'status' => 'paid', 'accounting' => array( 'merchant_net_units' => '12750000', 'lent_energy_units' => '110000' ) ) );
p2flux_test_reset_calls();
P2Flux_WC_Jobs::recover_order( 820 );
$verify = p2flux_test_calls( '/tron/v1/payments/verify' );
check( 'recovery asks the Tron API, without a transaction id', 1 === count( $verify ) && ! isset( $verify[0]['payload']['tx_id'] ) );
check( 'the order is paid once', $order->is_paid() && '0x' . tx( 820 ) === $order->completed_with );
check( 'the order says Tron and keeps the Tron transaction id', 'tron' === $order->get_meta( '_p2flux_network' ) && tx( 820 ) === $order->get_meta( '_p2flux_tx_id' ) );
check( 'the note names the network and links tronscan', (bool) array_filter( $order->notes, static function ( $n ) { return false !== strpos( $n, 'USDT on Tron' ) && false !== strpos( $n, 'nile.tronscan.org/#/transaction/' . tx( 820 ) ); } ) );
check( 'the economics note says USDT and claims nothing about gas', (bool) array_filter( $order->notes, static function ( $n ) { return false !== strpos( $n, '12.75 USDT' ) && false !== strpos( $n, '0.11 USDT' ); } ) && ! array_filter( $order->notes, static function ( $n ) { return false !== stripos( $n, 'gasless' ) || false !== strpos( $n, 'ETH' ); } ) );
P2Flux_WC_Jobs::recover_order( 820 );
check( 'the same payment found again changes nothing', 1 === count( array_filter( $order->notes, static function ( $n ) { return false !== strpos( $n, 'verified on chain' ); } ) ) && '' === (string) $order->get_meta( '_p2flux_unexpected_payment' ) );

// =================================================================================================
echo "\none-time: a store that takes both\n";

$both  = settings( array( 'networks' => 'both', 'tron_recipient' => TRON_WALLET ) );
$order = new_order( 830 );
p2flux_test_respond( '/v1/payments', array( 'intent' => 'p2f1.k1.dual-830.mac', 'reference' => '0x' . str_repeat( '12', 32 ), 'expires_at' => time() + 3600 ) );
p2flux_test_reset_calls();
$context = P2Flux_WC_Networks::one_time_context( $order, $both, TRON_PRICE, '1', 'test' );
$intent  = P2Flux_WC_Payments::ensure_intent( $order, $context );
$sent    = p2flux_test_calls( '/v1/payments' );
check( 'no choice: one Base order that also takes USDT (the hosted picker decides)', 1 === count( $sent ) && TRON_WALLET === $sent[0]['payload']['tron_recipient'] && BASE_WALLET === $sent[0]['payload']['recipient'] );
check( 'the ledger keeps the Tron wallet', TRON_WALLET === P2Flux_WC_Intents::find( $order, $intent['intent'] )['tron_recipient'] );
$tiny = P2Flux_WC_Networks::one_time_context( new_order( 831 ), $both, 500000, '1', 'test' );
check( 'under 1 USDC the Base order carries no Tron wallet (the checkout would not offer it)', ! isset( $tiny['tron_recipient'] ) && ! isset( $tiny['network'] ) );

$picked = new_order( 832 );
$_POST  = array( 'p2flux_network' => 'tron' );
$tctx   = P2Flux_WC_Networks::one_time_context( $picked, $both, TRON_PRICE, '1', 'test' );
check( 'the customer picked USDT: a Tron intent', 'tron' === ( $tctx['network'] ?? '' ) && TRON_WALLET === $tctx['recipient'] && ! isset( $tctx['tron_recipient'] ) );
$_POST = array( 'p2flux_network' => 'solana' );
check( 'an unknown pick falls back to Base', ! isset( P2Flux_WC_Networks::one_time_context( $picked, $both, TRON_PRICE, '1', 'test' )['network'] ) );
$_POST = array();
$picked->update_meta_data( P2Flux_WC_Networks::CHOICE_META, 'tron' );
check( 'the pick kept on the order holds on the pay page', 'tron' === ( P2Flux_WC_Networks::one_time_context( $picked, $both, TRON_PRICE, '1', 'test' )['network'] ?? '' ) );
check( 'a pick of a network the store does not take is ignored', ! isset( P2Flux_WC_Networks::one_time_context( $picked, $v14, TRON_PRICE, '1', 'test' )['network'] ) );

// The customer paid the Base order on Tron: the Base API reports the Tron leg.
p2flux_test_respond( '/v1/payments/recover', array( 'found' => true, 'valid' => true, 'network' => 'tron', 'tx_hash' => '0x' . tx( 830 ), 'amount' => '12.99', 'gas_payment_mode' => 'native', 'accounting' => array( 'merchant_net_units' => '12860100' ) ) );
P2Flux_WC_Jobs::recover_order( 830 );
check( 'the dual order is paid, on Tron', $order->is_paid() && 'tron' === P2Flux_WC_Networks::of_order( $order ) && tx( 830 ) === $order->get_meta( '_p2flux_tx_id' ) );
check( 'the settled intent is the Base one', 'p2f1.k1.dual-830.mac' === $order->get_meta( '_p2flux_settled_intent' ) );

// A second payment on Base for the same order: P2Flux counts one, and says so.
$order->update_meta_data( '_p2flux_intent_ledger', $order->get_meta( '_p2flux_intent_ledger' ) );
P2Flux_WC_Intents::revive( $order, 'p2f1.k1.dual-830.mac' );
p2flux_test_respond( '/v1/payments/recover', array( 'found' => true, 'valid' => false, 'code' => 'PAYMENT_ALREADY_PROCESSED', 'reason' => 'PAID_ON_OTHER_NETWORK', 'tx_hash' => '0x' . tx( 8301 ) ) );
P2Flux_WC_Jobs::recover_order( 830 );
$dup = json_decode( (string) $order->get_meta( '_p2flux_unexpected_payment' ), true );
check( 'a payment on the other network is flagged for a refund', is_array( $dup ) && ! empty( $dup['duplicate'] ) && '0x' . tx( 8301 ) === $dup['tx_hash'] && TRON_PRICE === $dup['units'] );
check( 'the order was paid once, by the first payment', '0x' . tx( 830 ) === $order->get_meta( '_p2flux_tx_hash' ) && 1 === count( array_filter( $order->notes, static function ( $n ) { return false !== strpos( $n, 'verified on chain' ); } ) ) );
check( 'the note names the second payment as USDC on Base', (bool) array_filter( $order->notes, static function ( $n ) { return false !== strpos( $n, 'second payment of 12.99 USDC' ) && false !== strpos( $n, 'basescan' ); } ), json_encode( array_slice( $order->notes, -1 ) ) );
P2Flux_WC_Jobs::recover_order( 830 );
check( 'and only once', 1 === count( array_filter( $order->notes, static function ( $n ) { return false !== strpos( $n, 'second payment' ); } ) ) );

// =================================================================================================
echo "\nrefunds\n";

$order = wc_get_order( 820 ); // Tron-only, paid on Tron with a push intent (p2t2), as both Tron APIs take them
$GLOBALS['wc_refunds'] = array();
p2flux_test_respond( '/tron/v1/capabilities', array( 'network' => 'tron', 'chain_id' => 3448148188 ) );
// The deployed API: a push refund's prepare needs a merchant token for the receiving wallet.
p2flux_test_respond(
	'/tron/v1/refunds/prepare',
	static function ( $payload ) {
		unset( $payload );
		$last = end( $GLOBALS['p2flux_test_calls'] );
		return 'p2m1.tok' === ( $last['headers']['p2flux-merchant-token'] ?? '' )
			? array( 200, array( 'refund_token' => 'p2trefund1.k1.r.mac', 'refund_amount' => '12.99', 'refund_amount_units' => '12990000' ) )
			: array( 400, array( 'error' => 'EXCHANGE_NOT_SELLER', 'reason' => 'MERCHANT_TOKEN_REQUIRED' ) );
	}
);
p2flux_test_respond( '/tron/v1/merchant-token', array( 'network' => 'tron', 'merchant_token' => 'p2m1.tok', 'wallet' => TRON_WALLET, 'expires_at' => time() + 30 * 86400 ) );
p2flux_test_reset_calls();
$refused = P2Flux_WC_Refunds::prepare( $order );
check( 'a push refund with no wallet signature asks for one, sends and reserves nothing', is_wp_error( $refused ) && 'p2flux_tron_wallet' === $refused->get_error_code() && 0 === count( p2flux_test_calls() ) && '' === P2Flux_WC_Refunds::state( $order )['status'] );

$ask = P2Flux_WC_Refunds::wallet_request( $order );
check( 'the wallet is asked to sign the API\'s merchant-token text for the wallet paid', is_array( $ask ) && TRON_WALLET === $ask['wallet'] && $ask['message'] === \P2FluxWC\Vendor\P2Flux\P2FluxClient::tronMerchantTokenMessage( 3448148188, TRON_WALLET, $ask['issued_at'], 'https://api-test.p2flux.com/tron' ) );
check( 'the text says it moves nothing, for this wallet, chain and API', false !== strpos( $ask['message'], 'moves no funds' ) && false !== strpos( $ask['message'], 'Wallet: ' . TRON_WALLET ) && false !== strpos( $ask['message'], 'Chain ID: 3448148188' ) && false !== strpos( $ask['message'], 'API: https://api-test.p2flux.com' ) );

$sig   = '0x' . str_repeat( 'ab', 65 );
$proof = array( 'wallet' => TRON_WALLET, 'signature' => $sig, 'issued_at' => (string) time() );
p2flux_test_reset_calls();
$other = P2Flux_WC_Refunds::prepare( $order, array( 'wallet' => 'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8' ) + $proof );
check( 'a signature from another wallet is refused before any call', is_wp_error( $other ) && 'p2flux_tron_wallet' === $other->get_error_code() && 0 === count( p2flux_test_calls() ) );
$old = P2Flux_WC_Refunds::prepare( $order, array( 'issued_at' => (string) ( time() - 600 ) ) + $proof );
check( 'a stale signature is refused before any call', is_wp_error( $old ) && 0 === count( p2flux_test_calls() ) );
$bad = P2Flux_WC_Refunds::prepare( $order, array( 'signature' => '0x12' ) + $proof );
check( 'a malformed signature is refused before any call', is_wp_error( $bad ) && 0 === count( p2flux_test_calls() ) );

p2flux_test_reset_calls();
$prepared = P2Flux_WC_Refunds::prepare( $order, $proof );
$minted   = p2flux_test_calls( '/tron/v1/merchant-token' );
$sent     = p2flux_test_calls( '/tron/v1/refunds/prepare' );
check( 'the signature is exchanged for a merchant token at the Tron API', 1 === count( $minted ) && array( 'wallet' => TRON_WALLET, 'signature' => $sig, 'issued_at' => (int) $proof['issued_at'] ) === $minted[0]['payload'] );
check( 'the push refund is prepared on the Tron API with that token', is_array( $prepared ) && 1 === count( $sent ) && 'p2m1.tok' === $sent[0]['headers']['p2flux-merchant-token'] && 'p2t2.k1.tron-820.mac' === $sent[0]['payload']['intent'] );
check( 'naming the payment by its bare Tron id, in full (USDT, 6 decimals)', tx( 820 ) === $sent[0]['payload']['tx_id'] && (string) TRON_PRICE === $sent[0]['payload']['amount'] );
check( 'the hosted refund page opens with the refund token', P2Flux_WC_Client::checkout_url( 'test' ) . '/#/refund/p2trefund1.k1.r.mac' === $prepared['url'] && 'tron' === $prepared['network'] );
check( 'the merchant token is kept nowhere on the order', false === strpos( serialize( $order ), 'p2m1.tok' ) && false === strpos( json_encode( $GLOBALS['p2flux_test_options'] ), 'p2m1.tok' ) );
check( 'and the refund is reserved', P2Flux_WC_Refunds::RESERVED === P2Flux_WC_Refunds::state( $order )['status'] );

// Confirming, in both shapes the Tron API has used: never recorded until REFUNDED.
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'network' => 'tron', 'status' => 'CONFIRMING', 'state' => 'confirming', 'refund_tx_id' => tx( 8201 ), 'retry_after' => 10 ) );
$v = P2Flux_WC_Refunds::verify( $order, tx( 8201 ) );
check( 'push refund 200 CONFIRMING: confirming, nothing recorded', is_array( $v ) && 'confirming' === $v['status'] && 0 === count( $GLOBALS['wc_refunds'] ) );
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'error' => 'REFUND_CONFIRMING', 'code' => 'REFUND_CONFIRMING', 'action' => 'WAIT' ), 409 );
$v = P2Flux_WC_Refunds::verify( $order, '' );
check( 'REFUND_CONFIRMING (409): confirming, nothing recorded, the same transaction asked again', is_array( $v ) && 'confirming' === $v['status'] && '0x' . tx( 8201 ) === $v['tx_hash'] && 0 === count( $GLOBALS['wc_refunds'] ) && P2Flux_WC_Refunds::SENT === P2Flux_WC_Refunds::state( $order )['status'] );
$asked = p2flux_test_calls( '/tron/v1/refunds/verify' );
check( 'verify sends the intent, the payment and the refund in USDT units, with no token', 'p2t2.k1.tron-820.mac' === end( $asked )['payload']['intent'] && (string) TRON_PRICE === end( $asked )['payload']['refund_amount'] && tx( 8201 ) === end( $asked )['payload']['refund_tx_id'] && array() === end( $asked )['headers'] );
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'status' => 'REFUNDED', 'network' => 'tron', 'refund_tx_id' => tx( 8201 ), 'refund_state' => 'refunded' ) );
$verified = P2Flux_WC_Refunds::verify( $order, tx( 8201 ) );
check( 'the Tron refund page reports the id without 0x, and it verifies', is_array( $verified ) && 'refunded' === $verified['status'] );
check( 'WooCommerce records it once, the order total, in USDT with the tronscan link', 1 === count( $GLOBALS['wc_refunds'] ) && $order->get_total() === $GLOBALS['wc_refunds'][0]['amount'] && false === $GLOBALS['wc_refunds'][0]['refund_payment'] && 0 === strpos( $GLOBALS['wc_refunds'][0]['reason'], 'Refunded in USDT via P2Flux: ' ) && false !== strpos( $GLOBALS['wc_refunds'][0]['reason'], 'nile.tronscan.org/#/transaction/' . tx( 8201 ) ) );
P2Flux_WC_Refunds::verify( $order, tx( 8201 ) );
P2Flux_WC_Refunds::verify( $order, '' );
check( 'asked again (two admins, a reload): never recorded twice', 1 === count( $GLOBALS['wc_refunds'] ) );
check( 'and nothing more can be prepared', is_wp_error( P2Flux_WC_Refunds::prepare( $order, $proof ) ) );

// A refund sent from the wallet by hand, its id pasted: checked by P2Flux first, recorded only then.
$hand = new_order( 825 );
p2flux_test_reset_calls();
foreach ( array( '_p2flux_env' => 'test', '_p2flux_tx_hash' => '0x' . tx( 825 ), '_p2flux_settled_intent' => 'p2t2.k1.tron-825.mac', '_p2flux_paid_units' => TRON_PRICE, '_p2flux_recipient' => TRON_WALLET, P2Flux_WC_Networks::PAID_META => 'tron' ) as $k => $val ) {
	$hand->update_meta_data( $k, $val );
}
$GLOBALS['wc_refunds'] = array();
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'error' => 'REFUND_TRANSACTION_MISMATCH' ), 400 );
$miss = P2Flux_WC_Refunds::verify( $hand, tx( 8259 ), true );
check( 'a pasted transaction P2Flux does not confirm records nothing', is_wp_error( $miss ) && 0 === count( $GLOBALS['wc_refunds'] ) );
check( 'definitely not this refund: said so, and the order is as it was (refund and paste still offered)', 'p2flux_not_this_refund' === $miss->get_error_code() && '' === P2Flux_WC_Refunds::state( $hand )['status'] && '' === (string) P2Flux_WC_Refunds::state( $hand )['refund_tx_hash'] );
foreach ( array( 'REFUND_RECORDED_ELSEWHERE', 'TRANSACTION_REVERTED', 'REFUND_AMOUNT_INVALID' ) as $refusal ) {
	p2flux_test_respond( '/tron/v1/refunds/verify', array( 'error' => $refusal ), 400 );
	$miss = P2Flux_WC_Refunds::verify( $hand, tx( 8258 ), true );
	check( $refusal . ' for a pasted id: not this order\'s refund, nothing written', is_wp_error( $miss ) && 'p2flux_not_this_refund' === $miss->get_error_code() && '' === P2Flux_WC_Refunds::state( $hand )['status'] );
}
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'network' => 'tron', 'status' => 'CONFIRMING', 'state' => 'confirming' ) );
$wait = P2Flux_WC_Refunds::verify( $hand, tx( 8257 ), true );
check( 'a pasted id P2Flux has not seen yet (CONFIRMING): asked again, but nothing written - a typo never locks the refund', is_array( $wait ) && 'confirming' === $wait['status'] && '' === P2Flux_WC_Refunds::state( $hand )['status'] );
$GLOBALS['wp_http_fail'] = false;
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'error' => 'INTERNAL' ), 500 );
$down = P2Flux_WC_Refunds::verify( $hand, tx( 8257 ), true );
check( 'P2Flux unavailable for a pasted id: nothing written either', is_wp_error( $down ) && 'p2flux_unavailable' === $down->get_error_code() && '' === P2Flux_WC_Refunds::state( $hand )['status'] );
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'status' => 'REFUNDED', 'network' => 'tron', 'refund_tx_id' => tx( 8251 ) ) );
$ok = P2Flux_WC_Refunds::verify( $hand, tx( 8251 ), true );
check( 'once P2Flux confirms it, it is recorded once, with no prepare and no token', is_array( $ok ) && 'refunded' === $ok['status'] && 1 === count( $GLOBALS['wc_refunds'] ) && 0 === count( p2flux_test_calls( '/tron/v1/merchant-token' ) ) && 0 === count( p2flux_test_calls( '/tron/v1/refunds/prepare' ) ) );

// A transfer the refund page reported that P2Flux says is not the refund: kept for a person (MISMATCH).
$page = new_order( 827 );
foreach ( array( '_p2flux_env' => 'test', '_p2flux_tx_hash' => '0x' . tx( 827 ), '_p2flux_settled_intent' => 'p2t2.k1.tron-827.mac', '_p2flux_paid_units' => TRON_PRICE, '_p2flux_recipient' => TRON_WALLET, P2Flux_WC_Networks::PAID_META => 'tron' ) as $k => $val ) {
	$page->update_meta_data( $k, $val );
}
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'error' => 'REFUND_RECORDED_ELSEWHERE' ), 409 );
$miss = P2Flux_WC_Refunds::verify( $page, tx( 8271 ) );
check( 'a reported transfer refused for good: MISMATCH with a note, not "could not confirm yet"', is_wp_error( $miss ) && 'p2flux_mismatch' === $miss->get_error_code() && P2Flux_WC_Refunds::MISMATCH === P2Flux_WC_Refunds::state( $page )['status'] );
p2flux_test_respond( '/tron/v1/refunds/verify', array( 'status' => 'REFUNDED', 'network' => 'tron', 'refund_tx_id' => tx( 8272 ) ) );
$ok = P2Flux_WC_Refunds::verify( $page, tx( 8272 ), true );
check( 'the right id pasted afterwards still records the refund', is_array( $ok ) && 'refunded' === $ok['status'] && P2Flux_WC_Refunds::REFUNDED === P2Flux_WC_Refunds::state( $page )['status'] );
ob_start();
( new ReflectionMethod( 'P2Flux_WC_Admin', 'render_refund' ) )->invoke( null, $hand, array( 'status' => P2Flux_WC_Refunds::MISMATCH ) + P2Flux_WC_Refunds::state( $hand ), '0x' . tx( 825 ) );
$box = ob_get_clean();
check( 'in MISMATCH, a Tron order still offers the paste field next to Re-check', false !== strpos( $box, 'p2flux-refund-recheck' ) && false !== strpos( $box, 'p2flux-refund-paste' ) && false !== strpos( $box, 'p2flux-refund-tx' ) );

// The API refuses the token (revoked, another wallet): nothing reserved, a sentence.
$again = new_order( 826 );
foreach ( array( '_p2flux_env' => 'test', '_p2flux_tx_hash' => '0x' . tx( 826 ), '_p2flux_settled_intent' => 'p2t2.k1.tron-826.mac', '_p2flux_paid_units' => TRON_PRICE, '_p2flux_recipient' => TRON_WALLET, P2Flux_WC_Networks::PAID_META => 'tron' ) as $k => $val ) {
	$again->update_meta_data( $k, $val );
}
$GLOBALS['seen_state'] = null;
p2flux_test_respond(
	'/tron/v1/merchant-token',
	static function ( $payload ) use ( $again ) {
		unset( $payload );
		$GLOBALS['seen_state'] = P2Flux_WC_Refunds::state( $again )['status'];
		return array( 400, array( 'error' => 'INVALID_SIGNATURE' ) );
	}
);
P2Flux_WC_Refunds::prepare( $again, $proof );
check( 'the refund is reserved before the token is asked for (a second click meanwhile is refused)', P2Flux_WC_Refunds::RESERVED === $GLOBALS['seen_state'] && '' === P2Flux_WC_Refunds::state( $again )['status'] );
p2flux_test_respond( '/tron/v1/merchant-token', array( 'network' => 'tron', 'merchant_token' => 'p2m1.other', 'wallet' => TRON_WALLET, 'expires_at' => time() + 30 * 86400 ) );
$no = P2Flux_WC_Refunds::prepare( $again, $proof );
check( 'MERCHANT_TOKEN_REQUIRED: a sentence about the signature, the reservation cleared', is_wp_error( $no ) && 'p2flux_tron_wallet' === $no->get_error_code() && '' === P2Flux_WC_Refunds::state( $again )['status'] );
p2flux_test_respond( '/tron/v1/merchant-token', array( 'error' => 'INVALID_SIGNATURE' ), 400 );
$no = P2Flux_WC_Refunds::prepare( $again, $proof );
check( 'a signature P2Flux refuses: nothing prepared, nothing reserved', is_wp_error( $no ) && '' === P2Flux_WC_Refunds::state( $again )['status'] );

$order = wc_get_order( 830 ); // dual, paid on Tron
p2flux_test_reset_calls();
$refused = P2Flux_WC_Refunds::prepare( $order );
check( 'a Base order paid on Tron is refused with a sentence (backend pending)', is_wp_error( $refused ) && 'p2flux_tron_dual_refund' === $refused->get_error_code() );
check( 'nothing was asked, nothing reserved', 0 === count( p2flux_test_calls() ) && '' === P2Flux_WC_Refunds::state( $order )['status'] );

// =================================================================================================
echo "\nsubscriptions on Tron\n";

settings( array( 'networks' => 'tron', 'tron_recipient' => TRON_WALLET ) );

$GLOBALS['p2flux_test_periods'] = array();
$GLOBALS['p2flux_test_locks']   = array();
$sub    = p2flux_test_register_subscription( new P2Flux_Test_Subscription( 840, 'pending' ) );
$parent = p2flux_test_register_order( new P2Flux_Suite_Order( 1840, 'pending' ) );
$sub->related = array( 1840 );
$sub->update_meta_data( '_p2flux_env', 'test' );
$sub->update_meta_data( '_p2flux_rate', '1' );
$sub->billing_period = 'day';
$salt  = '0x' . str_repeat( '5a', 32 );
$start = time() - 60;
$terms = array( 'v' => 1, 'chain' => 3448148188, 'recipient' => '0x41aa', 'amount' => '12990000', 'period' => 86400, 'start' => $start, 'end' => 0, 'salt' => $salt, 'max_gas' => '5000000', 'payer' => '0x41bb' );
$cap   = tron_capability( $terms );
$AUTH  = '0x' . str_repeat( 'cc', 32 );

// The setup.
$GLOBALS['home'] = 'https://shop.example/';
p2flux_test_respond( '/tron/v1/capabilities', array() );
p2flux_test_respond( '/tron/v1/subscriptions', array( 'network' => 'tron', 'setup' => tron_capability( array( 'salt' => $salt ) ), 'amount' => '12.99', 'period' => 86400, 'max_gas_reimbursement' => '5', 'expires_at' => time() + 86400 ) );
p2flux_test_reset_calls();
$setup = P2Flux_WC_Webhook::create_setup( P2Flux_WC_Client::for_environment( 'test' ), array( 'recipient' => TRON_WALLET, 'amount' => '12.99', 'period' => 86400 ), $parent );
$sent  = p2flux_test_calls( '/tron/v1/subscriptions' );
check( 'a Tron setup carries the webhook and no way back (return_url is Base-only)', 1 === count( $sent ) && 0 === strpos( $sent[0]['payload']['notify_url'], 'https://shop.example/?wc-api=p2flux_subscription' ) && ! isset( $sent[0]['payload']['return_url'] ) );
$fields = P2Flux_WC_Webhook::tron_setup_fields( $setup );
check( 'the pending record learns the network and the network fee cap', 'tron' === $fields['network'] && 5000000 === $fields['max_fee_units'] && $fields['reuse_until'] > time() + 3600 );
$GLOBALS['home'] = 'http://localhost/';
try {
	P2Flux_WC_Webhook::create_setup( P2Flux_WC_Client::for_environment( 'test' ), array( 'recipient' => TRON_WALLET, 'amount' => '12.99', 'period' => 86400 ), $parent );
	check( 'a store P2Flux cannot reach gets no Tron setup', false );
} catch ( \Exception $e ) {
	check( 'a store P2Flux cannot reach gets no Tron setup', true );
}
$GLOBALS['home'] = 'https://shop.example/';

P2Flux_WC_Auth_History::set_pending( $sub, array( 'purpose' => 'initial', 'setup_token' => 'p2tsetup1.x', 'salt' => $salt, 'expires' => time() + 3600, 'reuse_until' => time() + 3000, 'units' => 12990000, 'period' => 86400, 'recipient' => TRON_WALLET, 'environment' => 'test', 'order_id' => 1840, 'network' => 'tron', 'max_fee_units' => 5000000 ) );

$status = array( 'network' => 'tron', 'subscription_id' => $AUTH, 'payer' => 'TPayer', 'recipient' => TRON_WALLET, 'amount' => '12.99', 'period' => 86400, 'revoked' => false, 'ended' => false, 'current_period' => 0, 'last_charged_period' => 0, 'next_charge_at' => $start + 86400 );

// Activation: what the capability says must be this setup's.
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'recipient' => strtolower( TRON_WALLET ) ) + $status );
$wrong = P2Flux_WC_Activation::store( $sub, $parent, $cap );
check( 'a payout wallet that differs only in case is another wallet', is_wp_error( $wrong ) && 'RECIPIENT_MISMATCH' === $wrong->get_error_code() );
$other = P2Flux_WC_Activation::store( $sub, $parent, tron_capability( array( 'salt' => '0x' . str_repeat( '00', 32 ) ) + $terms ) );
check( 'another setup\'s capability is refused by its salt', is_wp_error( $other ) && 'SETUP_MISMATCH' === $other->get_error_code() );
$base_cap = P2Flux_WC_Activation::store( $sub, $parent, 'p2s2.capability' );
check( 'a Base capability for a Tron setup is refused before any call', is_wp_error( $base_cap ) && 'SETUP_MISMATCH' === $base_cap->get_error_code() );

p2flux_test_respond( '/tron/v1/subscriptions/status', $status );
$stored = P2Flux_WC_Activation::store( $sub, $parent, $cap );
$record = P2Flux_WC_Auth_History::active( $sub );
check( 'the matching capability is stored, encrypted', true === $stored && $record && 'p2ts1' === substr( P2Flux_WC_Auth_History::capability( $sub, $AUTH ), 0, 5 ) && false === strpos( (string) $record['cap'], 'p2ts1' ) );
check( 'the authorization is tagged Tron, with the signed terms', 'tron' === $record['network'] && TRON_WALLET === $record['recipient'] && 12990000 === $record['units'] && $start === $record['start'] && 5000000 === $record['max_fee_units'] );

// Period 0: paid by the customer when signing - never charged again.
p2flux_test_reset_calls();
$outcome = P2Flux_WC_Charger::collect( 840, 1840 );
check( 'period 0 settles from the chain\'s status, with no charge sent', 'charged' === $outcome['status'] && 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) && 0 === count( p2flux_test_calls( '/v1/charges' ) ) );
check( 'the signup order is paid and says Tron', $parent->is_paid() && 'tron' === $parent->get_meta( '_p2flux_network' ) && (bool) array_filter( $parent->notes, static function ( $n ) { return false !== strpos( $n, 'USDT on Tron' ); } ) );
$twice = P2Flux_WC_Charger::collect( 840, 1840 );
check( 'asking again changes nothing', 'refused' === $twice['status'] && 'ALREADY_PAID' === $twice['code'] && 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) );

// Period 0's transaction, from the webhook.
check( 'an event for an authorization this store does not know asks to be sent again while a setup is open', 200 === P2Flux_WC_Webhook::tron_charged( $sub, array( 'subscription_id' => '0x' . str_repeat( '99', 32 ), 'period_index' => 0, 'tx_id' => tx( 840 ) ) ) );
check( 'the charged event names period 0\'s transaction', 200 === P2Flux_WC_Webhook::tron_charged( $sub, array( 'network' => 'tron', 'subscription_id' => $AUTH, 'period_index' => 0, 'tx_id' => tx( 840 ) ) ) && '0x' . tx( 840 ) === $parent->get_meta( '_p2flux_tx_hash' ) && tx( 840 ) === P2Flux_WC_Auth_History::get( $sub, $AUTH )['first_tx'] );
check( 'and adds a note with its tronscan link once', 1 === count( array_filter( $parent->notes, static function ( $n ) { return false !== strpos( $n, 'transaction/' . tx( 840 ) ); } ) ) );
P2Flux_WC_Webhook::tron_charged( $sub, array( 'network' => 'tron', 'subscription_id' => $AUTH, 'period_index' => 0, 'tx_id' => tx( 840 ) ) );
check( 'the same event again changes nothing', 1 === count( array_filter( $parent->notes, static function ( $n ) { return false !== strpos( $n, 'transaction/' . tx( 840 ) ); } ) ) );

// A Tron webhook signup that arrives with the period-0 charge: the first second payment never double-activates.
$second_parent = p2flux_test_register_order( new P2Flux_Suite_Order( 1841, 'pending' ) );
$claim = P2Flux_WC_Periods::claim( array( 'auth_id' => $AUTH, 'period_index' => 0, 'subscription_id' => 840, 'engine' => 'wcs', 'order_id' => 1841, 'units' => 12990000, 'environment' => 'test' ) );
check( 'period 0 can never pay a second order', false === $claim );

// Renewals: period 1.
function renewal_scenario( $sub, $id ) {
	$order = p2flux_test_register_order( new P2Flux_Test_Order( $id, 'pending' ) );
	$sub->related[] = $id;
	$sub->set_status( 'active' );
	P2Flux_WC_Collection::set( $sub, P2Flux_WC_Collection::NORMAL, array( 'renewal_order_id' => 0 ) );
	return $order;
}
$a = P2Flux_WC_Auth_History::get( $sub, $AUTH );
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 86400 - 60 ) );
$renewal = renewal_scenario( $sub, 1842 );
p2flux_test_reset_calls();
p2flux_test_respond( '/tron/v1/charges', array( 'status' => 'CHARGED', 'network' => 'tron', 'period_index' => 1, 'tx_id' => tx( 842 ), 'tx_hash' => '0x' . tx( 842 ), 'net' => '12.47', 'fee' => '0.19', 'fixed_fee' => '0.05', 'gas_reimbursement' => '0.28' ) );
$outcome = P2Flux_WC_Charger::collect( 840, 1842 );
$charge  = p2flux_test_calls( '/tron/v1/charges' );
check( 'a renewal is charged on the Tron API with the Tron capability', 'charged' === $outcome['status'] && 1 === count( $charge ) && 0 === strpos( $charge[0]['payload']['subscription'], 'p2ts1.' ) && 0 === count( p2flux_test_calls( '/v1/charges' ) ) );
check( 'no merchant_ref goes to Tron', ! isset( $charge[0]['payload']['merchant_ref'] ) );
check( 'the renewal is paid with its Tron transaction', $renewal->is_paid() && tx( 842 ) === $renewal->get_meta( '_p2flux_tx_id' ) && (bool) array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'nile.tronscan.org/#/transaction/' . tx( 842 ) ); } ) );
check( 'with what the merchant got, network fee included', (bool) array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, '12.47 USDT' ) && false !== strpos( $n, 'network fee 0.28' ); } ) );

// The network fee is above the cap: wait, no customer email, no re-authorization.
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 2 * 86400 - 60 ) );
$renewal = renewal_scenario( $sub, 1843 );
p2flux_test_reset_calls();
p2flux_test_respond( '/tron/v1/charges', array( 'error' => 'NETWORK_FEE_HIGH', 'network_fee_units' => '6100000', 'max_network_fee_units' => '5000000', 'retry_after' => 1800 ), 409 );
$outcome = P2Flux_WC_Charger::collect( 840, 1843 );
$jobs    = scheduled( 1843, P2Flux_WC_Jobs::RECHARGE );
check( 'NETWORK_FEE_HIGH: pending, retried when the API says', 'pending' === $outcome['status'] && 1 === count( $jobs ) && 1800 === $jobs[0]['delay'] );
check( 'the order is not failed and the subscription keeps collecting', 'pending' === $renewal->get_status() && P2Flux_WC_Collection::NORMAL === P2Flux_WC_Collection::get( $sub )['state'] );
check( 'the note says why, in plain words', (bool) array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'network fee for this renewal is above' ); } ) );
$above = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'NETWORK_FEE_ABOVE_SIGNED_MAX', 'reason' => 'SIGN_AGAIN_WITH_HIGHER_MAX' ), 'tron' ) );
check( 'NETWORK_FEE_ABOVE_SIGNED_MAX waits too (signing again would sign the same cap)', 'pending' === $above['outcome'] && 'fee_wait' === $above['counter'] && null === $above['collection'] && ! $above['notify'] );
$held = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'RELAYER_NOT_READY', 'reason' => 'HOLD', 'retry_after' => 600 ), 'tron' ) );
check( 'a held or paused relayer waits (600 s as asked)', 'pending' === $held['outcome'] && 600 === $held['delay'] );
$day = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'NETWORK_FEE_HIGH' ), 'tron' ), array( 'fee_wait' => P2Flux_WC_Renewal::MAX_FEE_WAIT ) );
check( 'after a day of waiting: failed, for a person, no customer email', 'failed' === $day['outcome'] && 'failed' === $day['order_status'] && $day['admin'] && ! $day['notify'] );
$short = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'INSUFFICIENT_BALANCE' ), 'tron' ) );
check( 'a short wallet is dunning, worded in USDT', P2Flux_WC_Collection::DUNNING === $short['collection'] && false !== strpos( $short['note'], 'USDT' ) );
$allow = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'INSUFFICIENT_ALLOWANCE' ), 'tron' ) );
check( 'a used-up USDT approval asks for a new authorization (no hosted restore on Tron)', P2Flux_WC_Collection::REAUTH_REQUIRED === $allow['collection'] && $allow['notify'] );
$perm = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'PAYER_PERMISSIONS_CHANGED' ), 'tron' ) );
check( 'changed wallet permissions ask for a new authorization', P2Flux_WC_Collection::REAUTH_REQUIRED === $perm['collection'] );
$revoked = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'PERMISSION_REVOKED' ), 'tron' ) );
check( 'a revoked authorization cancels, as on Base', 'cancel' === $revoked['outcome'] );

// ALREADY_CHARGED (an answer lost): reconciled from the chain's status, never charged twice.
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 3 * 86400 - 60 ) );
$renewal = renewal_scenario( $sub, 1844 );
p2flux_test_reset_calls();
p2flux_test_respond( '/tron/v1/charges', array( 'status' => 'ALREADY_CHARGED', 'network' => 'tron', 'period_index' => 3 ) );
$outcome = P2Flux_WC_Charger::collect( 840, 1844 );
check( 'ALREADY_CHARGED is reconciled, not paid blind', 'reconciling' === $outcome['status'] && ! $renewal->is_paid() );
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'last_charged_period' => 3, 'current_period' => 3 ) + $status );
P2Flux_WC_Jobs::reconcile( 1844 );
check( 'the status shows period 3 collected: paid, without a recovered charge', $renewal->is_paid() && 0 === count( p2flux_test_calls( '/v1/charges/recover' ) ) && 0 === count( p2flux_test_calls( '/tron/v1/charges/recover' ) ) );
check( 'and the order says the transaction is not known yet, rather than a broken link', (bool) array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'when P2Flux reports it' ); } ) );
check( 'a renewal period is not described as paid when subscribing', ! array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'when subscribing' ); } ) );

// CONFIRMING that never lands: released after a few looks, and charged again (the contract takes a period once).
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 4 * 86400 - 60 ) );
P2Flux_WC_Collection::reset( $sub, 'reconcile' );
$renewal = renewal_scenario( $sub, 1845 );
p2flux_test_respond( '/tron/v1/charges', array( 'status' => 'CONFIRMING', 'network' => 'tron', 'period_index' => 4, 'tx_id' => tx( 845 ), 'tx_hash' => '0x' . tx( 845 ) ) );
P2Flux_WC_Charger::collect( 840, 1845 );
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'last_charged_period' => 3, 'current_period' => 4 ) + $status );
P2Flux_WC_Jobs::reconcile( 1845 );
P2Flux_WC_Jobs::reconcile( 1845 );
check( 'still confirming: waits', ! $renewal->is_paid() && $renewal->get_meta( '_p2flux_reconciling' ) );
$GLOBALS['p2flux_test_scheduled'] = array();
P2Flux_WC_Jobs::reconcile( 1845 );
check( 'not collected after three looks: released for a new charge', ! $renewal->get_meta( '_p2flux_reconciling' ) && 1 === count( scheduled( 1845, P2Flux_WC_Jobs::RECHARGE ) ) && P2Flux_WC_Periods::CLAIMED === P2Flux_WC_Periods::get( $AUTH, 4 )['state'] );
p2flux_test_respond( '/tron/v1/charges', array( 'status' => 'CHARGED', 'network' => 'tron', 'period_index' => 4, 'tx_id' => tx( 8451 ), 'tx_hash' => '0x' . tx( 8451 ) ) );
P2Flux_WC_Charger::collect( 840, 1845 );
check( 'the retry pays it once', $renewal->is_paid() && '0x' . tx( 8451 ) === $renewal->get_meta( '_p2flux_tx_hash' ) );

// Refunds of Tron subscription payments are not offered by the API yet.
$refused = P2Flux_WC_Refunds::prepare( $renewal );
check( 'a Tron subscription payment is not refunded automatically, and says how to', is_wp_error( $refused ) && 'p2flux_tron_subscription_refund' === $refused->get_error_code() );

// Webhook: a charged event for a renewal that is waiting wakes it.
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 5 * 86400 - 60 ) );
$renewal = renewal_scenario( $sub, 1846 );
p2flux_test_respond( '/tron/v1/charges', array( 'status' => 'CONFIRMING', 'network' => 'tron', 'period_index' => 5, 'tx_id' => tx( 846 ), 'tx_hash' => '0x' . tx( 846 ) ) );
P2Flux_WC_Charger::collect( 840, 1846 );
$GLOBALS['p2flux_test_scheduled'] = array();
P2Flux_WC_Webhook::tron_charged( $sub, array( 'network' => 'tron', 'subscription_id' => $AUTH, 'period_index' => 5, 'tx_id' => tx( 846 ) ) );
$jobs = scheduled( 1846, P2Flux_WC_Jobs::RECONCILE );
check( 'a charged event for a confirming renewal reconciles it now', 1 === count( $jobs ) && 0 === $jobs[0]['delay'] );

// The pay page for a Tron subscription: the fee the customer approves on top.
$GLOBALS['p2flux_test_transients'] = array();
p2flux_test_respond( '/tron/v1/subscriptions/resolve', array( 'network' => 'tron', 'estimated_gas_reimbursement_units' => '310000', 'max_gas_reimbursement_units' => '5000000' ) );
$fees = ( new ReflectionMethod( 'P2Flux_WC_Checkout_Page', 'tron_subscription_fees' ) )->invoke( null, array( 'setup_token' => 'p2tsetup1.k1.' . rtrim( base64_encode( '{}' ), '=' ) . '.mac', 'environment' => 'test', 'max_fee_units' => 5000000 ) );
check( 'the pay page shows the maximum network fee per renewal', '5.00' === $fees['maxFee'] || '5' === $fees['maxFee'] );
check( 'and the estimate when P2Flux gives one below it', isset( $fees['estFee'] ) && ( '0.31' === $fees['estFee'] ) );
p2flux_test_respond( '/tron/v1/subscriptions/resolve', array( 'network' => 'tron' ) );
$GLOBALS['p2flux_test_transients'] = array();
$fees = ( new ReflectionMethod( 'P2Flux_WC_Checkout_Page', 'tron_subscription_fees' ) )->invoke( null, array( 'setup_token' => 'p2tsetup1.k1.e30.mac', 'environment' => 'test', 'max_fee_units' => 5000000 ) );
check( 'without an estimate only the maximum is shown', ! isset( $fees['estFee'] ) && isset( $fees['maxFee'] ) );

// A later period collected says nothing about this one (the chain keeps only the last): a person decides.
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 6 * 86400 - 60 ) );
P2Flux_WC_Collection::reset( $sub, 'reconcile' );
$renewal = renewal_scenario( $sub, 1847 );
p2flux_test_respond( '/tron/v1/charges', array( 'status' => 'CONFIRMING', 'network' => 'tron', 'period_index' => 6, 'tx_id' => tx( 847 ), 'tx_hash' => '0x' . tx( 847 ) ) );
P2Flux_WC_Charger::collect( 840, 1847 );
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'last_charged_period' => 7, 'current_period' => 7 ) + $status );
P2Flux_WC_Jobs::reconcile( 1847 );
check( 'period 7 collected while 6 reconciles: 6 is NOT marked paid', ! $renewal->is_paid() && P2Flux_WC_Periods::SETTLED !== P2Flux_WC_Periods::get( $AUTH, 6 )['state'] );
check( 'it is handed to a person, with why', $renewal->get_meta( '_p2flux_needs_attention' ) && (bool) array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'later billing period (7)' ); } ) && ! $renewal->get_meta( '_p2flux_reconciling' ) );
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'last_charged_period' => 6, 'current_period' => 6 ) + $status );
$renewal->delete_meta_data( '_p2flux_needs_attention' );
$renewal->update_meta_data( '_p2flux_reconciling', 1 );
P2Flux_WC_Jobs::reconcile( 1847 );
check( 'the chain showing exactly this period collected settles it', $renewal->is_paid() );

// Network-fee waits stop at the end of the period being collected, never in the next one.
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 9 * 86400 + 300 ) );
P2Flux_WC_Collection::reset( $sub, 'fee_wait' );
$renewal = renewal_scenario( $sub, 1848 );
p2flux_test_reset_calls();
p2flux_test_respond( '/tron/v1/charges', array( 'error' => 'NETWORK_FEE_HIGH', 'retry_after' => 1800 ), 409 );
P2Flux_WC_Charger::collect( 840, 1848 );
$jobs = scheduled( 1848, P2Flux_WC_Jobs::RECHARGE );
check( 'five minutes before the period ends, the last retry runs at least two minutes before its end, not 30 minutes on', 1 === count( $jobs ) && $jobs[0]['delay'] <= 300 - 120 && $jobs[0]['delay'] >= 60 && $renewal->get_meta( '_p2flux_fee_wait_since' ) );
// The retry runs late, after the period ended: the clock now says period 9, the order tried period 8.
P2Flux_WC_Auth_History::annotate( $sub, $AUTH, array( 'start' => time() - 9 * 86400 - 60 ) );
p2flux_test_reset_calls();
$notes = count( $renewal->notes );
$late  = P2Flux_WC_Charger::collect( 840, 1848 );
check( 'a retry after its period ended charges nothing (the next period is not this order\'s)', 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) && 'PERIOD_PASSED' === ( $late['code'] ?? '' ) && ! $renewal->is_paid() );
check( 'a person is told, once, and period 9 stays free for its own renewal order', $renewal->get_meta( '_p2flux_needs_attention' ) && $notes + 1 === count( $renewal->notes ) && false !== strpos( end( $renewal->notes ), 'period 8 ended' ) && null === P2Flux_WC_Periods::get( $AUTH, 9 ) );
P2Flux_WC_Charger::collect( 840, 1848 );
check( 'said once', $notes + 1 === count( $renewal->notes ) && 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) );
$r      = \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'NETWORK_FEE_HIGH', 'retry_after' => 3600 ), 'tron' );
$capped = P2Flux_WC_Renewal::decide( $r, array(), time() + 600 );
check( 'a wait ends two minutes before its deadline', 'pending' === $capped['outcome'] && $capped['delay'] <= 480 && $capped['delay'] >= 470 );
$over = P2Flux_WC_Renewal::decide( $r, array(), time() + 170 );
check( 'under three minutes before the deadline: failed for a person, no customer email', 'failed' === $over['outcome'] && $over['admin'] && ! $over['notify'] );
$day = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'NETWORK_FEE_HIGH', 'retry_after' => 86400 ), 'tron' ), array(), time() + 7200 );
check( 'retry_after 86400 inside a two-hour window waits until two minutes before its end at most', $day['delay'] <= 7080 && $day['delay'] >= 7070 );
$wallet = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'RATE_LIMITED', 'reason' => 'CHARGE_FAILED_ON_CHAIN', 'retry_after' => 3000 ), 'tron' ) );
check( 'CHARGE_FAILED_ON_CHAIN is the customer\'s wallet: dunning, and the customer is told', 'failed' === $wallet['outcome'] && P2Flux_WC_Collection::DUNNING === $wallet['collection'] && $wallet['notify'] && 'dunning' === $wallet['counter'] );
$twice = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'RATE_LIMITED', 'reason' => 'CHARGE_FAILED_TWICE', 'retry_after' => 86400 ), 'tron' ) );
check( 'CHARGE_FAILED_TWICE too', P2Flux_WC_Collection::DUNNING === $twice['collection'] && $twice['notify'] );
$busy = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'RATE_LIMITED', 'reason' => 'CHARGE_IN_PROGRESS', 'retry_after' => 30 ), 'tron' ) );
check( 'another RATE_LIMITED is transient, not a fee wait and no email', 'pending' === $busy['outcome'] && 'transient' === $busy['counter'] && ! $busy['notify'] );
$base = P2Flux_WC_Renewal::decide( \P2FluxWC\Vendor\P2Flux\ChargeResult::fromArray( array( 'error' => 'RATE_LIMITED', 'reason' => 'CHARGE_FAILED_ON_CHAIN' ) ) );
check( 'Base RATE_LIMITED is unchanged (transient)', 'pending' === $base['outcome'] && 'transient' === $base['counter'] );

// A signed capability of a setup a newer one replaced: on Tron it paid period 0, so it is never dropped silently.
$parent = wc_get_order( 1840 );
$notes  = count( $parent->notes );
$mine   = array( 'recipient' => P2Flux_WC_Networks::tron_hex( TRON_WALLET ) );
$other  = tron_capability( array( 'salt' => '0x' . str_repeat( '78', 32 ), 'recipient' => '0x' . str_repeat( '12', 20 ) ) + $terms );
P2Flux_WC_Webhook::apply( $sub, $parent, $other, null );
check( 'a setup paying another address is not reported as this order\'s', $notes === count( $parent->notes ) && ! $parent->get_meta( '_p2flux_orphan_setup' ) );
P2Flux_WC_Webhook::apply( $sub, $parent, tron_capability( array( 'salt' => '0x' . str_repeat( '79', 32 ), 'amount' => '1000000' ) + $mine + $terms ), null );
P2Flux_WC_Webhook::apply( $sub, $parent, tron_capability( array( 'salt' => '0x' . str_repeat( '7a', 32 ), 'period' => 3600 ) + $mine + $terms ), null );
check( 'nor one for another amount or period', $notes === count( $parent->notes ) && ! $parent->get_meta( '_p2flux_orphan_setup' ) );
$old    = tron_capability( array( 'salt' => '0x' . str_repeat( '77', 32 ) ) + $mine + $terms );
p2flux_test_reset_calls();
$answer = P2Flux_WC_Webhook::apply( $sub, $parent, $old, null );
check( 'a replaced setup\'s capability is answered 200 and not stored', 200 === $answer && null === P2Flux_WC_Auth_History::get( $sub, '0x' . str_repeat( '77', 32 ) ) && 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) );
check( 'the order says so and a person is told', $notes + 1 === count( $parent->notes ) && false !== strpos( end( $parent->notes ), 'older checkout window' ) && $parent->get_meta( '_p2flux_orphan_setup' ) );
P2Flux_WC_Webhook::apply( $sub, $parent, $old, null );
check( 'once', $notes + 1 === count( $parent->notes ) );
P2Flux_WC_Webhook::apply( $sub, $parent, $cap, null );
check( 'the stored authorization\'s own capability again is no orphan', $notes + 1 === count( $parent->notes ) );

// =================================================================================================
echo "\nTron signups P2Flux is slow to report\n";

$GLOBALS['p2flux_test_periods'] = array();
p2flux_test_filter( 'p2flux_wc_period_seconds', static function ( $period, $subscription ) { return in_array( $subscription->get_id(), array( 860, 870 ), true ) ? 60 : $period; } );
$sub2    = p2flux_test_register_subscription( new P2Flux_Test_Subscription( 860, 'pending' ) );
$signup  = p2flux_test_register_order( new P2Flux_Suite_Order( 1860, 'pending' ) );
$sub2->related = array( 1860 );
$sub2->update_meta_data( '_p2flux_env', 'test' );
$sub2->update_meta_data( '_p2flux_rate', '1' );
$sub2->billing_period = 'day';
$salt2  = '0x' . str_repeat( '6b', 32 );
$start2 = time() - 200; // 60-second periods: the clock says period 3 by now
$terms2 = array( 'v' => 1, 'chain' => 3448148188, 'recipient' => '0x41aa', 'amount' => '12990000', 'period' => 60, 'start' => $start2, 'end' => 0, 'salt' => $salt2, 'max_gas' => '5000000', 'payer' => '0x41bb' );
$cap2   = tron_capability( $terms2 );
$AUTH2  = '0x' . str_repeat( 'dd', 32 );
P2Flux_WC_Auth_History::set_pending( $sub2, array( 'purpose' => 'initial', 'setup_token' => 'p2tsetup1.y', 'salt' => $salt2, 'expires' => time() - 10, 'reuse_until' => time() - 130, 'units' => 12990000, 'period' => 60, 'recipient' => TRON_WALLET, 'environment' => 'test', 'order_id' => 1860, 'network' => 'tron', 'max_fee_units' => 5000000 ) );
$signup->update_meta_data( P2Flux_WC_Networks::PAID_META, 'tron' );
$signup->update_meta_data( '_p2flux_env', 'test' );
$signup->update_meta_data( '_p2flux_expires_at', time() - 10 );

check( 'within a day of the setup\'s expiry WooCommerce does not cancel the signup', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $signup ) && ! $signup->get_meta( '_p2flux_setup_unconfirmed' ) );
$signup->update_meta_data( '_p2flux_expires_at', time() - DAY_IN_SECONDS - 10 );
$before = count( $signup->notes );
check( 'after that: still not cancelled', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $signup ) && ! $signup->get_meta( '_p2flux_auto_cancelled' ) );
check( 'a note says the customer may have paid, and a person is told', $signup->get_meta( '_p2flux_setup_unconfirmed' ) && $signup->get_meta( '_p2flux_needs_attention' ) && $before + 1 === count( $signup->notes ) && false !== strpos( end( $signup->notes ), 'kept for a week' ) );
P2Flux_WC_Lifecycle::cancel_unpaid( true, $signup );
P2Flux_WC_Jobs::flag_tron_signup( $signup );
check( 'said once', $before + 1 === count( $signup->notes ) );
check( '"Check again" with nothing reported says so', false !== strpos( P2Flux_WC_Jobs::check_tron_signup( $signup ), 'still not reported' ) );

// A charged event before subscription.created: retried only while a setup of this subscription could still match.
$unknown = array( 'network' => 'tron', 'subscription_id' => '0x' . str_repeat( 'de', 32 ), 'period_index' => 0, 'tx_id' => tx( 8600 ) );
check( 'period 0 of an unknown subscription, setup expired under a day ago: 503, P2Flux sends it again', 503 === P2Flux_WC_Webhook::tron_charged( $sub2, $unknown ) );
check( 'a later period of an unknown subscription can never match: 200 (ignored, logged)', 200 === P2Flux_WC_Webhook::tron_charged( $sub2, array( 'period_index' => 3 ) + $unknown ) );
$kept = P2Flux_WC_Auth_History::pending( $sub2, true );
P2Flux_WC_Auth_History::set_pending( $sub2, array( 'expires' => time() - DAY_IN_SECONDS - 60 ) + $kept );
check( 'a setup expired over a day ago: 200, no endless retries', 200 === P2Flux_WC_Webhook::tron_charged( $sub2, $unknown ) );
P2Flux_WC_Auth_History::set_pending( $sub2, $kept );

// The webhook arrives a day late, with the setup expired and the clock three 60-second periods on.
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'network' => 'tron', 'subscription_id' => $AUTH2, 'payer' => 'TPayer', 'recipient' => TRON_WALLET, 'amount' => '12.99', 'period' => 60, 'revoked' => false, 'ended' => false, 'current_period' => 3, 'last_charged_period' => 0 ) );
p2flux_test_reset_calls();
$answer = P2Flux_WC_Webhook::apply( $sub2, $signup, $cap2, null );
check( 'a late subscription.created for an expired setup is still stored', 200 === $answer && P2Flux_WC_Auth_History::active( $sub2 ) && $AUTH2 === strtolower( P2Flux_WC_Auth_History::active( $sub2 )['id'] ) );
check( 'the signup order takes period 0 whatever the clock says, and nothing is charged', $signup->is_paid() && 0 === (int) $signup->get_meta( '_p2flux_period_index' ) && 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) );
check( 'period 0 belongs to the signup order; period 3 to nobody yet', 1860 === (int) P2Flux_WC_Periods::get( $AUTH2, 0 )['order_id'] && null === P2Flux_WC_Periods::get( $AUTH2, 3 ) );
check( '"Check again" now says it is paid', 'This order is paid.' === P2Flux_WC_Jobs::check_tron_signup( $signup ) );

// The same, found by "Check again" after the webhook stored it but before it could settle.
$sub3   = p2flux_test_register_subscription( new P2Flux_Test_Subscription( 870, 'pending' ) );
$signup3 = p2flux_test_register_order( new P2Flux_Suite_Order( 1870, 'pending' ) );
$sub3->related = array( 1870 );
$sub3->update_meta_data( '_p2flux_env', 'test' );
$sub3->billing_period = 'day';
P2Flux_WC_Auth_History::activate( $sub3, array( 'id' => '0x' . str_repeat( 'ee', 32 ), 'cap' => P2Flux_WC_Crypto::encrypt( $cap2 ), 'environment' => 'test', 'recipient' => TRON_WALLET, 'units' => 12990000, 'period' => 60, 'start' => time() - 400, 'end' => 0, 'salt' => $salt2, 'activated_order' => 1870, 'allowance' => 'tron', 'network' => 'tron', 'contract_version' => 1 ) );
p2flux_test_respond( '/tron/v1/subscriptions/status', array( 'network' => 'tron', 'subscription_id' => '0x' . str_repeat( 'ee', 32 ), 'recipient' => TRON_WALLET, 'current_period' => 6, 'last_charged_period' => 0 ) );
p2flux_test_reset_calls();
$said = P2Flux_WC_Jobs::check_tron_signup( $signup3 );
check( '"Check again" settles period 0 from the chain (six periods late), with no charge', $signup3->is_paid() && 0 === count( p2flux_test_calls( '/tron/v1/charges' ) ) && false !== strpos( $said, 'order is paid' ) );

// =================================================================================================
echo "\nabandoned Tron signups\n";

/** The sweep's order query, as far as it uses it: status, payment method, one meta EXISTS/NOT EXISTS, a limit, oldest first. */
function wc_get_orders( $args ) {
	$out = array();
	foreach ( $GLOBALS['p2flux_test_orders'] as $order ) {
		$clause = $args['meta_query'][0] ?? null;
		$has    = $clause ? '' !== (string) $order->get_meta( $clause['key'] ) : true;
		if ( in_array( $order->get_status(), (array) $args['status'], true ) && 'p2flux' === $order->get_payment_method()
			&& ( ! $clause || ( 'EXISTS' === $clause['compare'] ? $has : ! $has ) ) ) {
			$out[] = $order->get_id();
		}
	}
	sort( $out );
	if ( 'ASC' !== ( $args['order'] ?? '' ) ) {
		$out = array_reverse( $out ); // newest first, as WooCommerce answers by default
	}

	return array_slice( $out, 0, $args['limit'] );
}
// Orders from earlier sections stay out of the sweep below.
foreach ( $GLOBALS['p2flux_test_orders'] as $order ) {
	if ( in_array( $order->get_status(), array( 'pending', 'on-hold', 'failed' ), true ) ) {
		$order->set_status( 'completed' );
	}
}

/** A Tron signup P2Flux never reported, its setup expired $ago seconds ago. */
function lost_signup( $id, $ago ) {
	$sub = p2flux_test_register_subscription( new P2Flux_Test_Subscription( $id - 1000, 'pending' ) );
	$o   = p2flux_test_register_order( new P2Flux_Suite_Order( $id, 'pending' ) );
	$sub->related = array( $id );
	P2Flux_WC_Auth_History::set_pending( $sub, array( 'purpose' => 'initial', 'setup_token' => 'p2tsetup1.z', 'salt' => '0x' . str_repeat( '5a', 32 ), 'expires' => time() - $ago, 'reuse_until' => time() - $ago, 'units' => 12990000, 'period' => 86400, 'recipient' => TRON_WALLET, 'environment' => 'test', 'order_id' => $id, 'network' => 'tron', 'max_fee_units' => 5000000 ) );
	$o->update_meta_data( P2Flux_WC_Networks::PAID_META, 'tron' );
	$o->update_meta_data( '_p2flux_env', 'test' );
	$o->update_meta_data( '_p2flux_expires_at', time() - $ago );
	return $o;
}
$week = lost_signup( 1950, 6 * DAY_IN_SECONDS );
check( 'six days after expiry: flagged, not cancelled', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $week ) && $week->get_meta( '_p2flux_setup_unconfirmed' ) && ! $week->get_meta( '_p2flux_auto_cancelled' ) );
$week->update_meta_data( '_p2flux_expires_at', time() - P2Flux_WC_Jobs::ABANDON_AFTER - 60 );
$notes = count( $week->notes );
check( 'a week after expiry WooCommerce may cancel it, marked as ours, with a note why', true === P2Flux_WC_Lifecycle::cancel_unpaid( true, $week ) && $week->get_meta( '_p2flux_auto_cancelled' ) && $notes + 1 === count( $week->notes ) && false !== strpos( end( $week->notes ), 'a week after it expired' ) );
$paid = lost_signup( 1951, P2Flux_WC_Jobs::ABANDON_AFTER + 60 );
$paid->update_meta_data( '_p2flux_orphan_setup', '0x' . str_repeat( '5b', 32 ) );
check( 'never one where P2Flux reported money (an older window signed)', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $paid ) && ! $paid->get_meta( '_p2flux_auto_cancelled' ) );
$paid->set_status( 'completed' );
$week->set_status( 'completed' );

// The hourly sweep: 60 unreported signups never starve an order that can still be recovered.
$GLOBALS['p2flux_test_scheduled'] = array();
for ( $i = 0; $i < 60; $i++ ) {
	lost_signup( 2000 + $i, DAY_IN_SECONDS )->update_meta_data( '_p2flux_setup_unconfirmed', time() - 3600 );
}
$old_one = lost_signup( 1999, P2Flux_WC_Jobs::ABANDON_AFTER + 60 );
$old_one->update_meta_data( '_p2flux_setup_unconfirmed', time() - 6 * DAY_IN_SECONDS );
$live = p2flux_test_register_order( new P2Flux_Suite_Order( 1990, 'pending' ) );
$live->update_meta_data( '_p2flux_env', 'test' );
P2Flux_WC_Intents::add( $live, array( 'intent' => 'p2t2.k1.tron-1990.mac', 'reference' => '0x' . str_repeat( '19', 32 ), 'expires' => time() + 600, 'network' => 'tron' ) );
P2Flux_WC_Jobs::sweep();
check( 'the recoverable order is looked at', 1 === count( scheduled( 1990, P2Flux_WC_Jobs::RECOVER ) ) );
check( 'the oldest abandoned signup is cancelled by the sweep (where WooCommerce never cancels), with its note', 'cancelled' === $old_one->get_status() && $old_one->get_meta( '_p2flux_auto_cancelled' ) && false !== strpos( end( $old_one->notes ), 'a week after it expired' ) );
check( 'the others, a day after expiry, are left for a person', 'pending' === wc_get_order( 2000 )->get_status() && 'pending' === wc_get_order( 2059 )->get_status() );
foreach ( $GLOBALS['p2flux_test_orders'] as $order ) {
	if ( 'pending' === $order->get_status() ) {
		$order->set_status( 'completed' );
	}
}

// =================================================================================================
echo "\none-time USDT payments P2Flux will not count by itself\n";

settings( array( 'networks' => 'tron', 'tron_recipient' => TRON_WALLET, 'recipient' => '' ) );
$late = new_order( 880 );
$late->update_meta_data( '_p2flux_env', 'test' );
p2flux_test_respond( '/tron/v1/payments', array( 'network' => 'tron', 'intent' => 'p2t2.k1.tron-880.mac', 'reference' => '0x' . str_repeat( '88', 32 ), 'expires_at' => time() - 3600 ) );
P2Flux_WC_Payments::ensure_intent( $late, P2Flux_WC_Networks::one_time_context( $late, get_option( 'woocommerce_p2flux_settings' ), TRON_PRICE, '1', 'test' ) );
$late->update_meta_data( '_p2flux_expires_at', time() - 3600 );
check( 'a Tron order is kept from auto-cancel through the API\'s late window (a day)', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $late ) );
p2flux_test_respond( '/tron/v1/payments/verify', array( 'valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'late', 'network' => 'tron' ) );
$notes = count( $late->notes );
P2Flux_WC_Jobs::recover_order( 880 );
check( 'a late USDT payment: a note, a person told, the order not paid', ! $late->is_paid() && 'late' === $late->get_meta( '_p2flux_tron_unsettled' ) && $late->get_meta( '_p2flux_needs_attention' ) && $notes + 1 === count( $late->notes ) && false !== strpos( end( $late->notes ), 'after the payment window' ) );
P2Flux_WC_Jobs::recover_order( 880 );
check( 'the same state again: no second note', $notes + 1 === count( $late->notes ) );
$late->update_meta_data( '_p2flux_expires_at', time() - 2 * DAY_IN_SECONDS );
check( 'after the late window it is still not auto-cancelled while a person decides', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $late ) );
p2flux_test_respond( '/tron/v1/payments/verify', array( 'valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'underpaid', 'network' => 'tron' ) );
P2Flux_WC_Jobs::recover_order( 880 );
check( 'a new state is said again', $notes + 2 === count( $late->notes ) && false !== strpos( end( $late->notes ), 'less than the order total' ) );
p2flux_test_respond( '/tron/v1/payments/verify', array( 'valid' => true, 'network' => 'tron', 'tx_id' => tx( 880 ), 'reference' => '0x' . str_repeat( '88', 32 ), 'amount' => '12.99', 'status' => 'paid' ) );
P2Flux_WC_Jobs::recover_order( 880 );
check( 'accepted by the merchant in P2Flux: it settles like any late payment', $late->is_paid() && tx( 880 ) === $late->get_meta( '_p2flux_tx_id' ) );
// Part paid while the payment window is open: the buyer can still send the rest (review 2 M3).
$short = new_order( 882 );
$short->update_meta_data( '_p2flux_env', 'test' );
p2flux_test_respond( '/tron/v1/payments', array( 'network' => 'tron', 'intent' => 'p2t2.k1.tron-882.mac', 'reference' => '0x' . str_repeat( '82', 32 ), 'expires_at' => time() + 1200 ) );
P2Flux_WC_Payments::ensure_intent( $short, P2Flux_WC_Networks::one_time_context( $short, get_option( 'woocommerce_p2flux_settings' ), TRON_PRICE, '1', 'test' ) );
p2flux_test_respond( '/tron/v1/payments/verify', array( 'valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'underpaid', 'network' => 'tron' ) );
p2flux_test_respond( '/tron/v1/payments/push/status', array( 'network' => 'tron', 'status' => 'underpaid', 'to' => TRON_WALLET, 'missing' => '2.99', 'missing_units' => '2990000' ) );
$notes = count( $short->notes );
P2Flux_WC_Jobs::recover_order( 882 );
check( 'underpaid inside the window: no note, nobody flagged, not paid', $notes === count( $short->notes ) && ! $short->get_meta( '_p2flux_needs_attention' ) && ! $short->get_meta( '_p2flux_tron_unsettled' ) && ! $short->is_paid() );
$GLOBALS['p2flux_test_transients'] = array();
$page = ajax( 'check', array( 'order_id' => '882', 'order_key' => 'wc_order_key_882', 'nonce' => 'x' ) );
check( 'the pay page is told to ask for the rest: the amount and the order\'s address, not "do not pay again"', true === $page['success'] && 'underpaid' === $page['data']['status'] && '2.99' === $page['data']['missing'] && TRON_WALLET === $page['data']['to'] );
check( 'and still nobody flagged', ! $short->get_meta( '_p2flux_needs_attention' ) );
$GLOBALS['p2flux_test_transients'] = array();
p2flux_test_respond( '/tron/v1/payments/push/status', array( 'error' => 'INTERNAL' ), 500 );
$page = ajax( 'check', array( 'order_id' => '882', 'order_key' => 'wc_order_key_882', 'nonce' => 'x' ) );
check( 'without the status read it still asks for the rest, to the order\'s address', 'underpaid' === $page['data']['status'] && ! isset( $page['data']['missing'] ) && TRON_WALLET === $page['data']['to'] );
$short->update_meta_data( '_p2flux_expires_at', time() - 60 );
$GLOBALS['p2flux_test_transients'] = array();
$page = ajax( 'check', array( 'order_id' => '882', 'order_key' => 'wc_order_key_882', 'nonce' => 'x' ) );
check( 'after the window closes: flagged for a person with a note, and the page says a person decides', 'review' === $page['data']['status'] && 'underpaid' === $short->get_meta( '_p2flux_tron_unsettled' ) && $short->get_meta( '_p2flux_needs_attention' ) && $notes + 1 === count( $short->notes ) );

$quiet = new_order( 881 );
$quiet->update_meta_data( '_p2flux_expires_at', time() - 3600 );
check( 'a Base-only order is cancelled exactly as before', true === P2Flux_WC_Lifecycle::cancel_unpaid( true, $quiet ) && $quiet->get_meta( '_p2flux_auto_cancelled' ) );

// A dual order paid on Tron first and then on Base: the Base API names only the Base payment.
$both  = settings( array( 'networks' => 'both', 'tron_recipient' => TRON_WALLET ) );
$dual  = new_order( 890 );
p2flux_test_respond( '/v1/payments', array( 'intent' => 'p2f1.k1.dual-890.mac', 'reference' => '0x' . str_repeat( '89', 32 ), 'expires_at' => time() + 3600 ) );
P2Flux_WC_Payments::ensure_intent( $dual, P2Flux_WC_Networks::one_time_context( $dual, $both, TRON_PRICE, '1', 'test' ) );
p2flux_test_respond( '/v1/payments/recover', array( 'found' => true, 'valid' => false, 'code' => 'PAYMENT_ALREADY_PROCESSED', 'reason' => 'PAID_ON_OTHER_NETWORK', 'tx_hash' => '0x' . tx( 8901 ) ) );
$notes = count( $dual->notes );
P2Flux_WC_Jobs::recover_order( 890 );
check( 'the order is not paid from a payment the store cannot see', ! $dual->is_paid() && '' === (string) $dual->get_meta( '_p2flux_tx_hash' ) );
check( 'a note names the second payment and a person is told (no endless "confirming")', $dual->get_meta( '_p2flux_needs_attention' ) && $notes + 1 === count( $dual->notes ) && false !== strpos( end( $dual->notes ), 'paid on the other network first' ) && false !== strpos( end( $dual->notes ), 'basescan' ) );
check( 'the pay page is told to stop waiting', true === P2Flux_WC_Payments::other_network( $dual, 'p2f1.k1.dual-890.mac', array( 'reason' => 'PAID_ON_OTHER_NETWORK', 'tx_hash' => '0x' . tx( 8901 ) ) ) );
check( 'said once', $notes + 1 === count( $dual->notes ) );
$dual->update_meta_data( '_p2flux_expires_at', time() - 2 * DAY_IN_SECONDS );
check( 'and never auto-cancelled', false === P2Flux_WC_Lifecycle::cancel_unpaid( true, $dual ) );

// =================================================================================================
echo "\nBase-only stores keep their 1.4.0 strings (translations)\n";

$source = '';
foreach ( glob( __DIR__ . '/../includes/*.php' ) as $file ) {
	$source .= file_get_contents( $file );
}
foreach ( array(
	'Converted at 1 USDC = %1$s %2$s.',
	'P2Flux: a payment of %1$s USDC arrived for an earlier version of this order and does NOT settle it. Review before fulfilling: %2$s',
	'P2Flux: a second payment of %1$s USDC arrived for this order after it was already paid. It has NOT been applied to the order - refund it to the customer: %2$s',
	'Refunded in USDC via P2Flux: %s',
	'Refunded in USDC',
	'Refund in USDC',
	'The terms of this subscription have changed, and your wallet has only authorized the old ones. To continue, authorize the new amount of %s USDC per period. Nothing is collected until you do.',
) as $msgid ) {
	check( 'kept: ' . substr( $msgid, 0, 60 ), false !== strpos( $source, "__( '" . $msgid . "'" ) || false !== strpos( $source, "esc_html__( '" . $msgid . "'" ) );
}

// Nothing Tron ever went to the Base API in this file's subscription part.
$base_calls = array_filter( $GLOBALS['p2flux_test_ever'], static function ( $c ) { return in_array( $c['path'], array( '/v1/charges', '/v1/subscriptions/status', '/v1/charges/recover' ), true ) && is_string( $c['payload']['subscription'] ?? null ) && 0 === strpos( $c['payload']['subscription'], 'p2ts' ); } );
check( 'no Tron capability was ever sent to the Base API', 0 === count( $base_calls ) );

echo "\n";
if ( $failures > 0 ) {
	echo "{$failures} of {$checks} checks FAILED\n";
	exit( 1 );
}
echo "all {$checks} checks passed\n";
