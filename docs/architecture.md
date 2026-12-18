# Architecture and invariants

What this plugin promises, where each promise is enforced, and which code you must not "simplify".
Every item here exists because the alternative is a customer paid twice, an order paid by nobody, or
a payment nobody can refund.

## The trust boundary

**A browser message is a claim. The server's verification is the verdict.**

The hosted checkout posts `p2flux.payment.completed { tx_hash }` and
`p2flux.subscription.created { subscription }` to the pay screen. Neither pays anything:

- `P2Flux_WC_Ajax::verify()` hands the hash to `P2Flux_WC_Payments::verify()`, which asks the P2Flux
  API to verify it against the chain for the exact intent this order minted. Only `valid: true` pays.
- `P2Flux_WC_Ajax::activate()` hands the capability to `P2Flux_WC_Activation::store()`, which reads
  the subscription's own terms from the chain via `status()` and compares salt, amount, recipient and
  period to the setup this order created before storing anything.

There is no code path from a `postMessage` to `payment_complete()` that does not pass through the API.

## Recurring ownership: one period funds one order

The contract allows one charge per billing period. It knows nothing about WooCommerce, which can end
up with two renewal orders for one period (an operator's retry, a plugin conflict). The protocol
would answer `ALREADY_CHARGED` to the second, and it would look paid.

`P2Flux_WC_Periods` is a dedicated table, `{prefix}p2flux_wc_periods`, with
`UNIQUE KEY (auth_id, period_index)`. The charger claims the period under the subscription lock
**before** sending the charge, so a lost response cannot leave it unclaimed. A second order finds the
row owned by someone else and is refused before any request is made (`PERIOD_CONFLICT`).

Rows are never deleted. A period settled years ago must still refuse a second claim and still name
the order a refund belongs to. `uninstall.php` keeps the table unless `P2FLUX_WC_REMOVE_DATA` is set.

A row is not payment proof. It records who may be paid by a settlement, never that one happened.

## The block checkout asks the cart

`P2Flux_WC_Gateway::subscription_cart_supported()` reads the cart's items rather than
`WC()->cart->recurring_carts`, because the latter is only filled once totals are calculated and the
block checkout builds its payment-method list before that. The same answer is published on the Store
API cart response as `extensions.p2flux.recurring` (registered in the plugin bootstrap, after the
classes exist), and `assets/blocks.js` reads it in `canMakePayment`. A flag baked into the script's
registration data cannot know what the shopper added afterwards; the cart can.

## `ALREADY_CHARGED` and `CONFIRMING` never pay an order

`P2Flux_WC_Renewal::decide()` pays an order only for `CHARGED` with a transaction hash.

- `ALREADY_CHARGED` proves the period was collected and names no transaction. An order paid without
  one cannot be attributed, audited or refunded (refunds start from the settlement). The order goes to
  **reconciling**: `P2Flux_WC_Jobs::reconcile()` calls `recoverCharge(auth, period_index, hint)`,
  validates the returned settlement against the order (`subscription_id`, `period_index`,
  `recipient`, `amount_units`) and only then calls `payment_complete()`. A settlement that does not
  match is flagged (`_p2flux_recover_mismatch`) and never applied.
- `CONFIRMING` is on chain but not settled. The order stays pending, nothing is emailed, and only
  reconciliation jobs run — never a second `/v1/charges` for that period.

### The response names the period, not the clock

The charger claims the period it derives from the clock, then sends the charge. The API's answer
carries `period_index`, and that one is authoritative: it differs from the claim whenever an earlier
charge is still settling (the API answers about *that* period) or the transaction crossed a period
boundary in the mempool. `P2Flux_WC_Charger::reconcile()` moves the claim to the reported period
before deciding anything; if that period belongs to another order the response is refused
(`PERIOD_CONFLICT`, `_p2flux_period_conflict`) and nothing is recorded as payment. The clock-derived
row stays claimed by the same order so a later charge can still use it.

Found on staging: the first renewal after signup came back `CONFIRMING` about period 7 while the
charger had claimed period 9, and recovery for period 9 correctly found nothing. The order stayed
unpaid, which is the right outcome from a wrong attribution, but it would have stayed that way.

### A pending subscription may take its first charge

WooCommerce Subscriptions leaves a new subscription in `pending` until its parent order is paid, and
paying that order is precisely the first charge. `P2Flux_WC_Collection::may_charge()` therefore
allows `pending` alongside `active` and the renewal-time `on-hold`; `pending-cancel`, `expired` and
`switched` remain refused.

Both are pinned by `tests/integration.php`.

## The charge path

`P2Flux_WC_Charger::collect()` is the only caller of `charge()`. Every entry point — a scheduled
renewal, a dunning retry, "Try the payment again", an allowance just restored, the first charge at
signup — goes through it:

```
acquire the subscription lock (or return 'busy' and let the caller reschedule; never wait)
re-read the subscription and the order from storage
re-check: paid? manually paid? collection state permits? status permits? authorization decryptable?
re-check the terms: Woo's amount and period against what the customer signed
claim the period (table above)
record the attempt time (the recovery hint)
send exactly one charge
re-read the subscription and the order AGAIN
verify the lock lease is still ours
apply the financial result; apply the lifecycle result only if the current state allows it
release
```

The lock (`P2Flux_WC_Lock`) is a compare-and-set on an options-table row with a 120-second lease.
WooCommerce and Action Scheduler expose no named cross-process lock, and MySQL `GET_LOCK` is
unavailable on several hosted stacks. The lock protects WooCommerce's own consistency; the chain's
one-charge-per-period rule remains the last line of defence, so a lock failure costs a duplicate
*request*, never a duplicate *payment*.

## The wallet window opens from the click

Browsers open a window only from a real click, and the hosted checkout's address (the setup or
intent token) exists only after WooCommerce has created the order. So `assets/checkout-handoff.js`
opens a blank, named window from the "Place order" click itself - block or classic checkout - and
writes a "Preparing your payment…" splash into it. The splash polls its opener; once WooCommerce has
redirected that tab to the order's pay screen, `assets/checkout.js` exposes
`window.p2fluxHandoffAdopt`, hands the window the hosted address, and treats it as the popup it
would otherwise have opened from its own button. A checkout that stops (validation, decline) closes
the window; a window nobody answers closes itself after two minutes; a browser that refuses any of
this gets the pay screen's button exactly as before. Nothing about payment changes: the window still
only reports a claim, and the server still verifies it.

