<?php
/**
 * USDT on Tron where it meets WooCommerce's own screens: the classic checkout's description and network
 * picker, the Tron wallet setting, and the native-subscription product gate. Against a minimal
 * WC_Payment_Gateway (the real one prints the description exactly so).
 *
 *   php tests/tron-ui.php
 *
 * @package P2Flux_For_WooCommerce
 */

require __DIR__ . '/fakes.php';
require __DIR__ . '/../includes/class-p2flux-wc-money.php';
require __DIR__ . '/../includes/class-p2flux-wc-networks.php';
require __DIR__ . '/../includes/vendor/p2flux/P2FluxException.php';
require __DIR__ . '/../includes/vendor/p2flux/ChargeResult.php';
require __DIR__ . '/../includes/vendor/p2flux/P2FluxClient.php';
require __DIR__ . '/../includes/class-p2flux-wc-logger.php';
require __DIR__ . '/../includes/class-p2flux-wc-client.php';

define( 'P2FLUX_WC_FILE', __DIR__ . '/../p2flux-for-woocommerce.php' );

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

function plugins_url( $path = '', $file = '' ) {
	unset( $file );
	return 'https://shop.example/wp-content/plugins/p2flux-for-woocommerce/' . $path;
}
function is_admin() {
	return false;
}
function wptexturize( $text ) {
	return $text;
}
function wpautop( $text ) {
	return '<p>' . $text . "</p>\n";
}
function wp_kses_post( $text ) {
	return strip_tags( $text, '<p><a><strong><em>' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function checked( $a, $b ) {
	if ( (string) $a === (string) $b ) {
		echo " checked='checked'";
	}
}

/** Just the parts of WooCommerce's gateway base the plugin's gateway uses here, with WooCommerce's behaviour. */
#[\AllowDynamicProperties]
class WC_Payment_Gateway {
	public $id;
	public $settings = array();
	public $form_fields = array();
	public $has_fields = false;
	public $description = '';
	public $title = '';
	public function init_settings() {
		$stored         = get_option( 'woocommerce_' . $this->id . '_settings', array() );
		$this->settings = is_array( $stored ) ? $stored : array();
	}
	public function get_option( $key, $empty_value = null ) {
		if ( isset( $this->settings[ $key ] ) ) {
			return $this->settings[ $key ];
		}
		return isset( $this->form_fields[ $key ]['default'] ) ? $this->form_fields[ $key ]['default'] : $empty_value;
	}
	public function get_description() {
		return $this->description;
	}
	/** WooCommerce's own: the description, unfiltered. */
	public function payment_fields() {
		$description = $this->get_description();
		if ( $description ) {
			echo wpautop( wptexturize( $description ) ); // phpcs:ignore
		}
	}
}

$GLOBALS['p2flux_wc_gateway'] = null;
/** WooCommerce Subscriptions' cart check: whether the cart holds a subscription. */
class WC_Subscriptions_Cart {
	public static $contains = false;
	public static function cart_contains_subscription() {
		return self::$contains;
	}
}
function WC() {
	return new class() {
		public $cart = null;
		public function payment_gateways() {
			return new class() {
				public function payment_gateways() {
					return array( 'p2flux' => $GLOBALS['p2flux_wc_gateway'] );
				}
			};
		}
	};
}

require __DIR__ . '/../includes/class-p2flux-wc-gateway.php';
require __DIR__ . '/../includes/class-p2flux-wc-native-product.php';

const BASE_WALLET = '0x9b710c4cc6a63fc0728748af852e2183fb936262';
const TRON_WALLET = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';
// A description with markup a store may well use (a form, a script) - 1.4.0 printed it as is.
const DESCRIPTION = 'Pay in crypto. <iframe src="https://shop.example/badge"></iframe><script>badge()</script>';

function gateway( array $settings ) {
	update_option( 'woocommerce_p2flux_settings', $settings + array( 'enabled' => 'yes', 'description' => DESCRIPTION ) );
	$gateway                      = new P2Flux_WC_Gateway();
	$GLOBALS['p2flux_wc_gateway'] = $gateway;
	return $gateway;
}
function fields( $gateway ) {
	ob_start();
	$gateway->payment_fields();
	return ob_get_clean();
}

echo "\nclassic checkout\n";

$base = gateway( array( 'recipient' => BASE_WALLET ) );
check( 'a Base-only store prints the description exactly as WooCommerce (and 1.4.0) did, markup kept', '<p>' . DESCRIPTION . "</p>\n" === fields( $base ), fields( $base ) );
check( 'and no picker', ! $base->has_fields && false === strpos( fields( $base ), 'p2flux_network' ) );
$tron = gateway( array( 'networks' => 'tron', 'tron_recipient' => TRON_WALLET ) );
check( 'a Tron-only store: no picker either', ! $tron->has_fields && false === strpos( fields( $tron ), 'p2flux_network' ) );
$both = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET ) );
check( 'a store taking both, a one-time cart: no coin choice (the wallet decides in the P2Flux checkout)', '<p>' . DESCRIPTION . "</p>\n" === fields( $both ) );
WC_Subscriptions_Cart::$contains = true;
$out  = fields( $both );
check( 'a store taking both, a subscription cart: ONE method, no coin choice (P2F-DUAL-SUB-001: the wallet decides)', '<p>' . DESCRIPTION . "</p>\n" === $out && ! $both->has_fields && false === strpos( $out, 'p2flux_network' ) );
WC_Subscriptions_Cart::$contains = false;
$half = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8' ) );
check( 'both chosen but the Tron wallet is invalid: no picker', ! $half->has_fields && false === strpos( fields( $half ), 'p2flux_network' ) );
$js = (string) file_get_contents( __DIR__ . '/../assets/blocks.js' );
check( 'the block checkout has no network picker either', false === strpos( $js, 'p2flux_network' ) && false === strpos( $js, 'NetworkPicker' ) );

