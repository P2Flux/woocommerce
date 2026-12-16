<?php
/**
 * The invariants that involve more than one class.
 *
 *   php tests/integration.php
 *
 * These run the real charger, the real reconciliation and the real decision logic against a fake
 * store and a stub API, because what they prove is not "does this function work" but "can this
 * combination of events take money twice, or pay an order nobody can refund".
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
require __DIR__ . '/../includes/class-p2flux-wc-lifecycle.php';
require __DIR__ . '/../includes/class-p2flux-wc-activation.php';
require __DIR__ . '/../includes/class-p2flux-wc-webhook.php';
require __DIR__ . '/../includes/class-p2flux-wc-account.php';

$failures = 0;
$checks   = 0;

/**
 * Assert one thing.
 *
 * @param string $label     What is proven.
 * @param bool   $condition The proof.
 * @param string $detail    Shown on failure.
 * @return void
 */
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

/**
 * The gateway's period helper, which the charger consults. The real class needs WooCommerce.
 */
class P2Flux_WC_Gateway {

	/**
	 * @param object $subscription Subscription.
	 * @return int|null
	 */
	public static function billing_period( $subscription ) {
		return P2Flux_WC_Money::period_seconds( $subscription->get_billing_period(), $subscription->get_billing_interval() );
	}
}

p2flux_test_filter( 'p2flux_wc_transport', static function () {
	return p2flux_test_transport();
} );
p2flux_test_filter( 'p2flux_wc_api_url', static function ( $url ) {
	return $url;
} );

$AUTH = '0x' . str_repeat( 'ab', 32 );

/**
 * A subscription, its parent order, and a renewal order, all authorized and ready to charge.
 *
 * @param int    $id     Base id.
 * @param string $auth   Authorization id.
 * @param int    $period Period seconds.
 * @param array  $extra  More fields of the authorization record (contract_version).
 * @return array{0:P2Flux_Test_Subscription,1:P2Flux_Test_Order}
 */
function scenario( $id, $auth, $period = 2419200, array $extra = array() ) {
	$GLOBALS['p2flux_test_periods'] = array();
	$GLOBALS['p2flux_test_locks']   = array();

	$subscription = p2flux_test_register_subscription( new P2Flux_Test_Subscription( $id, 'active' ) );
	$renewal      = p2flux_test_register_order( new P2Flux_Test_Order( $id + 1000, 'pending' ) );

	$subscription->related = array( $renewal->get_id() );
	$subscription->update_meta_data( '_p2flux_env', 'test' );
	$subscription->update_meta_data( '_p2flux_rate', '1' );

	P2Flux_WC_Auth_History::activate(
		$subscription,
		array(
			'id'          => $auth,
			'cap'         => P2Flux_WC_Crypto::encrypt( 'p2s2.capability' ),
			'environment' => 'test',
			'recipient'   => '0x' . str_repeat( '11', 20 ),
			'units'       => 12990000,
			'period'      => $period,
			// Started one period ago, so the current period index is 1.
			'start'       => time() - $period,
		) + $extra
	);

	return array( $subscription, $renewal );
}

// --- the few WordPress request functions My Account's AJAX endpoints need -------------------------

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
	if ( ! isset( $_POST[ $field ] ) || 'nonce-' . $action !== $_POST[ $field ] ) {
		throw new P2Flux_Test_Json( false, 'bad nonce' );
	}
	return 1;
}
function wp_send_json_success( $data = null ) {
	throw new P2Flux_Test_Json( true, $data );
}
function wp_send_json_error( $data = null, $status = null ) {
	unset( $status );
	throw new P2Flux_Test_Json( false, $data );
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}
function wp_unslash( $value ) {
	return $value;
}
function get_current_user_id() {
	return 1;
}

/** Run one My Account endpoint for a subscription and return what it sent. */
function account( $handler, $subscription, array $post = array() ) {
	$_POST = $post + array( 'nonce' => 'nonce-p2flux_wc_account', 'subscription' => P2Flux_WC_Subscriptions::ref( $subscription ) );
	try {
		call_user_func( array( 'P2Flux_WC_Account', $handler ) );
	} catch ( P2Flux_Test_Json $sent ) {
		return array( 'success' => $sent->success, 'data' => $sent->data );
	}
	return array( 'success' => null, 'data' => null );
}

