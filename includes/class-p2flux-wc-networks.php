<?php
/**
 * Which network a payment, an authorization or a store is on: USDC on Base, USDT on Tron.
 *
 * Everything before 1.5.0 is Base, and nothing written then says so: a record, an order or a setting
 * without a network is a Base one. That is the whole upgrade path - no migration, and a Base-only
 * store reads exactly what it always read.
 *
 * Two rules every caller relies on:
 *
 *   A Tron address is base58 and case-sensitive. It is never lowercased (a lowercased one is a
 *   different string, and usually an invalid address). Only a 0x address is.
 *
 *   The network of a thing is decided once, when it is created, and stored on it. A merchant who
 *   later switches the store to Base only still has Tron orders and Tron subscriptions, and those
 *   keep talking to the Tron API.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Network helpers.
 */
class P2Flux_WC_Networks {

	/** USDC on Base. Every record from before 1.5.0. */
	const BASE = 'base';
	/** USDT on Tron. */
	const TRON = 'tron';

	/** Settings: which networks the store takes. */
	const BOTH = 'both';

	/** A subscription signup order whose setup takes both networks (P2F-DUAL-SUB-001): its network comes from the signup event. */
	const DUAL_META = '_p2flux_dual_sub';
	/** The network that actually paid an order (only written for Tron; absent = Base). */
	const PAID_META = '_p2flux_network';
	/** The paid transaction in the network's own form (Tron: 64 hex without 0x). */
	const TX_ID_META = '_p2flux_tx_id';

	/**
	 * The Tron API takes USDT from 1 USDT, and the hosted checkout offers the Tron side of a dual
	 * payment only from there.
	 */
	const TRON_MIN_UNITS = 1000000;

	/** The shortest Tron subscription period on mainnet (a day); Nile takes a minute. */
	const TRON_MIN_PERIOD_LIVE = 86400;

	const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