echo "\nthe method title and description (no coin named before the wallet decides)\n";

$base_desc = 'Pay in USDC from your own wallet on Base. No account needed.';
$fresh     = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET, 'description' => $base_desc ) );
check( 'both coins, title never saved: "Pay with crypto"', 'Pay with crypto' === $fresh->title, $fresh->title );
check( 'both coins, the stored Base default description reads neutral', 'Pay from your own crypto wallet. No account needed.' === $fresh->description, $fresh->description );
$stored = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET, 'title' => 'Pay with USDC' ) );
check( 'both coins, the Base default title stored by a settings save: "Pay with crypto"', 'Pay with crypto' === $stored->title );
check( 'a merchant\'s own description is kept', DESCRIPTION === $stored->description );
$own = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET, 'title' => 'Crypto (USDC/USDT)' ) );
check( 'a merchant\'s own title is kept', 'Crypto (USDC/USDT)' === $own->title );
$blocks = (string) file_get_contents( __DIR__ . '/../includes/class-p2flux-wc-blocks.php' );
check( 'the block checkout shows the same title and description (the gateway\'s, not the raw setting)', false !== strpos( $blocks, "'title'       => \$gateway ? \$gateway->title" ) && false !== strpos( $blocks, "'description' => \$gateway ? \$gateway->description" ) );
$single = gateway( array( 'recipient' => BASE_WALLET, 'description' => $base_desc ) );
check( 'Base only: "Pay with USDC" and the Base description, as before', 'Pay with USDC' === $single->title && $base_desc === $single->description );
$half = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8', 'title' => 'Pay with USDC' ) );
check( 'both chosen but only Base offered (invalid Tron wallet): "Pay with USDC"', 'Pay with USDC' === $half->title );

echo "\nthe Tron wallet setting\n";

$both = gateway( array( 'networks' => 'both', 'recipient' => BASE_WALLET, 'tron_recipient' => TRON_WALLET ) );
check( 'a valid Tron address is saved as typed', TRON_WALLET === $both->validate_tron_recipient_field( 'tron_recipient', '  ' . TRON_WALLET . ' ' ) );
check( 'a bad checksum is not saved: the previous value stays', TRON_WALLET === $both->validate_tron_recipient_field( 'tron_recipient', 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8' ) );
check( 'a lowercased address is another (invalid) address, never "fixed"', TRON_WALLET === $both->validate_tron_recipient_field( 'tron_recipient', strtolower( TRON_WALLET ) ) );
check( 'a Base address is not a Tron wallet', TRON_WALLET === $both->validate_tron_recipient_field( 'tron_recipient', BASE_WALLET ) );
check( 'empty clears it', '' === $both->validate_tron_recipient_field( 'tron_recipient', '' ) );

echo "\nnative subscriptions\n";

$gate = new ReflectionMethod( 'P2Flux_WC_Native_Product', 'gateway_available' );
gateway( array( 'networks' => 'tron', 'tron_recipient' => TRON_WALLET, 'recipient' => '' ) );
check( 'a Tron-only store can sell native subscriptions', true === $gate->invoke( null ) );
gateway( array( 'recipient' => BASE_WALLET ) );
check( 'a Base-only store as before', true === $gate->invoke( null ) );
gateway( array( 'recipient' => '' ) );
check( 'no wallet on any network: not offered', false === $gate->invoke( null ) );
gateway( array( 'networks' => 'tron', 'tron_recipient' => '', 'recipient' => BASE_WALLET ) );
check( 'Tron chosen without a Tron wallet: not offered (the Base wallet is not used)', false === $gate->invoke( null ) );

echo "\n";
if ( $failures > 0 ) {
	echo "{$failures} of {$checks} checks FAILED\n";
	exit( 1 );
}
echo "all {$checks} checks passed\n";