// Sponsorship is switched on for the whole of this file: nothing recurring may
// ask about it, or send a gas mode it did not send before.
update_option( 'woocommerce_p2flux_settings', array( 'environment' => 'test', 'sponsored' => 'yes' ) );

echo "\nthe browser is never the authority\n";

list( $subscription, $renewal ) = scenario( 10, $AUTH );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'tx_hash' => '0x' . str_repeat( 'cd', 32 ), 'period_index' => 1 ) );

$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
check( 'a charge with a transaction pays the renewal', $renewal->is_paid() && 'charged' === $outcome['status'] );
check( 'and records the settlement on the order', str_starts_with( (string) $renewal->get_meta( '_p2flux_tx_hash' ), '0xcdcd' ) );
check( 'exactly one charge request was sent', 1 === count( p2flux_test_calls( '/v1/charges' ) ) );
check( 'the charge carries the renewal order number as merchant_ref', (string) $renewal->get_id() === ( p2flux_test_calls( '/v1/charges' )[0]['payload']['merchant_ref'] ?? null ) );

echo "\nmerchant_ref per renewal, also against an API that does not know it yet\n";
list( $subscription, $renewal ) = scenario( 15, 'auth-mr' );
p2flux_test_reset_calls();
p2flux_test_respond(
	'/v1/charges',
	static function ( $payload ) {
		return isset( $payload['merchant_ref'] )
			? array( 400, array( 'error' => 'INVALID_REQUEST', 'action' => 'FIX_REQUEST' ) )
			: array( 200, array( 'status' => 'CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'tx_hash' => '0x' . str_repeat( 'ce', 32 ), 'period_index' => 1 ) );
	}
);
$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
$sent    = p2flux_test_calls( '/v1/charges' );
check( 'an old API: the renewal is still collected', $renewal->is_paid() && 'charged' === $outcome['status'] );
check( 'by one retry without merchant_ref', 2 === count( $sent ) && '1015' === ( $sent[0]['payload']['merchant_ref'] ?? null ) && ! isset( $sent[1]['payload']['merchant_ref'] ) );
check( 'and the note claims no merchant reference', array() === array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'Merchant reference' ); } ) );

list( $subscription, $renewal ) = scenario( 17, 'auth-mr3' );
p2flux_test_reset_calls();
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
$sent = p2flux_test_calls( '/v1/charges' );
check( 'that environment is remembered for an hour: the next charge goes once, without merchant_ref', $renewal->is_paid() && 1 === count( $sent ) && ! isset( $sent[0]['payload']['merchant_ref'] ) );
$memo = array_filter( $GLOBALS['p2flux_test_transients'] ?? array(), static function ( $k ) { return 0 === strpos( $k, 'p2flux_wc_no_mr_' ); }, ARRAY_FILTER_USE_KEY );
check( 'as a one-hour transient per API host', 1 === count( $memo ) && HOUR_IN_SECONDS === reset( $memo )['ttl'] );
foreach ( array_keys( $memo ) as $k ) {
	delete_transient( $k ); // the hour is over: the API was upgraded
}

list( $subscription, $renewal ) = scenario( 16, 'auth-mr2' );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'tx_hash' => '0x' . str_repeat( 'cf', 32 ), 'period_index' => 1, 'merchant_ref' => '1016' ) );
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
check( 'a new API: one request, and the note names the merchant_ref', 1 === count( p2flux_test_calls( '/v1/charges' ) ) && 1 === count( array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'collected this billing period' ) && false !== strpos( $n, 'Merchant reference: 1016.' ); } ) ) );

echo "\none blockchain payment cannot pay two orders\n";

list( $subscription, $renewal ) = scenario( 20, $AUTH );
$duplicate = p2flux_test_register_order( new P2Flux_Test_Order( 2222, 'pending' ) );
$subscription->related[] = $duplicate->get_id();