	/**
	 * The networks the store takes payments on right now: selected in the settings AND with a valid
	 * wallet for it. A network without a wallet is never offered.
	 *
	 * @param array|null $settings Gateway settings (default: the stored ones).
	 * @return array<int,string> Base first.
	 */
	public static function enabled( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : get_option( 'woocommerce_p2flux_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$selected = isset( $settings['networks'] ) ? (string) $settings['networks'] : self::BASE;
		$out      = array();

		if ( self::TRON !== $selected && self::valid_base_address( isset( $settings['recipient'] ) ? $settings['recipient'] : '' ) ) {
			$out[] = self::BASE;
		}
		if ( in_array( $selected, array( self::TRON, self::BOTH ), true ) && self::valid_tron_address( isset( $settings['tron_recipient'] ) ? $settings['tron_recipient'] : '' ) ) {
			$out[] = self::TRON;
		}

		return $out;
	}

	/**
	 * The store's receiving wallet on a network ('' when there is none).
	 *
	 * @param string     $network  BASE | TRON.
	 * @param array|null $settings Gateway settings.
	 * @return string
	 */
	public static function recipient( $network, $settings = null ) {
		$settings = is_array( $settings ) ? $settings : get_option( 'woocommerce_p2flux_settings', array() );
		if ( self::TRON === $network ) {
			$address = isset( $settings['tron_recipient'] ) ? trim( (string) $settings['tron_recipient'] ) : '';

			return self::valid_tron_address( $address ) ? $address : '';
		}
		$address = isset( $settings['recipient'] ) ? trim( (string) $settings['recipient'] ) : '';

		return self::valid_base_address( $address ) ? strtolower( $address ) : '';
	}

	/**
	 * A usable Base payout wallet: well-formed, and not the burn address.
	 *
	 * @param mixed $address Address.
	 * @return bool
	 */
	public static function valid_base_address( $address ) {
		$address = trim( (string) $address );

		// Paying the zero address burns the money. It is a plausible typo and an unrecoverable one.
		return 1 === preg_match( '/^0x[0-9a-fA-F]{40}$/', $address ) && '0x0000000000000000000000000000000000000000' !== strtolower( $address );
	}

	/**
	 * A Tron mainnet/Nile address: base58check, 25 bytes, version 0x41, checksum the first four bytes
	 * of a double SHA-256. A typo almost always fails the checksum, which is the point: USDT sent to a
	 * mistyped address is gone.
	 *
	 * @param mixed $address Candidate.
	 * @return bool
	 */
	public static function valid_tron_address( $address ) {
		$address = is_string( $address ) ? trim( $address ) : '';
		if ( 1 !== preg_match( '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $address ) ) {
			return false;
		}
		$bytes = self::base58_decode( $address );
		if ( null === $bytes || 25 !== strlen( $bytes ) || "\x41" !== $bytes[0] ) {
			return false;
		}
		$check = substr( hash( 'sha256', hash( 'sha256', substr( $bytes, 0, 21 ), true ), true ), 0, 4 );

		// The zero address (T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb) burns the money, exactly as 0x000... does.
		return hash_equals( $check, substr( $bytes, 21, 4 ) ) && str_repeat( "\0", 20 ) !== substr( $bytes, 1, 20 );
	}

	/**
	 * A Tron address as the API's hex form (0x + the 20 address bytes, lowercase), or '' when it is not one.
	 *
	 * @param mixed $address Base58 Tron address.
	 * @return string
	 */
	public static function tron_hex( $address ) {
		if ( ! self::valid_tron_address( $address ) ) {
			return '';
		}

		return '0x' . bin2hex( substr( (string) self::base58_decode( trim( $address ) ), 1, 20 ) );
	}

	/**
	 * Base58 to bytes, or null. Pure PHP: no bcmath or gmp needed.
	 *
	 * @param string $text Base58 text.
	 * @return string|null
	 */
	private static function base58_decode( $text ) {
		$bytes = array();
		$len   = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$carry = strpos( self::BASE58, $text[ $i ] );
			if ( false === $carry ) {
				return null;
			}
			foreach ( $bytes as $j => $byte ) {
				$carry      += $byte * 58;
				$bytes[ $j ] = $carry & 0xff;
				$carry     >>= 8;
			}
			while ( $carry > 0 ) {
				$bytes[] = $carry & 0xff;
				$carry >>= 8;
			}
		}
		// Each leading '1' is a leading zero byte.
		for ( $i = 0; $i < $len && '1' === $text[ $i ]; $i++ ) {
			$bytes[] = 0;
		}

		return implode( '', array_map( 'chr', array_reverse( $bytes ) ) );
	}

	/**
	 * Is this a Tron address (by shape)?
	 *
	 * @param mixed $address Candidate.
	 * @return bool
	 */
	public static function is_tron_address( $address ) {
		return is_string( $address ) && 1 === preg_match( '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $address );
	}

	/**
	 * An address as it is stored and compared: a 0x one lowercased, a Tron one exactly as given.
	 *
	 * @param mixed $address Address.
	 * @return string
	 */
	public static function normalize( $address ) {
		$address = trim( (string) $address );

		return 0 === stripos( $address, '0x' ) ? strtolower( $address ) : $address;
	}

	/**
	 * Do two addresses name the same wallet? 0x ones case-insensitively, Tron ones exactly.
	 *
	 * @param mixed $a Address.
	 * @param mixed $b Address.
	 * @return bool
	 */
	public static function same_address( $a, $b ) {
		return self::normalize( $a ) === self::normalize( $b );
	}

	/**
	 * The network of a stored record (an intent, a setup, an authorization). None = Base (1.4.0).
	 *
	 * @param mixed $record Record.
	 * @return string
	 */
	public static function of_record( $record ) {
		return is_array( $record ) && isset( $record['network'] ) && self::TRON === $record['network'] ? self::TRON : self::BASE;
	}

	/**
	 * The network that paid an order. None = Base.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function of_order( $order ) {
		return self::TRON === (string) $order->get_meta( self::PAID_META ) ? self::TRON : self::BASE;
	}

	/**
	 * The coin a network settles in.
	 *
	 * @param string $network BASE | TRON.
	 * @return string
	 */
	public static function coin( $network ) {
		return self::TRON === $network ? 'USDT' : 'USDC';
	}

	/**
	 * "Base Mainnet", "Tron Nile · test" and so on, for a human.
	 *
	 * @param string $network     BASE | TRON.
	 * @param string $environment P2Flux_WC_Client::TEST | LIVE.
	 * @return string
	 */
	public static function label( $network, $environment ) {
		$live = P2Flux_WC_Client::LIVE === $environment;
		if ( self::TRON === $network ) {
			return $live ? __( 'Tron', 'p2flux-for-woocommerce' ) : __( 'Tron Nile · test', 'p2flux-for-woocommerce' );
		}

		return $live ? __( 'Base Mainnet', 'p2flux-for-woocommerce' ) : __( 'Base Sepolia · test', 'p2flux-for-woocommerce' );
	}

	/**
	 * A transaction id in a network's own form: Base 0x + 64 hex lowercased, Tron 64 hex without 0x.
	 * '' when it is not a transaction id at all.
	 *
	 * @param string $network BASE | TRON.
	 * @param mixed  $tx      Transaction id, with or without 0x.
	 * @return string
	 */
	public static function tx_id( $network, $tx ) {
		$bare = strtolower( (string) preg_replace( '/^0x/i', '', trim( (string) $tx ) ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $bare ) ) {
			return '';
		}

		return self::TRON === $network ? $bare : '0x' . $bare;
	}

	/**
	 * Where a human can look at a transaction.
	 *
	 * @param string $network     BASE | TRON.
	 * @param string $environment P2Flux_WC_Client::TEST | LIVE.
	 * @param string $tx          Transaction id (either form).
	 * @return string
	 */
	public static function tx_url( $network, $environment, $tx ) {
		if ( self::TRON === $network ) {
			$base = P2Flux_WC_Client::LIVE === $environment ? 'https://tronscan.org' : 'https://nile.tronscan.org';

			return $base . '/#/transaction/' . self::tx_id( self::TRON, $tx );
		}

		return P2Flux_WC_Client::explorer_url( $environment ) . '/tx/' . $tx;
	}

	/**
	 * The shortest Tron subscription period the API takes in an environment.
	 *
	 * @param string $environment P2Flux_WC_Client::TEST | LIVE.
	 * @return int
	 */
	public static function tron_min_period( $environment ) {
		return P2Flux_WC_Client::LIVE === $environment ? self::TRON_MIN_PERIOD_LIVE : MINUTE_IN_SECONDS;
	}

	/**
	 * The network of a subscription signup for this order (one-time: one_time_context()).
	 *
	 * One enabled network: that one. Both: Base, as ONE dual setup that also takes USDT on Tron
	 * (dual_tron_recipient()). The buyer never picks a coin (owner, 18 Dec 2026): the wallet in the P2Flux
	 * checkout decides, and the network the subscription runs on comes from its signup event.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $settings Gateway settings.
	 * @return string BASE | TRON, or '' when none is usable.
	 */
	public static function for_order( $order, array $settings ) {
		$enabled = self::enabled( $settings );

		return $enabled ? $enabled[0] : '';
	}

	/**
	 * The Tron wallet a subscription setup of this store also takes (P2F-DUAL-SUB-001): the store takes both
	 * networks. '' for a single-network store, whose setups are exactly what they were.
	 *
	 * @param array $settings Gateway settings.
	 * @return string
	 */
	public static function dual_tron_recipient( array $settings ) {
		return array( self::BASE, self::TRON ) === self::enabled( $settings ) ? self::recipient( self::TRON, $settings ) : '';
	}

	/**
	 * Is this stored setup a dual one (a Base setup that also takes USDT on Tron)?
	 *
	 * @param mixed $record Pending setup record.
	 * @return bool
	 */
	public static function is_dual( $record ) {
		return is_array( $record ) && self::BASE === self::of_record( $record ) && self::valid_tron_address( $record['tron_recipient'] ?? '' );
	}

	/**
	 * The salt of the Tron side of a dual setup: derived from the Base setup's salt by the API, so a Tron
	 * capability proves which Base setup it came from.
	 *
	 * @param string $base_salt The Base setup's salt (decimal).
	 * @return string 0x + 64 hex, or '' when the salt is not a Base one.
	 */
	public static function dual_tron_salt( $base_salt ) {
		if ( 1 !== preg_match( '/^\d{1,78}$/D', (string) $base_salt ) ) {
			return '';
		}

		if ( ! class_exists( '\P2FluxWC\Vendor\P2Flux\Keccak' ) ) {
			require_once __DIR__ . '/vendor/p2flux/Keccak.php';
		}

		return \P2FluxWC\Vendor\P2Flux\Keccak::hash256( 'p2flux.dual-sub.tron:' . $base_salt );
	}

	/**
	 * Does a setup salt name this stored setup: its own, or the Tron side of a dual one?
	 *
	 * @param mixed  $record Setup or authorization record.
	 * @param string $salt   Salt.
	 * @return bool
	 */
	public static function salt_names( $record, $salt ) {
		$own  = is_array( $record ) ? strtolower( (string) ( $record['salt'] ?? '' ) ) : '';
		$salt = strtolower( (string) $salt );

		return '' !== $own && '' !== $salt && ( $own === $salt || ( ! empty( $record['tron_recipient'] ) && self::dual_tron_salt( $own ) === $salt ) );
	}

	/**
	 * What a one-time intent for this order is made of: the amount, the wallet, the network.
	 *
	 * A Base intent of a store that also takes Tron carries the Tron wallet too (`tron_recipient`), so
	 * the hosted checkout can still offer USDT - but only from 1 USDC, the least it offers Tron for.
	 *
	 * @param WC_Order $order       Order.
	 * @param array    $settings    Gateway settings.
	 * @param int      $units       Amount in micro-units.
	 * @param string   $rate        Store currency per coin.
	 * @param string   $environment TEST | LIVE.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function one_time_context( $order, array $settings, $units, $rate, $environment ) {
		// No coin choice for a one-time payment (owner, 18 Dec 2026): both networks = the Base order that
		// also takes USDT, and the wallet in the P2Flux checkout decides. A pick (an older page) is ignored.
		$enabled = self::enabled( $settings );
		$network = 1 === count( $enabled ) ? $enabled[0] : ( $enabled ? self::BASE : '' );
		if ( '' === $network ) {
			return new WP_Error( 'p2flux_wallet', __( 'This store has no payout wallet set up for P2Flux.', 'p2flux-for-woocommerce' ) );
		}
		$context = array(
			'units'       => (int) $units,
			'recipient'   => self::recipient( $network, $settings ),
			'environment' => $environment,
			'rate'        => $rate,
		);
		if ( self::TRON === $network ) {
			if ( (int) $units < self::TRON_MIN_UNITS ) {
				return new WP_Error( 'p2flux_bounds', __( 'USDT on Tron takes payments from 1 USDT. Please choose USDC on Base for this order.', 'p2flux-for-woocommerce' ) );
			}
			$context['network'] = self::TRON;
		} elseif ( in_array( self::TRON, self::enabled( $settings ), true ) && (int) $units >= self::TRON_MIN_UNITS ) {
			$context['tron_recipient'] = self::recipient( self::TRON, $settings );
		}

		return $context;
	}
}
