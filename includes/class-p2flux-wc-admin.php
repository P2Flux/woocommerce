<?php
/**
 * What a shop manager sees and can do about a P2Flux payment.
 *
 * The refund box exists because WooCommerce's own refund button cannot work here: a P2Flux refund is
 * a transfer from the merchant's own wallet, which no server-side call can make. The gateway
 * therefore does not declare refund support, and this box says plainly what to do instead - rather
 * than leaving a manager clicking a button that fails.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order screen and admin notices.
 */
class P2Flux_WC_Admin {

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Add the box to the order screen, on either storage backend.
	 *
	 * @return void
	 */
	public static function meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'p2flux_wc_order',
			__( 'P2Flux', 'p2flux-for-woocommerce' ),
			array( __CLASS__, 'render' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * The box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Whichever the screen hands over.
	 * @return void
	 */
	public static function render( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order || 'p2flux' !== $order->get_payment_method() ) {
			echo '<div class="p2flux-box"><p class="p2flux-box__note">' . esc_html__( 'This order was not paid with P2Flux.', 'p2flux-for-woocommerce' ) . '</p></div>';
			return;
		}

		$environment = (string) $order->get_meta( '_p2flux_env' );
		$hash        = (string) $order->get_meta( '_p2flux_tx_hash' );
		$units       = (int) $order->get_meta( '_p2flux_paid_units' );
		$explorer    = P2Flux_WC_Client::explorer_url( $environment );
		$refund      = P2Flux_WC_Refunds::state( $order );
		$live        = P2Flux_WC_Client::LIVE === $environment;
		$period      = $order->get_meta( '_p2flux_period_index' );
		// The network that paid it; an order without one is a Base order, as every order before 1.5.0.
		$network     = P2Flux_WC_Networks::of_order( $order );
		$coin        = P2Flux_WC_Networks::coin( $network );

		echo '<div class="p2flux-box">';
		echo '<dl class="p2flux-box__rows">';

		echo '<dt>' . esc_html__( 'Network', 'p2flux-for-woocommerce' ) . '</dt><dd>';
		printf(
			'<span class="p2flux-box__pill %s">%s</span>',
			$live ? 'p2flux-box__pill--live' : 'p2flux-box__pill--test',
			esc_html( P2Flux_WC_Networks::label( $network, $environment ) )
		);
		echo '</dd>';

		if ( $units > 0 ) {
			echo '<dt>' . esc_html__( 'Paid', 'p2flux-for-woocommerce' ) . '</dt><dd>' . esc_html( P2Flux_WC_Money::display( $units ) . ' ' . $coin ) . '</dd>';
		}
		if ( '' !== (string) $period ) {
			echo '<dt>' . esc_html__( 'Billing period', 'p2flux-for-woocommerce' ) . '</dt><dd>' . esc_html( (string) (int) $period ) . '</dd>';
		}
		if ( $units > 0 && P2Flux_WC_Networks::TRON === $network ) {
			echo '<dt>' . esc_html__( 'Fees', 'p2flux-for-woocommerce' ) . '</dt><dd>' . esc_html( P2Flux_WC_Money::fee_text( 2, '' !== (string) $period, false, $coin ) ) . '</dd>';
		} elseif ( $units > 0 ) {
			// An order from before 1.4.0 has no version: it was paid on v1.
			$version = 2 === (int) $order->get_meta( '_p2flux_contract_version' ) ? 2 : 1;
			$fees    = P2Flux_WC_Money::fee_text( $version, '' !== (string) $period, P2Flux_WC_Sponsorship::SPONSORED === $order->get_meta( '_p2flux_gas_mode' ) );
			/* translators: 1: fee terms such as "1%", 2: contract version number. */
			echo '<dt>' . esc_html__( 'Fees', 'p2flux-for-woocommerce' ) . '</dt><dd>' . esc_html( sprintf( __( '%1$s (contracts v%2$d)', 'p2flux-for-woocommerce' ), $fees, $version ) ) . '</dd>';
		}
		if ( P2Flux_WC_Refunds::REFUNDED === $refund['status'] ) {
			echo '<dt>' . esc_html__( 'Refund', 'p2flux-for-woocommerce' ) . '</dt><dd><span class="p2flux-box__pill p2flux-box__pill--refunded">' . esc_html( 'USDT' === $coin ? __( 'Refunded in USDT', 'p2flux-for-woocommerce' ) : __( 'Refunded in USDC', 'p2flux-for-woocommerce' ) ) . '</span></dd>';
		}

		echo '</dl>';

		if ( '' !== $hash ) {
			printf(
				'<a class="p2flux-box__link" href="%s" target="_blank" rel="noopener noreferrer">%s ↗</a>',
				esc_url( P2Flux_WC_Networks::tx_url( $network, $environment, $hash ) ),
				esc_html__( 'View the transaction', 'p2flux-for-woocommerce' )
			);
		}

		if ( $order->get_meta( '_p2flux_reconciling' ) ) {
			// The period was collected; the settlement behind it is not known yet. Until it is, the
			// order cannot be refunded - a refund starts from the original transaction.
			echo '<div class="p2flux-box__section">';
			echo '<p class="p2flux-box__note">' . esc_html__( 'This billing period was collected, but its transaction has not been recovered yet. The order is marked paid once it has been.', 'p2flux-for-woocommerce' ) . '</p>';
			printf(
				'<p class="p2flux-box__actions"><button type="button" class="button" id="p2flux-recover" data-order="%d">%s</button></p>',
				(int) $order->get_id(),
				esc_html__( 'Recover transaction', 'p2flux-for-woocommerce' )
			);
			echo '</div>';
		}

		if ( $order->get_meta( '_p2flux_setup_unconfirmed' ) && ! $order->is_paid() ) {
			echo '<div class="p2flux-box__section">';
			echo '<p class="p2flux-box__warning">' . esc_html__( 'P2Flux never reported this USDT subscription signup. The customer may have paid its first period when signing.', 'p2flux-for-woocommerce' ) . '</p>';
			printf(
				'<p class="p2flux-box__actions"><button type="button" class="button" id="p2flux-setup-check" data-order="%d">%s</button></p>',
				(int) $order->get_id(),
				esc_html__( 'Check again', 'p2flux-for-woocommerce' )
			);
			if ( $order->get_meta( '_p2flux_setup_paid' ) ) {
				// P2Flux reports it paid; its capability comes only with the event, sent again on the merchant's word.
				printf(
					'<p class="p2flux-box__actions"><button type="button" class="button button-primary" id="p2flux-setup-redeliver" data-order="%d">%s</button></p>',
					(int) $order->get_id(),
					esc_html__( 'Request the details again', 'p2flux-for-woocommerce' )
				);
			}
			echo '<p class="p2flux-box__status" id="p2flux-setup-status" role="status" aria-live="polite"></p>';
			echo '</div>';
		}

		// USDT on Tron that P2Flux reported but the store cannot settle by itself (see the order notes).
		if ( $order->get_meta( '_p2flux_orphan_setup' ) ) {
			echo '<p class="p2flux-box__warning">' . esc_html__( 'The customer signed (and paid) a replaced USDT subscription setup of this order. Review the order notes.', 'p2flux-for-woocommerce' ) . '</p>';
		}
		if ( $order->get_meta( '_p2flux_other_network_unseen' ) && ! $order->is_paid() ) {
			echo '<p class="p2flux-box__warning">' . esc_html__( 'P2Flux reports this order paid on the other network, which the store cannot see. Review the order notes before completing it.', 'p2flux-for-woocommerce' ) . '</p>';
		}
		if ( $order->get_meta( '_p2flux_tron_unsettled' ) && ! $order->is_paid() ) {
			echo '<p class="p2flux-box__warning">' . esc_html__( 'A USDT payment arrived that P2Flux does not count yet (late, short or unmatched). Accept or refund it in P2Flux; see the order notes.', 'p2flux-for-woocommerce' ) . '</p>';
		}

		if ( $order->get_meta( '_p2flux_unexpected_payment' ) ) {
			echo '<p class="p2flux-box__warning">' . esc_html__( 'A payment arrived that does not settle this order. Review the order notes before fulfilling.', 'p2flux-for-woocommerce' ) . '</p>';
		}
		if ( $order->get_meta( '_p2flux_period_conflict' ) ) {
			echo '<p class="p2flux-box__warning">' . esc_html__( 'P2Flux answered about a billing period that belongs to another order. Review both orders before fulfilling.', 'p2flux-for-woocommerce' ) . '</p>';
		}
		self::render_duplicates( $order );

		$tron_refund = P2Flux_WC_Refunds::tron_unsupported( $order );
		if ( null !== $tron_refund && P2Flux_WC_Refunds::REFUNDED !== $refund['status'] ) {
			echo '<p class="p2flux-box__warning">' . esc_html( $tron_refund->get_error_message() ) . '</p>';
		} elseif ( 'no' === $order->get_meta( '_p2flux_refundable' ) ) {
			echo '<p class="p2flux-box__warning">' . esc_html__( 'Paid privately (through a privacy service such as Hinkal): P2Flux cannot refund it. To refund, ask the customer for a wallet address and send it from your own wallet.', 'p2flux-for-woocommerce' ) . '</p>';
		} else {
			self::render_refund( $order, $refund, $hash );
		}
		echo '</div>';
	}