p2flux_test_reset_calls();
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

// WooCommerce Subscriptions produced a second renewal order for the same period - an operator's
// retry, a plugin conflict. The protocol would answer ALREADY_CHARGED and the second order would
// look collected, so the period's owner refuses it before anything is sent.
p2flux_test_reset_calls();
$second = P2Flux_WC_Charger::collect( $subscription->get_id(), $duplicate->get_id() );

check( 'the second order is refused', 'refused' === $second['status'] && 'PERIOD_CONFLICT' === $second['code'] );
check( 'and no charge was sent for it', 0 === count( p2flux_test_calls( '/v1/charges' ) ) );
check( 'the second order stays unpaid', ! $duplicate->is_paid() );
check( 'the first one is still the paid one', $renewal->is_paid() );

echo "\nALREADY_CHARGED never pays an order on its own\n";

list( $subscription, $renewal ) = scenario( 30, $AUTH );
p2flux_test_reset_calls();
// The classic lost response: the charge landed, the merchant never saw it, the retry says the
// period is collected - and names no transaction.
p2flux_test_respond( '/v1/charges', array( 'status' => 'ALREADY_CHARGED', 'ok' => true, 'already_paid' => true, 'action' => 'SUCCESS', 'period_index' => 1 ) );

$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'the order is NOT paid yet', ! $renewal->is_paid() );
check( 'it is reconciling instead', 'reconciling' === $outcome['status'] );
check( 'a reconciliation job is queued', as_has_scheduled_action( P2Flux_WC_Jobs::RECONCILE, array( $renewal->get_id() ) ) );

// Reconciliation finds the exact settlement, and only then is the order paid - which is what makes
// it attributable and refundable.
p2flux_test_respond(
	'/v1/charges/recover',
	array(
		'found'           => true,
		'subscription_id' => $AUTH,
		'period_index'    => 1,
		'tx_hash'         => '0x' . str_repeat( 'ef', 32 ),
		'recipient'       => '0x' . str_repeat( '11', 20 ),
		'amount_units'    => '12990000',
	)
);
P2Flux_WC_Jobs::reconcile( $renewal->get_id() );

check( 'the recovered settlement pays the order', $renewal->is_paid() );
check( 'with the exact transaction', str_starts_with( (string) $renewal->get_meta( '_p2flux_tx_hash' ), '0xefef' ) );
check( 'and the period is recorded as settled', P2Flux_WC_Periods::SETTLED === P2Flux_WC_Periods::get( $AUTH, 1 )['state'] );

echo "\na settlement that does not match is never applied\n";

list( $subscription, $renewal ) = scenario( 40, $AUTH );
p2flux_test_respond( '/v1/charges', array( 'status' => 'ALREADY_CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'period_index' => 1 ) );
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

// The recovered settlement paid a different wallet than the customer authorized. Real money, wrong
// order: a human decides, and nothing is marked paid in the meantime.
p2flux_test_respond(
	'/v1/charges/recover',
	array(
		'found'           => true,
		'subscription_id' => $AUTH,
		'period_index'    => 1,
		'tx_hash'         => '0x' . str_repeat( 'ef', 32 ),
		'recipient'       => '0x' . str_repeat( '99', 20 ),
		'amount_units'    => '12990000',
	)
);
P2Flux_WC_Jobs::reconcile( $renewal->get_id() );

check( 'a mismatched settlement does not pay the order', ! $renewal->is_paid() );
check( 'it is flagged for review', 'recipient' === $renewal->get_meta( '_p2flux_recover_mismatch' ) );

echo "\nconfirming is not payment\n";

list( $subscription, $renewal ) = scenario( 50, $AUTH );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'CONFIRMING', 'ok' => false, 'action' => 'WAIT', 'tx_hash' => '0x' . str_repeat( '11', 32 ), 'period_index' => 1 ) );

