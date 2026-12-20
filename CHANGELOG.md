# Changelog

## 1.6.1 - 2026-12-20

### Fixed

- **Legacy (posts) order store.** WooCommerce's posts order store drops `meta_query` (a `doing_it_wrong` notice since
  WooCommerce 9.2), so on stores with HPOS off five order queries lost their filter (since 1.4.0/1.5.0): the admin
  "needs your review" and "duplicate payment - refund due" notices could list any orders; after an update every unpaid
  P2Flux order got a reconcile job (renewal orders could get a false "no settlement" note); the daily sweep's Tron-signup
  pass read the oldest orders instead of the flagged ones. The queries now use `meta_key`/`meta_value`/`meta_compare`,
  which both stores support. HPOS stores were not affected.

## 1.6.0 - 2026-12-20

### Changed

- **One Subscribe for both coins (P2F-DUAL-SUB-001).** A store that takes both networks no longer shows a network
  picker for a subscription either (classic and block checkout). The signup is ONE setup that takes USDC on Base and
  USDT on Tron at the same price; the wallet the customer connects in the P2Flux checkout decides, and renewals stay on
  that network. The network is taken from the `subscription.created` event, never from the order. A Tron signup's
  first period is paid when signing and is never charged again; the order is paid only once the chain shows it.
- The payment page names no coin for a dual setup or a Base payment that also takes USDT, before the wallet decides
  (amount in USD, neutral texts; P2F-DUAL-SUB-001 review 2 L2).
- A store taking both coins: the default method title is "Pay with crypto" and the default description names no coin
  (a title or description the merchant wrote is kept; a Base-only store keeps "Pay with USDC"). A subscription that
  cannot be set up for both wallets says so without naming a coin.
- A dual setup needs a public https store address, at least 1 USDT per period and a period of a day or more on
  mainnet. Otherwise the subscription is refused with a sentence - never a silent USDC-only setup.
- A dual signup is never replaced by a fresh setup while it may still be paid: the pay page re-offers the same
  setup, and after it expires a new one is made only when P2Flux says its Tron side was not paid. Single-network
  stores behave exactly as before. Vendored sdk-php 0.18.0 (release candidate: `feat/dual-sub` 40317bf, re-vendored from the v0.18.0 tag before the release build).
- A P2Flux API with dual subscriptions switched off (`DUAL_SUBSCRIPTIONS_OFF`, or an older API that refuses the
  field without a reason) gets the same subscription as a plain USDC on Base setup, and the log says so. Any other
  refusal stays an error.

## 1.5.1 - 2026-12-18

### Changed

- A store that takes both networks no longer shows a coin choice for a one-time purchase: the order is one Base
  order that also takes USDT (from 1 USDC), and the wallet in the P2Flux checkout decides. A posted or stored pick
  is ignored for one-time orders. The network picker stays for a subscription (it runs on one network).

## 1.5.0 - 2026-12-18

### Added

- **USDT on Tron.** New settings: *Networks* (USDC on Base only - the default -, USDT on Tron only, or both)
  and *Payout wallet on Tron* (checked as a Tron address with its checksum before it is saved). Each network is
  offered only with a valid wallet; a Tron-only store needs no Base wallet. Same P2Flux fees on both networks.
- A store that takes both shows a network picker in the classic and the block checkout. Without a pick (an
  order paid later from its pay link) a one-time order is one Base order that also takes USDT, and the hosted
  checkout offers both. One order, paid once: a payment on the other network is flagged for a refund.
- One-time payments, subscriptions (WooCommerce Subscriptions and native), refunds and recovery on Tron. The
  network and the Tron transaction id are stored on the order (`_p2flux_network`, `_p2flux_tx_id`) and named
  in its notes; Tron transactions link to tronscan.org (nile.tronscan.org in test mode).
- Tron subscriptions need the store to be reachable over https (P2Flux hands the subscription over by
  webhook). The customer pays the first period when signing; renewals pay the Tron network fee from the
  amount, up to the maximum the customer signed: the pay page shows that maximum and P2Flux's estimate.
  Renewals held back by a high network fee or a paused relayer wait (hourly, at most a day, no customer
  email). The subscription webhook also takes Tron's `subscription.charged`.
- Filter `p2flux_wc_tron_api_url` for a store that points `p2flux_wc_api_url` at its own host.

### Changed

- The HTTP transport is `wp_remote_request` with the method and headers the SDK passes (Tron reads with GET).
  A Base request is the same JSON POST as before.
- A store upgraded from 1.4.0 behaves exactly as before: settings without the new keys are Base only, and
  records without a network are Base.

### Not yet

- Refunding Tron subscription payments through P2Flux (the Tron API has none; Base has): the order box says so;
  refund from the Tron wallet by hand. Base subscription setups used once (item H on Base): waiting for core.