## Waiting for the previous period

When the API answers a charge with the previous period's transaction - still reconciling here, or
settled here by exact recovery while the API waits for its own finality - the charger keeps this
order's claim, notes it once, and asks again a minute later. Bounded by `SETTLING_RETRIES` (20): past
that the order stays unpaid with a note and no further job, and the next scheduled collection or a
person decides. The counter lives in the collection state and is cleared by the first real answer.

Collection counters are written under the subscription lock by every charge path; the reconcile job
bumps its own counter outside it, and a lost increment there costs one extra reconcile attempt, never
a charge.

## The cancellation race

WCS can persist a status change without our lock. The guarantee is therefore:

- Cancellation or suspension committed **before** the worker's locked re-read → zero `/v1/charges`.
- The worker passed validation and the request is in flight when cancellation commits → that one
  already-authorized period **may settle**. The settlement is recorded on the order (it is real
  money), the cancellation is never overwritten, and no later period is ever collected.
- A worker whose lease expired mid-request records a proven settlement only if the order is still
  unpaid and the period row is still its own, and writes **no lifecycle state at all**.

`P2Flux_WC_Charger::reconcile()` implements this; the "stale worker" and "cancelled during flight"
cases are in `tests/integration.php`.

## Dunning is not suspension

WCS sets a subscription on-hold for two opposite reasons: itself, moments before asking the gateway
to collect a renewal ("collect now"), and a human suspending it ("never collect"). Status alone
cannot tell them apart.

`P2Flux_WC_Collection` stores the plugin's own reason: `normal`, `dunning` (we put it on hold, with
bounded retries for one named renewal), `suspended`, `reauth_required`, `cancelled`.
`P2Flux_WC_Lifecycle::on_hold()` distinguishes the transitions: inside a scheduled renewal request,
or flagged as our own, it is ignored; otherwise it is a suspension, and every queued job for the
subscription is dropped. `may_charge()` refuses `suspended` and `cancelled` unconditionally, and lets
a dunning retry collect only the renewal it was set for.