$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'a confirming charge does not pay the order', ! $renewal->is_paid() );
check( 'and does not fail it either', 'pending' === $renewal->get_status() );
check( 'reconciliation is queued rather than another charge', as_has_scheduled_action( P2Flux_WC_Jobs::RECONCILE, array( $renewal->get_id() ) ) );

// The customer cancels while that transaction is still settling. The already-authorized period may
// still land - and when it does, it belongs on the order. The cancellation stands regardless.
$subscription->set_status( 'cancelled' );
P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::CANCELLED, array( 'reason' => 'customer' ) );

p2flux_test_respond(
	'/v1/charges/recover',
	array(
		'found'           => true,
		'subscription_id' => $AUTH,
		'period_index'    => 1,
		'tx_hash'         => '0x' . str_repeat( '11', 32 ),
		'recipient'       => '0x' . str_repeat( '11', 20 ),
		'amount_units'    => '12990000',
	)
);
P2Flux_WC_Jobs::reconcile( $renewal->get_id() );

check( 'a settlement that lands after cancellation is still recorded', $renewal->is_paid() );
check( 'and the subscription stays cancelled', 'cancelled' === $subscription->get_status() );

echo "\nnothing charges a subscription a human stopped\n";

list( $subscription, $renewal ) = scenario( 60, $AUTH );
$subscription->set_status( 'on-hold' );
P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::SUSPENDED, array( 'reason' => 'suspended' ) );

p2flux_test_reset_calls();
$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'a suspended subscription is refused', 'refused' === $outcome['status'] );
check( 'with zero charge requests', 0 === count( p2flux_test_calls( '/v1/charges' ) ) );
check( 'and no claim on the period', null === P2Flux_WC_Periods::get( $AUTH, 1 ) );

echo "\nterms that changed are never charged at the old amount\n";

list( $subscription, $renewal ) = scenario( 70, $AUTH );
// The shop raised the price. The customer signed for the old one.
$renewal->total = '15.99';

p2flux_test_reset_calls();
$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'a changed price stops the charge', 'refused' === $outcome['status'] && 'TERMS_CHANGED' === $outcome['code'] );
check( 'nothing was sent', 0 === count( p2flux_test_calls( '/v1/charges' ) ) );
check( 'and the subscription asks for a new authorization', P2Flux_WC_Collection::REAUTH_REQUIRED === P2Flux_WC_Collection::get( $subscription )['state'] );

echo "\na renewal paid by hand is never collected again\n";

list( $subscription, $renewal ) = scenario( 80, $AUTH );
// The customer paid this renewal from the order-pay screen while a retry was queued.
$renewal->paid = true;
$renewal->update_meta_data( '_p2flux_manual_paid', 1 );

p2flux_test_reset_calls();
$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'the queued retry does nothing', 'refused' === $outcome['status'] );
check( 'and sends no charge', 0 === count( p2flux_test_calls( '/v1/charges' ) ) );

echo "\na stale worker never overwrites a newer decision\n";

list( $subscription, $renewal ) = scenario( 90, $AUTH );
p2flux_test_respond( '/v1/charges', array( 'status' => 'INSUFFICIENT_BALANCE', 'ok' => false, 'action' => 'CUSTOMER_ACTION_REQUIRED' ) );

// While this charge is in flight, another process takes over the expired lease and cancels the
// subscription. The failing result must not resurrect it as a dunning hold.
p2flux_test_filter( 'p2flux_wc_transport', static function () use ( $subscription ) {
	return static function ( $url, $payload, $timeout ) use ( $subscription ) {
		P2Flux_WC_Lock::expire( $subscription->get_id() );
		$subscription->set_status( 'cancelled' );

		return p2flux_test_transport()( $url, $payload, $timeout );
	};
} );

$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'the stale outcome is not applied', 'cancelled' === $subscription->get_status() );
check( 'the order is not failed by it', 'pending' === $renewal->get_status() );
check( 'and it is certainly not paid', ! $renewal->is_paid() );

p2flux_test_filter( 'p2flux_wc_transport', static function () {
	return p2flux_test_transport();
} );

echo "\na revoked authorization stops everything\n";