- Review 1 fixes: Tron refunds are prepared with the store wallet's TronLink signature (the API needs a
  merchant token for push payments; none is stored), and a hand-sent refund can be pasted by transaction id.
  Tron signups P2Flux never reported are kept and handed to a person ("Check again"), late activations settle
  period 0 on the signup order, reconciliation never pays a period proven only by a later one, network-fee
  waits stop at the period's end, a customer's failed Tron charges email them, late/short/unmatched USDT and
  dual orders paid on Tron first are noted and kept from auto-cancel. Tron-only stores can sell native
  subscriptions; Base-only checkout description and 1.4.0 strings unchanged; the Tron API filter is https on
  an allow-list.
- Review 2 fixes: a Tron renewal never collects a later period than the one it first tried (a person is told)
  and its last fee-wait retry runs two minutes before the period ends; a pasted refund id records nothing until
  P2Flux confirms it, and a refusal says "not this order's refund"; the admin stops polling after two minutes;
  a USDT payment short inside its window asks the buyer for the rest; the refund is reserved before the token
  is asked for; a replaced setup is reported only for this store's address and terms; charged events of
  unknown subscriptions stop being retried; unreported Tron signups are cancelled a week after expiry, and the
  hourly sweep never lets them crowd out recoverable orders.
- **Backend items A-H (P2F-TRON-COMPLETE-001).**
  - Duplicate payments of a dual order (B, E): P2Flux counts the first final payment on either network and lists
    the others in `duplicates`. Each is stored apart from the order (`_p2flux_duplicates`, keyed by its
    `refund_reference`), the order says "Duplicate payment received - refund due" (`_p2flux_duplicate_due`, and an
    admin notice on stores that take USDT), and its status, totals and WooCommerce refunds never change. A dual
    order created on a store P2Flux can reach opts in to `payment.duplicate` (`notify_url` + `notify_duplicates`);
    the event is checked with the API (recover must list that transaction) before anything is recorded. A second
    payment the browser reports is recorded the same way.
  - Refunds (A, F): a Base order paid in USDT is refunded through the Base API by its refund reference (the Tron
    wallet signs in TronLink, as for Tron orders). Each duplicate has its own "Refund duplicate" (by its reference,
    its own amount), recorded on the duplicate only, never as a WooCommerce refund. `REFUND_IN_PROGRESS` shows the
    open refund (amount, whether a page is sending it, until when, a transfer already seen) and is never retried.
  - Tron subscriptions (D, H): a second subscription of one setup (`duplicate_of`) is never stored or charged; it
    is recorded on the signup order with both transactions and what the merchant received. Tron has no API refund
    for subscription payments (Base does: parity gap): the merchant refunds from the Tron wallet and records the
    refund's transaction ("Record refund", noted as unverified). A charge refused as `DUPLICATE_SETUP_USE` stops
    with its own note. An unreported signup is asked about by its setup token (`by-setup`) before it is cancelled:
    a PAID one is never cancelled and "Request the details again" (TronLink signs) has P2Flux send its
    `subscription.created` again. No new Tron setup replaces an earlier one that is already paid.
  - The Tron payment window (G): a window P2Flux extended moves the order's wait; "not started" invents none.
  - Base item H (API from Dec 2026: a Base setup belongs to the first wallet that signs it; another wallet gets
    SETUP_ALREADY_USED on the hosted page, which sends the customer back to the store): after a wallet window
    closed without a result, the pay page asks the store for a fresh setup before opening the next one
    (`wc-ajax=p2flux_setup`). Never for a paid order; an order authorized meanwhile collects its first payment
    instead; a Tron setup keeps its own rules. A late hand-off of the replaced setup is not stored (one subscription
    per order, and Base subscriptions are charged only by the store). The checkout itself still re-offers the open
    setup (a double submit is one setup). The setup request is unchanged. At most one new setup per order every
    10 seconds (within it the open one is answered again), made under the subscription lock (two calls, one
    setup). No new setup for anything the charger would refuse: paid, paid by hand, refunded, cancelled, another
    method, a cancelled or expired subscription. The late webhook of a replaced setup is logged (never the
    capability), and the pay page tells the customer that an earlier approval is never charged and can be revoked
    in that wallet. My Account re-authorization does the same after a closed wallet window (`fresh`).
  - Review 45 fixes: duplicate records are changed under the order's duplicates lock on a fresh read (a webhook's
    new duplicate is never overwritten); a duplicate whose refund transfer did not match can be checked against
    the right transaction ("Check this transaction"); a P2Flux API from before refund references answers "refund it
    by hand" instead of "try again".
  - Base-only stores: no new request field, meta, note, query or page output, except the fresh setup above (a
    second Base setup request, the same as the first, when a customer reopens a closed wallet window).
- Vendored sdk-php v0.17.0 (commit 17281be; the v0.17.0 tag must point at that commit).