## Authorization history

`_p2flux_authorizations` on the WC subscription holds every authorization the subscription ever had:
id (the on-chain subscription id), the encrypted capability, environment, recipient, units, period,
start, salt, status (`active | superseded | revoked | expired`). `_p2flux_active_auth_id` points at
the one renewals charge. Every paid order records `_p2flux_auth_id` and `_p2flux_period_index`.

A refund resolves the capability from the **order's** authorization id, never from the active
pointer — a customer may have re-authorized since, and the settlement being refunded was collected
by the old one. `tests/unit.php` proves an old order still resolves its own capability after a
replacement becomes active.

A replacement authorization for an existing subscription inherits that subscription's stored
recipient and environment. Global settings apply only to new payments and newly created
subscriptions.

## Environment and recipient are historical

`_p2flux_env` and `_p2flux_recipient` are written on every order and subscription when it is created
and never rewritten. `P2Flux_WC_Client::for_object()` builds the client from the stored environment.
A merchant who switches the gateway from test to live still has test orders, and those must keep
talking to the API that issued their tokens; a merchant who changes the payout wallet does not
change what a customer already authorized.

## Secrets

- The capability is encrypted with libsodium `secretbox` (`P2Flux_WC_Crypto`). Key order:
  `P2FLUX_WC_ENCRYPTION_KEY`, then `P2FLUX_WC_ENCRYPTION_KEY_PREVIOUS`, then the option
  `p2flux_wc_key` (generated once, never autoloaded). Ciphertext is stamped with a key id so
  rotation is legible; `wp p2flux rekey` re-encrypts everything with the current key. A value no key
  opens fails closed: the renewal is refused, the subscription is marked `reauth_required`, a note
  and a log line say why. Nothing is ever charged with a broken reference.
- `P2Flux_WC_Logger::redact()` removes every P2Flux token prefix from anything logged.
- The capability appears in plaintext exactly once on the wire: the `p2flux_activate` request that
  carries it from the pay screen to the server, over a same-origin POST with a nonce and the order
  key. No response ever echoes it. No order note, no page, no URL ever carries it.

## Sponsored one-time payments

How the network fee is paid is sealed into the intent at `POST /v1/payments`; the hosted checkout
never re-routes a one-time payment. So the plugin chooses when it mints
(`P2Flux_WC_Payments::ensure_intent()`):

- **Sticky mode.** An order with an active intent keeps that intent's mode (a ledger record without
  `mode` is a 1.0.0 intent and native). The default - sponsored when the `sponsored` setting is
  `yes`, capabilities say so and the amount covers the fees - applies only to an order with no
  active intent. A sponsored order drops to native once sponsorship is no longer allowed.
- **Capabilities fail closed** (`P2Flux_WC_Sponsorship`): `supported`, a USDC token with
  `payment_token` in `gas_payment_modes`, `operations.one_time_payment === true` and a numeric
  `fixed_network_fee_units`; anything else is native. 5 s timeout, cached 1 h, 5 min on failure.
- **Local floor**: `units > intdiv(units, 100) + fixed` - 101011 is the smallest sponsorable amount
  at a 0.10 USDC fixed fee.
- **Fallback**: a sponsored create refused with `PAYMENT_TOKEN_GAS_*`, or `AMOUNT_OUT_OF_BOUNDS`,
  marks capabilities unavailable for 5 minutes and is retried once as native. `NETWORK_ERROR` and
  `RATE_LIMITED` are never retried: a second slow call would outlast the request.
- A native create sends the 1.0.0 payload plus `contract_version: 2`; `gas_payment_mode` only when
  sponsored. A private (Hinkal) intent sends no `contract_version` (v1): P2Flux refuses
  `private_payment` on v2.