list( $subscription, $renewal ) = scenario( 100, $AUTH );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'PERMISSION_REVOKED', 'ok' => false, 'action' => 'STOP_SUBSCRIPTION' ), 400 );

$outcome = P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'the subscription is cancelled', 'cancelled' === $subscription->get_status() );
check( 'the authorization is marked revoked', P2Flux_WC_Auth_History::REVOKED === P2Flux_WC_Auth_History::get( $subscription, $AUTH )['status'] );
check( 'and nothing is scheduled to try again', ! as_has_scheduled_action( P2Flux_WC_Jobs::RECHARGE, array( $renewal->get_id() ) ) );

echo "\ndeterministic refusals do not become retry ladders\n";

list( $subscription, $renewal ) = scenario( 110, $AUTH );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'INVALID_SUBSCRIPTION', 'ok' => false, 'action' => 'INVALID_REQUEST' ), 400 );

P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );

check( 'no retry is queued for an invalid request', ! as_has_scheduled_action( P2Flux_WC_Jobs::RECHARGE, array( $renewal->get_id() ) ) );
check( 'the renewal is failed for a human', 'failed' === $renewal->get_status() );

echo "\nthe renewal on-hold is not a suspension\n";

// WCS puts a subscription on hold at priority 1 of the parent hook, before the gateway hook fires. That
// transition must not be read as a human suspending the subscription - it would drop the very renewal
// being collected.
list( $subscription, $renewal ) = scenario( 120, $AUTH );
p2flux_test_reset_calls();
P2Flux_WC_Jobs::schedule( 'recharge', $renewal->get_id(), 60 );
$GLOBALS['p2flux_test_doing'] = array( 'woocommerce_scheduled_subscription_payment' );
$subscription->set_status( 'on-hold' );
P2Flux_WC_Lifecycle::on_hold( $subscription );
$GLOBALS['p2flux_test_doing'] = array();

check( 'the scheduled renewal on-hold leaves the collection state alone', P2Flux_WC_Collection::NORMAL === P2Flux_WC_Collection::get( $subscription )['state'] );
check( 'and keeps the queued jobs', as_has_scheduled_action( P2Flux_WC_Jobs::RECHARGE, array( $renewal->get_id() ) ) );

// The same transition outside a renewal request IS a suspension.
P2Flux_WC_Lifecycle::on_hold( $subscription );
check( 'an on-hold outside a renewal is a suspension', P2Flux_WC_Collection::SUSPENDED === P2Flux_WC_Collection::get( $subscription )['state'] );
check( 'which drops the queued jobs', ! as_has_scheduled_action( P2Flux_WC_Jobs::RECHARGE, array( $renewal->get_id() ) ) );

echo "\ncontracts v2: a subscription renews on the contracts it was signed on\n";

// An authorization stored by 1.3.1 carries no version: it was signed on v1.
list( $subscription, $renewal ) = scenario( 130, 'auth-v1' );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'tx_hash' => '0x' . str_repeat( 'a1', 32 ), 'period_index' => 1 ) );
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
$charge = p2flux_test_calls( '/v1/charges' );
check( 'a v1 renewal is collected', $renewal->is_paid() );
check( 'its charge sends no contract_version (the signed capability decides the contract)', 1 === count( $charge ) && ! array_key_exists( 'contract_version', $charge[0]['payload'] ) );
check( 'and the renewal order records v1', 1 === $renewal->get_meta( '_p2flux_contract_version' ) );

list( $subscription, $renewal ) = scenario( 140, 'auth-v2', 2419200, array( 'contract_version' => 2 ) );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'status' => 'CHARGED', 'ok' => true, 'action' => 'SUCCESS', 'tx_hash' => '0x' . str_repeat( 'a2', 32 ), 'period_index' => 1 ) );
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
check( 'a v2 renewal is collected the same way, and the order records v2', $renewal->is_paid() && 2 === $renewal->get_meta( '_p2flux_contract_version' ) && ! array_key_exists( 'contract_version', p2flux_test_calls( '/v1/charges' )[0]['payload'] ) );

