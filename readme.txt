=== P2Flux for WooCommerce ===
Contributors: p2flux, modulout
Tags: woocommerce, payments, usdc, crypto, subscriptions
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 11.0
Stable tag: 1.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDC on Base or USDT on Tron straight to your own wallet, subscriptions included. Non-custodial: nobody holds your money but you.

== Description ==

P2Flux settles payments from the customer's wallet to yours in a single on-chain transaction. There
is no account to open, no balance to withdraw and no third party holding your revenue: the money
never sits anywhere on its way to you.

Subscriptions work the same way. The customer signs one authorization in their wallet, and after
that the store decides when a renewal is due and this plugin collects it. The customer's wallet is
never asked again, and the amount, the wallet it pays and the billing period are fixed by what they
signed - a merchant cannot change them afterwards, which is the point.

= Native Simple Subscriptions =

Simple recurring products can use P2Flux Native Subscriptions without any separate subscription
extension: WooCommerce plus this plugin is enough. Tick "P2Flux recurring subscription" on an
ordinary simple product, choose daily, weekly, monthly or yearly, and the product's price becomes
the recurring amount. The plugin creates a renewal order each period, collects it, and shows the
subscription under My Account → USDC subscriptions and WooCommerce → P2Flux Subscriptions.

Native v1 supports fixed-price, non-taxable virtual subscription products, priced in US dollars,
bought one at a time and on their own. Taxes, coupons, shipping, free trials, sign-up fees and
variable subscriptions are not supported in native mode. Native subscription products are paid
through P2Flux only; other WooCommerce gateways cannot be used for them. Normal WooCommerce
products continue to use your existing payment gateways - the P2Flux-only requirement applies only
to products using P2Flux Native Subscriptions.

If you already run WooCommerce Subscriptions, it keeps working as before and the two coexist; a
product belongs to one of them, never both.

= What you need =

* A wallet address on Base that you control, a Tron wallet address for USDT on Tron, or both. Payments
  arrive there directly.
* Prices in USD for subscriptions. One-time payments work in any currency the plugin can convert.
* For advanced subscription features (trials, sign-up fees, variable subscriptions, switching),
  WooCommerce Subscriptions. Simple fixed subscriptions need nothing extra.

= Fees =

P2Flux takes 1% of a one-time payment, and 1.5% plus a fixed 0.05 USDC network fee on a recurring
charge. On a renewal the gas is reimbursed out of the charge, capped by what the customer signed.
Subscriptions started before version 1.4.0 keep 2% plus 0.10 USDC per renewal, the terms the
customer signed, until the customer signs again. A subscription under 1 USDC per billing period
also uses those earlier terms.

A one-time payment's network fee is paid one of two ways. With "No-ETH checkout" on, the customer
pays it in USDC on top of the price, so they need no ETH, and you pay an additional fixed 0.05 USDC
out of the amount you receive: a 20.00 USDC order pays you 20.00 - 0.20 - 0.05 = 19.75 USDC. The
customer can still choose to pay the network fee in ETH themselves, and then you receive the price
less 1%, as with "No-ETH checkout" off.

= Test it first =

The plugin ships with a test mode that settles on Base Sepolia. It behaves exactly like the live
one - same contracts, same signatures, same failure modes - with faucet money instead of real USDC.
Orders keep the environment they were created in, so switching to live later never disturbs them.

== External services ==

This plugin sends data to two external services. A third (Hinkal) is involved only if you switch on private payments, and only through P2Flux's payment page, never from your store.