- **Contracts v2** (1.4.0): new intents and new subscription setups (from 1 USDC a period; RecurringV2
  refuses less) ask for `contract_version: 2`; the answer's `contract_version` is stored on the intent,
  the pending setup and the authorization record (none = v1, everything before 1.4.0), and on each
  order as `_p2flux_contract_version`. Renewals, cancellation, allowance restore and refunds go
  through the capability or the intent, which the API already binds to its contract - a v1
  subscription keeps renewing on v1 until the customer signs again (a re-authorization is a new v2
  setup). A deployment that answers `CONTRACTS_V2_UNAVAILABLE` gets the same request once more
  without the field (`P2Flux_WC_Client::contract_v2_fallback`). The sponsored floor still uses the
  capabilities fixed fee (v1's 0.10), which is stricter than v2's 0.05.
- **Switching** (`switch_mode()`, `wc_ajax_p2flux_mode`, 10 s per-order cooldown) runs
  `recoverPayment` on the active intent first and mints nothing if a payment is found. The mint
  cooldown is per mode, and an unexpired `replaced` intent of the requested mode is revived rather
  than minting again, so toggling costs at most one intent of each kind.
- The verdict's `amount` is the price in both modes, so the settlement comparison and the refund
  amount (`_p2flux_paid_units`) are unchanged. The buyer's network fee is never refunded.
- Recurring payments never consult sponsorship.

## Several intents, one order

An order may hold more than one payable intent (a mode switch, an old tab), and the contract does
not enforce expiry, so any of them can settle:

- Verification uses the intent the browser posts only if `P2Flux_WC_Intents::find()` finds it in the
  order's own ledger; otherwise the active intent. It only selects which of the order's own
  intents is verified - the API verdict and the amount check still decide.
- A settlement on an already-paid order with a new hash is a **duplicate**: intent status
  `duplicate`, `_p2flux_unexpected_payment` with `duplicate: true`, an order note to refund it,
  never a second `payment_complete()`. After a settlement, one sibling check is scheduled at
  `max(sibling expires) + 900`.
- Minting runs under `P2Flux_WC_Lock::with( 'intent-' . $id )` and re-reads the ledger inside it.

## Scheduler health

`P2Flux_WC_Jobs::health()` answers `missing` (no Action Scheduler) or `late` (a pending `p2flux`
job more than two hours overdue). It never reads `DISABLE_WP_CRON`, so a store running a server
cron cannot false-alarm. Shown in `P2Flux_WC_Admin::notices()` on store screens to
`manage_woocommerce`; never on the frontend, never blocking checkout.

## Action Scheduler jobs

All in group `p2flux`, all per order, all bounded, all re-reading state before acting.

| Hook | Purpose |
|---|---|
| `p2flux_wc_recharge` | Try a renewal charge again (transient failure, dunning, `NOT_DUE`). Ladder and ceilings in `P2Flux_WC_Renewal`. |
| `p2flux_wc_reconcile` | Recover the exact settlement behind `ALREADY_CHARGED` / `CONFIRMING` and pay the order. Bounded; flags the order for a human when exhausted. |
| `p2flux_wc_recover_order` | Ask whether a one-time payment landed after the checkout window died. Five fixed offsets from intent creation, then stops. |
| `p2flux_wc_sweep` | Daily reconciliation only: schedules the two jobs above for pending orders whose queue was lost (a restored backup). Not the primary mechanism. |

`P2Flux_WC_Jobs::unschedule_subscription()` drops everything for a subscription on cancellation,
suspension and manual payment.

## Manual payment of a renewal

A renewal that could not be collected can be paid from the order-pay screen as a one-off. When that
settles, `P2Flux_WC_Payments::stop_recurring_collection()` marks the period `manually_satisfied`,
drops every queued job and sets `_p2flux_manual_paid`, and the charger refuses the order from then
on. The period stays uncollected on chain, which costs nothing — there is no catch-up billing, and
the next renewal falls in a later period.

## Money

Integers only, everywhere (`P2Flux_WC_Money`). Micro-USDC has six decimals; conversion is
`round_half_up(amount_scaled * 1e6 / rate_scaled)` on scaled integers. The intermediate reaches 1e18,
which fits 64-bit PHP and not 32-bit — `supported_platform()` makes the gateway unavailable rather
than overflow.

A month maps to 28 days and a year to 365, shorter than the calendar interval WCS uses. The contract's
periods are fixed-length; an authorization whose period is never longer than the interval guarantees
each renewal lands in a fresh period (at worst skipping one, which is free). The reverse would make
renewals arrive early and answer `NOT_DUE` forever.

## The development-only short-period fixture

`dev/mu-plugins/p2flux-test-fixture.php` defines `P2FLUX_WC_DEV_SHORT_PERIODS` and filters
`p2flux_wc_period_seconds` to 60 seconds, so two real renewals can be watched in two minutes on Base
Sepolia. `P2Flux_WC_Gateway::billing_period()` honours the filter only in the **test** environment;
the API refuses periods under an hour anywhere but Base Sepolia. The fixture is excluded from any
package by `.distignore`, and `dev/release-check.sh` fails the build if shipped code references it.
It must never be documented as a merchant feature.

## Recurring test target (interim)

Development recurring E2E is currently validated against Automattic's public
**woocommerce-subscriptions-core v8.2.0** (commit `442d585955ab048673c765a8afca680b1ea38e07`), booted on a
controlled staging site by `dev/tests/mu-plugins/p2flux-wcs-core-harness.php`. The harness replicates three
things the commercial plugin provides and the core library does not: the bridge that fires
`woocommerce_scheduled_subscription_payment_{gateway}` after `prepare_renewal`, automatic (non-manual) renewal
for gateways other than WooCommerce Payments, and re-adding such gateways to a subscription checkout. None of
that touches the plugin.

**Compatibility with the current commercial WooCommerce Subscriptions release must still be validated
before public release.** Passing against the 8.2.0 core is not that validation.

## Native subscriptions

The plugin's own recurring engine, for stores without WooCommerce Subscriptions. The shared classes
never learned a second API: a `P2Flux_WC_Native_Subscription` is a row in `{prefix}p2flux_wc_subscriptions`
that exposes the same surface a `WC_Subscription` does (status, meta, billing period, customer, related
orders), and `P2Flux_WC_Subscriptions` is the one place a subscription is found - from an order or from a
reference (`wcs:12`, `native:7`) - so ids from two engines never collide. Locks are keyed per engine.

**Storage.** Columns for what is listed and scheduled; a JSON `meta` column for what the shared classes
read and write (authorization history as ciphertext, collection state). Writes are whole-row and
compare-and-set on `meta_version`, portable to the MySQL 5.5 / MariaDB 10.1 WordPress declares; every
financial writer also holds the per-subscription lock.

**Calendar.** `P2Flux_WC_Calendar` computes every due instant from the anchor and the cycle number, in
UTC: Jan 31 stays the 31st and clamps only in shorter months; Feb 29 yearly maps to Feb 28 off leap
years. The anchor is `auth.start + paid_period × period`, fixed when the first payment settles.

**The on-chain period is a duplicate gate, not the schedule.** A renewal order carries its due instant;
the period that instant falls in is the only one it may use. The charger asks the engine before
claiming a period: earlier → wait (`CYCLE_NOT_OPEN`, retried at the boundary plus a grace); later →
`CYCLE_PERIOD_PASSED`, and the renewal is a miss. A later period never pays an older invoice.

**Activation window.** A signup may use exactly one period - the one open when the authorization was
verified - and at most 24 hours (`activation_deadline = min(start + 24 h, end of that period)`; the
dev fixture shortens it with the period, in test mode only). Retries inside the window are clamped to
it. Past it, without a charge sent: parent order cancelled, subscription **expired** (never active),
jobs dropped, setup session discarded - and the encrypted authorization kept, so the customer can
revoke it from My Account. A charge sent inside the window keeps reconciling after it; exact settlement
still activates. FORGOTTEN_SIGNUP_CAN_AUTO_CHARGE_LATER: NO.

**Misses.** `after_missed` marks the renewal order failed (still payable by hand through the one-time
path, which marks the period MANUAL), counts the miss for diagnostics, clears dunning, and leaves the
subscription **on hold**. Nothing cancels automatically. When the clock reaches a later cycle, at most
one currently eligible cycle is attempted; every older one is recorded as skipped in one note. Long
downtime creates no historical orders. Only a person cancels.
A renewal order still reconciling when its period passes is not marked missed (reconciliation pays it
if the money moved, or flags it `_p2flux_needs_attention`, listed in an admin notice); the schedule
resumes past it.

**Known limit: server clock jumps.** Periods, windows and reuse deadlines are read from the server's
`time()` as it is. A clock that jumps by more than the grace can misplace a renewal (a jump back delays
it, a jump forward can skip a cycle as missed); not handled in 1.4.0.

**Emails.** Two `WC_Email` classes: action required (balance, allowance, re-authorization, missed - once
per order per reason, never while confirming or reconciling) and cancellation (never for an expired
signup). WooCommerce's generic failed-order email is suppressed for native orders.

**One gateway.** A native product is paid through P2Flux only, enforced in every layer: the available
gateways filter, classic checkout validation, the Store API `p2flux_native` payment requirement and
checkout validation, order-pay, and `woocommerce_valid_order_statuses_for_payment_complete` returning
nothing for a native order with another method. Ordinary carts, one-time P2Flux orders and
WCS-managed products are untouched.

## USDT on Tron

The same plugin takes USDT on Tron next to USDC on Base. `P2Flux_WC_Networks` holds the rules:

- **The network is decided once and stored.** A one-time intent, a pending setup and an authorization record
  carry `network: 'tron'`; an order paid on Tron carries `_p2flux_network` and `_p2flux_tx_id`. Absent means
  Base - every record written before 1.5.0 - so an upgraded Base-only store reads exactly what it did and sends
  exactly the same requests (tests/tron.php proves it against 1.4.0-shaped options and meta).
- **Base58 is case-sensitive.** Tron addresses are compared and stored as typed; only 0x addresses are
  lowercased (`normalize()`, `same_address()`).
- **One order, paid once.** A store that takes both shows no coin choice: a one-time order is a Base
  intent with `tron_recipient`, and the API decides which payment counts. A subscription signup is one dual Base
  setup with `tron_recipient` (P2F-DUAL-SUB-001): the first network that takes a signature holds it, and the
  `subscription.created` event says which (a Tron capability's salt is derived from the Base salt). Any other payment comes back
  `PAYMENT_ALREADY_PROCESSED` / `PAID_ON_OTHER_NETWORK` and is flagged on the order for a refund, never applied.
- **The Tron checkout window is silent.** It posts nothing to the pay page, so the page polls the store's
  `check` endpoint for Tron and dual orders, and Tron subscriptions reach the store only through the
  `subscription.created` webhook (no webhook, no Tron subscription).
- **Period 0 is paid at signing.** A Tron subscription exists only after the customer paid its first period,
  so the charger settles period 0 from `status()` (`last_charged_period`) instead of charging it; the period
  claim still lets it pay one order only. `subscription.charged` names its transaction later. The order that
  activated the authorization (`activated_order`) always takes period 0, whatever the clock says, so a late
  activation never charges it again. A setup signed in time but reported after it expired is still stored
  (the salt binds it); a signed setup this order had replaced is noted and handed to a person, never dropped -
  but only when its capability pays this store's Tron address the same amount every same period. A
  `subscription.charged` for a subscription the store does not hold is answered 503 (sent again) only for
  period 0 within a day of a pending setup's expiry; otherwise 200 and logged.
- **Signups P2Flux does not report.** The signup order's `_p2flux_expires_at` is the setup's expiry; it is not
  auto-cancelled until a day after; then it is noted (`_p2flux_setup_unconfirmed`), listed in the admin
  notice, and the P2Flux box offers "Check again". A week after the expiry (`ABANDON_AFTER`) it is cancelled
  with a note, by WooCommerce or by the hourly sweep, unless P2Flux reported money for it (an orphan setup, an
  unsettled payment). The sweep gives these orders their own pass (oldest first), so they never take the 50
  places of orders that can still be recovered. Only a core read can find a signed setup whose webhook never
  came (see the open points in the review notes).
- **Tron renewals.** Charged on the Tron API (no merchant_ref). There is no `recoverCharge`: reconciliation
  reads `status()`, and a charge that never landed is released for a new attempt after three looks - safe
  because the contract collects a period once. The chain keeps only the last period collected, so a period is
  settled only when it IS that one; a later one collected hands the order to a person. Network-fee and relayer
  answers (`NETWORK_FEE_HIGH`, `NETWORK_FEE_ABOVE_SIGNED_MAX`, `TOKEN_FEE_ENABLED`, `RELAYER_NOT_READY`) are a
  wait with their own counter (`fee_wait`): at most a day from the first wait, the last retry at least 120 s
  before the end of the period being collected, never a re-authorization or a customer email. `RATE_LIMITED` with
  `CHARGE_FAILED_ON_CHAIN` / `CHARGE_FAILED_TWICE` is the customer's wallet: dunning, the customer is told; any
  other `RATE_LIMITED` is transient. These rules apply only to results whose `network` is `tron`; Base
  decisions are unchanged. A Tron renewal order is bound to the period it first tried (`_p2flux_charge_attempts`):
  a retry that runs after that period ended sends nothing (`PERIOD_PASSED`), a person is told, and the next
  renewal order collects the new period.
- **Refunds.** A Tron one-time payment is a push payment (`p2t2`), which the Tron API refunds only for its
  seller (a merchant token for the receiving wallet). The store keeps no token: the admin's browser has
  TronLink sign the API's merchant-token message (`signMessageV2`, moves nothing), the store exchanges that
  signature for a token for the one prepare call and forgets it, and the hosted refund page sends the USDT
  from the merchant's wallet. The refund is reserved before the token is asked for. A refund sent by hand can be pasted by
  its transaction id (also after a mismatch); a pasted id is only a question - nothing is written until P2Flux
  says REFUNDED, and a definite refusal (`REFUND_TRANSACTION_MISMATCH`, `REFUND_RECORDED_ELSEWHERE`,
  `TRANSACTION_REVERTED`, `REFUND_AMOUNT_INVALID`) is "not this order's refund". Either way WooCommerce records
  it only after `/v1/refunds/verify` says REFUNDED (`CONFIRMING` / `REFUND_CONFIRMING` waits; the admin page
  asks every 5 s for two minutes, then offers Re-check / Verify). A dual
  order paid on Tron is refunded through the Base API by its `refund_reference` (`tron:<id>`, stored from the
  answer as `_p2flux_refund_reference`, else built from the Tron id), with the Tron wallet's token (the wallet is
  the Base intent's `tron_recipient`). Tron subscription payments cannot be refunded by the API (a parity gap
  with Base): the box says so, nothing is reserved or recorded. P2Flux keeps one open refund per payment:
  `REFUND_IN_PROGRESS` is shown with its terms (amount, reserved, expiry, a transfer already seen) and the
  store's own reservation is released - never prepared around.
- **USDT the store cannot settle by itself.** A payment short while its window is still open is not a case
  yet: the pay page asks for the rest (amount from the push status, to the order's address) and keeps checking.
  Push payments that came late, short after the window, or unmatched (`late`,
  `underpaid`, `possible`) and a dual order whose first payment was on Tron while the Base API names only the
  second are noted once, handed to a person, and kept from auto-cancel; the pay page says a person confirms it
  (`review`). A Tron or dual order waits a day after its window (the API's late window) before WooCommerce may
  cancel it.
- **Tron API filter.** `p2flux_wc_tron_api_url` is used only for https (http only for localhost) on
  api.p2flux.com, api-test.p2flux.com or the store's own Base API host: Tron calls carry capabilities.
- **No restore, no hosted revoke on Tron.** My Account offers "Stop this subscription" (the store stops
  collecting) and says the wallet's USDT approval stays until the customer removes it.

## Duplicate payments (backend items B, E, H)

P2Flux counts one payment per order: the first final one, on either network of a dual order. Every other one is
listed in verify/recover answers as `duplicates`, each with its `refund_reference` (`base:0x<hash>` or
`tron:<id>`; none for a coin change). `P2Flux_WC_Payments::observe()` hands every answer to
`P2Flux_WC_Duplicates::record()` wherever answers are read (verify, the pay page's check, recovery, the mode
switch); an answer without the list (any Base-only order) writes nothing.

- **Never a sale.** A duplicate is stored in `_p2flux_duplicates` (JSON, keyed by its reference; `sub:<id>` for a
  duplicate subscription, `manual:<network>:<tx>` without a reference), once, under the lock `dup-<order>`. The
  order's status, totals, `payment_complete()` and WooCommerce refunds are never touched. `_p2flux_duplicate_due`
  is 1 while one is not refunded; the box and an admin notice (only on stores that take USDT) say "Duplicate
  payment received - refund due". The order's own payment is never its own duplicate (reference or transaction).
- **Opt-in webhook.** A dual order on a store P2Flux can reach is created with `notify_url` (the store's webhook
  address for that order) and `notify_duplicates: true`; the ledger records `notify_duplicates` when the API
  echoes it. `P2Flux_WC_Webhook::route()` sends a payment event to `payment_event()` only for such an intent:
  `payment.duplicate` goes through the SDK's `handleNotification()` (recover must list that transaction;
  `duplicates_incomplete` = 503, sent again), `payment.paid` only wakes the order's recovery. An API refusing the
  opt-in still gets the payment, without it.
- **Refund per duplicate.** "Refund duplicate" reserves that duplicate, prepares by `['intent', 'refund_reference']`
  for its own received amount (a `tron:` one with the Tron wallet's TronLink signature), opens the hosted page,
  and `/v1/refunds/verify` by the same reference records it on the duplicate only. Same rules as the order's
  refund: a transfer that exists is only re-checked; anything but REFUNDED is a MISMATCH for a person.
- **Duplicate Tron subscription (H).** `subscription.created` / `subscription.charged` with `duplicate_of`
  (P2Flux's signed word) never reach `apply()`: recorded with the duplicate's transaction, what the merchant
  received (`net`), the payer and the original's transaction; never stored, never charged (P2Flux refuses it
  too: `PERMISSION_REVOKED` / `DUPLICATE_SETUP_USE`, a note of its own). Tron has no API refund for subscription
  payments, so the merchant sends it back by hand and records its transaction ("Record refund", noted as not
  checked by P2Flux) - no refund architecture was added for it.
- **Setup outcome (D).** `P2Flux_WC_Jobs::setup_outcome()` asks `subscriptionBySetup()` with the pending setup
  token (no merchant token). Used before an unreported signup is cancelled (a PAID one is never cancelled; a read
  that fails transiently cancels nothing that round), by "Check again", and before a new Tron setup replaces an
  earlier one (`may_replace_tron_setup()`: never while the earlier one is paid - it would charge twice; a
  wallet switch before paying is allowed). A paid-but-unreported signup is flagged (`_p2flux_setup_paid`) and
  "Request the details again" has the store's Tron wallet sign for `redeliverSubscriptionCreated()`: the same
  `subscription.created` arrives and activates through the usual door.
- **Payment window (G).** A Tron answer with `window` open/closed and a later `expires_at` moves the order's
  `_p2flux_expires_at` (a part payment extends it); `not_started` invents none, and it never shortens.
- **Base item H.** Core takes a Base setup for the first wallet that signs it (same wallet again: its own
  subscription back; another: SETUP_ALREADY_USED, reason SETUP_USED_BY_OTHER_WALLET, on the hosted page). The pay
  page re-offers its order's setup for ~15 minutes, so after a wallet window closed without a result the next
  click opens the window at once, asks `wc-ajax=p2flux_setup` (`P2Flux_WC_Gateway::fresh_setup()`, decided by
  `P2Flux_WC_Jobs::base_retry()`): paid order - refused; authorized meanwhile - collect; a Tron setup - kept (its
  reservation and by-setup rules); else a new Base setup replaces the pending one. The first wallet's capability
  arriving later no longer matches the pending setup's salt (SETUP_MISMATCH): never stored, never charged - Base
  subscriptions are charged only by this store. `process_payment` keeps re-offering the open setup.
  Spacing: one new setup per order every 10 s (`p2flux_wc_setup_<order>` transient; within it the open setup is
  answered again), made under the subscription lock (`Lock::with( lock_key )`, shared with `Activation::store`),
  so two calls make one setup and a hand-off stored meanwhile is seen (collect). `base_retry()` refuses whatever
  the charger refuses (`Charger::settled()`, `needs_payment()`, the p2flux method, `Collection::may_charge()`).
  My Account re-authorization: after a closed wallet window `account.js` posts `fresh=1` and a Base re-auth gets a
  new setup (once per 10 s per subscription).
  Residual risk (review 45 L3): the replaced setup's capability still exists (the buyer's browser, P2Flux's event
  store, P2Flux itself while that setup's signing window is open) and `/v1/charges` takes it as a bearer token.
  The store never charges it and logs its late webhook ("setup replaced", never the capability). The wallet keeps
  its USDC approval to the recurring contract: the pay page and the FAQ tell the customer it can be revoked.
- **Not here.** Payment links are not used by this plugin, so item C needs nothing here.
