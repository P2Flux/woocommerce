<?php
/**
 * The order-pay screen: one button, and what the browser needs to open the popup.
 *
 * Everything customer-facing about WHAT is being bought stays here, on the shop's own page. P2Flux
 * is told an amount, a wallet and a period; it never learns the product, the plan or the customer.
 *
 * The popup opens from a real click. Browsers block a window opened from a timer or an async
 * callback, and a token that rides in the URL fragment must not travel through a redirect - so a
 * button is not a nicety here, it is the mechanism.
 *
 * @package P2Flux_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the pay screen.
 */
class P2Flux_WC_Checkout_Page {

	/**
	 * Print the screen for an order.
	 *
	 * @param WC_Order          $order   Order.
	 * @param P2Flux_WC_Gateway $gateway Gateway, for settings and re-minting.
	 * @return void
	 */
	/**
	 * On the checkout page: the script that opens the wallet window from the "Place order" click.
	 *
	 * @return void
	 */
	public static function handoff() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : array();
		if ( empty( $gateways['p2flux'] ) ) {
			return;
		}

		wp_enqueue_script( 'p2flux-wc-handoff', plugins_url( 'assets/checkout-handoff.js', P2FLUX_WC_FILE ), array(), P2FLUX_WC_VERSION, true );
		wp_add_inline_script(
			'p2flux-wc-handoff',
			'window.p2fluxWcHandoff = ' . wp_json_encode(
				array(
					'title'     => 'P2Flux',
					'preparing' => __( 'Preparing your payment…', 'p2flux-for-woocommerce' ),
					'ttl'       => 120000,
				)
			) . ';',
			'before'
		);
	}

	public static function render( $order, $gateway ) {
		$subscription = self::subscription_for( $order );
		$config       = $subscription ? self::subscription_config( $order, $subscription, $gateway ) : self::payment_config( $order, $gateway );

		if ( is_wp_error( $config ) ) {
			echo '<p class="woocommerce-error">' . esc_html( $config->get_error_message() ) . '</p>';
			return;
		}

		wp_enqueue_style(
			'p2flux-wc-checkout',
			plugins_url( 'assets/checkout.css', P2FLUX_WC_FILE ),
			array(),
			P2FLUX_WC_VERSION
		);
		wp_enqueue_script(
			'p2flux-wc-checkout',
			plugins_url( 'assets/checkout.js', P2FLUX_WC_FILE ),
			array(),
			P2FLUX_WC_VERSION,
			true
		);
		wp_add_inline_script(
			'p2flux-wc-checkout',
			'window.p2fluxWc = ' . wp_json_encode( $config ) . ';',
			'before'
		);

		$environment = (string) $order->get_meta( '_p2flux_env' );
		$units       = (int) $order->get_meta( '_p2flux_units' );
		$rate        = (string) $order->get_meta( '_p2flux_rate' );
		$tron        = ! empty( $config['tron'] );
		$coin        = self::shown_coin( $config );

		?>
		<div class="p2flux-pay">
			<div class="p2flux-pay__head">
				<img src="<?php echo esc_url( plugins_url( 'assets/p2flux-mark.svg', P2FLUX_WC_FILE ) ); ?>" alt="" width="26" height="26" />
				<span class="p2flux-pay__name">P2Flux</span>
				<?php if ( P2Flux_WC_Client::TEST === $environment ) : ?>
					<span class="p2flux-pay__badge"><?php esc_html_e( 'Test mode', 'p2flux-for-woocommerce' ); ?></span>
				<?php endif; ?>
			</div>

			<p class="p2flux-pay__amount">
				<?php echo esc_html( P2Flux_WC_Money::display( $units ) ); ?><span><?php echo esc_html( $coin ); ?></span>
			</p>

			<?php if ( '' !== $rate && '1' !== $rate ) : ?>
				<p class="p2flux-pay__meta">
					<?php
					echo esc_html(
						sprintf(
							'USDT' === $coin
								/* translators: 1: exchange rate, 2: store currency code. */
								? __( 'Converted at 1 USDT = %1$s %2$s.', 'p2flux-for-woocommerce' )
								: ( 'USD' === $coin
									/* translators: 1: exchange rate, 2: store currency code. */
									? __( 'Converted at 1 USD = %1$s %2$s.', 'p2flux-for-woocommerce' )
									/* translators: 1: exchange rate, 2: store currency code. */
									: __( 'Converted at 1 USDC = %1$s %2$s.', 'p2flux-for-woocommerce' ) ),
							$rate,
							get_woocommerce_currency()
						)
					);
					?>
				</p>
			<?php endif; ?>

			<p class="p2flux-pay__meta">
				<?php
				if ( $tron ) {
					echo esc_html(
						'subscribe' === $config['mode']
							? __( 'Paid in USDT on Tron from your own wallet. You approve the subscription and pay the first period now; renewals are collected without asking your wallet again. Your wallet needs some TRX for the network fee.', 'p2flux-for-woocommerce' )
							: __( 'Paid in USDT on Tron from your own wallet. The money goes straight to the store. Your wallet needs some TRX for the network fee, unless the checkout offers to cover it.', 'p2flux-for-woocommerce' )
					);
				} else {
					echo esc_html(
						'subscribe' === $config['mode']
							? __( 'One wallet signature sets this up. Your wallet is not asked again for renewals.', 'p2flux-for-woocommerce' )
							: ( 'USD' === $coin
								? __( 'Paid from your own wallet. The money goes straight to the store.', 'p2flux-for-woocommerce' )
								: __( 'Paid from your own wallet on Base. The money goes straight to the store.', 'p2flux-for-woocommerce' ) )
					);
				}
				?>
			</p>

			<?php if ( $tron && 'subscribe' === $config['mode'] && ! empty( $config['maxFee'] ) ) : ?>
				<p class="p2flux-pay__meta">
					<?php
					echo esc_html(
						! empty( $config['estFee'] )
							? sprintf(
								/* translators: 1: estimated network fee in USDT, 2: maximum network fee in USDT. */
								__( 'Each renewal also pays the Tron network fee from your USDT: about %1$s USDT now, never more than %2$s USDT.', 'p2flux-for-woocommerce' ),
								$config['estFee'],
								$config['maxFee']
							)
							: sprintf(
								/* translators: 1: maximum network fee in USDT. */
								__( 'Each renewal also pays the Tron network fee from your USDT, never more than %1$s USDT.', 'p2flux-for-woocommerce' ),
								$config['maxFee']
							)
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( 'pay' === $config['mode'] ) : ?>
				<p class="p2flux-pay__meta" id="p2flux-gas-note"<?php echo P2Flux_WC_Sponsorship::SPONSORED === $config['gas'] ? '' : ' hidden'; ?>>
					<?php
					echo esc_html(
						'USD' === $coin
							? __( 'The network fee is paid from the payment coin; the exact amount is shown before you confirm.', 'p2flux-for-woocommerce' )
							: __( 'The network fee is paid in USDC; the exact amount is shown before you confirm.', 'p2flux-for-woocommerce' )
					);
					?>
				</p>
			<?php endif; ?>

			<div class="p2flux-pay__actions">
				<?php /* Disabled until the script binds it: a button that swallows the first click is
					worse than one that is visibly not ready yet. */ ?>
				<button type="button" class="button alt p2flux-pay__primary" id="p2flux-pay" disabled aria-disabled="true">
					<?php
					if ( 'subscribe' === $config['mode'] ) {
						esc_html_e( 'Authorize with your wallet', 'p2flux-for-woocommerce' );
					} elseif ( 'pay' === $config['mode'] && P2Flux_WC_Sponsorship::SPONSORED === $config['gas'] ) {
						esc_html_e( 'Pay with USDC — no ETH required', 'p2flux-for-woocommerce' );
					} else {
						esc_html_e( 'Pay with your wallet', 'p2flux-for-woocommerce' );
					}
					?>
				</button>

				<?php /* Filled in and shown by the script, which is the only thing that can act on it. */ ?>
				<button type="button" class="p2flux-pay__link" id="p2flux-mode" hidden></button>

				<?php /* Shown only once a payment may already exist. Never a second way to pay. */ ?>
				<button type="button" class="p2flux-pay__secondary" id="p2flux-check" hidden>
					<?php esc_html_e( 'I already paid — check my payment', 'p2flux-for-woocommerce' ); ?>
				</button>
			</div>

			<p class="p2flux-pay__status" id="p2flux-status" role="status" aria-live="polite"></p>

			<?php if ( P2Flux_WC_Client::TEST === $environment ) : ?>
				<p class="p2flux-pay__note">
					<?php
					$tron
						? esc_html_e( 'Test mode: this payment settles on Tron Nile and moves no real money.', 'p2flux-for-woocommerce' )
						: esc_html_e( 'Test mode: this payment settles on Base Sepolia and moves no real money.', 'p2flux-for-woocommerce' );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * What the page needs for a one-time payment.
	 *
	 * @param WC_Order          $order   Order.
	 * @param P2Flux_WC_Gateway $gateway Gateway.
	 * @return array|WP_Error
	 */
	private static function payment_config( $order, $gateway ) {
		$rate = $gateway->rate();
		if ( null === $rate ) {
			return new WP_Error( 'p2flux_rate', __( 'The USDC exchange rate is unavailable. Please try again shortly.', 'p2flux-for-woocommerce' ) );
		}

		$units = P2Flux_WC_Money::to_units( $order->get_total(), $rate );
		if ( null === $units ) {
			return new WP_Error( 'p2flux_amount', __( 'This order total cannot be converted to USDC.', 'p2flux-for-woocommerce' ) );
		}

		/*
		 * The customer may arrive here long after checkout - a saved link, a failed first attempt -
		 * so the intent is refreshed if it has expired. Reuse is the normal path: minting one per
		 * page load would leave several live payment instructions for one order.
		 */
		$settings = array(
			'recipient'      => (string) $gateway->get_option( 'recipient' ),
			'networks'       => (string) $gateway->get_option( 'networks' ),
			'tron_recipient' => (string) $gateway->get_option( 'tron_recipient' ),
		);
		$context  = P2Flux_WC_Networks::one_time_context( $order, $settings, $units, $rate, (string) $order->get_meta( '_p2flux_env' ) ?: P2Flux_WC_Client::current_environment() );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$intent = P2Flux_WC_Payments::ensure_intent( $order, $context );

		if ( is_wp_error( $intent ) ) {
			return $intent;
		}

		/*
		 * The other way of paying the network fee. Paying in ETH is always offered next to a USDC
		 * intent - it is the way out when the fee service cannot take this payment right now. The way
		 * back is offered only to a customer who switched away from it.
		 */
		$gas       = P2Flux_WC_Intents::mode( $intent );
		$switch_to = '';
		if ( P2Flux_WC_Sponsorship::SPONSORED === $gas ) {
			$switch_to = P2Flux_WC_Sponsorship::NATIVE;
		} else {
			foreach ( P2Flux_WC_Intents::all( $order ) as $item ) {
				if ( P2Flux_WC_Sponsorship::SPONSORED === P2Flux_WC_Intents::mode( $item ) ) {
					$switch_to = P2Flux_WC_Sponsorship::allowed( $intent['environment'], $intent['units'] ) ? P2Flux_WC_Sponsorship::SPONSORED : '';
					break;
				}
			}
		}

		$tron = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $intent );

		return self::base_config( $order ) + array(
			'mode'     => 'pay',
			'token'    => $intent['intent'],
			'gas'      => $gas,
			'switchTo' => $tron ? '' : $switch_to,
			'tron'     => $tron,
			/* Tron's checkout window tells this page nothing (Base's does): a USDT payment, or a Base order the
			 * customer may pay in USDT, is found by asking the store while the window is open. */
			'poll'     => $tron || ! empty( $intent['tron_recipient'] ),
			// A customer coming back to an intent they were given earlier may already have paid it:
			// the page asks once before offering to pay. A just-minted intent cannot have been paid.
			'recheck'  => isset( $intent['created'] ) && time() - (int) $intent['created'] > MINUTE_IN_SECONDS,
		);
	}

	/**
	 * The coin the pay page names: USDT on Tron, USDC on Base, and none ('USD') while the buyer's wallet has not
	 * decided - a dual setup, or a Base payment that also takes USDT (owner rule, P2F-DUAL-SUB-001).
	 *
	 * @param array $config The page config.
	 * @return string
	 */
	public static function shown_coin( array $config ) {
		if ( ! empty( $config['tron'] ) ) {
			return 'USDT';
		}
		$undecided = ! empty( $config['dual'] ) || ( 'pay' === ( $config['mode'] ?? '' ) && ! empty( $config['poll'] ) );
		return $undecided ? 'USD' : 'USDC';
	}

	/**
	 * What the page needs for a subscription authorization.
	 *
	 * @param WC_Order          $order        Parent order.
	 * @param WC_Subscription   $subscription Subscription.
	 * @param P2Flux_WC_Gateway $gateway      Gateway.
	 * @return array|WP_Error
	 */
	private static function subscription_config( $order, $subscription, $gateway ) {
		// Already authorized: the customer signed, and what is left is collecting. The page opens no
		// wallet at all - it asks the server to try the charge again.
		if ( P2Flux_WC_Auth_History::active( $subscription ) ) {
			return self::base_config( $order ) + array(
				'mode'  => 'collect',
				'token' => '',
			);
		}

		$pending = P2Flux_WC_Auth_History::pending( $subscription );
		if ( ! $pending || ! P2Flux_WC_Auth_History::reusable( $pending ) ) {
			return new WP_Error( 'p2flux_setup', __( 'This authorization link has expired. Please start the subscription again from the checkout.', 'p2flux-for-woocommerce' ) );
		}

		$tron = P2Flux_WC_Networks::TRON === P2Flux_WC_Networks::of_record( $pending );

		return self::base_config( $order ) + array(
			'mode'  => 'subscribe',
			'token' => $pending['setup_token'],
		) + ( $tron ? self::tron_subscription_fees( $pending ) : array() )
			// A dual setup (P2F-DUAL-SUB-001) is never swapped for a fresh one from the page: a Tron signup may be paid.
			+ ( P2Flux_WC_Networks::is_dual( $pending ) ? array( 'dual' => true ) : array() );
	}

	/**
	 * What a Tron subscription's renewals may add for the network fee: the maximum the customer signs,
	 * and P2Flux's current estimate when it gives one (absent when unknown, or not below the maximum).
	 *
	 * @param array $pending The pending setup.
	 * @return array<string,mixed>
	 */
	private static function tron_subscription_fees( array $pending ) {
		$out = array( 'tron' => true );
		if ( empty( $pending['max_fee_units'] ) ) {
			return $out;
		}
		$out['maxFee'] = P2Flux_WC_Money::display( (int) $pending['max_fee_units'] );

		$key      = 'p2flux_wc_tron_fee_' . md5( (string) $pending['setup_token'] );
		$estimate = get_transient( $key );
		if ( false === $estimate ) {
			$estimate = '';
			try {
				$resolved = P2Flux_WC_Client::for_environment( (string) $pending['environment'] )->resolveSubscription( (string) $pending['setup_token'] );
				$units    = isset( $resolved['estimated_gas_reimbursement_units'] ) ? (string) $resolved['estimated_gas_reimbursement_units'] : '';
				if ( ctype_digit( $units ) && (int) $units < (int) $pending['max_fee_units'] ) {
					$estimate = P2Flux_WC_Money::display( (int) $units );
				}
			} catch ( \Exception $e ) {
				$estimate = '';
			}
			// An estimate moves with the price of energy; ten minutes is fresh enough for a pay page.
			set_transient( $key, $estimate, 10 * MINUTE_IN_SECONDS );
		}
		if ( '' !== $estimate ) {
			$out['estFee'] = $estimate;
		}

		return $out;
	}

	/**
	 * The parts every mode needs.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>
	 */
	private static function base_config( $order ) {
		$environment = (string) $order->get_meta( '_p2flux_env' ) ?: P2Flux_WC_Client::current_environment();

		return array(
			'checkout' => P2Flux_WC_Client::checkout_url( $environment ),
			'orderId'  => $order->get_id(),
			// The order key is what lets a guest act on their own order without logging in, and what
			// stops anyone else acting on it by guessing an id.
			'orderKey' => $order->get_order_key(),
			'nonce'    => wp_create_nonce( 'p2flux_wc' ),
			'ajax'     => array(
				'verify'   => WC_AJAX::get_endpoint( 'p2flux_verify' ),
				'check'    => WC_AJAX::get_endpoint( 'p2flux_check' ),
				'activate' => WC_AJAX::get_endpoint( 'p2flux_activate' ),
				'state'    => WC_AJAX::get_endpoint( 'p2flux_state' ),
				'setup'    => WC_AJAX::get_endpoint( 'p2flux_setup' ),
				'mode'     => WC_AJAX::get_endpoint( 'p2flux_mode' ),
			),
			'redirect' => $order->get_checkout_order_received_url(),
			'i18n'     => array(
				'opening'    => __( 'Your wallet is opening in a new window. Confirm the payment there.', 'p2flux-for-woocommerce' ),
				// Base item H: a new authorization after a closed window. An earlier signature is never charged by the store.
				'freshSetup' => __( 'A new authorization is opening in your wallet window. If you approved an earlier one with another wallet, this store never charges it; you can revoke that approval in that wallet.', 'p2flux-for-woocommerce' ),
				'blocked'    => __( 'Your browser blocked the wallet window. Allow pop-ups for this site, then try again.', 'p2flux-for-woocommerce' ),
				'verifying'  => __( 'Confirming your payment on the blockchain. This takes a few seconds.', 'p2flux-for-woocommerce' ),
				/* Deliberately reads as good news: the money HAS moved, and a customer told
				 * "confirming" in a warning tone starts looking for a way to pay again. */
				'confirming' => __( 'Your payment has been sent and is being confirmed. This page updates itself — no need to pay again.', 'p2flux-for-woocommerce' ),
				'collecting' => __( 'Setting up your subscription and taking the first payment…', 'p2flux-for-woocommerce' ),
				'closed'     => __( 'The wallet window closed. If you confirmed the payment, use the link below — do not pay a second time.', 'p2flux-for-woocommerce' ),
				'checking'   => __( 'Looking for your payment on the blockchain…', 'p2flux-for-woocommerce' ),
				'notFound'   => __( 'No payment has arrived yet. If you have just confirmed one, wait a moment and check again.', 'p2flux-for-woocommerce' ),
				'review'     => __( 'A payment for this order has arrived, and the store confirms it by hand. Do not pay again; the store will be in touch.', 'p2flux-for-woocommerce' ),
				/* translators: 1: USDT amount still missing, 2: Tron address. */
				'sendRest'   => __( 'Part of your payment arrived, but not all of it. Send the rest (%1$s USDT) to %2$s before the payment window closes. Do not send the full amount again.', 'p2flux-for-woocommerce' ),
				/* translators: %2$s: Tron address. */
				'sendRestNoAmount' => __( 'Part of your payment arrived, but not all of it. Send the rest to %2$s before the payment window closes. Do not send the full amount again.', 'p2flux-for-woocommerce' ),
				'wait'       => __( 'Checked a moment ago. Please wait a few seconds and check again.', 'p2flux-for-woocommerce' ),
				'stillConfirming' => __( 'Your payment is still being confirmed. Use the button below to check again — do not pay a second time.', 'p2flux-for-woocommerce' ),
				'failed'     => __( 'That payment could not be completed. Nothing was taken from your wallet.', 'p2flux-for-woocommerce' ),
				'retry'      => __( 'We could not reach the payment service just now. Your payment, if you made one, is safe — check again in a moment.', 'p2flux-for-woocommerce' ),
				'payUsdc'    => __( 'Pay with USDC — no ETH required', 'p2flux-for-woocommerce' ),
				'payWallet'  => __( 'Pay with your wallet', 'p2flux-for-woocommerce' ),
				'toNative'   => __( 'I have ETH on Base — pay the network fee in ETH', 'p2flux-for-woocommerce' ),
				'toUsdc'     => __( 'Pay the network fee in USDC instead — no ETH required', 'p2flux-for-woocommerce' ),
				'switching'  => __( 'Preparing your payment…', 'p2flux-for-woocommerce' ),
			),
		);
	}

	/**
	 * The subscription this order is the parent of, if any.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Subscription|null
	 */
	private static function subscription_for( $order ) {
		return P2Flux_WC_Subscriptions::for_order( $order, true );
	}
}