## 1.4.0 - 2026-12-01

### Changed

- **Contracts v2.** New one-time payments (native and No-ETH) and new subscription setups, re-authorizations
  included, ask P2Flux for `contract_version: 2`: subscriptions 1.5% + 0.05 USDC per payment (was 2% + 0.10),
  No-ETH one-time payments a fixed 0.05 USDC (was 0.10), one-time fee 1% as before. The version P2Flux answered
  with is stored on the intent, the pending setup, the authorization record and each order
  (`_p2flux_contract_version`); records from before 1.4.0 have none and are v1.
- Existing subscriptions are untouched: a renewal sends only the signed capability, which binds its contract, so
  a v1 subscription keeps renewing on v1 until the customer signs again. Cancellation, allowance restore and
  refunds go through the capability or the intent as before.
- Kept on v1: subscription setups under 1 USDC a period (RecurringV2 refuses them) and private (Hinkal) intents
  (P2Flux refuses `private_payment` on v2). A deployment answering `CONTRACTS_V2_UNAVAILABLE` gets the same
  request once more without the field.
- The order box shows the fees by contract version; the No-ETH setting says 0.05 USDC; a renewal refused with
  `AMOUNT_BELOW_FEES` gets its own note (no retry, as for every INVALID_REQUEST).
- Vendored sdk-php v0.16.0 (from the tag).
- readme: FAQ for stores moving from DePay or Coinbase Commerce.

### Fixed

- **Subscriptions signed on a phone were never activated.** The pay page learned of a signed subscription only
  from the wallet window it had opened; a customer who finished in a phone wallet's browser (or on a desktop that
  handed over to the phone) left the page waiting, the store never got the subscription reference and never
  collected. The store now gives every subscription setup a webhook (`?wc-api=p2flux_subscription`): P2Flux's server
  reports the signature from any device, it goes through the same checks and lock as the page's own hand-off, and
  the first payment is collected once. The pay page notices by itself and closes the waiting wallet window.
  Needs a public https store address and the P2Flux API from 2026-11-21; otherwise nothing changes.
- **A subscription checkout was reused for up to a day**, although P2Flux lets a setup be signed for about 15
  minutes: a customer returning later met a checkout that could only refuse. A new setup is now made once the old
  one can no longer be signed.
- Re-authorization at new terms from My Account also reaches the store through the webhook, when there is an
  outstanding renewal order to hang it on (not end-to-end tested on Sepolia yet).
- The webhook receiver catches the vendored SDK's exception class (a bad signature answered 503, now 400); new
  filter `p2flux_wc_subscription_webhook_url` for a store behind a proxy or a test relay.
- The webhook collects the first payment. It stored the authorization and then looked for it on the copy of the
  subscription it had loaded before storing, found none, and never charged (found in the Sepolia release test).
- A background job that asks for its own follow-up gets one. Action Scheduler counts the job that is running as
  scheduled, so a reconciliation still confirming got no next attempt, and a native renewal collected inside its
  own job left the subscription without a next renewal job until the daily sweep.
- A signature is accepted until the setup itself expires (a day), as in 1.3.x. Earlier 1.4.0 builds stopped
  accepting it two minutes before the end of the signing window, so a late signature or a retried webhook was
  dropped, and a re-authorization was silently discarded while the customer was told it worked. The shorter time
  now only decides whether a setup is offered again (`reuse_until`); a setup stored by 1.3.1 is still accepted but
  never offered again.
- The pay page no longer says "failed" while the first charge is confirming, and says "paid" once it settled.
- A signature that arrives while another request is storing it (a double click, or the webhook at the same
  moment) is no longer reported as failed: the pay page and My Account try again in 5 seconds, the webhook answers
  503 so P2Flux sends it again.
- A late native renewal is attempted once. The job that caught up after downtime charged the current cycle and
  also queued a second job that charged it again seconds later (two dunning attempts used for one renewal).
- A webhook that finds the first charge busy schedules a retry in 60 seconds, so the first payment is not lost if
  the other request dies.
- A native subscription whose renewal could not be reconciled no longer stops for good. The order stays open for
  reconciliation and review, and the schedule moves on to the next renewal. Orders that need a human are listed in
  an admin notice on WooCommerce screens. After an update the plugin checks once for open (unpaid, not cancelled or
  refunded) reconciling orders of any age without a job, and for native subscriptions without one.
- The daily sweep rebuilds lost jobs: retries of WooCommerce Subscriptions renewals still in balance retries or a
  transient retry, and the next renewal job of active and on-hold native subscriptions.
- A renewal refused because the amount no longer covers P2Flux's fees (`AMOUNT_BELOW_FEES`) no longer offers the
  customer a re-authorization at the same amount, which would be refused the same way. The store must change the
  price first; the order note says so.