	/**
	 * Duplicate payments of this order: each with its network, transaction, amount and refund reference, and its own
	 * refund - apart from the order's payment and its WooCommerce refunds. Nothing for an order without any.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function render_duplicates( $order ) {
		$all = P2Flux_WC_Duplicates::all( $order );
		if ( ! $all ) {
			return;
		}
		$environment = (string) $order->get_meta( '_p2flux_env' );
		echo '<div class="p2flux-box__section p2flux-box__duplicates">';
		echo P2Flux_WC_Duplicates::due( $order )
			? '<p class="p2flux-box__warning"><strong>' . esc_html__( 'Duplicate payment received - refund due', 'p2flux-for-woocommerce' ) . '</strong></p>'
			: '<p class="p2flux-box__note">' . esc_html__( 'Duplicate payments of this order - all refunded.', 'p2flux-for-woocommerce' ) . '</p>';
		echo '<p class="p2flux-box__note">' . esc_html__( 'Not part of the order: not in its total, not counted as a sale.', 'p2flux-for-woocommerce' ) . '</p><ul>';
		foreach ( $all as $key => $entry ) {
			$network = (string) ( $entry['network'] ?? '' );
			$coin    = P2Flux_WC_Networks::coin( $network );
			$status  = (string) ( $entry['status'] ?? '' );
			$tx      = (string) ( $entry['tx'] ?? '' );
			echo '<li>';
			if ( 'subscription' === ( $entry['kind'] ?? '' ) ) {
				printf(
					/* translators: 1: duplicate subscription id, 2: original subscription id. */
					esc_html__( 'Second subscription %1$s of this signup (the original is %2$s).', 'p2flux-for-woocommerce' ),
					esc_html( (string) $entry['subscription_id'] ),
					esc_html( (string) ( $entry['duplicate_of'] ?? '?' ) )
				);
			} else {
				echo esc_html( P2Flux_WC_Networks::label( $network, $environment ) );
			}
			if ( ! empty( $entry['units'] ) ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: 1: amount, 2: USDC or USDT. */
						'subscription' === ( $entry['kind'] ?? '' ) ? __( 'You received %1$s %2$s.', 'p2flux-for-woocommerce' ) : __( 'Received: %1$s %2$s.', 'p2flux-for-woocommerce' ),
						P2Flux_WC_Money::display( (int) $entry['units'] ),
						$coin
					)
				);
			}
			foreach ( array( 'tx' => __( 'Its transaction', 'p2flux-for-woocommerce' ), 'original_tx' => __( 'The original’s', 'p2flux-for-woocommerce' ), 'refund_tx' => __( 'Refund', 'p2flux-for-woocommerce' ) ) as $field => $label ) {
				if ( ! empty( $entry[ $field ] ) ) {
					printf( ' <a href="%s" target="_blank" rel="noopener noreferrer">%s ↗</a>', esc_url( P2Flux_WC_Networks::tx_url( $network, $environment, (string) $entry[ $field ] ) ), esc_html( $label ) );
				}
			}
			if ( ! empty( $entry['payer'] ) ) {
				echo ' ' . esc_html__( 'Payer:', 'p2flux-for-woocommerce' ) . ' <code>' . esc_html( (string) $entry['payer'] ) . '</code>';
			}
			if ( ! empty( $entry['refund_reference'] ) ) {
				echo '<br>' . esc_html__( 'Refund reference:', 'p2flux-for-woocommerce' ) . ' <code>' . esc_html( (string) $entry['refund_reference'] ) . '</code>';
			}
			if ( P2Flux_WC_Duplicates::REFUNDED === $status ) {
				echo ' <span class="p2flux-box__pill p2flux-box__pill--refunded">' . esc_html__( 'Refunded', 'p2flux-for-woocommerce' ) . '</span>';
			} elseif ( ! empty( $entry['refund_reference'] ) && in_array( $status, array( P2Flux_WC_Duplicates::SENT, P2Flux_WC_Duplicates::MISMATCH ), true ) ) {
				// A transfer exists: only asking about it again, never a second one.
				printf( '<br><button type="button" class="button p2flux-dup-recheck" data-order="%d" data-ref="%s">%s</button>', (int) $order->get_id(), esc_attr( (string) $key ), esc_html__( 'Re-check refund', 'p2flux-for-woocommerce' ) );
				if ( P2Flux_WC_Duplicates::MISMATCH === $status ) {
					// The wrong transfer was named: the right one can still be (review 45 L5). Never a second refund page.
					printf(
						'<br>%s <input type="text" class="p2flux-dup-tx" autocomplete="off" spellcheck="false" aria-label="%s" placeholder="%s" /> <button type="button" class="button p2flux-dup-check" data-order="%d" data-ref="%s">%s</button>',
						esc_html__( 'Refund sent with another transaction?', 'p2flux-for-woocommerce' ),
						esc_attr__( 'Refund transaction id', 'p2flux-for-woocommerce' ),
						esc_attr__( 'Refund transaction id', 'p2flux-for-woocommerce' ),
						(int) $order->get_id(),
						esc_attr( (string) $key ),
						esc_html__( 'Check this transaction', 'p2flux-for-woocommerce' )
					);
				}
			} elseif ( ! empty( $entry['refund_reference'] ) ) {
				printf(
					'<br><button type="button" class="button p2flux-dup-refund" data-order="%d" data-ref="%s" data-network="%s">%s</button>',
					(int) $order->get_id(),
					esc_attr( (string) $key ),
					esc_attr( 0 === strpos( (string) $entry['refund_reference'], 'tron:' ) ? 'tron' : 'base' ),
					esc_html__( 'Refund duplicate', 'p2flux-for-woocommerce' )
				);
			} else {
				// P2Flux cannot refund it (a Tron subscription payment - a parity gap with Base - or a coin change).
				printf(
					'<br>%s <input type="text" class="p2flux-dup-tx" autocomplete="off" spellcheck="false" aria-label="%s" placeholder="%s" /> <button type="button" class="button p2flux-dup-record" data-order="%d" data-ref="%s">%s</button>',
					esc_html__( 'Send it back from your wallet, then record the refund:', 'p2flux-for-woocommerce' ),
					esc_attr__( 'Refund transaction id', 'p2flux-for-woocommerce' ),
					esc_attr__( 'Refund transaction id', 'p2flux-for-woocommerce' ),
					(int) $order->get_id(),
					esc_attr( (string) $key ),
					esc_html__( 'Record refund', 'p2flux-for-woocommerce' )
				);
			}
			echo '</li>';
		}
		echo '</ul><p class="p2flux-box__status" id="p2flux-dup-status" role="status" aria-live="polite"></p></div>';
	}

	/**
	 * The refund half of the box.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $refund Refund state.
	 * @param string   $hash   Settlement transaction.
	 * @return void
	 */
	private static function render_refund( $order, array $refund, $hash ) {
		if ( P2Flux_WC_Refunds::REFUNDED === $refund['status'] ) {
			return;
		}

		echo '<div class="p2flux-box__section">';

		if ( '' === $hash ) {
			echo '<p class="p2flux-box__note">' . esc_html__( 'A refund needs the original transaction, which is not known for this order yet.', 'p2flux-for-woocommerce' ) . '</p></div>';
			return;
		}

		echo '<p class="p2flux-box__note">' . esc_html__( 'A P2Flux refund is sent from your own wallet, in full. WooCommerce records it once the transfer is confirmed on chain.', 'p2flux-for-woocommerce' ) . '</p>';

		if ( in_array( $refund['status'], array( P2Flux_WC_Refunds::SENT, P2Flux_WC_Refunds::MISMATCH ), true ) ) {
			// A transfer exists. From here the only safe action is asking about it again - never
			// offering to send another.
			printf(
				'<p class="p2flux-box__actions"><button type="button" class="button" id="p2flux-refund-recheck" data-order="%d">%s</button></p>',
				(int) $order->get_id(),
				esc_html__( 'Re-check refund', 'p2flux-for-woocommerce' )
			);
			if ( P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_order( $order ) ) {
				// Tron: the right transfer can still be named, whatever was reported before (review 2 M2).
				echo '<p class="p2flux-box__status" id="p2flux-refund-status" role="status" aria-live="polite"></p>';
				self::render_paste( $order );
			}
			echo '</div>';
			return;
		}

		if ( P2Flux_WC_Networks::TRON !== P2Flux_WC_Networks::of_order( $order ) ) {
			printf(
				'<p class="p2flux-box__actions"><button type="button" class="button button-primary" id="p2flux-refund" data-order="%d">%s</button></p>',
				(int) $order->get_id(),
				esc_html__( 'Refund in USDC', 'p2flux-for-woocommerce' )
			);
			echo '<p class="p2flux-box__status" id="p2flux-refund-status" role="status" aria-live="polite"></p>';
			echo '</div>';
			return;
		}

		// USDT on Tron: TronLink signs that the wallet is the store's (moves nothing), then the hosted page sends it.
		printf(
			'<p class="p2flux-box__actions"><button type="button" class="button button-primary" id="p2flux-refund" data-order="%d" data-network="tron">%s</button></p>',
			(int) $order->get_id(),
			esc_html__( 'Refund in USDT', 'p2flux-for-woocommerce' )
		);
		echo '<p class="p2flux-box__status" id="p2flux-refund-status" role="status" aria-live="polite"></p>';
		self::render_paste( $order );
		echo '</div>';
	}

	/**
	 * Tron: "Verify refund" for a transfer sent from the wallet by hand. A question only: nothing is recorded
	 * until P2Flux confirms it.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function render_paste( $order ) {
		// Already refunded from the wallet by hand: P2Flux checks the transfer on chain before anything is recorded.
		printf(
			'<p class="p2flux-box__note">%s</p><p class="p2flux-box__actions"><input type="text" id="p2flux-refund-tx" class="widefat" autocomplete="off" spellcheck="false" aria-label="%s" placeholder="%s" /> <button type="button" class="button" id="p2flux-refund-paste" data-order="%d">%s</button></p>',
			esc_html__( 'Sent the refund from your Tron wallet already? Paste its transaction id to check and record it.', 'p2flux-for-woocommerce' ),
			esc_attr__( 'Refund transaction id', 'p2flux-for-woocommerce' ),
			esc_attr__( 'Tron transaction id', 'p2flux-for-woocommerce' ),
			(int) $order->get_id(),
			esc_html__( 'Verify refund', 'p2flux-for-woocommerce' )
		);
	}

	/**
	 * Scripts for the order screen.
	 *
	 * @param string $hook Current admin page.
	 * @return void
	 */
	public static function assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_order = $screen && ( 'shop_order' === $screen->id || ( function_exists( 'wc_get_page_screen_id' ) && wc_get_page_screen_id( 'shop-order' ) === $screen->id ) );

		if ( ! $is_order ) {
			return;
		}
		unset( $hook );

		wp_enqueue_style( 'p2flux-wc-admin', plugins_url( 'assets/admin.css', P2FLUX_WC_FILE ), array(), P2FLUX_WC_VERSION );
		wp_enqueue_script( 'p2flux-wc-admin', plugins_url( 'assets/admin.js', P2FLUX_WC_FILE ), array(), P2FLUX_WC_VERSION, true );
		wp_add_inline_script(
			'p2flux-wc-admin',
			'window.p2fluxWcAdmin = ' . wp_json_encode(
				array(
					'ajax'  => admin_url( 'admin-ajax.php' ),
					'nonce' => wp_create_nonce( 'p2flux_wc_admin' ),
					'i18n'  => array(
						'blocked'    => __( 'Your browser blocked the wallet window. Allow pop-ups for this site and try again.', 'p2flux-for-woocommerce' ),
						'sending'    => __( 'Waiting for your wallet…', 'p2flux-for-woocommerce' ),
						'confirming' => __( 'The refund is confirming on chain…', 'p2flux-for-woocommerce' ),
						'refunded'   => __( 'Refunded and recorded.', 'p2flux-for-woocommerce' ),
						'recovering' => __( 'Looking for the settlement…', 'p2flux-for-woocommerce' ),
						'tronlink'   => __( 'TronLink was not found in this browser. Open this order in a browser with TronLink and the store’s Tron wallet, or send the refund from your wallet and paste its transaction id below.', 'p2flux-for-woocommerce' ),
						'wrongWallet' => __( 'TronLink is on another wallet. Switch it to the wallet this order was paid to and try again.', 'p2flux-for-woocommerce' ),
						'signing'    => __( 'Sign in TronLink that this is your wallet (this moves nothing)…', 'p2flux-for-woocommerce' ),
						'notSigned'  => __( 'The signature was not given. Nothing was sent.', 'p2flux-for-woocommerce' ),
						'checking'   => __( 'Checking…', 'p2flux-for-woocommerce' ),
						'notSeen'    => __( 'P2Flux has not seen that refund on chain yet. Nothing was recorded. Check the transaction id, then try again in a few minutes.', 'p2flux-for-woocommerce' ),
						'recorded'   => __( 'Recorded.', 'p2flux-for-woocommerce' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Configuration problems worth interrupting for.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings = get_option( 'woocommerce_p2flux_settings', array() );
		if ( empty( $settings['enabled'] ) || 'yes' !== $settings['enabled'] ) {
			return;
		}

		if ( ! P2Flux_WC_Money::supported_platform() ) {
			self::notice( __( 'P2Flux needs 64-bit PHP to calculate amounts safely, and this server is running a 32-bit build. The payment method is disabled.', 'p2flux-for-woocommerce' ) );
			return;
		}

		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::notice( __( 'P2Flux cannot encrypt stored subscription authorizations on this server, so the payment method is disabled.', 'p2flux-for-woocommerce' ) );
			return;
		}

		$selected = isset( $settings['networks'] ) ? (string) $settings['networks'] : P2Flux_WC_Networks::BASE;
		$enabled  = P2Flux_WC_Networks::enabled( $settings );
		if ( ! $enabled ) {
			self::notice( __( 'P2Flux is enabled but has no valid payout wallet, so it is not being offered at checkout.', 'p2flux-for-woocommerce' ) );
		} elseif ( P2Flux_WC_Networks::BOTH === $selected && 1 === count( $enabled ) ) {
			self::notice(
				P2Flux_WC_Networks::BASE === $enabled[0]
					? __( 'P2Flux is set to take USDC and USDT, but the Tron payout wallet is missing or invalid, so only USDC on Base is offered.', 'p2flux-for-woocommerce' )
					: __( 'P2Flux is set to take USDC and USDT, but the Base payout wallet is missing or invalid, so only USDT on Tron is offered.', 'p2flux-for-woocommerce' ),
				'warning'
			);
		}

		$health = self::store_screen() ? P2Flux_WC_Jobs::health() : '';
		if ( '' !== $health ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p></div>',
				esc_html(
					'missing' === $health
						? __( 'P2Flux cannot schedule background jobs: Action Scheduler is not available. Payments whose browser was closed are not recovered automatically, and renewals are not collected.', 'p2flux-for-woocommerce' )
						: __( 'P2Flux background jobs are running late: at least one is more than two hours overdue. Payment recovery and renewals depend on WP-Cron or a server cron running regularly.', 'p2flux-for-woocommerce' )
				),
				esc_url( 'https://p2flux.com/docs/woocommerce#recovery' ),
				esc_html__( 'How to fix this', 'p2flux-for-woocommerce' )
			);
		}

		// Orders a background job handed to a human (a settlement it could not find, a renewal it would not
		// charge). Unpaid ones only: paying or cancelling the order is how the merchant resolves it.
		$attention = self::store_screen() ? wc_get_orders(
			array(
				'payment_method' => 'p2flux',
				'status'         => array( 'pending', 'on-hold', 'failed' ),
				'limit'          => 10,
				// meta_key/meta_value, not meta_query: the legacy (posts) order store drops meta_query without a word.
				'meta_key'       => '_p2flux_needs_attention', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- store screens only, at most 10 rows.
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		) : array();
		if ( $attention ) {
			$links = array();
			foreach ( $attention as $order ) {
				$links[] = sprintf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) );
			}
			printf(
				'<div class="notice notice-warning"><p>%s %s</p></div>',
				esc_html__( 'P2Flux could not settle these orders automatically and needs you to review them (see each order’s notes):', 'p2flux-for-woocommerce' ),
				implode( ', ', $links ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		}

		// Paid orders with a duplicate still to refund. Only a store that takes USDT can have one: a Base-only store
		// runs no extra query.
		$due = self::store_screen() && in_array( P2Flux_WC_Networks::TRON, $enabled, true ) ? wc_get_orders(
			array(
				'payment_method' => 'p2flux',
				'limit'          => 10,
				'meta_key'       => P2Flux_WC_Duplicates::FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- store screens only, at most 10 rows.
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		) : array();
		if ( $due ) {
			$links = array();
			foreach ( $due as $order ) {
				$links[] = sprintf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) );
			}
			printf(
				'<div class="notice notice-warning"><p>%s %s</p></div>',
				esc_html__( 'P2Flux: duplicate payment received - refund due on these orders (see the P2Flux box on each):', 'p2flux-for-woocommerce' ),
				implode( ', ', $links ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		}

		if ( P2Flux_WC_Client::TEST === P2Flux_WC_Client::current_environment() && self::store_screen() ) {
			self::notice( __( 'P2Flux is in test mode: payments settle on Base Sepolia and move no real money.', 'p2flux-for-woocommerce' ), 'info' );
		}
	}

	/**
	 * Is this a screen where the store's payments are the subject?
	 *
	 * Test mode is worth saying where a merchant is looking at orders, subscriptions or WooCommerce
	 * settings, and nowhere else: the errors above mean the payment method is off and belong on every
	 * screen, but this one is a standing state and would otherwise follow the merchant around.
	 *
	 * @return bool
	 */
	private static function store_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		return 0 === strpos( $screen->id, 'woocommerce' )
			|| in_array(
				$screen->id,
				array( 'toplevel_page_woocommerce', 'shop_order', 'edit-shop_order', 'shop_subscription', 'edit-shop_subscription' ),
				true
			);
	}

	/**
	 * Print one notice.
	 *
	 * @param string $message Text.
	 * @param string $level   'error' | 'info'.
	 * @return void
	 */
	private static function notice( $message, $level = 'error' ) {
		printf(
			'<div class="notice notice-%s"><p>%s</p></div>',
			esc_attr( in_array( $level, array( 'info', 'warning' ), true ) ? $level : 'error' ),
			esc_html( $message )
		);
	}
}