list( $subscription, $renewal ) = scenario( 150, 'auth-fees', 2419200, array( 'contract_version' => 2 ) );
p2flux_test_reset_calls();
p2flux_test_respond( '/v1/charges', array( 'error' => 'AMOUNT_BELOW_FEES', 'action' => 'INVALID_REQUEST' ), 400 );
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
check( 'AMOUNT_BELOW_FEES: no retry, the order says why', ! as_has_scheduled_action( P2Flux_WC_Jobs::RECHARGE, array( $renewal->get_id() ) ) && 'failed' === $renewal->get_status()
	&& 1 === count( array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'no longer covers the fees' ); } ) ) );

echo "\ncontracts v2: a new subscription setup\n";
check( 'from 1 USDC a period a new setup asks for contract_version 2', array( 'contract_version' => 2 ) === P2Flux_WC_Client::setup_version_term( 1000000 ) );
check( 'under 1 USDC (RecurringV2 refuses it) it stays on v1 and sends nothing new', array() === P2Flux_WC_Client::setup_version_term( 999999 ) );
p2flux_test_respond(
	'/v1/subscriptions',
	static function ( $payload ) {
		return array( 200, array( 'setup_token' => 'p2u1.setup', 'salt' => '0x01', 'amount' => $payload['amount'], 'expires_at' => time() + 86400 ) + ( 2 === ( $payload['contract_version'] ?? null ) ? array( 'contract_version' => 2, 'fee_bps' => 150 ) : array() ) );
	}
);
p2flux_test_reset_calls();
$terms = array( 'recipient' => '0x' . str_repeat( '11', 20 ), 'amount' => '12.99', 'period' => 2419200, 'allowance' => 'unlimited' );
$setup = P2Flux_WC_Client::for_environment( 'test' )->createSubscription( $terms + P2Flux_WC_Client::setup_version_term( 12990000 ) );
check( 'the setup request carries contract_version 2 and the answer reads as v2', 2 === ( p2flux_test_calls( '/v1/subscriptions' )[0]['payload']['contract_version'] ?? null ) && 2 === P2Flux_WC_Client::version_of( $setup ) );
p2flux_test_respond(
	'/v1/subscriptions',
	static function ( $payload ) {
		return isset( $payload['contract_version'] )
			? array( 400, array( 'error' => 'INVALID_REQUEST', 'action' => 'FIX_REQUEST', 'reason' => 'CONTRACTS_V2_UNAVAILABLE' ) )
			: array( 200, array( 'setup_token' => 'p2u1.setup-v1', 'salt' => '0x02', 'amount' => $payload['amount'], 'expires_at' => time() + 86400 ) );
	}
);
$setup = P2Flux_WC_Client::for_environment( 'test' )->createSubscription( $terms + P2Flux_WC_Client::setup_version_term( 12990000 ) );
check( 'where v2 is unavailable the setup is made on v1 and reads as v1', 'p2u1.setup-v1' === $setup['setup_token'] && 1 === P2Flux_WC_Client::version_of( $setup ) );
check( 'a stored record without a version is v1', 1 === P2Flux_WC_Client::stored_version( array( 'units' => 1 ) ) && 2 === P2Flux_WC_Client::stored_version( array( 'contract_version' => 2 ) ) );