- A verified refund is booked under a lock, so two verifications at once (two admins, a double click) record one
  WooCommerce refund.
- The webhook receiver keeps P2Flux's signing keys for an hour instead of fetching them on every request, and an
  event for another setup (wrong salt) is answered without asking the API.

## 1.3.1 — 2026-11-09

- The checkout's payment check asks the P2Flux API at most once per order every 3 seconds (the page asks
  every 5, so a normal payment never notices); an already paid order answers at once without asking.
- The page stops checking automatically after about 10 minutes, says the payment is still being confirmed,
  and offers the "check my payment" button.
- A second payment on an already paid order still goes to the API and is flagged for a refund.
- "Check my payment" pressed twice within 10 seconds answers "checked a moment ago" instead of "no payment
  has arrived yet".
- Uninstall also removes the short-lived per-order check transients.

## 1.3.0 — 2026-11-04

- `merchant_ref` = the order number (`get_order_number()`, trimmed; left out unless it matches
  `^[A-Za-z0-9._:/#-]{1,64}$`) on every one-time `createPayment()`, on the subscription signup (`createSubscription()`) and on every renewal
  `charge($capability, $merchantRef)` (the renewal order's own number). The "verified" / "collected"
  order notes append "Merchant reference: X." when the API's answer carries one.
- Compatibility: an API without merchant_ref refuses the field as `400 INVALID_REQUEST` (it names no
  field, and capabilities have no flag), so the transport resends a request that carried
  `merchant_ref` once without it on exactly that answer. A 400 creates nothing; nothing else is
  retried.
- Vendored SDK: sdk-php 0.15.0 (adds `Keccak.php`). This plugin has no webhook receiver (it verifies
  in the browser flow and the recovery jobs), so signed webhooks do not apply to it.

## 1.2.0 — 2026-10-27

- New setting `private_payment` ("Private payments", default off). When on and the environment is
  live, a native intent is created with `private_payment: 'hinkal'`, so the hosted checkout also
  offers "Pay privately with Hinkal". Sponsored (no-ETH) intents, subscriptions and the test network
  never carry it (P2Flux refuses it there).
- A verified settlement whose `accounting.refundable` is `false` (paid through a privacy service)
  stores `_p2flux_refundable = no` and adds an order note on how to refund manually.

## 1.1.2 — 2026-10-22

- `settle()` takes an order-keyed `P2Flux_WC_Lock` lease and re-reads the order inside it: two
  confirmations of one order at the same moment (verify, status check, mode switch, recovery job)
  complete it once.
- `REFUND_PAYER_UNSUPPORTED` (payment made through a privacy service such as Hinkal's Emporium)
  gets its own message: refund manually to an address the customer gives, not "try again".

## 1.1.0 — 2026-09-18

- No-ETH checkout: a one-time payment can be minted with its network fee paid in USDC
  (`gas_payment_mode: payment_token`), so the customer needs no ETH. The merchant receives the
  price less 1% less a fixed 0.10 USDC. Setting `sponsored`: on for fresh installs, written `no`
  for installs upgraded from 1.0.0. Offered only when `/v1/capabilities` says sponsored one-time
  USDC payments are supported (5 s timeout, cached 1 h, 5 min on failure) and the amount covers
  the fees; a refused sponsored create falls back to native once.
- The pay screen offers "I have ETH on Base — pay the network fee in ETH", and the way back after
  a switch (`wc_ajax_p2flux_mode`). A switch first asks whether the current intent was paid, and
  reuses an unexpired intent of the requested mode.
- A second settlement on an already-paid order is recorded (`_p2flux_unexpected_payment`,
  `duplicate`) with a note to refund it; `payment_complete()` is never called twice. Sibling
  intents are checked once after they can no longer be started.
- Verification uses the intent the browser opened, only if it is in the order's own ledger.
- Minting is serialised per order under the intent lock.
- Settlement stores `_p2flux_gas_mode` and a note with what the merchant received.
- Returning to the pay screen checks for an earlier payment before offering to pay.
- Admin warning when Action Scheduler is missing or a `p2flux` job is more than two hours overdue.
- Uninstall also removes the capabilities and mode-switch transients, by exact name.
- Vendored `p2flux/sdk-php` v0.7.3, read from the tag itself.

## 1.0.0 — 2026-09-05

First release.

- One-time USDC payments on Base, in the classic and the block checkout.
- Subscriptions via WooCommerce Subscriptions: authorization, first charge, renewals, bounded
  dunning, cancellation and customer-side revocation.
- Recovery for payments whose checkout window died before the store heard about them, and for
  renewal charges whose response was lost.
- Full refunds from the merchant's own wallet, recorded in WooCommerce only after P2Flux confirms
  the transfer on chain.
- Test mode on Base Sepolia; orders keep the environment they were created in.