**P2Flux** (https://api.p2flux.com, https://api-test.p2flux.com, and the hosted checkout at
https://pay.p2flux.com / https://pay-test.p2flux.com)

Used to create payment instructions, to verify payments against the Base blockchain, and to collect
subscription renewals. Sent: your payout wallet address, the amount in USDC, the billing period for
a subscription, transaction hashes for verification, and the order number (as `merchant_ref`, so a
payment can be matched to its order in your books; only a salted hash of it is written to the
blockchain). Your customers' browsers open the hosted checkout window, which sees only the amount,
the recipient, the network and the order number - never the product or the customer.

Terms of service: https://p2flux.com/terms.html. Privacy policy: https://p2flux.com/privacy.html.

**Coinbase exchange rates** (https://api.coinbase.com/v2/exchange-rates)

Used only when your store's currency is not USD, to convert a price into USDC. Sent: nothing but the
request itself; the response is cached for an hour. No order, customer or store data is included.

Terms of service: https://www.coinbase.com/legal/developer-platform/terms-of-service. Privacy policy:
https://www.coinbase.com/legal/privacy.

**Hinkal** (https://hinkal.io) - only if you switch on "Private payments"

The plugin itself never contacts Hinkal: it only asks P2Flux to offer "Pay privately with Hinkal" on
the hosted checkout. A customer who chooses it is taken to P2Flux's private payment page
(https://private.pay.p2flux.com), which connects their wallet to Hinkal to pay from their Hinkal
private balance. Your store sends Hinkal nothing.

Terms of service: https://hinkal.io/tos. Privacy policy: https://hinkal.io/privacy-policy.

== Privacy ==

The plugin stores no name, address, email, wallet address, IP address or user agent of its own;
those stay in WooCommerce's customer and order records and follow WooCommerce's own personal-data
export and erasure. What the plugin stores is the financial history of each payment and
subscription: amounts, billing periods, public blockchain identifiers (an authorization id and
transaction hashes), the store's own payout wallet, and - for subscriptions - the customer's
recurring authorization, encrypted, which the store needs to refund a payment and the customer to
revoke it. Native subscriptions live in a table of their own, linked to the customer account by id.

Personal-data requests: the plugin registers an exporter (what each subscription record says) and
an eraser. Erasure unlinks the subscription from the customer, cancels it so a wallet whose owner
the store no longer knows is never charged, and keeps the financial rows; deleting the customer's
WordPress account does the same. Financial records are retained because a payment that happened on a
public blockchain is not made private by deleting the store's only record of it, and the encrypted
authorization is what still allows a refund. Uninstalling keeps them too unless the store opts into
destructive removal.

== Documentation ==

The full guide - installation, every renewal outcome, cancellation, refunds, recovery,
troubleshooting - is at https://p2flux.com/docs/woocommerce.html. Developer documentation and the
source are at https://github.com/P2Flux/woocommerce.

== Frequently Asked Questions ==

= Where does the money go? =

Straight to the wallet you configure, in the same transaction the customer sends. P2Flux never holds
it and cannot move it.

= Moving from DePay? =

DePay has announced that its services end on 31 December 2026 (see depay.com). DePay paid into your
own wallet, and P2Flux does too, for 1% per one-time payment. P2Flux takes USDC on Base only, where
DePay accepted more tokens and networks.

To move: install this plugin, paste your Base wallet address (the same 0x address you used with
DePay works), and try a payment in test mode on Base Sepolia. Then switch DePay off before
31 December, once its last orders are complete.

= Moving from Coinbase Commerce? =

The Coinbase Commerce plugin for WooCommerce has been closed on WordPress.org since 5 October 2026
(WordPress.org lists the closure as temporary, pending a review), and Coinbase has moved Commerce
into Coinbase Business, which pays into a Coinbase account. P2Flux pays USDC on Base straight to
your own wallet.

To move: install this plugin, paste your Base wallet address, and try a payment in test mode on
Base Sepolia. Then switch the Coinbase Commerce gateway off once its last orders are complete.

= What happens if a customer closes the payment window? =

Nothing is lost. The order keeps its payment instruction, the plugin checks whether the payment
arrived, and the customer's own "I already paid - check my payment" link asks the same question. It
never offers to pay again while a payment might already exist.

For a subscription, opening the wallet window again gives a new authorization, so the customer can
switch wallets. An authorization approved earlier with another wallet is never charged by the store;
the customer can revoke that wallet's USDC approval in the wallet.

= Can I refund? =

Yes, in full, from your own wallet. The order screen has a P2Flux box that prepares the refund and
opens your wallet; WooCommerce records the refund once P2Flux confirms the transfer on chain. The
refund on chain is the USDC the customer paid; the WooCommerce refund record is the order total in
your store currency, so on a non-USD store the two figures differ by the conversion applied at
checkout (recurring products are USD-only, so the two always agree there). WooCommerce's normal
refund button is not offered, because no server can send money out of your wallet - only you can.
The P2Flux protocol allows exactly one refund per payment, so the plugin offers that refund in full: a
partial refund would use up the only refund the order will ever have.

= What does the customer see at checkout? =

They choose P2Flux, place the order, and a small P2Flux window opens from that same click: connect
a wallet, confirm, done. The order's pay screen stays behind it to show progress, and if a browser
refuses the window it offers a button that opens it on demand - "Pay with USDC — no ETH required"
when the network fee is paid in USDC.

= Do customers need ETH? =

Not with "No-ETH checkout" on (the default for new installs). The customer pays the price plus the
network fee in USDC, signs once in their wallet, and P2Flux sends the transaction: their wallet
needs USDC on Base and no ETH at all. The exact network fee is shown in the P2Flux window before
they confirm. A customer who holds ETH on Base can choose "I have ETH on Base — pay the network fee
in ETH" on the pay screen instead. The setting costs you an extra fixed 0.05 USDC per payment made
that way (see Fees), and it does not apply to subscriptions. Stores upgraded from 1.0.0 keep it off
until you turn it on under WooCommerce → Settings → Payments → P2Flux.

= How does payment recovery work? =

It is safe for a customer to close the browser after confirming a payment. The payment instruction
is stored on the order, so the store can find the payment on the blockchain without the customer:

* Automatic checks run about 15 minutes, 1 hour, 6 hours, 24 hours and 48 hours after the payment
  was started. A payment found is verified and marks the order paid with its exact transaction.
* A daily sweep re-queues those checks for P2Flux orders from the last week that are still pending.
* A customer who comes back to the order's payment page is checked first, before being offered to
  pay, and "I already paid — check my payment" asks at once.

The automatic checks and the sweep, like subscription renewals, run from WooCommerce's Action
Scheduler, which runs from WP-Cron. On a store with little traffic WP-Cron only runs when someone
visits, so checks can run late; if WP-Cron is disabled, a server cron must call it. Either way, set
up a real cron job that runs every few minutes, for example:

`*/5 * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron > /dev/null`

or `wp cron event run --due-now` from WP-CLI. If P2Flux jobs are more than two hours overdue, or
Action Scheduler is missing, the plugin shows a warning to store managers in the WordPress admin.

= A renewal failed. What now? =

It depends on why, and the plugin says so on the order. A wallet that is short of USDC is retried
daily for three days and the customer is told to top up. An approval that ran short cannot be fixed
by retrying, so the customer gets a "Restore USDC approval" button on their account page. A customer
who revoked their authorization has their subscription cancelled.

= I changed a subscription's price. What happens? =

Renewals stop, with a note on the order, because the customer's wallet authorized the old amount and
the plugin never charges an old authorization for new terms. The customer's account page explains
the new amount and offers "Re-authorize": one signature in their wallet, and the outstanding renewal
is collected straight away. The old authorization stays on record so its payments remain refundable.

= What if the customer cancels? =

WooCommerce stops collecting immediately - that part is entirely in the store's hands. The standing
permission in the customer's wallet is theirs to remove, and their account page offers it.

= Do free trials work? =

Not in this version. A subscription's first charge and its renewals are one signed amount with one
start date, so a trial would need protocol support that does not exist yet. Sign-up fees, a second
subscription, or anything else in the cart alongside the subscription - all of which make the first
payment differ from the renewals - are unsupported for the same reason. P2Flux is simply not offered
for such a cart, rather than selling a subscription it cannot renew; the customer pays with another
method, or removes the extra item.

= Why does the wallet approve unlimited USDC at signup? =

Because the subscription has no end and the approval can only ever be used for the terms the
customer signed: it is granted to the P2Flux recurring contract, which moves nothing a signed
authorization does not permit. If you would rather bound it, the "USDC approval for subscriptions"
setting asks the wallet for 12, 24 or 36 billing periods' worth instead; when that runs out the
customer's account page offers "Restore USDC approval" and the renewal is collected right after.

= Can I price subscriptions in euros? =

Not in this version. A recurring authorization fixes one USDC amount for its whole life, so a
subscription priced in another currency would drift away from its own price as the rate moved -
and neither you nor the customer would have agreed to what it became. One-time payments convert
normally.

= Do I need WooCommerce Subscriptions? =

Not for simple fixed subscriptions. P2Flux Native Subscriptions handle a fixed price, one product,
one interval, with renewals, dunning, cancellation and refunds. WooCommerce Subscriptions is
still the right choice for free trials, sign-up fees, variable subscriptions, switching and
proration, which native mode intentionally does not do.

Feature comparison - P2Flux Native / WooCommerce Subscriptions: simple fixed subscription yes/yes;
USDC recurring yes/via P2Flux; free trial no/WCS may support; sign-up fee no/WCS may support;
variable subscriptions no/WCS may support; switching and proration no/WCS may support; multiple
advanced lifecycle features no/yes.

= How does a native subscription start? =

The customer authorizes it in their wallet at checkout and the first payment is collected right
away. The first payment must complete shortly after authorization; if the setup expires before it
does, the subscription is marked expired, it never activates, and nothing is charged automatically
later. The customer simply starts a new order. An expired signup keeps its unused wallet
authorization on record so the customer can revoke it from My Account.

= What happens when a native renewal cannot be collected? =

The renewal order is marked failed, the subscription goes on hold, and the customer is emailed what
to do (add USDC, restore the approval, or authorize again). Retries stay inside the renewal's own
billing period. A period that passes unpaid is never collected later, there is no catch-up billing,
and the subscription is not cancelled automatically however many renewals are missed: it stays on
hold until a later payment succeeds or somebody cancels it. If the store was offline for a while,
at most one payment is attempted when it comes back - the current one.

= Where are subscription authorizations stored? =

Encrypted, in your own database, and never in a log, a page or a URL. For stronger protection add a
key to `wp-config.php`:

`define( 'P2FLUX_WC_ENCRYPTION_KEY', 'your-base64-key' );`

Without it the plugin generates a key and stores it in the options table, which protects an exported
orders table or a stolen backup but not a full database compromise. To rotate: set the new key,
keep the old one in `P2FLUX_WC_ENCRYPTION_KEY_PREVIOUS`, and every stored authorization keeps
working while new ones use the new key.

== Screenshots ==

1. The payment method at checkout: pay with USDC from your own wallet, no account needed.
2. Placing the order opens the P2Flux window; the pay screen behind it shows progress.
3. The hosted checkout: the amount, the terms, the network, and the wallets found in the browser.
4. My Account → USDC subscriptions: every subscription with its status and next payment.
5. One subscription: payments, wallet authorization, and the customer's own controls.
6. WooCommerce → P2Flux Subscriptions: a merchant's view of one subscription, with history and actions.
7. The P2Flux box on an order: settlement transaction, explorer link, and the refund control.
8. Gateway settings: environment, payout wallet, USDC approval mode, exchange rate.
9. A simple product turned into a P2Flux Native Subscription with one checkbox and an interval.

== Changelog ==

= 1.6.1 =
* Fix for stores that keep orders in WordPress posts storage (HPOS off): the "needs your review" and "duplicate payment - refund due" notices could list orders that need nothing. Check an order's P2Flux notes before refunding. After an update, the plugin no longer re-checks every unpaid P2Flux order. Stores using WooCommerce's order tables (HPOS, the default) were not affected.

= 1.6.0 =
* One Subscribe button for both coins. A store that takes USDC on Base and USDT on Tron no longer asks the customer to pick a network for a subscription either: the wallet the customer connects in the P2Flux checkout decides (an EVM wallet such as MetaMask subscribes in USDC on Base, TronLink in USDT on Tron, both: USDC on Base by default with TronLink in the wallet list), at the same price. Renewals stay on that network. Nothing to change in your settings.
* Stores that take one network see no change.
* The P2Flux payment page names no coin before the customer's wallet decides (the amount is shown in USD).
* A store taking both coins shows "Pay with crypto" as the default title, and its default description names no coin. Your own title and description are kept; a Base-only store keeps "Pay with USDC".
* Subscriptions in a store that takes both coins need a public https store address, at least 1 USDT per billing period and a period of a day or more. If the P2Flux service has this feature switched off, the subscription is set up in USDC on Base as before, and the log says so.

= 1.5.1 =
* A store that takes both networks no longer asks the customer to pick a coin for a one-time purchase: the wallet the customer connects in the P2Flux checkout decides (USDC on Base or USDT on Tron, the same price). Subscriptions still ask for the network, because a subscription runs on one network.

= 1.5.0 =
* USDT on Tron. New settings: Networks (USDC on Base only - the default -, USDT on Tron only, or both) and a payout wallet on Tron. Same P2Flux fees on both networks. A store upgraded from 1.4.0 stays on Base only until you choose otherwise.
* One-time payments, subscriptions (WooCommerce Subscriptions and native), refunds and payment recovery on Tron. Tron transactions link to tronscan.org. Customers paying on Tron use a Tron wallet such as TronLink and need some TRX for the network fee.
* Tron subscriptions need a public https store address. The customer pays the first period when signing; each renewal pays the Tron network fee from the amount, up to the maximum the customer signed.
* A store that takes both networks shows a network picker. An order is paid once: a second payment on the other network is flagged for a refund and is never counted as a sale.
* Refunds of Tron subscription payments are made from your Tron wallet by hand; the order box says so.

= 1.4.0 =
* Lower fees on new subscriptions: 1.5% plus 0.05 USDC per payment (was 2% plus 0.10 USDC), through the P2Flux v2 contracts. Subscriptions started before 1.4.0 keep the terms the customer signed (2% plus 0.10 USDC per renewal) and keep renewing exactly as before, until the customer signs again. Subscriptions under 1 USDC per billing period stay on the earlier terms.
* No-ETH checkout costs you 0.05 USDC per payment made that way (was 0.10 USDC). The fee on one-time payments stays 1%. Private payments with Hinkal stay on the earlier contracts for now, at the same 1%.
* Each order records which P2Flux contracts it was paid on, and the P2Flux box on the order shows its fees.
* Subscriptions signed on a phone are now activated: P2Flux tells the store about the signature through a webhook, so the first payment is collected even when the customer finished in a phone wallet's browser. Needs a public https store address. Re-authorizations from My Account use the same webhook.
* A subscription checkout is offered again only while it can still be signed (about 15 minutes), not for a day. A signature is still accepted until the setup expires, so a late signature is not lost.
* The webhook collects the first payment of a subscription signed on a phone.
* Background jobs that ask for their own follow-up (a payment still confirming, the next renewal) get one at once instead of at the next daily check.
* The payment page no longer says "failed" while the first payment is still confirming, or while the same signature is being stored by another request; it keeps checking.
* A renewal that runs late after downtime is attempted once, not twice.
* A subscription whose renewal could not be confirmed no longer stops renewing. Orders that need your review are listed in a notice on WooCommerce screens.
* The daily check rebuilds lost retry and renewal jobs, and after an update the plugin checks once for orders and subscriptions that lost theirs.
* A renewal refused because its amount no longer covers the P2Flux fees no longer asks the customer to re-authorize the same amount; raise the price first.
* A refund confirmed twice at the same moment is recorded once.
* The webhook receiver asks P2Flux for its signing keys at most about once an hour instead of on every request.
* A new filter, `p2flux_wc_subscription_webhook_url`, for stores behind a proxy.
* FAQ: moving from DePay or Coinbase Commerce.
* Bundled P2Flux PHP SDK updated to v0.16.0.

= 1.3.1 =
* The payment page checks for the payment less often (at most once every 3 seconds per order), so busy shops make fewer calls to P2Flux. Normal payments are not slower.
* After about 10 minutes the page stops checking on its own, says the payment is still being confirmed and offers the "Check my payment" button.
* A second payment on an order that is already paid is still flagged for a refund.
* Pressing "Check my payment" twice quickly now says it was checked a moment ago.
* Uninstalling also removes the short-lived payment-check data.

= 1.3.0 =
* Each payment, each subscription signup and each renewal carries its order number to P2Flux (`merchant_ref`), so payments can be matched to orders in your books and statements. The order note of a verified payment names it. An order number with characters P2Flux does not accept (such as spaces) is left out.
* Works with the current P2Flux API too: if P2Flux does not accept the order number yet, the payment is created without it.

= 1.2.0 =
* Private payments with Hinkal (optional, off by default): customers with a Hinkal private balance can pay a one-time order without their own wallet appearing on chain. You receive the same amount for the same 1% fee; the customer pays Hinkal's small fee on top. Live network only.
* An order paid privately gets a note explaining that P2Flux cannot refund it automatically and how to refund it from your own wallet.

= 1.1.2 =
* One order is recorded once: when the payment page, the status check and the recovery job confirm the same order at the same moment, only one of them completes it (no duplicate emails or stock changes).
* A refund of an order paid through a privacy service (such as Hinkal) now explains that P2Flux cannot send it back to the payer, and how to refund it manually, instead of "please try again".

= 1.1.1 =
* Sanctions screening (P2Flux checks wallets against the U.S. OFAC list): if the store's receiving wallet is refused, the customer sees "This payment cannot be processed. No transaction was submitted." instead of "P2Flux could not be reached", and the log says to check the wallet in the settings.
* A renewal refused because the customer's wallet is sanctioned now says so in the order note (it said "expired"); a renewal refused because the store's wallet is listed tells the merchant to check the wallet and is never retried.

= 1.1.0 =
* No-ETH checkout: customers can pay a one-time order's network fee in USDC and need no ETH. On by default for new installs, off for upgrades; costs the merchant an extra fixed 0.10 USDC per payment made that way.
* Customers can switch to paying the network fee in ETH from the pay screen, and back.
* A second payment for an order that was already paid is caught, recorded, and flagged for a refund instead of going unnoticed.
* Verification asks about the payment instruction the customer actually paid, when the order has more than one.
* A customer returning to the pay screen is checked for an earlier payment before being offered to pay.
* An admin warning when background jobs (payment recovery, renewals) are more than two hours overdue, or Action Scheduler is missing.
* Bundled P2Flux PHP SDK updated to v0.7.3.

= 1.0.0 =
* One-time USDC payments on Base, classic and block checkout; the wallet window opens from the "Place order" click.
* P2Flux Native Subscriptions: simple fixed-price recurring products without WooCommerce Subscriptions.
* Subscriptions through WooCommerce Subscriptions: authorization, first charge, renewals, dunning, re-authorization after a price change.
* A "USDC approval for subscriptions" setting: unlimited, or a number of billing periods.
* Payment recovery when a checkout window dies before the store hears about the payment.
* Full refunds from the merchant's own wallet, recorded in WooCommerce only after confirmation.
* Privacy export and erasure for subscription records.
* Test mode on Base Sepolia.

== Upgrade notice ==

= 1.4.0 =
New subscriptions and No-ETH payments cost less (P2Flux v2 contracts). Existing subscriptions keep their signed terms and renew as before. Fixes activation of subscriptions signed on a phone.

= 1.1.0 =
Adds No-ETH checkout, off on upgraded stores until you enable it (it costs 0.10 USDC per payment made that way). Catches duplicate payments and warns when background jobs stop running.

= 1.0.0 =
First release.