echo "\nre-authorization: a signature is accepted until the setup expires, not only while it is offered\n";
// 1.4.0 stored the reuse deadline (signing window - 2 minutes) as the record's expiry, so a signature made
// in the last two minutes was dropped: store() saw no pending setup and silently kept the old authorization.
list( $subscription, $renewal ) = scenario( 160, 'auth-old' );
P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::REAUTH_REQUIRED, array( 'renewal_order_id' => 0 ) );
$subscription->total = '13.99';
p2flux_test_respond( '/v1/subscriptions', array( 'setup_token' => 'p2setup2.late', 'salt' => '0x5a', 'expires_at' => time() + 86400, 'checkout_valid_until' => time() + 60 ) );
$sent = account( 'reauth', $subscription );
check( 'a re-authorization setup is created', true === $sent['success'] && 'p2setup2.late' === $sent['data']['token'] );
p2flux_test_respond( '/v1/subscriptions/status', array( 'subscription_id' => '0x' . str_repeat( '5a', 32 ), 'terms' => array( 'recipient' => '0x' . str_repeat( '11', 20 ), 'amount_units' => '13990000', 'period' => 2419200, 'start' => time(), 'end' => 0, 'salt' => '0x5a' ) ) );
account( 'reauthorized', $subscription, array( 'subscription_capability' => 'p2s2.late' ) );
$active = P2Flux_WC_Auth_History::active( $subscription );
check( 'a signature made after the setup stopped being offered still replaces the old authorization', $active && '0x' . str_repeat( '5a', 32 ) === $active['id'], $active ? $active['id'] : 'none' );
P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::REAUTH_REQUIRED, array( 'renewal_order_id' => 0 ) );
$subscription->total = '14.99';
P2Flux_WC_Auth_History::set_pending( $subscription, array( 'purpose' => 'reauth', 'setup_token' => 'p2setup2.old', 'salt' => '0x5b', 'expires' => time() + 3600, 'units' => 14990000, 'period' => 2419200, 'recipient' => '0x' . str_repeat( '11', 20 ), 'environment' => 'test', 'order_id' => 0, 'replaces_auth_id' => $active['id'] ) );
p2flux_test_respond( '/v1/subscriptions', array( 'setup_token' => 'p2setup2.new', 'salt' => '0x5c', 'expires_at' => time() + 86400, 'checkout_valid_until' => time() + 900 ) );
check( 'a pending setup from 1.3.1 (no reuse_until) is still accepted, but never offered again', null !== P2Flux_WC_Auth_History::pending( $subscription ) && 'p2setup2.new' === account( 'reauth', $subscription )['data']['token'] );
$made = count( p2flux_test_calls( '/v1/subscriptions' ) );
$sent = account( 'reauth', $subscription );
check( 'a setup inside its signing window is offered again, not made again', 'p2setup2.new' === $sent['data']['token'] && $made === count( p2flux_test_calls( '/v1/subscriptions' ) ) );
p2flux_test_respond( '/v1/subscriptions', array( 'setup_token' => 'p2setup2.fresh', 'salt' => '0x5f', 'expires_at' => time() + 86400, 'checkout_valid_until' => time() + 900 ) );
$sent = account( 'reauth', $subscription, array( 'fresh' => '1' ) );
check( 'Base item H (review 45 L2): after a closed wallet window (fresh) a new re-authorization setup is made', 'p2setup2.fresh' === $sent['data']['token'] && $made + 1 === count( p2flux_test_calls( '/v1/subscriptions' ) ) );
p2flux_test_respond( '/v1/subscriptions', array( 'setup_token' => 'p2setup2.again', 'salt' => '0x60', 'expires_at' => time() + 86400, 'checkout_valid_until' => time() + 900 ) );
$sent = account( 'reauth', $subscription, array( 'fresh' => '1' ) );
check( '...but at most one every 10 seconds: within it the open one is offered again', 'p2setup2.fresh' === $sent['data']['token'] && $made + 1 === count( p2flux_test_calls( '/v1/subscriptions' ) ) );

echo "\nre-authorization while another request holds the subscription lock: pending, not failed\n";
list( $subscription, $renewal ) = scenario( 170, 'auth-busy' );
P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::REAUTH_REQUIRED, array( 'renewal_order_id' => 0 ) );
P2Flux_WC_Auth_History::set_pending( $subscription, array( 'purpose' => 'reauth', 'setup_token' => 'p2setup2.busy', 'salt' => '0x5d', 'expires' => time() + 3600, 'reuse_until' => time() + 600, 'units' => 12990000, 'period' => 2419200, 'recipient' => '0x' . str_repeat( '11', 20 ), 'environment' => 'test', 'order_id' => 0, 'replaces_auth_id' => 'auth-busy' ) );
$held = P2Flux_WC_Lock::acquire( P2Flux_WC_Subscriptions::lock_key( $subscription ) );
$sent = account( 'reauthorized', $subscription, array( 'subscription_capability' => 'p2s2.busy' ) );
check( 'the page is told pending (it asks again), not failed', true === $sent['success'] && 'pending' === $sent['data']['status'] && 'BUSY' === $sent['data']['code'], wp_json_encode( $sent['data'] ) );
P2Flux_WC_Lock::release( P2Flux_WC_Subscriptions::lock_key( $subscription ), $held );

echo "\nAMOUNT_BELOW_FEES: no re-authorization at the same amount is offered (it would be refused the same way)\n";
list( $subscription, $renewal ) = scenario( 180, 'auth-fees2', 2419200, array( 'contract_version' => 2 ) );
p2flux_test_respond( '/v1/charges', array( 'error' => 'AMOUNT_BELOW_FEES', 'action' => 'INVALID_REQUEST' ), 400 );
P2Flux_WC_Charger::collect( $subscription->get_id(), $renewal->get_id() );
check( 'the refusal asks for a new authorization', P2Flux_WC_Collection::REAUTH_REQUIRED === P2Flux_WC_Collection::get( $subscription )['state'] );
check( 'and the order note says the price must be raised first', 1 === count( array_filter( $renewal->notes, static function ( $n ) { return false !== strpos( $n, 'until the subscription price is raised' ); } ) ) );
// Without the renewal order the setup is made without the webhook (this fake store has no public address).
P2Flux_WC_Collection::set( $subscription, P2Flux_WC_Collection::REAUTH_REQUIRED, array( 'renewal_order_id' => 0 ) );
p2flux_test_respond( '/v1/subscriptions', array( 'setup_token' => 'p2setup2.same', 'salt' => '0x5e', 'expires_at' => time() + 86400, 'checkout_valid_until' => time() + 900 ) );
p2flux_test_reset_calls();
$sent = account( 'reauth', $subscription );
check( 'My Account makes no setup for the same amount', false === $sent['success'] && 0 === count( p2flux_test_calls( '/v1/subscriptions' ) ), wp_json_encode( $sent ) );
$subscription->total = '19.99';
$sent = account( 'reauth', $subscription );
check( 'once the store raises the price, the new amount can be authorized', true === $sent['success'] && 'p2setup2.same' === $sent['data']['token'] );

echo "\nnotes and logs never carry a capability\n";

$leaked = false;
foreach ( $GLOBALS['p2flux_test_orders'] as $order ) {
	foreach ( $order->notes as $note ) {
		if ( false !== strpos( $note, 'p2s2.' ) ) {
			$leaked = true;
		}
	}
}
check( 'no order note contains a capability', ! $leaked );
check( 'and the redactor removes one if it ever appears', '[p2s2 redacted] arrived' === P2Flux_WC_Logger::redact( 'p2s2.k1.body.mac arrived' ) );
check( 'the redactor removes a Tron capability, setup and merchant token too', '[p2ts1 redacted] [p2tsetup1 redacted] [p2m1 redacted]' === P2Flux_WC_Logger::redact( 'p2ts1.k1.body.mac p2tsetup1.k1.b.m p2m1.k1.b.m' ) );

echo "\nthe sponsored setting does not reach recurring payments\n";
$ever = $GLOBALS['p2flux_test_ever'];
check( 'the recurring flows made requests at all', count( $ever ) > 10 );
check( 'no capabilities call anywhere in them', array() === array_filter( $ever, static function ( $call ) { return '/v1/capabilities' === $call['path']; } ) );
check( 'no request carried a gas payment mode', array() === array_filter( $ever, static function ( $call ) { return is_array( $call['payload'] ) && array_key_exists( 'gas_payment_mode', $call['payload'] ); } ) );

echo "\n";
echo 0 === $failures
	? "all {$checks} checks passed\n"
	: "{$failures} of {$checks} checks FAILED\n";

exit( 0 === $failures ? 0 : 1 );
