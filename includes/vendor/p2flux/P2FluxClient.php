<?php

declare(strict_types=1);

namespace P2FluxWC\Vendor\P2Flux;

/**
 * P2Flux PHP SDK - a thin client over the HTTP API, no dependencies beyond curl.
 *
 * P2Flux executes payments. Your application owns the subscription lifecycle: when a renewal is
 * due, who the customer is, what happens after a failure. There is deliberately no scheduler and
 * no state here - call charge() from your existing renewal job (WP-Cron, Laravel scheduler, a
 * worker, whatever you already run).
 *
 *   $p2flux = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example']);
 *   $result = $p2flux->charge($subscriptionRef);
 *   if ($result->ok) { // CHARGED or ALREADY_CHARGED
 *       $subscription->markRenewalPaid();
 *   }
 *
 * Pass a `transport` callable to route requests through the host application's HTTP client instead
 * of curl (see __construct) - hosts with their own stack, and tests, both need that.
 */
final class P2FluxClient
{
    /** Status => what the merchant system should do about it. */
    public const ACTIONS = [
        'CHARGED' => 'SUCCESS',
        'ALREADY_CHARGED' => 'SUCCESS',
        // The money moved and the chain has not settled. Not a failure and not a success: leave the
        // period open, change nothing, ask again shortly - and never send a second charge.
        'CONFIRMING' => 'WAIT',
        'PAYMENT_CONFIRMING' => 'WAIT',
        /* Refunds. REFUND_CONFIRMING is the same shape as PAYMENT_CONFIRMING and matters for the
         * same reason: the transfer is on chain but not settled, so keep the refund pending against
         * the SAME hash. Sending another because this one has not confirmed would refund twice. */
        'REFUND_CONFIRMING' => 'WAIT',
        /* Permanent: a token that is malformed or past its fifteen minutes never becomes valid.
         * These were absent, so the ?? fallback in throwIfError() reported them as RETRY_LATER and
         * a merchant would retry a dead token forever. */
        'INVALID_REFUND_TOKEN' => 'INVALID_REQUEST',
        'REFUND_TOKEN_EXPIRED' => 'INVALID_REQUEST',
        'REFUND_AMOUNT_INVALID' => 'INVALID_REQUEST',
        'REFUND_WRONG_MERCHANT' => 'INVALID_REQUEST',
        /* The receipt does not contain the refund it was supposed to. Never mark an order refunded
         * on this - investigate the transaction. */
        'REFUND_TRANSACTION_MISMATCH' => 'INVALID_REQUEST',
        'REFUND_ORIGINAL_PAYMENT_INVALID' => 'INVALID_REQUEST',
        /* Recovery. PAYMENT_NOT_FOUND is an as-of-this-block answer and never a permanent one, so
         * it is a retry rather than a verdict; the other two are operational. */
        'PAYMENT_NOT_FOUND' => 'RETRY_LATER',
        'PAYMENT_RECOVERY_INCONSISTENT' => 'RETRY_LATER',
        'RECOVERY_UNAVAILABLE' => 'RETRY_LATER',
        'NOT_DUE' => 'RETRY_LATER',
        'INSUFFICIENT_BALANCE' => 'CUSTOMER_ACTION_REQUIRED',
        'INSUFFICIENT_ALLOWANCE' => 'CUSTOMER_ACTION_REQUIRED',
        'PERMISSION_REVOKED' => 'STOP_SUBSCRIPTION',
        'SUBSCRIPTION_EXPIRED' => 'STOP_SUBSCRIPTION',
        'INVALID_SUBSCRIPTION' => 'INVALID_REQUEST',
        'INVALID_REQUEST' => 'INVALID_REQUEST',
        // Permanent: the amount or period is outside what the terms can express. Fix the request,
        // do not retry it - the fallback used to call these retryable, which reads as an outage.
        'AMOUNT_OUT_OF_BOUNDS' => 'INVALID_REQUEST',
        'PERIOD_OUT_OF_BOUNDS' => 'INVALID_REQUEST',
        'RPC_ERROR' => 'RETRY_LATER',
        'RELAYER_ERROR' => 'RETRY_LATER',
        'TRANSACTION_REVERTED' => 'RETRY_LATER',
        'INTERNAL_ERROR' => 'RETRY_LATER',
        'NETWORK_ERROR' => 'RETRY_LATER',
        // Infrastructure protection, not a payment outcome: the request was turned away before any
        // money could move, so the subscription is untouched and the call is safe to repeat.
        'RATE_LIMITED' => 'RETRY_LATER',
        'CONCURRENCY_LIMIT' => 'RETRY_LATER',
        // Gas could not be priced, or moved above what this subscription authorized. Nothing was
        // spent and the subscription is unchanged; the charge waits for better conditions.
        'GAS_TOO_HIGH' => 'RETRY_LATER',
        'GAS_QUOTE_UNAVAILABLE' => 'RETRY_LATER',
        'GAS_FEE_TOO_HIGH' => 'RETRY_LATER',
        /* Operator-side limits, not payment outcomes: refused before anything reached the chain, so
         * nothing was spent and the subscription is untouched. Nothing a customer can act on. */
        'RELAYER_TX_COST_TOO_HIGH' => 'RETRY_LATER',
        'RELAYER_BUDGET_EXCEEDED' => 'RETRY_LATER',
        'RELAYER_NOT_READY' => 'RETRY_LATER',
        // The service is at its own capacity: come back shortly, not "you asked too often".
        'RPC_BUSY' => 'RETRY_LATER',
        /* The API ships no `action` for these, so this local fallback is what a merchant sees. A
         * dead or mismatched token never becomes valid by retrying - integration errors, all. */
        'INVALID_INTENT' => 'INVALID_REQUEST',
        'INTENT_EXPIRED' => 'INVALID_REQUEST',
        'INVALID_REFERENCE' => 'INVALID_REQUEST',
        'INVALID_SETUP_TOKEN' => 'INVALID_REQUEST',
        'SETUP_TOKEN_EXPIRED' => 'INVALID_REQUEST',
        'INVALID_CANCEL_TOKEN' => 'INVALID_REQUEST',
        'CANCEL_TOKEN_EXPIRED' => 'INVALID_REQUEST',
        'TERMS_MISMATCH' => 'INVALID_REQUEST',
        'PERMISSION_NOT_FOUND' => 'INVALID_REQUEST',
        'INVALID_SIGNATURE' => 'INVALID_REQUEST',
        'UNSUPPORTED_SIGNATURE_FORMAT' => 'INVALID_REQUEST',
        'WRONG_SPENDER' => 'INVALID_REQUEST',
        'WRONG_TOKEN' => 'INVALID_REQUEST',
        'INVALID_EXTRA_DATA' => 'INVALID_REQUEST',
        // A settled intent cannot settle twice; retrying will not change the answer.
        'PAYMENT_ALREADY_PROCESSED' => 'INVALID_REQUEST',
        /* Contracts v2: these exact terms were settled through ANOTHER P2Flux contract (v1 or v2). Not
         * paid: a duplicate or unrelated settlement for the merchant to sort out. */
        'SETTLED_ELSEWHERE' => 'INVALID_REQUEST',
        /* RecurringV2: at the current registry rates the amount no longer covers the fees. The
         * subscription is still valid - raise the price or have the payer sign again. */
        'AMOUNT_BELOW_FEES' => 'INVALID_REQUEST',
        // The transaction may still be propagating or mining - the same question can answer anew.
        'TRANSACTION_NOT_FOUND' => 'RETRY_LATER',
        /* The customer's contract wallet costs more to validate than the API will spend. Only the
         * customer can fix that, by authorizing from an ordinary wallet. */
        'SIGNATURE_VALIDATION_TOO_EXPENSIVE' => 'CUSTOMER_ACTION_REQUIRED',
        /* Paying the network fee in the payment token. Unsupported is a fact about the deployment,
         * not a moment in time: fall back to native gas rather than retrying. An expired quote needs
         * a fresh price and a fresh signature, which only the customer can give. A sponsored
         * transaction that failed moved no money - the fee and the operation settle together - so it
         * is safe to try again with a new quote. */
        'PAYMENT_TOKEN_GAS_UNSUPPORTED' => 'INVALID_REQUEST',
        'PAYMENT_TOKEN_GAS_UNAVAILABLE' => 'RETRY_LATER',
        'PAYMENT_TOKEN_GAS_QUOTE_EXPIRED' => 'CUSTOMER_ACTION_REQUIRED',
        'PAYMENT_TOKEN_GAS_LIMIT_EXCEEDED' => 'RETRY_LATER',
        'INVALID_GAS_QUOTE' => 'INVALID_REQUEST',
        'INSUFFICIENT_PAYMENT_TOKEN_FOR_GAS' => 'CUSTOMER_ACTION_REQUIRED',
        'SPONSORED_TRANSACTION_FAILED' => 'RETRY_LATER',
        'SPONSORED_PERMIT_FAILED' => 'RETRY_LATER',
        // In flight: look the settlement up, never send another one.
        'SPONSORSHIP_CONFIRMING' => 'WAIT',
        /* Payment links: a link this deployment did not sign, one past its date, a kind not offered
         * (or its contract replaced, or the subscription store full), a wallet already subscribed. */
        'INVALID_LINK' => 'INVALID_REQUEST',
        'LINK_EXPIRED' => 'INVALID_REQUEST',
        'LINK_UNAVAILABLE' => 'INVALID_REQUEST',
        'ALREADY_SUBSCRIBED' => 'INVALID_REQUEST',
        /* Sanctions screening (no KYC): the paying wallet is on the U.S. OFAC list or restricted by the
         * token issuer - stop charging it; the merchant's receiving wallet is on the OFAC list - nothing
         * can be created for or sent to it. Nothing was submitted in either case. */
        'PAYER_SANCTIONED' => 'STOP_SUBSCRIPTION',
        'RECIPIENT_SANCTIONED' => 'INVALID_REQUEST',
        // Signed webhooks (verifyWebhook): not signed by P2Flux, or signed too long ago.
        'WEBHOOK_SIGNATURE_INVALID' => 'INVALID_REQUEST',
        'WEBHOOK_TOO_OLD' => 'INVALID_REQUEST',
        /* USDT on Tron renewals, as the Tron API maps them: an energy price spike or a Tether transfer fee
         * waits (nothing was sent, ask again later in the same period); only a new signature fixes the rest. */
        'NETWORK_FEE_HIGH' => 'RETRY_LATER',
        'TOKEN_FEE_ENABLED' => 'RETRY_LATER',
        'NETWORK_FEE_ABOVE_SIGNED_MAX' => 'CUSTOMER_ACTION_REQUIRED',
        'PAYER_PERMISSIONS_CHANGED' => 'CUSTOMER_ACTION_REQUIRED',
        'PAYER_PERMISSIONS_UNSUPPORTED' => 'CUSTOMER_ACTION_REQUIRED',
        // Tron refunds: the payer is a contract, or the refund transfer is already recorded for another payment.
        'REFUND_PAYER_UNSUPPORTED' => 'INVALID_REQUEST',
        'REFUND_RECORDED_ELSEWHERE' => 'INVALID_REQUEST',
        // A Tron token or address with an apiUrl that has no known Tron API: set `tronApiUrl`. No retry changes it.
        'TRON_NOT_CONFIGURED' => 'INVALID_REQUEST',
        // A custom transport that would drop what a Tron call needs (the headers, the GET method): fix the transport.
        'TRANSPORT_TOO_OLD' => 'INVALID_REQUEST',
        // As the APIs map them: wait for the payment's open refund (refundInProgress() reads its terms); a direct setup
        // makes one subscription only (Base `reason` SETUP_USED_BY_OTHER_WALLET: make a new setup; Tron, also after it
        // ended: none, SETUP_RESERVED, FIRST_PAYMENT_SEEN, RESERVATION_LAPSED).
        'REFUND_IN_PROGRESS' => 'WAIT',
        'SETUP_ALREADY_USED' => 'INVALID_REQUEST',
        // verifyPayment: a coin change delivery whose P2Flux fee is not paid (`reason` COIN_CHANGE_FEE_NOT_PAID, `status`
        // possible). The money moved: never ask the buyer to pay again; the seller decides.
        'PAYMENT_FEE_PENDING' => 'WAIT',
    ];

    /** A Tron address as the Tron API takes it: base58, starting with T. */
    private const TRON_ADDRESS = '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D';
    /** Tron mainnet and Nile. A payment link carries its chain id; every other one is Base. */
    private const TRON_CHAINS = [728126428, 3448148188];
    /** The P2Flux APIs whose Tron API is at `<apiUrl>/tron`. */
    private const TRON_DEFAULT = ['https://api.p2flux.com', 'https://api-test.p2flux.com'];

    /** The Tron API (no trailing slash), or '' when this apiUrl has none: Tron calls then fail TRON_NOT_CONFIGURED. */
    private string $tronApiUrl;
    /** The Tron recurring contract (base58), from Tron capabilities: asked once per client, a failure not kept. */
    private ?string $tronContract = null;
    /** How many arguments the custom transport takes (variadic: any), read once by reflection. */
    private ?int $transportArity = null;

    private string $apiUrl;
    private int $timeout;
    /** The configured checkout address, as given; validated only by checkoutLink(). */
    private ?string $checkoutUrl;

    /** P2Flux's hosted checkout, per API host. */
    private const HOSTED_CHECKOUT = [
        'api.p2flux.com' => 'https://pay.p2flux.com',
        'api-test.p2flux.com' => 'https://pay-test.p2flux.com',
    ];

    /** `link` opens a payment link for a buyer; `links` is the merchant's private overview of one. */
    private const CHECKOUT_PAGES = ['pay', 'subscribe', 'cancel', 'refund', 'approve', 'link', 'links'];
    /** @var null|callable(string, array<string, mixed>, int): array{0: int, 1: array<string, mixed>} */
    private $transport;

    /* The curl transport, built once and only when something actually needs it. A host that passes
     * its own transport never loads the class at all, which is the point: a WordPress plugin
     * vendoring this SDK must be able to ship it without shipping a curl call. */
    private static ?CurlTransport $defaultTransport = null;

    /**
     * The webhook signing keys from capabilities, per API URL and per PROCESS (not per client): a
     * long-running worker fetches them once. Under PHP-FPM statics reset with every request, so each
     * verify there costs one capabilities call - pass `keys` to verifyWebhook() to avoid it.
     *
     * @var array<string, array{keys: array<string, string>, at: int}>
     */
    private static array $signingKeys = [];

    /** @var array<string, string> p2flux-merchant-token / p2flux-partner-key, when given. */
    private array $limitHeaders = [];

    /**
     * @param array{apiUrl: string, timeout?: int, transport?: callable, checkoutUrl?: string} $options
     *        timeout defaults to 60 s: a charge waits for on-chain confirmation, which on a busy
     *        public RPC can take tens of seconds. Abandoning it early is safe but noisy - the
     *        payment may still land, and the next call returns ALREADY_CHARGED.
     *
     *        transport replaces curl with your own HTTP client - a host framework's (WordPress's
     *        wp_remote_post, Guzzle, Symfony HttpClient) or a stub in tests. It receives the
     *        absolute URL, the payload array and the timeout, and must return
     *        [int $httpStatus, array $decodedBody]. Throw P2FluxException('NETWORK_ERROR', ...)
     *        when the request never reached the API; charge() turns that into a retryable result.
     *
     *        checkoutUrl is where buyers open the checkout, for checkoutLink(). Defaults to P2Flux's
     *        hosted checkout for the API you use (api.p2flux.com -> https://pay.p2flux.com,
     *        api-test.p2flux.com -> https://pay-test.p2flux.com). Set it when you host the checkout
     *        yourself, e.g. https://pay.yourcompany.com or https://yourcompany.com/pay.
     *
     *        merchantToken (from createMerchantToken()) is sent as the p2flux-merchant-token header:
     *        requests paying that token's wallet are rate limited per wallet (higher) instead of per IP.
     *        partnerKey (confirmed partners, `<kid>.<secret>`) is sent as p2flux-partner-key. With
     *        either set, a custom transport receives the headers as a fourth argument.
     *
     *        tronApiUrl is the Tron API, for Tron tokens (`p2t...`), Tron payment links and `T...` addresses
     *        (USDT on Tron). Default `<apiUrl>/tron` for https://api.p2flux.com and https://api-test.p2flux.com;
     *        any other apiUrl needs it set, or Tron calls fail with TRON_NOT_CONFIGURED (INVALID_REQUEST). Base
     *        calls never use it. One read on Tron is GET only (capabilities(), network 'tron'): a custom
     *        transport then gets the headers (maybe []) as the fourth argument and 'GET' as a fifth.
     */
    public function __construct(array $options)
    {
        if (empty($options['apiUrl'])) {
            throw new \InvalidArgumentException('apiUrl is required');
        }
        if (isset($options['transport']) && !is_callable($options['transport'])) {
            throw new \InvalidArgumentException('transport must be callable');
        }
        $this->apiUrl = rtrim($options['apiUrl'], '/');
        $this->timeout = $options['timeout'] ?? 60;
        $this->transport = $options['transport'] ?? null;
        /* Kept as given and checked only when a link is built: an optional setting with a typo must not
         * stop this client from creating, verifying or charging payments. Empty means not set. */
        $checkoutUrl = $options['checkoutUrl'] ?? null;
        $this->checkoutUrl = is_string($checkoutUrl) && trim($checkoutUrl) !== '' ? trim($checkoutUrl) : null;
        foreach (['merchantToken' => 'p2flux-merchant-token', 'partnerKey' => 'p2flux-partner-key'] as $option => $header) {
            if (isset($options[$option]) && is_string($options[$option]) && $options[$option] !== '') {
                $this->limitHeaders[$header] = $options[$option];
            }
        }
        /* Resolved here, checked only when a Tron call is made, so a Base-only merchant never meets it. Only
         * P2Flux's own hosts get a default: a token never goes to a guessed host. */
        $tron = $options['tronApiUrl'] ?? null;
        $this->tronApiUrl = is_string($tron) && trim($tron) !== ''
            ? rtrim(trim($tron), '/')
            : (in_array($this->apiUrl, self::TRON_DEFAULT, true) ? $this->apiUrl . '/tron' : '');
    }

    /**
     * The exact text a receiving wallet signs (personal_sign) for createMerchantToken(). $chainId is the
     * API's network (capabilities()['chain_id']); $issuedAt unix seconds, at most 5 minutes old when sent;
     * $apiUrl the API you send it to (the client's apiUrl) - its origin is in the text, so the signature
     * is good at that deployment only.
     */
    public static function merchantTokenMessage(int $chainId, string $wallet, int $issuedAt, string $apiUrl): string
    {
        return "P2Flux merchant token\n\nThis signature only raises your P2Flux API limits. It moves no funds and approves nothing.\n\n"
            . 'Wallet: ' . strtolower($wallet) . "\nAPI: " . self::origin($apiUrl) . "\nChain ID: " . $chainId . "\nIssued at: " . $issuedAt;
    }

    /**
     * The exact text a Tron receiving wallet signs (TronLink signMessageV2) for createMerchantToken() with a
     * `T...` wallet: merchantTokenMessage()'s, with the base58 address as is (it is case-sensitive) and the
     * Tron chain id (capabilities('tron')['chain_id']). $apiUrl is the Tron API's address. Same text as core.
     */
    public static function tronMerchantTokenMessage(int $chainId, string $wallet, int $issuedAt, string $apiUrl): string
    {
        return "P2Flux merchant token\n\nThis signature only raises your P2Flux API limits. It moves no funds and approves nothing.\n\n"
            . 'Wallet: ' . $wallet . "\nAPI: " . self::origin($apiUrl) . "\nChain ID: " . $chainId . "\nIssued at: " . $issuedAt;
    }

    /**
     * One webhook event, the same shape from both APIs: the event's data plus `type`, `network` ('base'
     * unless the event says 'tron'), `tx_id` (Tron's id without 0x; Base's 0x `tx_hash`), and the event's own
     * `event_id` / `event_created_at` (deduplicate deliveries on event_id). Pure - it checks nothing: run
     * verifyWebhook() first, and decide on money with verifyPayment() or handleNotification().
     *
     * @param array<string, mixed> $event the decoded event (verifyWebhook()'s answer)
     * @return array<string, mixed>
     */
    public static function normalizeWebhookEvent(array $event): array
    {
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $network = ($data['network'] ?? null) === 'tron' ? 'tron' : 'base';
        $id = $data['tx_id'] ?? $data['tx_hash'] ?? null;

        return ['type' => is_string($event['type'] ?? null) ? $event['type'] : '', 'network' => $network]
            + (is_string($id) ? ['tx_id' => $network === 'tron' ? self::bareTx($id) : $id] : [])
            + (is_string($event['id'] ?? null) ? ['event_id' => $event['id']] : [])
            + (is_int($event['created_at'] ?? null) ? ['event_created_at' => $event['created_at']] : [])
            + $data;
    }

    /**
     * The exact text a receiving wallet signs (personal_sign) for setExchangeSeller(): turns "Pay from an
     * exchange" on or off. `$action` is 'enable' or 'disable'; `$issuedAt` unix seconds, at most 5 minutes
     * old and newer than the last one accepted. Same text as sdk-js and core.
     */
    public static function exchangeOptInMessage(int $chainId, string $wallet, string $action, int $issuedAt, string $apiUrl): string
    {
        if ($action !== 'enable' && $action !== 'disable') {
            throw new \InvalidArgumentException("action must be 'enable' or 'disable'");
        }
        $notice = $action === 'enable'
            ? 'Buyers may pay this wallet by withdrawing USDC from an exchange. It moves no funds and approves nothing.'
            : 'Buyers may no longer pay this wallet from an exchange. It moves no funds and approves nothing.';

        return "P2Flux: {$action} exchange payments\n\n{$notice}\n\n"
            . 'Wallet: ' . strtolower($wallet) . "\nAPI: " . self::origin($apiUrl) . "\nChain ID: " . $chainId . "\nIssued at: " . $issuedAt;
    }

    /** scheme://host[:port] as a browser's URL.origin writes it: lowercase, default port dropped. */
    private static function origin(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            throw new \InvalidArgumentException('apiUrl must be an absolute URL');
        }
        $scheme = strtolower($p['scheme']);
        $port = $p['port'] ?? null;
        $default = ['https' => 443, 'http' => 80][$scheme] ?? null;

        return $scheme . '://' . strtolower($p['host']) . ($port !== null && $port !== $default ? ':' . $port : '');
    }

    /**
     * Prove your receiving wallet once for higher limits: sign merchantTokenMessage() with that wallet
     * (a Safe works too) and pass the returned merchant_token as the merchantToken option. Valid 30
     * days; it moves no money and opens no data.
     *
     * A `T...` wallet signs tronMerchantTokenMessage() and gets a token for the Tron API only: a merchant with a
     * Base and a Tron wallet uses two clients, one per merchantToken.
     *
     * @param array{wallet: string, signature: string, issued_at: int} $proof
     * @return array{merchant_token: string, wallet: string, expires_at: int}
     */
    public function createMerchantToken(array $proof): array
    {
        $payload = [
            'wallet' => (string) ($proof['wallet'] ?? ''),
            'signature' => (string) ($proof['signature'] ?? ''),
            'issued_at' => (int) ($proof['issued_at'] ?? 0),
        ];
        // A `T...` wallet signs tronMerchantTokenMessage(); its token is good at the Tron API only.
        if (self::isTronAddress($payload['wallet'])) {
            return $this->tronCall('/v1/merchant-token', $payload);
        }
        [$httpStatus, $body] = $this->post('/v1/merchant-token', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Does this on-chain `$reference` commit to your `$merchantRef`? True exactly when
     * reference == keccak256("p2flux.merchant_ref.v1" || salt || merchant_ref), computed here with no
     * call to P2Flux - so you, or an auditor you hand the salt to, can prove the payment on chain was
     * CREATED WITH that merchant_ref. Not who created it: anyone can create a payment to any wallet with
     * any merchant_ref. Ownership comes from your own records (the intent or reference you stored for the
     * order) or `merchant_ref_verified` (the creator proved control of the receiving wallet). `$salt` is
     * the `reference_salt` the payment came back with. Malformed input is false. Pure PHP
     * (P2Flux\Keccak), no extension.
     */
    public static function checkMerchantRef(string $reference, string $salt, string $merchantRef): bool
    {
        if (preg_match('/^0x[0-9a-fA-F]{64}$/', $reference) !== 1 || preg_match('/^0x[0-9a-fA-F]{64}$/', $salt) !== 1
            || preg_match('~^[A-Za-z0-9._:/#-]{1,64}$~D', $merchantRef) !== 1) {
            return false;
        }
        if (!class_exists(Keccak::class)) {
            require_once __DIR__ . '/Keccak.php';
        }

        return Keccak::hash256('p2flux.merchant_ref.v1' . hex2bin(substr($salt, 2)) . $merchantRef) === strtolower($reference);
    }

    /**
     * Check a webhook's `p2flux-signature` header and return the decoded event.
     *
     * Pass the body EXACTLY as received (file_get_contents('php://input'), before any decoding) and
     * the header's value ($_SERVER['HTTP_P2FLUX_SIGNATURE']). Throws P2FluxException
     * `WEBHOOK_SIGNATURE_INVALID` (not signed by P2Flux, or changed) or `WEBHOOK_TOO_OLD` (signed more
     * than `tolerance_sec` from now - a replay, or a clock to fix); both have action INVALID_REQUEST.
     *
     * A valid signature proves P2Flux sent this event, not that money moved: still decide on money
     * with verifyPayment() (or handleNotification(), which does both).
     *
     * @param array{keys?: array<string, string>, tolerance_sec?: int, now?: int} $options
     *        keys: kid => base64url public key; default the API's own, from capabilities(), fetched
     *        once per process. tolerance_sec (int >= 0) defaults to 300; now (unix seconds) is for tests.
     * @return array<string, mixed>
     */
    public function verifyWebhook(string $rawBody, string $header, array $options = []): array
    {
        $parts = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) === 2) {
                $parts[trim($pair[0])] = trim($pair[1]);
            }
        }
        $t = $parts['t'] ?? '';
        $kid = $parts['kid'] ?? '';
        $invalid = new P2FluxException('WEBHOOK_SIGNATURE_INVALID', 'INVALID_REQUEST');
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new \LogicException('verifyWebhook() needs the PHP sodium extension (ext-sodium)');
        }
        $tolerance = filter_var($options['tolerance_sec'] ?? 300, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_int($tolerance)) {
            throw new \InvalidArgumentException('tolerance_sec must be a whole number of seconds, 0 or more');
        }
        if (preg_match('/^\d{1,12}$/D', $t) !== 1 || $kid === '' || ($parts['v1'] ?? '') === '') {
            throw $invalid;
        }
        $key = isset($options['keys']) ? ($options['keys'][$kid] ?? null) : $this->signingKey($kid);
        $publicKey = is_string($key) ? self::base64UrlDecode($key) : null;
        $signature = self::base64UrlDecode($parts['v1']);
        try {
            $ok = $publicKey !== null && $signature !== null
                && sodium_crypto_sign_verify_detached($signature, "{$t}.{$rawBody}", $publicKey);
        } catch (\SodiumException) {
            $ok = false;
        }
        if (!$ok) {
            throw $invalid;
        }
        // Checked after the signature, so a stale answer is only ever given about a genuine P2Flux event.
        if (abs(($options['now'] ?? time()) - (int) $t) > $tolerance) {
            throw new P2FluxException('WEBHOOK_TOO_OLD', 'INVALID_REQUEST');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new P2FluxException('WEBHOOK_SIGNATURE_INVALID', 'INVALID_REQUEST', ['reason' => 'MALFORMED']);
        }

        return $event;
    }

    /**
     * A webhook signing key by kid, from capabilities: fetched once per process, again for a kid not seen
     * yet (a rotation) - but at most once a minute, so forged kids cannot make every check a fetch. A
     * failed refetch keeps the keys already known.
     */
    private function signingKey(string $kid): ?string
    {
        $cached = self::$signingKeys[$this->apiUrl] ?? null;
        if ($cached === null || (!isset($cached['keys'][$kid]) && time() - $cached['at'] > 60)) {
            if ($cached !== null) {
                self::$signingKeys[$this->apiUrl]['at'] = time(); // a failing refetch is still once a minute
            }
            $keys = [];
            foreach ($this->capabilities()['webhook_signing_keys'] ?? [] as $k) {
                if (is_string($k['kid'] ?? null) && is_string($k['public_key'] ?? null)) {
                    $keys[$k['kid']] = $k['public_key'];
                }
            }
            $cached = self::$signingKeys[$this->apiUrl] = ['keys' => $keys, 'at' => time()];
        }

        return $cached['keys'][$kid] ?? null;
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }

    /**
     * The address that opens a checkout page for a token the API issued: 'pay' for a payment
     * intent, 'subscribe' for a setup token, 'cancel', 'refund' and 'approve' for theirs. The token
     * goes in the fragment, which browsers never send to a server or put in a Referer header.
     *
     * @throws \InvalidArgumentException for an unknown page, an empty token, or when no checkout
     *         address is known (an API address of your own needs an explicit checkoutUrl)
     */
    public function checkoutLink(string $page, string $token): string
    {
        if (!in_array($page, self::CHECKOUT_PAGES, true)) {
            throw new \InvalidArgumentException("unknown checkout page: $page");
        }
        if ($token === '') {
            throw new \InvalidArgumentException('checkoutLink needs a token');
        }
        $base = self::checkoutBase($this->apiUrl, $this->checkoutUrl);
        if ($base === null) {
            throw new \InvalidArgumentException('checkoutUrl is required for this apiUrl');
        }
        return $base . '/#/' . $page . '/' . rawurlencode($token);
    }

    private static function checkoutBase(string $apiUrl, ?string $checkoutUrl): ?string
    {
        if ($checkoutUrl === null) {
            $host = parse_url($apiUrl, PHP_URL_HOST);
            return is_string($host) ? (self::HOSTED_CHECKOUT[strtolower($host)] ?? null) : null;
        }
        $parts = parse_url($checkoutUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException("checkoutUrl is not a URL: $checkoutUrl");
        }
        $local = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true);
        if (strtolower($parts['scheme']) !== 'https' && !($local && strtolower($parts['scheme']) === 'http')) {
            throw new \InvalidArgumentException('checkoutUrl must be https (http only for localhost)');
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('checkoutUrl must not carry credentials, a query or a fragment');
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return rtrim(strtolower($parts['scheme']) . '://' . $parts['host'] . $port . ($parts['path'] ?? ''), '/');
    }

    /**
     * Technical terms for a recurring authorization. No customer, order or product fields exist -
     * the API rejects unknown properties. The returned setup_token goes in the checkout URL
     * fragment; `salt` identifies this exact setup, so a capability finalized from a different one
     * can be told apart later (compare it against the salt in status()).
     *
     * `allowance` bounds the standing ERC-20 allowance the hosted checkout asks the customer for:
     * 'unlimited' (the default: renewals never need the wallet again), 'until_end' (needs `end`),
     * or ['periods' => N] for N charges' worth, after which your restore flow asks again. Whatever
     * the mode, the allowance only reaches the recurring contract, which moves nothing the signed
     * authorization does not permit.
     *
     * Optional `merchant_ref` (your own number, rules as for createPayment()): carried in the signed
     * setup and echoed by resolveSubscription() and status(). Not part of any on-chain value.
     *
     * Optional `notify_url` (public https): the moment the buyer signs, P2Flux POSTs a signed
     * `subscription.created` event there with the subscription reference - from any device. USE IT: the
     * checkout window's own message reaches your page only when the buyer finishes in the window your page
     * opened, not in a phone wallet's browser. Answer it with handleSubscriptionCreated(). Refused with 429
     * when your daily webhook budget is used up. Optional `return_url`: a checkout running alone shows
     * "Back to <your host>" after signing, with `p2flux_subscription` (the public id) and `p2flux_status`
     * (authorized | approval_needed | expired); it proves nothing - act on the webhook.
     * The setup can be signed until `checkout_valid_until` (about 15 minutes): create a new one for every
     * attempt, never reuse one. Store `salt`: it ties the webhook to THIS setup. Needs an API from 2026-11-21.
     *
     * Optional `contract_version` (1|2): 2 uses RecurringV2 (renewal fee from the on-chain fee registry, at
     * least 1 USDC per period), only where the API has contracts v2 switched on - else INVALID_REQUEST with
     * `raw['reason']` CONTRACTS_V2_UNAVAILABLE. The answer then carries `contract_version`, `fee_bps` and,
     * when the registry has a change scheduled, `pending_change` / `pending_changes`. Omit it for v1.
     *
     * Optional `tron_recipient` with a `0x` recipient (P2F-DUAL-SUB-001, where the API has it on): your USDT wallet on
     * Tron as well. ONE setup and ONE Subscribe button: the buyer's wallet in the hosted checkout decides - an EVM wallet
     * subscribes in USDC on Base, TronLink alone in USDT on Tron, at the same price; renewals stay on that network.
     * Refused when the Tron side would refuse these terms (`raw['reason']` TRON_SIDE_REFUSED) - send it again without it
     * for a Base-only setup. A Tron signup's first period is paid at signup: never charge period 0 of a `network` tron
     * subscription. Pass the same wallet as `tron_recipient` to handleSubscriptionCreated().
     *
     * @param array{recipient: string, amount: string, period: int, end?: int, allowance?: string|array{periods: int}, merchant_ref?: string, notify_url?: string, return_url?: string, contract_version?: 1|2, tron_recipient?: string} $terms
     * @return array{setup_token: string, salt: string, amount: string, expires_at: int, checkout_valid_until?: int, notify_url?: string, return_url?: string, merchant_ref?: string, merchant_ref_verified?: bool, contract_version?: 2, fee_bps?: int, pending_change?: array{fee_bps: int, fixed_network_fee_units: string, partner_rate: bool, effective_at: int}, pending_changes?: list<array{fee_bps: int, fixed_network_fee_units: string, partner_rate: bool, effective_at: int}>, ...}
     */
    public function createSubscription(array $terms): array
    {
        // A `T...` recipient: a subscription on Tron, renewed on Tron (no cross-network subscriptions).
        if (self::isTronAddress($terms['recipient'] ?? null)) {
            self::refuseBaseOnly(array_intersect_key($terms, array_flip(['allowance', 'return_url', 'contract_version', 'tron_recipient'])));
            // Checked first: the recurring contract is read with a GET, and a setup without it is not left half-made.
            if ($this->tronApiUrl !== '') {
                $this->requireTransport('GET');
            }
            $body = $this->tronCall('/v1/subscriptions', $terms);
            /* Tron answers `setup` (not `setup_token`) and states the chain and salt only inside it. The salt is
             * what ties a `subscription.created` event to this setup (handleSubscriptionCreated()). */
            $setup = is_string($body['setup'] ?? null) ? $body['setup'] : '';
            $inside = self::tokenPayload($setup);

            return $body + [
                'setup_token' => $setup,
                'salt' => $inside['salt'] ?? null,
                'chain_id' => $inside['chain'] ?? null,
                'contract' => $this->tronSubscriptionContract(),
                'network' => 'tron',
            ];
        }
        [$httpStatus, $body] = $this->post('/v1/subscriptions', $terms);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * The authoritative terms behind a setup token, plus the exact EIP-712 payload (`typed_data`)
     * the customer's wallet must sign. This is what a checkout displays - the token, not the page
     * that opened it, is the source of truth for what is being authorized.
     *
     * @param string|null $gasPaymentMode 'payment_token' also prices the allowance transaction
     *                                    P2Flux would send for a customer holding no native
     *                                    currency; requires `$payer`.
     * @param string|null $payer With `payment_token`: the wallet whose allowance will be set. The
     *                           price depends on it, which is why it is not known at creation time.
     * @return array{typed_data: array<string, mixed>, terms?: array<string, mixed>, quote?: string, ...}
     */
    public function resolveSubscription(
        string $setupToken,
        ?string $gasPaymentMode = null,
        ?string $payer = null
    ): array {
        if (self::isTronToken($setupToken)) {
            self::refuseBaseOnly(['gas_payment_mode' => $gasPaymentMode]);
            $body = $this->tronCall('/v1/subscriptions/resolve', ['setup' => $setupToken] + ($payer === null ? [] : ['payer' => $payer]));
            // Chain, salt and expiry are only inside the setup; `start` and `typed_data` come only with a payer.
            $inside = self::tokenPayload($setupToken);

            return $body + [
                'contract' => $body['spender'] ?? null,
                'chain_id' => $inside['chain'] ?? null,
                'salt' => $inside['salt'] ?? null,
                'expires_at' => $inside['expires_at'] ?? null,
                'network' => 'tron',
            ];
        }
        $payload = ['setup_token' => $setupToken];
        /* Zero-native signup: the customer holds no native currency, so instead of sending an
         * approval they sign one, and this prices the transaction P2Flux will send for them. Both
         * fields or neither - the quote is for a specific wallet's allowance. */
        if ($gasPaymentMode !== null && $payer !== null) {
            $payload['gas_payment_mode'] = $gasPaymentMode;
            $payload['payer'] = $payer;
        }

        [$httpStatus, $body] = $this->post('/v1/subscriptions/resolve', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Exchange the customer's EIP-712 signature for the `p2s2.` charge capability.
     *
     * The hosted checkout performs this step itself; call it directly when you run your OWN
     * checkout page and collected the signature there. The returned `subscription` is the ONE
     * thing your system stores per subscription - treat it like a credential: encrypted at rest,
     * never in a URL, never in a log.
     *
     * One wallet per setup (APIs from Dec 2026, setups made by createSubscription() from then on): the first wallet
     * that signs takes the setup; the same wallet again gets the same subscription (safe to retry). Another wallet
     * gets SETUP_ALREADY_USED (action INVALID_REQUEST, `raw['reason']` SETUP_USED_BY_OTHER_WALLET): make a NEW setup
     * for it - never a second charge for an order that is already paid. Subscription links are not affected.
     *
     * @param array<string,string>|null $sponsorship For a customer with no native currency: the
     *        `quote`, `permit_signature`, `network_fee_signature` and optional `permit_nonce` they
     *        signed at resolve. The capability is minted first and costs nothing, so a sponsorship
     *        that fails is reported inside the response (`sponsorship.status`) rather than thrown -
     *        the subscription exists either way, and the allowance is repairable from the restore
     *        flow. `ALREADY_SETTLED` means a repeat of a request that already succeeded.
     * @return array{subscription: string, subscription_id?: string, sponsorship?: array{status: string, ...}, ...}
     */
    public function finalizeSubscription(
        string $setupToken,
        string $payer,
        string $signature,
        ?array $sponsorship = null
    ): array {
        /* Tron's finalize also needs the `start` the buyer signed (from resolve's typed data), which this signature
         * has no place for: a Tron checkout of your own calls tronPost('/v1/subscriptions/finalize', ...). */
        self::baseOnlyCall('finalizeSubscription', $setupToken, $payer);
        $payload = [
            'setup_token' => $setupToken,
            'payer' => $payer,
            'signature' => $signature,
        ];
        if ($sponsorship !== null) {
            $payload['sponsorship'] = $sponsorship;
        }

        [$httpStatus, $body] = $this->post('/v1/subscriptions/finalize', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Technical terms for a one-time payment. The reference is server-generated: keep your own
     * order -> reference mapping.
     *
     * The hosted API enforces a 0.01 USDC minimum per one-time payment; a smaller amount is
     * refused as AMOUNT_OUT_OF_BOUNDS before an intent exists. The server is canonical - this SDK
     * deliberately does not duplicate the check.
     *
     * `gas_payment_mode` is optional. Omitted - or 'native' - is what has always happened: the buyer
     * sends the transaction and pays the network in the chain's own currency. With 'payment_token'
     * the buyer needs none of that currency: P2Flux sends the transaction and the buyer reimburses
     * the quoted network cost in the payment token. P2Flux's own fees come out of the amount, so
     * the merchant funds them and the buyer pays no fee on top of the price. Check
     * `capabilities()` first; not every network and token supports it, and an unsupported request is
     * refused here rather than after a customer has been sent to a checkout that cannot work.
     *
     * `notify_url` is optional: a public https URL P2Flux POSTs a `payment.paid` event to once the
     * payment is verified on chain. Omit it and nothing changes. Answer it with handleNotification().
     *
     * `return_url` is optional: where the hosted checkout sends the buyer after paying (https; http on
     * the test network only), with `p2flux_reference`, `p2flux_tx` and `p2flux_status` (`paid` or
     * `confirming`) in the query. A convenience, never proof: confirm with verifyPayment() or a webhook.
     * The answer carries `checkout_url`, P2Flux's hosted page for this payment (absent from older APIs;
     * a self-hosted checkout uses checkoutLink() instead).
     *
     * `private_payment` is optional, Base only: `'hinkal'` also offers the buyer "Pay privately with
     * Hinkal" on the hosted checkout (paid from their Hinkal private balance; native gas only). You
     * receive the same amount and fee; such a payment cannot be refunded automatically - its
     * verification says `accounting.refundable === false`.
     *
     * `merchant_ref` is optional: your own order or invoice number (ASCII letters, digits and
     * `. _ : / # -`, 1-64 characters; no spaces, no `@`). Signed, not encrypted - the buyer can read
     * it, so never personal data. The answer carries it back with `reference_salt`, and the on-chain
     * `reference` then equals keccak256("p2flux.merchant_ref.v1" || reference_salt || merchant_ref),
     * so you or an auditor can prove which order a payment settled. verifyPayment(), recoverPayment(),
     * resolvePayment(), verifyRefund() and the payment.paid webhook echo it. Needs an API with
     * merchant_ref (an older one refuses the field). Check the commitment with
     * P2FluxClient::checkMerchantRef() (no API call).
     *
     * `contract_version` is optional (1|2): 2 settles through the v2 contracts, only where the API has them
     * switched on (else INVALID_REQUEST with `raw['reason']` CONTRACTS_V2_UNAVAILABLE). `gas_payment_mode`
     * 'auto' (v2 only) lets the buyer pay gas in ETH or, without ETH, in USDC. The answer then carries
     * `contract_version` and `fees` with the registry's `fee_bps`, `partner_rate` and, when a change is
     * scheduled, `pending_change` / `pending_changes`. Omit it for v1.
     *
     * `confirmation` is optional: how long the payment must sit on chain before it counts as paid -
     * 'standard' (default, about 6 s), 'fast' (under 1 s; a rare network reorg in that second could still
     * undo it), 'safe' (about 100 s, for high value). Signed into the payment. Needs an API with
     * confirmation levels (an older one refuses the field).
     *
     * USDT on Tron: a `T...` `recipient` creates the payment on the Tron API (a Tron-only merchant; the answer
     * carries `network` 'tron'); the Base-only options above are refused locally (INVALID_REQUEST, `raw['reason']`
     * BASE_ONLY_OPTION). A Base `recipient` plus `tron_recipient` ('T...', the same merchant's Tron address) lets
     * the hosted checkout's buyer pay USDC on Base or USDT on Tron: one order, paid once; verify names the network.
     *
     * @param array{recipient: string, amount: string, gas_payment_mode?: 'native'|'payment_token'|'auto', contract_version?: 1|2, notify_url?: string, return_url?: string, private_payment?: 'hinkal', merchant_ref?: string, confirmation?: 'standard'|'fast'|'safe', tron_recipient?: string} $terms
     * @return array{intent: string, reference: string, amount: string, notify_url?: string, return_url?: string, private_payment?: 'hinkal', checkout_url?: string, merchant_ref?: string, merchant_ref_verified?: bool, reference_salt?: string, contract_version?: 2, fees?: array{payment_fee_units: string, fixed_network_fee_units: string, merchant_net_units: string, fee_bps?: int, partner_rate?: bool, pending_change?: array<string, mixed>, pending_changes?: list<array<string, mixed>>}, ...}
     */
    public function createPayment(array $terms): array
    {
        // A `T...` recipient is a Tron-only merchant: the Tron API (which has none of the Base-only options).
        if (self::isTronAddress($terms['recipient'] ?? null)) {
            self::refuseBaseOnly(array_intersect_key($terms, array_flip(['gas_payment_mode', 'contract_version', 'private_payment', 'exchange', 'exchange_tolerance_bps', 'confirmation', 'tron_recipient'])));

            return $this->tronCall('/v1/payments', $terms) + ['network' => 'tron'];
        }
        [$httpStatus, $body] = $this->post('/v1/payments', $terms);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * The authoritative terms for a checkout to display, read back from the intent itself.
     * Refuses an expired intent (INTENT_EXPIRED) - expiry stops a payment being STARTED; it never
     * makes an existing settlement unverifiable.
     *
     * `$sponsored` (v2 `auto` payments only, buyer without ETH): also price the sponsored payment.
     *
     * @return array{intent?: string, recipient: string, amount: string, contract_version?: 2, ...}
     */
    public function resolvePayment(string $intent, bool $sponsored = false): array
    {
        if (self::isTronToken($intent)) {
            self::refuseBaseOnly(['sponsored' => $sponsored ? true : null]);
            $body = $this->tronCall('/v1/payments/resolve', ['intent' => $intent]);

            // Tron states the recipient, token, chain and units inside `pay`.
            return $body + (is_array($body['pay'] ?? null) ? $body['pay'] : []) + ['network' => 'tron'];
        }
        $payload = ['intent' => $intent];
        if ($sponsored) {
            $payload['sponsored'] = true;
        }
        [$httpStatus, $body] = $this->post('/v1/payments/resolve', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * The buyer chose to pay from an exchange (a payment created with `'exchange' => true`): the exact
     * amount (price plus unique cents), the seller's address and the window. Asking again returns the
     * same order.
     *
     * @return array{reference: string, status: string, amount?: string, recipient?: string, expires_at?: int, ...}
     */
    public function startExchangePayment(string $intent): array
    {
        // Tron: the push order's exchange path (one transfer from the exchange, fee on the seller's invoice).
        if (self::isTronToken($intent)) {
            return self::tronExchange($this->tronCall('/v1/payments/push/start', ['intent' => $intent]));
        }
        [$httpStatus, $body] = $this->post('/v1/payments/exchange', ['intent' => $intent]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Where an exchange payment stands, from P2Flux's record (no chain read). The way to confirm an
     * exchange webhook (`data.exchange` true): fulfil on `paid` or `overpaid` only. There is no single
     * transaction to pass to verifyPayment().
     *
     * @return array{reference: string, status: string, received_units?: string, possible?: list<array<string, mixed>>, ...}
     */
    public function exchangePaymentStatus(string $intent): array
    {
        if (self::isTronToken($intent)) {
            return self::tronExchange($this->tronCall('/v1/payments/push/status', ['intent' => $intent]));
        }
        [$httpStatus, $body] = $this->post('/v1/payments/exchange/status', ['intent' => $intent]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Seller only (merchantToken for the receiving wallet; a partner key is refused): count a possible payment
     * (from `payment.possible`), or a late one, for this order. Refused once the order is paid.
     *
     * @return array{reference: string, status: string, ...}
     */
    public function acceptExchangePayment(string $intent, string $txHash, int $logIndex): array
    {
        // Tron names a transfer by its transaction alone: $logIndex is not sent.
        if (self::isTronToken($intent)) {
            return self::tronExchange($this->tronCall('/v1/payments/push/accept', ['intent' => $intent, 'tx_id' => self::bareTx($txHash)]));
        }
        [$httpStatus, $body] = $this->post('/v1/payments/exchange/accept', ['intent' => $intent, 'tx_hash' => $txHash, 'log_index' => $logIndex]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Turn "Pay from an exchange" on or off for a receiving wallet: `signature` of exchangeOptInMessage()
     * by that wallet with its `issued_at`, or neither when this client carries a merchantToken for it.
     *
     * @param array{wallet: string, action: 'enable'|'disable', issued_at?: int, signature?: string} $request
     * @return array{wallet: string, exchange_enabled: bool}
     */
    public function setExchangeSeller(array $request): array
    {
        // Tron: only with this client's merchant token for the wallet (there is no signed opt-in message on Tron).
        if (self::isTronAddress($request['wallet'] ?? null)) {
            self::refuseBaseOnly(array_intersect_key($request, array_flip(['issued_at', 'signature'])));

            $action = $request['action'] ?? null;
            if ($action !== 'enable' && $action !== 'disable') {
                throw new \InvalidArgumentException("action must be 'enable' or 'disable'");
            }

            return $this->tronCall('/v1/push/exchange', ['recipient' => $request['wallet'], 'enabled' => $action === 'enable']);
        }
        [$httpStatus, $body] = $this->post('/v1/exchange/sellers', $request);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Whether "Pay from an exchange" is on for a wallet. Public, no chain read.
     *
     * @return array{wallet: string, exchange_enabled: bool}
     */
    public function exchangeSellerStatus(string $wallet): array
    {
        if (self::isTronAddress($wallet)) {
            return $this->tronCall('/v1/push/exchange/status', ['recipient' => $wallet]);
        }
        [$httpStatus, $body] = $this->post('/v1/exchange/sellers/status', ['wallet' => $wallet]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Settle a payment whose buyer holds no native currency.
     *
     * The buyer signed the token authorization the hosted checkout showed them; this hands that
     * signature to P2Flux, which sends the transaction and takes the quoted network fee out of the
     * same authorization. Nothing is fronted on credit: the fee and the payment settle together, or
     * neither does.
     *
     * `status => 'CONFIRMING'` means it is in flight. Ask `verifyPayment()` about the hash - do NOT
     * call this again, because the buyer's authorization may already be spent.
     *
     * @return array{status: string, tx_hash?: string, ...}
     */
    public function sponsorPayment(string $intent, string $quote, string $payer, string $signature): array
    {
        self::baseOnlyCall('sponsorPayment', $intent, $payer);
        [$httpStatus, $body] = $this->post('/v1/payments/sponsor', [
            'intent' => $intent,
            'quote' => $quote,
            'payer' => $payer,
            'signature' => $signature,
        ]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * What this deployment supports, per token and per operation.
     *
     * Read it once at start-up rather than per checkout - it changes only when the deployment does -
     * and use it to decide whether to offer a buyer the option of paying the network fee in the
     * payment currency. Architectural possibility is not support: an operation reported false here
     * has not been deployed and tested on this network, whatever the token is capable of.
     *
     * `$network` 'tron' reads the Tron API's (GET): its own `token` and `operations`, plus `supported` and one
     * `tokens` entry in the shape below (`address` '' - resolvePayment() names the USDT contract).
     *
     * @return array{
     *     chain_id: int,
     *     network: string,
     *     native_currency: string,
     *     supported: bool,
     *     tokens: list<array{
     *         address: string,
     *         symbol: string,
     *         decimals: int,
     *         gas_payment_modes: list<string>,
     *         fixed_network_fee_units?: string,
     *         operations?: array<string, bool>,
     *         sponsor_contracts?: array<string, string>,
     *         ...
     *     }>,
     *     ...
     * }
     */
    public function capabilities(?string $network = null): array
    {
        /* Tron (`'tron'`): GET only, one `token` and `operations` as objects. `supported` and `tokens` are added
         * in the Base shape; the Tron answer does not name the USDT contract (`address` ''), the buyer pays Tron's
         * network cost itself (gas mode 'native' only) and nothing is sponsored by contract. */
        if ($network === 'tron') {
            $body = $this->tronCall('/v1/capabilities', [], 'GET');
            $token = is_array($body['token'] ?? null) ? $body['token'] : [];
            $ops = is_array($body['operations'] ?? null) ? $body['operations'] : [];
            $oneTime = is_array($ops['one_time_payment'] ?? null) ? $ops['one_time_payment'] : null;

            return $body + [
                'supported' => is_int($body['chain_id'] ?? null),
                'tokens' => is_string($token['symbol'] ?? null) ? [[
                    'address' => is_string($token['address'] ?? null) ? $token['address'] : '',
                    'symbol' => $token['symbol'],
                    'decimals' => $token['decimals'] ?? null,
                    'gas_payment_modes' => ['native'],
                    'fixed_network_fee_units' => is_string($oneTime['fixed_fee_units'] ?? null) ? $oneTime['fixed_fee_units'] : '0',
                    'operations' => [
                        'one_time_payment' => $oneTime !== null,
                        'subscription' => isset($ops['subscription']),
                        'refund' => isset($ops['refund']),
                        'coin_change' => ($ops['coin_change']['enabled'] ?? null) === true,
                        'gasfree' => ($oneTime['gasfree'] ?? null) === true,
                    ],
                    'sponsor_contracts' => [],
                    'zero_native_revoke' => false,
                ]] : [],
            ];
        }
        [$httpStatus, $body] = $this->get('/v1/capabilities');
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * ECB daily euro reference rates for USD and GBP, from..to (YYYY-MM-DD, at most 366 days), from
     * P2Flux's own copy. For statements in EUR or GBP; USDC counts as USD 1:1. A day the ECB did not
     * publish carries the last published day's rates, named in rate_date.
     *
     * @param array{from: string, to: string} $range
     * @return array{source: 'ECB', base: 'EUR', fetched_at: int, rates: array<string, array{USD: float, GBP: float, rate_date: string}>}
     */
    public function rates(array $range): array
    {
        [$httpStatus, $body] = $this->post('/v1/rates', ['from' => (string) ($range['from'] ?? ''), 'to' => (string) ($range['to'] ?? '')]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * The trust boundary for one-time payments: re-reads the receipt on chain and checks it against
     * the signed intent. Never grant access on a browser's word alone - call this server-side.
     *
     * A rejected payment is `['valid' => false, 'code' => ...]` with HTTP 200, not an exception.
     *
     * `$settlementReceipt` is the sealed token a previous CONFIRMED verification of this same
     * payment returned (the checkout couriers it to your callback). Passing it lets the server
     * answer without re-reading the chain; a missing or broken one silently falls back to the full
     * verification, so it is always safe to pass whatever the browser handed you - the server,
     * not the receipt, remains the authority.
     *
     * Tron (a `p2t...` intent): `$txHash` with or without 0x, or '' to let the API find the payment. Valid only
     * for `status` paid or overpaid; the answer adds `network` 'tron', `tx_id` (no 0x) and `tx_hash` (0x + it).
     * A Base intent of a dual order paid on Tron answers `network` 'tron'. A Base `$txHash` of 64 hex digits
     * without 0x (a Tron-style id) gets the 0x it needs.
     *
     * `duplicates[]` (a dual order's other final payments) carry `refunded_units` and `refund_state` on a 0.17+ API.
     * `code` PAYMENT_FEE_PENDING (`action` WAIT, `reason` COIN_CHANGE_FEE_NOT_PAID): a coin change delivery whose
     * P2Flux fee is not paid - the money moved; never ask the buyer to pay again.
     *
     * @return array{
     *     valid: bool,
     *     code?: string,
     *     reason?: string,
     *     tx_hash?: string,
     *     block_number?: int,
     *     reference?: string,
     *     amount?: string,
     *     settlement_receipt?: string,
     *     gas_payment_mode?: 'native'|'payment_token',
     *     screening?: 'clear'|'sanctioned'|'unknown',
     *     merchant_ref?: string, merchant_ref_verified?: bool,
     *     reference_salt?: string,
     *     accounting?: array{
     *         payment_units: string,
     *         payment_fee_units: string,
     *         network_fee_units: string,
     *         fixed_network_fee_units: string,
     *         merchant_net_units: string,
     *         buyer_total_units: string,
     *         payer: string,
     *         refundable?: false,
     *         ...
     *     },
     *     retry_after?: int,
     *     ...
     * }
     */
    public function verifyPayment(string $intent, string $txHash, ?string $settlementReceipt = null): array
    {
        /* Tron (a `p2t` intent): with $txHash '' the API looks for the payment itself (Tron's verify is also its
         * recovery); a Tron id is sent without 0x. Not paid yet is `valid => false` PAYMENT_NOT_FOUND with `status`
         * saying where the order stands; `late` and `underpaid` wait for the merchant to accept them. */
        if (self::isTronToken($intent)) {
            self::refuseBaseOnly(['settlement_receipt' => $settlementReceipt === '' ? null : $settlementReceipt]);
            $body = $this->tronCall('/v1/payments/verify', ['intent' => $intent] + ($txHash === '' ? [] : ['tx_id' => self::bareTx($txHash)]));

            /* Base's shape for a payment that arrived and is settling (about a minute on Tron): PAYMENT_CONFIRMING / WAIT,
             * never "not found" - a cron must not give up on it. Tron's own word ('confirming') stays in `status`. */
            if (($body['valid'] ?? null) === false && ($body['status'] ?? null) === 'confirming') {
                $body = ['code' => 'PAYMENT_CONFIRMING', 'error' => 'PAYMENT_CONFIRMING', 'action' => 'WAIT'] + $body;
            }

            return self::withTxHash($body) + ['network' => 'tron'];
        }
        // A Tron-style id (64 hex, no 0x, as normalizeWebhookEvent() gives) of a dual order: Base needs the 0x.
        if (preg_match('/^[0-9a-fA-F]{64}$/D', $txHash) === 1) {
            $txHash = '0x' . $txHash;
        }
        $payload = ['intent' => $intent, 'tx_hash' => $txHash];
        if ($settlementReceipt !== null && $settlementReceipt !== '') {
            $payload['settlement_receipt'] = $settlementReceipt;
        }
        [$httpStatus, $body] = $this->post('/v1/payments/verify', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Find the transaction that settled an intent, when its hash was lost.
     *
     * The failure this is for: the checkout window dies between the wallet returning a hash and
     * your server recording it. The money has moved, the order looks unpaid, and there is nothing
     * to reconcile against. Give this the intent and it finds the settlement on chain - you supply
     * no hash and no hint, and the match is bound to the exact payment the intent describes, so it
     * can never hand you somebody else's transaction.
     *
     * Pure reads and idempotent, so it is safe to call from a cron for any order you are unsure
     * about. It also works long after the intent expired: expiry stops a payment being STARTED and
     * says nothing about one that already happened.
     *
     * `['found' => false, 'code' => 'PAYMENT_NOT_FOUND']` means no settlement existed AS OF the
     * block named in `as_of_block` - NOT that the buyer will never pay. The contract does not
     * enforce your intent's expiry, so a slow wallet can still settle afterwards and a later call
     * will find it. Stop retrying on your own business rules, never on one not-found.
     *
     * A settlement that is still confirming comes back with `found => true` and the transaction
     * hash, so you keep the hash rather than having to recover it again.
     *
     * @return array{
     *     found: bool,
     *     valid?: bool,
     *     code?: string,
     *     tx_hash?: string,
     *     block_number?: int,
     *     amount?: string,
     *     as_of_block?: int,
     *     gas_payment_mode?: 'native'|'payment_token',
     *     accounting?: array<string, string>,
     *     merchant_ref?: string, merchant_ref_verified?: bool,
     *     reference_salt?: string,
     *     ...
     * }
     */
    public function recoverPayment(string $intent): array
    {
        /* Tron has one call for both: verify without a transaction id searches for the payment. Not found adds
         * `order_status` - `none`, `waiting`, `underpaid` (wait for the rest), `late`, `possible`. */
        if (self::isTronToken($intent)) {
            $v = $this->verifyPayment($intent, '');
            if (($v['valid'] ?? false) === true) {
                return ['found' => true] + $v;
            }
            // Settling, as Base answers it: found, PAYMENT_CONFIRMING - ask again. (Tron names no transaction yet then.)
            $found = ($v['code'] ?? null) === 'PAYMENT_CONFIRMING';

            return ['found' => $found] + $v + (is_string($v['status'] ?? null) ? ['order_status' => $v['status']] : []);
        }
        [$httpStatus, $body] = $this->post('/v1/payments/recover', ['intent' => $intent]);

        /* Nothing settled, and still confirming, are both ANSWERS - only a broken request or a
         * deployment that cannot recover is an exception. */
        $code = isset($body['code']) ? (string) $body['code'] : (isset($body['error']) ? (string) $body['error'] : '');
        if ($httpStatus >= 400 && $code !== 'PAYMENT_NOT_FOUND' && $code !== 'PAYMENT_CONFIRMING') {
            $this->throwIfError($httpStatus, $body);
        }

        return $body;
    }

    /**
     * Find the transaction that charged one recurring period, when its hash was lost.
     *
     * The failure this is for: a charge lands, the response never reaches your worker, and the
     * retry answers ALREADY_CHARGED - which proves the period was collected and names no
     * transaction. P2Flux stores nothing, so the hash lives only in the contract's log, and without
     * it you cannot attribute the payment to an order, audit it, or refund it: refunds start from
     * the original settlement.
     *
     * The period index is required and exact. There is no "current period" form, because you are
     * reconciling one specific collection - today, or a year from now - and the answer must not
     * move under you. Take it from the charge response or from status().
     *
     * `['found' => false, 'code' => 'PAYMENT_NOT_FOUND']` is ordinary, not an error: there is no
     * catch-up billing, so a period that was never collected is a normal history, and a later
     * period having been charged says nothing about an earlier one. Like recoverPayment(), it is a
     * statement about one block height rather than a permanent verdict.
     *
     * `$hint` (`['attempted_at' => unix seconds]` or `['block' => n]`) is where your own records say
     * you attempted the charge. It narrows the search and nothing else - it can never turn a miss
     * into a hit - and omitting it is always safe.
     *
     * @param array{attempted_at?: int, block?: int}|null $hint
     * @return array{
     *     found: bool,
     *     code?: string,
     *     tx_hash?: string,
     *     block_number?: int,
     *     subscription_id?: string,
     *     period_index?: int,
     *     payer?: string,
     *     recipient?: string,
     *     amount_units?: string,
     *     net_units?: string,
     *     fee_units?: string,
     *     network_fee_units?: string,
     *     as_of_block?: int,
     *     ...
     * }
     */
    public function recoverCharge(string $subscriptionRef, int $periodIndex, ?array $hint = null): array
    {
        // Tron: status() shows the last charged period, and a repeated charge() answers ALREADY_CHARGED.
        self::baseOnlyCall('recoverCharge', $subscriptionRef);
        $payload = ['subscription' => $subscriptionRef, 'period_index' => $periodIndex];
        if ($hint !== null && $hint !== []) {
            $payload['hint'] = $hint;
        }

        [$httpStatus, $body] = $this->post('/v1/charges/recover', $payload);

        /* Nothing found, and a settlement still confirming, are both ANSWERS - the same rule
         * recoverPayment() follows, and for the same reason: a caller that has just been told
         * ALREADY_CHARGED will ask again, and an exception would make that a special case. */
        $code = isset($body['code']) ? (string) $body['code'] : (isset($body['error']) ? (string) $body['error'] : '');
        if ($httpStatus >= 400 && $code !== 'PAYMENT_NOT_FOUND' && $code !== 'PAYMENT_CONFIRMING') {
            $this->throwIfError($httpStatus, $body);
        }

        return $body;
    }

    /**
     * A session for restoring the token allowance one subscription needs.
     *
     * INSUFFICIENT_ALLOWANCE is not a dead subscription: the authorization the customer signed is
     * intact and you can still collect. What ran short is the ERC-20 allowance, and the fix is one
     * approve() from the customer's own wallet - no new signature, no new subscription.
     *
     * The token this returns is the narrowest P2Flux issues: the payer, the spender, the token and
     * how much the next charge pulls. It cannot charge, cannot revoke and cannot refund. Open
     * <checkout>/#/approve/<approve_token> and wait for `p2flux.allowance.restored`, then charge()
     * the SAME subscription again.
     *
     * @return array{approve_token: string, ...}
     */
    public function createAllowanceRestoreSession(string $subscriptionRef): array
    {
        self::baseOnlyCall('createAllowanceRestoreSession', $subscriptionRef);
        [$httpStatus, $body] = $this->post('/v1/allowances/restore/session', ['subscription' => $subscriptionRef]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Read an allowance-restore session back: what to approve, and who must approve it.
     *
     * Browser-side, like the other resolve calls - the checkout uses it to show the terms and build
     * the customer's own approve(). A merchant server has no reason to call it.
     *
     * @return array<string, mixed>
     */
    public function resolveAllowanceRestore(string $approveToken, ?string $gasPaymentMode = null): array
    {
        self::baseOnlyCall('resolveAllowanceRestore', $approveToken);
        $payload = ['approve_token' => $approveToken];
        /* With 'payment_token' the response also carries a price and the two messages the customer
         * signs, and P2Flux sends the transaction for them. Without it nothing changes: the terms
         * describe the customer's own `approve()`, which their wallet sends and pays gas for. */
        if ($gasPaymentMode !== null && $gasPaymentMode !== '') {
            $payload['gas_payment_mode'] = $gasPaymentMode;
        }
        [$httpStatus, $body] = $this->post('/v1/allowances/restore/resolve', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Carry a customer's signed allowance change onto the chain, so they need no native currency.
     *
     * They signed two things: the allowance change, and a bounded fee for the transaction that
     * carries it. P2Flux sends one call that does both - a change that cannot execute returns the
     * fee, so the customer is never charged for something that did not happen.
     *
     * `$allowanceUnits` of "0" REMOVES the allowance, which stops collection. That is not a
     * revocation of the recurring authorization - only the payer's own transaction does that - and
     * the two must be described separately to customers.
     *
     * @return array<string, mixed>
     */
    public function submitAllowanceRestore(
        string $approveToken,
        string $quote,
        string $permitSignature,
        string $networkFeeSignature,
        ?string $allowanceUnits = null,
        ?string $permitNonce = null
    ): array {
        self::baseOnlyCall('submitAllowanceRestore', $approveToken);
        $payload = [
            'approve_token' => $approveToken,
            'quote' => $quote,
            'permit_signature' => $permitSignature,
            'network_fee_signature' => $networkFeeSignature,
        ];
        if ($allowanceUnits !== null) {
            $payload['allowance_units'] = $allowanceUnits;
        }
        if ($permitNonce !== null) {
            $payload['permit_nonce'] = $permitNonce;
        }
        [$httpStatus, $body] = $this->post('/v1/allowances/restore/submit', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Exchange a p2s2 for a short-lived cancellation token that can safely reach the customer's
     * browser: it carries the authorization fields needed to build revoke(), and neither the
     * customer's signature nor any ability to charge. Open <checkout>/#/cancel/<cancel_token>.
     *
     * The contract still requires the payer's own wallet to send the transaction, so possession of
     * the token alone cannot revoke anything.
     *
     * @return array{cancel_token: string, ...}
     */
    public function createCancellationSession(string $subscriptionRef): array
    {
        // Tron has no hosted cancel session: prepareSubscriptionCancellation() gives the buyer's revoke call.
        self::baseOnlyCall('createCancellationSession', $subscriptionRef);
        [$httpStatus, $body] = $this->post('/v1/subscriptions/revoke/session', ['subscription' => $subscriptionRef]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Attempt one recurring charge.
     *
     * Never throws for a payment outcome - inspect $result->status and $result->action. Only an
     * unreachable API produces NETWORK_ERROR, which is itself retryable.
     *
     * Safe to retry: the contract allows one charge per billing period, so a repeat call after a
     * timeout or a crashed worker returns ALREADY_CHARGED instead of charging again.
     *
     * `$merchantRef`: this charge's own invoice number (rules as for createPayment()'s merchant_ref),
     * echoed as $result->merchantRef and by recoverCharge(). Needs an API with merchant_ref. Send the same merchant_ref when retrying a charge: it is echoed from the request (stateless), so a
     * retry with another ref echoes that one.
     */
    public function charge(string $subscriptionRef, ?string $merchantRef = null): ChargeResult
    {
        // Never throws, so a Tron charge that cannot be sent (no Tron API, a Base-only option) is a result too.
        if (self::isTronToken($subscriptionRef)) {
            /* $merchantRef is not sent: the Tron charge takes the capability only (core e209537 /v1/charges). It is your
             * own label for this renewal - keep it on your side; the renewal itself goes ahead. */
            return $this->tronApiUrl === ''
                ? ChargeResult::fromArray(self::notConfigured(), 'tron')
                : $this->tronCharge('/v1/charges', ['subscription' => $subscriptionRef]);
        }
        try {
            [, $body] = $this->post('/v1/charges', ['subscription' => $subscriptionRef] + ($merchantRef === null ? [] : ['merchant_ref' => $merchantRef]));
        } catch (P2FluxException $e) {
            /* The exception's raw body rides along (curl's `detail`, for one), because the place an
             * operator most needs to know WHY the API was unreachable is their renewal job's log -
             * and this used to be the one place that reason was dropped. */
            return ChargeResult::fromArray(['status' => 'NETWORK_ERROR'] + $e->raw);
        }

        return ChargeResult::fromArray($body);
    }

    /**
     * Create a payment link - nothing is stored. Send `checkoutLink('link', $link['link'])` to buyers
     * (e-mail, chat, QR code); keep `$link['manage']` for yourself (`checkoutLink('links', ...)`).
     *
     * `kind`: `once` (an invoice the contract lets settle only once), `reusable` (a fixed price) or
     * `subscription` (a plan P2Flux collects every `period` seconds, at least a day; `periods` limits
     * the number of charges). Optional `label` (up to 60 characters, no web addresses), `expires_at`
     * (unix seconds) and, for one-time kinds, `gas_payment_mode`. Optional `notify_url`: a webhook for
     * every payment through the link (`payment.paid`, or `subscription.charged` / `subscription.updated`).
     * Optional `return_url`: as for createPayment() (subscriptions: `p2flux_subscription` instead of
     * `p2flux_reference`). The answer carries `checkout_url`, the hosted page for the link.
     * Optional `private_payment` (`'hinkal'`, `once` and `reusable` links, not subscriptions): as for createPayment().
     * Optional `merchant_ref` (rules as for createPayment()): carried in the signed link (the buyer can
     * read it) and echoed by paymentLinkStatus() and the link's webhooks. The on-chain reference of a
     * link payment does not commit to it. A self-hosted checkout must be new enough to accept it.
     *
     * `confirmation` (optional, once and reusable links only): as for createPayment(); not for subscriptions.
     *
     * Tron: as createPayment() - a `T...` `recipient` makes a Tron-only link, `tron_recipient` a Base link that
     * also takes USDT on Tron. Link and manage tokens carry their chain id, so every later call finds its API.
     *
     * P2F-DUAL-SUB-001: `dual` => true with `tron_recipient` on a `subscription` link (where the API has dual subscriptions
     * on) lets the buyer's wallet pick USDC on Base or USDT on Tron (renewals stay there); `manage` then lists, stops and
     * collects its Tron subscribers too (`network` tron). Opt-in: without `dual` (or `single`) a subscription link's
     * `tron_recipient` changes nothing, as before. "Collect now" for a Tron subscriber answers the Tron API's collect answer
     * and refuses `merchant_ref`; the status is refused (RPC_ERROR, reason TRON_SIDE_UNAVAILABLE) while Tron cannot be read.
     * `single` => true (implies `dual`): ONE subscriber in total (a billing panel's own service) - the network is locked
     * right before the buyer signs, the first wallet whose signature is accepted takes the link; any other refused.
     *
     * @param array{kind: string, recipient: string, amount: string, label?: string, expires_at?: int, gas_payment_mode?: string, period?: int, periods?: int, suspend_after_days?: int, notify_url?: string, return_url?: string, private_payment?: 'hinkal', merchant_ref?: string, confirmation?: 'standard'|'fast'|'safe', tron_recipient?: string, dual?: bool, single?: bool} $terms
     * @return array{link: string, manage: string, kind: string, id: string, recipient: string, amount: string, amount_units: string, created_at: int, expires_at: int, return_url?: string, checkout_url?: string, merchant_ref?: string, merchant_ref_verified?: bool, ...}
     */
    public function createPaymentLink(array $terms): array
    {
        // A `T...` recipient makes a Tron-only link; `tron_recipient` beside a Base one a link that takes both.
        if (self::isTronAddress($terms['recipient'] ?? null)) {
            self::refuseBaseOnly(array_intersect_key($terms, array_flip(['gas_payment_mode', 'private_payment', 'confirmation', 'tron_recipient', 'dual', 'single'])));

            return $this->tronCall('/v1/links', $terms) + ['network' => 'tron'];
        }
        [$httpStatus, $body] = $this->post('/v1/links', $terms);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * For a checkout of your own: the intent (one-time kinds) or setup token (subscriptions) a link
     * opens into. The P2Flux checkout calls this itself.
     *
     * @return array<string, mixed>
     */
    public function openPaymentLink(string $link, ?string $payer = null): array
    {
        if (self::isTronToken($link)) {
            return $this->tronCall('/v1/links/open', ['link' => $link] + ($payer === null ? [] : ['payer' => $payer]));
        }
        [$httpStatus, $body] = $this->post('/v1/links/open', ['link' => $link] + ($payer === null ? [] : ['payer' => $payer]));
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * For a checkout of your own: join a subscription link with the capability the buyer just signed
     * (finalizeSubscription). P2Flux charges the first period at once and keeps the subscription only
     * when that charge landed or is on its way. Same answers as charge(); never throws. The raw answer
     * also says who collects the renewals (`collected_by`).
     */
    public function subscribePaymentLink(string $link, string $subscriptionRef): ChargeResult
    {
        // Tron's link subscribe takes the setup and the buyer's signature, not a capability: tronPost().
        $refused = self::tronValueIn('subscribePaymentLink', $link, $subscriptionRef);
        if ($refused !== null) {
            return ChargeResult::fromArray($refused, 'tron');
        }
        try {
            [, $body] = $this->post('/v1/links/subscribe', ['link' => $link, 'subscription' => $subscriptionRef]);
        } catch (P2FluxException $e) {
            return ChargeResult::fromArray(['status' => 'NETWORK_ERROR'] + $e->raw);
        }

        return ChargeResult::fromArray($body);
    }

    /**
     * What a link has collected. Pass `['link' => ...]` for the public view (invoice paid or not) or
     * `['manage' => ...]` for yours: who paid, every payment read from chain (`complete: false` means
     * ask again for more), every subscriber of a subscription link.
     *
     * @param array{link?: string, manage?: string} $token
     * Manage view of an invoice paid more than once: `duplicates` (money to refund, never a sale), each with
     * `refund_needed` (false once its refund is recorded in full; 0.17+ API), `refunded_units` and `refund_state`
     * (`not_refunded` / `partially_refunded` / `refunded`). A Tron payment's `block_number` is "0": order by `timestamp`.
     *
     * @return array{kind: string, state: string, paid?: bool, payment?: array<string, mixed>, payments?: list<array<string, mixed>>, duplicates?: list<array<string, mixed>>, complete?: bool, subscribers?: list<array<string, mixed>>, ...}
     */
    public function paymentLinkStatus(array $token): array
    {
        if (self::isTronToken($token['link'] ?? $token['manage'] ?? null)) {
            return self::linkPayments($this->tronCall('/v1/links/status', $token) + ['network' => 'tron']);
        }
        [$httpStatus, $body] = $this->post('/v1/links/status', $token);
        $this->throwIfError($httpStatus, $body);

        // A Base link that also takes Tron lists its Tron payments the Tron way.
        return self::linkPayments($body);
    }

    /**
     * Answer a webhook from P2Flux: the raw body of the POST to your `notify_url` (string) or its
     * decoded array.
     *
     * A notification is a hint, never a proof: it carries no secret. This asks the API again - verify
     * for a payment, the manage view for a subscription - and checks the answer belongs to YOUR order.
     * Pass `reference` (stored with the order from createPayment) or your payment link's `link_id`, plus
     * its `manage` token for subscription events.
     *
     * - `payment.paid` confirmed: fulfil idempotently on `dedupe_key` (`reference:tx_hash`, from the API's
     *   verdict - never the event's own id, which anyone can make up).
     * - `subscription.charged` confirmed: the subscriber is paid through `subscriber.last_period`; grant
     *   access up to there (idempotent on `dedupe_key`), never "one more period per event".
     * - `subscription.updated` confirmed: apply `subscriber.state` as it is now (no `dedupe_key`).
     *
     * Answer the POST with a 2xx when this returns. It THROWS P2FluxException when the answer is not
     * final yet (a payment still confirming, the API busy or unreachable): answer 5xx then, and P2Flux
     * sends it again. A wrong, forged or replayed event returns `confirmed => false`, and when the event
     * does not even name your order the API is not asked. InvalidArgumentException on a missing or
     * malformed `$expect`.
     *
     * Optional `signature`: the `p2flux-signature` header. Given, the raw body (a string) is checked
     * first (verifyWebhook(), with `keys` / `tolerance_sec` as there) and a bad or stale one returns
     * `confirmed => false` with reason WEBHOOK_SIGNATURE_INVALID / WEBHOOK_TOO_OLD: answer those with a
     * 4xx/5xx, never a 2xx, so the event is sent again and shows in the delivery history. `signature`
     * null or absent (no header: an API before the signing release) checks the event unsigned - accepted
     * only because the API's verdict decides, never the event body.
     *
     * @param string|array<string, mixed> $notification
     * @param array{reference?: string, link_id?: string, manage?: string, signature?: string, keys?: array<string, string>, tolerance_sec?: int} $expect
     * A confirmed payment.paid for a payment created with `merchant_ref` also carries `merchant_ref`,
     * `reference_salt` and (newer APIs) `merchant_ref_verified`, taken from the verified answer (never
     * from the event body).
     *
     * `payment.duplicate` is NEVER confirmed (reason DUPLICATE_PAYMENT): a second payment of a paid order. With
     * `duplicate` (checked with the API, recover's `duplicates` entry): record it once, on its `refund_reference`, as a
     * refund due - apart from sales, never fulfilled.
     *
     * @return array{confirmed: bool, event_id: string, type: string, dedupe_key?: string, reason?: string, payment?: array<string, mixed>, subscriber?: array<string, mixed>, merchant_ref?: string, merchant_ref_verified?: bool, reference_salt?: string, duplicate?: array<string, mixed>, detail?: string}
     */
    public function handleNotification(string|array $notification, array $expect): array
    {
        $reference = is_string($expect['reference'] ?? null) ? strtolower($expect['reference']) : '';
        $linkId = is_string($expect['link_id'] ?? null) ? strtolower($expect['link_id']) : '';
        if ($reference === '' && $linkId === '') {
            throw new \InvalidArgumentException('handleNotification needs reference or link_id in $expect');
        }
        // A malformed id would match too much ('0x' is a prefix of every reference).
        if (($reference !== '' && preg_match('/^0x[0-9a-f]{64}$/', $reference) !== 1) || ($linkId !== '' && preg_match('/^0x[0-9a-f]{32}$/', $linkId) !== 1)) {
            throw new \InvalidArgumentException('reference must be the 32-byte reference from createPayment, link_id the 16-byte link id');
        }
        if (isset($expect['signature'])) {
            if (!is_string($notification)) {
                throw new \InvalidArgumentException('signature needs the raw body as a string');
            }
            try {
                $this->verifyWebhook($notification, (string) $expect['signature'], array_intersect_key($expect, ['keys' => 1, 'tolerance_sec' => 1]));
            } catch (P2FluxException $e) {
                if ($e->action !== 'INVALID_REQUEST') {
                    throw $e;
                }

                return ['confirmed' => false, 'event_id' => '', 'type' => '', 'reason' => $e->status];
            }
        }
        $event = is_string($notification) ? json_decode($notification, true) : $notification;
        if (!is_array($event)) {
            return ['confirmed' => false, 'event_id' => '', 'type' => '', 'reason' => 'MALFORMED'];
        }
        $eventId = is_string($event['id'] ?? null) ? $event['id'] : '';
        $type = is_string($event['type'] ?? null) ? $event['type'] : '';
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $no = static fn (string $reason, array $extra = []): array => ['confirmed' => false, 'event_id' => $eventId, 'type' => $type, 'reason' => $reason] + $extra;
        $ours = static fn (mixed $ref): bool => is_string($ref) && preg_match('/^0x[0-9a-f]{64}$/', strtolower($ref)) === 1
            && ($reference !== '' ? strtolower($ref) === $reference : str_starts_with(strtolower($ref), $linkId));
        // An answer about the request (a bad intent, an unknown link) is a verdict; the API being unreachable is not.
        $asked = static function (callable $work) use ($no): array {
            try {
                return ['ok' => $work()];
            } catch (P2FluxException $e) {
                if ($e->action === 'INVALID_REQUEST') {
                    return ['no' => $no($e->status)];
                }
                throw $e;
            }
        };

        if ($type === 'payment.paid') {
            // A Tron payment names its transaction `tx_id`.
            $tx = $data['tx_hash'] ?? $data['tx_id'] ?? null;
            if (!is_string($data['intent'] ?? null) && is_string($tx) && is_string($data['link_id'] ?? null)) {
                return $this->linkLegNotification($eventId, $data, $tx, $expect, $linkId, $no, $asked);
            }
            if (!is_string($data['intent'] ?? null) || !is_string($tx)) {
                return $no('MALFORMED');
            }
            /* A Tron link's payment has a random reference: the link id is inside its intent (`link`). Read here (not
             * trusted), and trusted below only once the Tron API verified that intent, which checks the intent's MAC. */
            $intent = $data['intent'];
            $intentRef = strtolower(self::intentReference($intent));
            $tronLink = $reference === '' && self::isTronToken($intent);
            $linkOf = self::tokenPayload($intent)['link'] ?? null;
            $mine = static fn (mixed $ref): bool => $tronLink
                ? preg_match('/^0x[0-9a-f]{64}$/D', $intentRef) === 1 && is_string($ref) && strtolower($ref) === $intentRef
                    && is_string($linkOf) && strtolower($linkOf) === $linkId
                : $ours($ref);
            // Read (not trusted) locally: an intent for another order is refused without spending an API call.
            if (!$mine($data['reference'] ?? null) || !$mine($intentRef)) {
                return $no('NOT_YOUR_ORDER');
            }
            $answer = $asked(fn () => $this->verifyPayment($intent, $tx));
            if (isset($answer['no'])) {
                return $answer['no'];
            }
            $verdict = $answer['ok'];
            if (($verdict['valid'] ?? false) !== true) {
                $code = is_string($verdict['code'] ?? null) ? $verdict['code'] : 'INTERNAL_ERROR';
                $action = self::ACTIONS[$code] ?? 'RETRY_LATER';
                // Not final yet (still confirming, RPC trouble): thrown, so the endpoint answers 5xx and it comes again.
                if ($action === 'WAIT' || $action === 'RETRY_LATER') {
                    throw new P2FluxException($code, $action, $verdict);
                }

                return $no($code, ['payment' => $verdict]);
            }
            // The reference that counts is the API's, from the verdict - not the one in the notification.
            if (!$mine($verdict['reference'] ?? null)) {
                return $no('NOT_YOUR_ORDER', ['payment' => $verdict]);
            }

            return ['confirmed' => true, 'event_id' => $eventId, 'type' => $type,
                'dedupe_key' => strtolower((string) $verdict['reference']) . ':' . strtolower((string) ($verdict['tx_hash'] ?? '')), 'payment' => $verdict]
                + array_filter(['merchant_ref' => $verdict['merchant_ref'] ?? null, 'reference_salt' => $verdict['reference_salt'] ?? null], 'is_string')
                + array_filter(['merchant_ref_verified' => $verdict['merchant_ref_verified'] ?? null], 'is_bool');
        }

        if ($type === 'subscription.charged' || $type === 'subscription.updated' || $type === 'subscription.held') {
            /* Only payment links' subscription events are answered here. A direct Tron subscription also announces
             * period 0 as `subscription.charged` (no link_id): nothing to confirm - use status() / charge(). */
            if (!is_string($data['link_id'] ?? null)) {
                return $no('UNKNOWN_EVENT');
            }
            $manage = (string) ($expect['manage'] ?? '');
            if ($manage === '' || $linkId === '') {
                throw new \InvalidArgumentException("subscription events need link_id and manage (the link's manage token) in \$expect");
            }
            if ((is_string($data['link_id'] ?? null) ? strtolower($data['link_id']) : '') !== $linkId) {
                return $no('NOT_YOUR_ORDER');
            }
            $period = $data['period_index'] ?? null;
            if ($type === 'subscription.charged' && (!is_int($period) || $period < 0)) {
                return $no('MALFORMED');
            }
            $answer = $asked(fn () => $this->paymentLinkStatus(['manage' => $manage]));
            if (isset($answer['no'])) {
                return $answer['no'];
            }
            $status = $answer['ok'];
            if ((is_string($status['id'] ?? null) ? strtolower($status['id']) : '') !== $linkId) {
                return $no('NOT_YOUR_ORDER');
            }
            foreach ($status['subscribers'] ?? [] as $subscriber) {
                $id = is_string($subscriber['subscription_id'] ?? null) ? strtolower($subscriber['subscription_id']) : '';
                if ($id === '' || $id !== (is_string($data['subscription_id'] ?? null) ? strtolower($data['subscription_id']) : '')) {
                    continue;
                }
                if ($type === 'subscription.updated') {
                    return ['confirmed' => true, 'event_id' => $eventId, 'type' => $type, 'subscriber' => $subscriber];
                }
                /* Tron: this period's renewal is on hold (`reason` NETWORK_FEE_HIGH, ...), nothing was sent. The subscriber
                 * is the API's; the reason is the event's own word, a hint to show, never a reason to stop billing. */
                if ($type === 'subscription.held') {
                    return ['confirmed' => true, 'event_id' => $eventId, 'type' => $type, 'subscriber' => $subscriber]
                        + (is_string($data['reason'] ?? null) ? ['held_reason' => $data['reason']] : []);
                }
                /* Only the subscriber's latest collected period: an older one (or one skipped and never
                 * paid) is not something to grant now - a newer charge event covers the subscription. */
                $last = is_int($subscriber['last_period'] ?? null) ? $subscriber['last_period'] : -1;
                if ($period !== $last) {
                    return $no($period < $last ? 'NOT_CURRENT' : 'NOT_CHARGED', ['subscriber' => $subscriber]);
                }

                return ['confirmed' => true, 'event_id' => $eventId, 'type' => $type, 'dedupe_key' => "{$id}:{$last}", 'subscriber' => $subscriber];
            }

            return $no('NOT_FOUND');
        }

        /*
         * `payment.duplicate` (opt-in `notify_duplicates`): another final payment of an order that is already paid. NEVER
         * a payment: never confirmed, nothing to fulfil. For an intent the API is asked again (recoverPayment) and the
         * duplicate is returned only when its answer lists that same transaction - money to refund by its
         * refund_reference. A link's duplicate is a hint (its view has no duplicates list): reconcile with paymentLinkStatus.
         */
        if ($type === 'payment.duplicate') {
            $tx = $data['tx_hash'] ?? $data['tx_id'] ?? null;
            $bare = static fn (mixed $id): string => is_string($id) ? strtolower(self::bareTx($id)) : '';
            if (is_string($data['intent'] ?? null) && is_string($tx)) {
                if (!$ours($data['reference'] ?? null) || !$ours(self::intentReference($data['intent']))) {
                    return $no('NOT_YOUR_ORDER');
                }
                $answer = $asked(fn () => $this->recoverPayment($data['intent']));
                if (isset($answer['no'])) {
                    return $answer['no'];
                }
                $recovered = $answer['ok'];
                foreach (is_array($recovered['duplicates'] ?? null) ? $recovered['duplicates'] : [] as $duplicate) {
                    if (is_array($duplicate) && preg_match('/^[0-9a-f]{64}$/', $bare($tx)) === 1 && $bare($duplicate['tx_id'] ?? null) === $bare($tx)) {
                        return $no('DUPLICATE_PAYMENT', ['duplicate' => $duplicate]);
                    }
                }
                // The other network could not be read just now: thrown, so the endpoint answers 5xx and it comes again.
                if (($recovered['duplicates_incomplete'] ?? false) === true) {
                    throw new P2FluxException('RPC_ERROR', 'RETRY_LATER', $recovered, 'the other network could not be read just now');
                }

                return $no('NOT_FOUND');
            }
            if (is_string($data['link_id'] ?? null) && is_string($tx)) {
                if ($linkId === '' || strtolower($data['link_id']) !== $linkId) {
                    return $no('NOT_YOUR_ORDER');
                }

                return $no('DUPLICATE_PAYMENT', ['detail' => 'A second payment through your link: never fulfil for it. Answer 2xx: it is money to refund (the event names its network, transaction and refund_reference); reconcile with paymentLinkStatus([\'manage\' => ...]).']);
            }

            return $no('MALFORMED');
        }

        return $no('UNKNOWN_EVENT');
    }

    /**
     * `payment.paid` for a payment link's payment on the link's OTHER network: a Base link with `tron_recipient` paid
     * on Tron, or a Tron link with a Base wallet paid on Base. These events name no intent (core b03749d
     * services/webhooks.ts tronLegs, e209537 apps/api-tron/src/webhooks.ts), so there is nothing to verify the
     * transaction against. An invoice (`once`) is confirmed from the link's manage view instead: both APIs show
     * there only its one decided payment, final on either network. A reusable link's view lists the other
     * network's payments without saying whether they are final, so that is not proof: NEEDS_LINK_STATUS.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $expect
     * @return array<string, mixed>
     */
    private function linkLegNotification(string $eventId, array $data, string $tx, array $expect, string $linkId, \Closure $no, \Closure $asked): array
    {
        $reference = is_string($data['reference'] ?? null) ? strtolower($data['reference']) : '';
        if ($linkId === '' || strtolower((string) $data['link_id']) !== $linkId || preg_match('/^0x[0-9a-f]{64}$/D', $reference) !== 1) {
            return $no('NOT_YOUR_ORDER');
        }
        $needs = static fn (string $why): array => $no('NEEDS_LINK_STATUS', ['detail' => $why
            . ' Answer 2xx and reconcile with paymentLinkStatus([\'manage\' => ...]); this event names no intent to verify.']);
        $manage = is_string($expect['manage'] ?? null) ? $expect['manage'] : '';
        if ($manage === '') {
            return $needs('A payment on the link\'s other network: pass the link\'s manage token as $expect[\'manage\'].');
        }
        $answer = $asked(fn () => $this->paymentLinkStatus(['manage' => $manage]));
        if (isset($answer['no'])) {
            return $answer['no'];
        }
        $status = $answer['ok'];
        if ((is_string($status['id'] ?? null) ? strtolower($status['id']) : '') !== $linkId) {
            return $no('NOT_YOUR_ORDER');
        }
        $eventNetwork = ($data['network'] ?? null) === 'tron' ? 'tron' : 'base';
        $linkNetwork = ($status['network'] ?? null) === 'tron' ? 'tron' : 'base';
        if ($eventNetwork === $linkNetwork || ($status['kind'] ?? null) !== 'once') {
            return $needs('Only an invoice link paid on its other network can be confirmed from the link view.');
        }
        $payment = ($status['paid'] ?? null) === true && is_array($status['payment'] ?? null) ? $status['payment'] : null;
        // Announced only once decided: not paid in the view yet is a moment's lag - thrown, so it comes again.
        if ($payment === null) {
            throw new P2FluxException('PAYMENT_NOT_FOUND', 'RETRY_LATER', $status);
        }
        $hash = static fn (mixed $id): string => is_string($id) ? '0x' . strtolower(self::bareTx($id)) : '';
        if ($hash($payment['tx_hash'] ?? $payment['tx_id'] ?? null) !== $hash($tx) || strtolower((string) ($payment['reference'] ?? '')) !== $reference) {
            return $no('NOT_YOUR_ORDER', ['payment' => $payment]);
        }

        return ['confirmed' => true, 'event_id' => $eventId, 'type' => 'payment.paid', 'dedupe_key' => $reference . ':' . $hash($tx), 'payment' => $payment + ['network' => $eventNetwork]]
            + array_filter(['merchant_ref' => $status['merchant_ref'] ?? null], 'is_string')
            + array_filter(['merchant_ref_verified' => $status['merchant_ref_verified'] ?? null], 'is_bool');
    }

    /**
     * Answer a `subscription.created` webhook: the buyer signed the subscription you set up with
     * createSubscription([... 'notify_url' => ...]). Pass the RAW body, the `p2flux-signature` header and the
     * `salt` createSubscription() returned for the setup you are waiting on.
     *
     * Confirmed means: signed by P2Flux, for exactly that setup (salt), and the API itself reads the same
     * terms out of the reference. `subscription` is then the reference charge() needs: store it and collect
     * the first payment, idempotently on `dedupe_key` (the subscription id - the same subscription can be
     * announced twice, the second time with `allowance_ready` true).
     * The salt is what makes it yours: anyone can create a setup naming your wallet, your webhook and one of
     * your order numbers at a lower price, so never act on `merchant_ref` alone.
     * `allowance_ready` false is not "do not charge": try, and retry later on INSUFFICIENT_ALLOWANCE.
     *
     * Not confirmed (`confirmed => false`, with `reason`): answer 2xx and do nothing for NOT_YOUR_SETUP,
     * TERMS_MISMATCH, UNKNOWN_EVENT and MALFORMED; answer 4xx/5xx for WEBHOOK_SIGNATURE_INVALID / WEBHOOK_TOO_OLD.
     * Throws P2FluxException when the API cannot be asked right now: answer 5xx, P2Flux sends it again.
     *
     * @param array{salt: string, recipient?: string, tron_recipient?: string, amount_units?: string, period?: int, keys?: array<string, string>, tolerance_sec?: int} $expect
     * @return array{confirmed: bool, event_id: string, type: string, reason?: string, dedupe_key?: string, subscription?: string, subscription_id?: string, payer?: string, allowance?: string, allowance_ready?: bool, merchant_ref?: string}
     */
    public function handleSubscriptionCreated(string $rawBody, string $signature, array $expect): array
    {
        $salt = is_string($expect['salt'] ?? null) ? $expect['salt'] : '';
        /* Base salts are decimal; Tron salts are 32 bytes of hex, accepted only for a Tron event (its capability is
         * `p2ts1`), so a Base call with a hex salt throws exactly as before. Read unverified, only to pick the rule. */
        $peek = json_decode($rawBody, true);
        $tronEvent = self::isTronToken(is_array($peek) && is_array($peek['data'] ?? null) ? ($peek['data']['subscription'] ?? null) : null);
        if ($salt === '' || (preg_match('/^\d{1,78}$/', $salt) !== 1 && !($tronEvent && preg_match('/^0x[0-9a-fA-F]{64}$/D', $salt) === 1))) {
            throw new \InvalidArgumentException('handleSubscriptionCreated needs the salt createSubscription() returned');
        }
        $salt = strtolower($salt);
        try {
            $this->verifyWebhook($rawBody, $signature, array_intersect_key($expect, ['keys' => 1, 'tolerance_sec' => 1, 'now' => 1]));
        } catch (P2FluxException $e) {
            if ($e->action !== 'INVALID_REQUEST') {
                throw $e;
            }

            return ['confirmed' => false, 'event_id' => '', 'type' => '', 'reason' => $e->status];
        }
        $event = json_decode($rawBody, true);
        $eventId = is_array($event) && is_string($event['id'] ?? null) ? $event['id'] : '';
        $type = is_array($event) && is_string($event['type'] ?? null) ? $event['type'] : '';
        $data = is_array($event) && is_array($event['data'] ?? null) ? $event['data'] : [];
        $no = static fn (string $reason): array => ['confirmed' => false, 'event_id' => $eventId, 'type' => $type, 'reason' => $reason];
        if ($type !== 'subscription.created') {
            return $no('UNKNOWN_EVENT');
        }
        /* A Tron event carries no salt of its own: it is inside the capability (`p2ts1`), read locally first and
         * trusted only once the Tron API accepted that capability as its own (the status call below). */
        $tron = self::isTronToken($data['subscription'] ?? null);
        $capability = $tron ? self::tokenPayload($data['subscription']) : [];
        $eventSalt = $tron ? ($capability['salt'] ?? null) : ($data['salt'] ?? null);
        /* P2F-DUAL-SUB-001: the Tron signup of a dual Base setup. Its Tron salt is derived from the Base salt you stored, so
         * the capability itself proves which Base setup it came from - checked here, never taken from the event. */
        $dualSalt = null;
        if ($tron && preg_match('/^\d{1,78}$/', $salt) === 1) {
            if (!class_exists(Keccak::class)) {
                require_once __DIR__ . '/Keccak.php';
            }
            $dualSalt = Keccak::hash256('p2flux.dual-sub.tron:' . $salt);
            if (is_string($eventSalt) && hash_equals($dualSalt, strtolower($eventSalt))) {
                $eventSalt = $salt;
            }
        }
        if (!is_string($data['subscription'] ?? null) || !is_string($data['subscription_id'] ?? null) || !is_string($eventSalt)) {
            return $no('MALFORMED');
        }
        // Read locally first: an event for somebody else's setup costs no API call.
        if (!hash_equals($salt, strtolower($eventSalt))) {
            return $no('NOT_YOUR_SETUP');
        }
        /* A second subscription of one direct Tron setup (H): signed by P2Flux, so `duplicate_of` is the API's word (no
         * status call needed). Not confirmed - no capability handed over, nothing to activate - but named, so its first
         * payment gets refunded: its transactions and amounts are in subscriptionBySetup($setup) - the original's
         * `first_charge`, the duplicate's `duplicates[].first_charge` (`net` = what was received). */
        if (is_string($data['duplicate_of'] ?? null)) {
            return $no('DUPLICATE_SETUP_USE') + [
                'subscription_id' => strtolower($data['subscription_id']),
                'duplicate_of' => strtolower($data['duplicate_of']),
                'payer' => $tron ? (string) ($data['payer'] ?? '') : strtolower((string) ($data['payer'] ?? '')),
                'network' => $tron ? 'tron' : 'base',
            ] + (is_array($data['duplicate'] ?? null) ? ['duplicate' => $data['duplicate']] : []);
        }
        // The reference is the API's own token: what IT says the terms are is what a charge will collect.
        try {
            $state = $this->status($data['subscription']);
            $terms = $tron
                ? ['salt' => $capability['salt'], 'recipient' => $state['recipient'] ?? null, 'amount_units' => $capability['amount'] ?? null, 'period' => $capability['period'] ?? null]
                : ($state['terms'] ?? null);
        } catch (P2FluxException $e) {
            if ($e->action === 'INVALID_REQUEST') {
                return $no($e->status);
            }
            throw $e;
        }
        if (!is_array($terms) || !hash_equals($dualSalt ?? $salt, strtolower((string) ($terms['salt'] ?? '')))) {
            return $no('NOT_YOUR_SETUP');
        }
        $same = static fn (string $key, mixed $want): bool => $want === null || strtolower((string) ($terms[$key] ?? '')) === strtolower((string) $want);
        // A Tron signup of a dual setup is paid to your Tron wallet: checked against `tron_recipient` (exactly: base58 is case-sensitive).
        $recipientOk = $dualSalt !== null
            ? (!is_string($expect['tron_recipient'] ?? null) || (string) ($terms['recipient'] ?? '') === $expect['tron_recipient'])
            : $same('recipient', $expect['recipient'] ?? null);
        if (!$recipientOk || !$same('amount_units', $expect['amount_units'] ?? null) || !$same('period', $expect['period'] ?? null)) {
            return $no('TERMS_MISMATCH');
        }

        return [
            'confirmed' => true,
            'event_id' => $eventId,
            'type' => $type,
            'dedupe_key' => strtolower($data['subscription_id']),
            'subscription' => $data['subscription'],
            'subscription_id' => strtolower($data['subscription_id']),
            // A base58 address is case-sensitive: only a Base one is lowercased.
            'payer' => $tron ? (string) ($data['payer'] ?? '') : strtolower((string) ($data['payer'] ?? '')),
            'allowance' => is_string($data['allowance'] ?? null) ? $data['allowance'] : 'unconfirmed',
            'allowance_ready' => ($data['allowance_ready'] ?? false) === true,
        ] + (is_string($data['merchant_ref'] ?? null) ? ['merchant_ref' => $data['merchant_ref']] : [])
            + ($tron ? ['network' => 'tron'] : []);
    }

    /** "Collect now" for one subscriber of your subscription link. Same answers as charge(); never throws. */
    public function collectPaymentLink(string $manage, string $subscriptionId): ChargeResult
    {
        if (self::isTronToken($manage)) {
            return $this->tronApiUrl === ''
                ? ChargeResult::fromArray(self::notConfigured(), 'tron')
                : $this->tronCharge('/v1/links/collect', ['manage' => $manage, 'subscription_id' => $subscriptionId]);
        }
        try {
            [, $body] = $this->post('/v1/links/collect', ['manage' => $manage, 'subscription_id' => $subscriptionId]);
        } catch (P2FluxException $e) {
            return ChargeResult::fromArray(['status' => 'NETWORK_ERROR'] + $e->raw);
        }

        return ChargeResult::fromArray($body);
    }

    /**
     * Stop automatic collection for one subscriber (collectPaymentLink resumes it). Only the buyer's
     * wallet can revoke the permission on chain.
     *
     * @return array{subscription_id: string, state: string}
     */
    public function stopPaymentLink(string $manage, string $subscriptionId): array
    {
        if (self::isTronToken($manage)) {
            return $this->tronCall('/v1/links/stop', ['manage' => $manage, 'subscription_id' => $subscriptionId]);
        }
        [$httpStatus, $body] = $this->post('/v1/links/stop', ['manage' => $manage, 'subscription_id' => $subscriptionId]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Current state, read straight from the chain. Use it to reconcile after downtime.
     *
     * @return array{
     *     terms: array{salt: string, amount_units: string, recipient: string, period: int, ...},
     *     due?: bool,
     *     charged_this_period?: bool,
     *     period_index?: int,
     *     next_period_at?: string,
     *     revoked?: bool,
     *     ...
     * }
     */
    public function status(string $subscriptionRef): array
    {
        if (self::isTronToken($subscriptionRef)) {
            return self::tronStatus($this->tronCall('/v1/subscriptions/status', ['subscription' => $subscriptionRef]));
        }
        [$httpStatus, $body] = $this->post('/v1/subscriptions/status', ['subscription' => $subscriptionRef]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Calldata that cancels this one subscription. Only the customer's wallet can send it -
     * P2Flux cannot revoke wallet authority and does not pretend to.
     *
     * @return array<string, mixed>
     */
    public function prepareSubscriptionCancellation(string $subscriptionRef): array
    {
        // Tron: the recurring contract's `revoke(auth)` call; `to` is the contract (base58), `description` its function.
        if (self::isTronToken($subscriptionRef)) {
            $body = $this->tronCall('/v1/subscriptions/revoke/prepare', ['subscription' => $subscriptionRef]);

            return $body + [
                'chain_id' => self::tokenPayload($subscriptionRef)['chain'] ?? null,
                'to' => $body['contract'] ?? null,
                'description' => $body['function'] ?? null,
                'network' => 'tron',
            ];
        }
        [$httpStatus, $body] = $this->post('/v1/subscriptions/revoke/prepare', ['subscription' => $subscriptionRef]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * What P2Flux did with the webhooks of one payment (`['intent' => ...]`) or one payment link
     * (`['manage' => ...]`): every event, every attempt's time, HTTP status (0 = no answer) and
     * duration, and when the next try is due. Kept 7 days; no bodies, no URLs.
     *
     * @param array{intent?: string, manage?: string} $token
     * @return array{events: list<array{id: string, type: string, created_at: int, attempts: list<array{at: int, status: int, duration_ms: int}>, next_at: int|null, outcome: string}>, ...}
     */
    public function webhookDeliveries(array $token): array
    {
        if (self::isTronToken($token['intent'] ?? $token['manage'] ?? null)) {
            return $this->tronCall('/v1/webhooks/deliveries', $token);
        }
        [$httpStatus, $body] = $this->post('/v1/webhooks/deliveries', $token);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * "Retry now" for one webhook event that is still pending (see webhookDeliveries()): P2Flux sends
     * it at once instead of at its next scheduled try. At most 3 times per event per hour.
     *
     * @param array{intent?: string, manage?: string} $token
     * @return array<string, mixed>
     */
    public function redeliverWebhook(array $token, string $eventId): array
    {
        if (self::isTronToken($token['intent'] ?? $token['manage'] ?? null)) {
            return $this->tronCall('/v1/webhooks/redeliver', $token + ['event_id' => $eventId]);
        }
        [$httpStatus, $body] = $this->post('/v1/webhooks/redeliver', $token + ['event_id' => $eventId]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Calldata that removes the token allowance entirely - stops every P2Flux subscription paid
     * in that token from this wallet. `$contractVersion` 2 removes the allowance given to RecurringV2
     * instead (v2 subscriptions); the answer then names it as `spender`, with `contract_version`.
     *
     * @param 1|2|null $contractVersion
     * @return array<string, mixed>
     */
    public function prepareAllowanceRevocation(?int $contractVersion = null): array
    {
        $payload = $contractVersion === null ? [] : ['contract_version' => $contractVersion];
        [$httpStatus, $body] = $this->post('/v1/allowances/revoke/prepare', $payload);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * The one read with no body. Sent through the same transport as everything else, so a host that
     * injects its own HTTP client keeps one place to configure.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function get(string $path): array
    {
        return $this->post($path, []);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function post(string $path, array $payload): array
    {
        return $this->send($this->apiUrl, $path, $payload);
    }

    /**
     * One request to the Base API ($root = apiUrl) or the Tron API. POST is sent exactly as before; only a
     * GET adds arguments (the headers, then 'GET'), so an old three-argument transport never sees a change.
     *
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function send(string $root, string $path, array $payload, string $method = 'POST'): array
    {
        if ($this->transport !== null) {
            /* Old transports take three arguments; the headers are passed only when there are some. */
            [$httpStatus, $body] = $method === 'GET'
                ? ($this->transport)($root . $path, $payload, $this->timeout, $this->limitHeaders, 'GET')
                : ($this->limitHeaders === []
                    ? ($this->transport)($root . $path, $payload, $this->timeout)
                    : ($this->transport)($root . $path, $payload, $this->timeout, $this->limitHeaders));

            return [(int) $httpStatus, is_array($body) ? $body : []];
        }

        if (!class_exists(CurlTransport::class)) {
            throw new P2FluxException(
                'NETWORK_ERROR',
                'RETRY_LATER',
                ['detail' => 'no transport: pass one, or load P2Flux\\CurlTransport']
            );
        }

        return (self::$defaultTransport ??= new CurlTransport($this->timeout))($root . $path, $payload, $this->timeout, $this->limitHeaders, $method);
    }

    // --- USDT on Tron ----------------------------------------------------------------------------

    /**
     * Tron: the merchant's own look at a subscription its buyer registered through its setup - `pending` until
     * the buyer paid period 0, then `active` with `subscription`, the capability charge() renews with. For a
     * buyer who closed the tab before your page heard of it. Needs a merchantToken for the receiving wallet
     * (or a partner key). Base has no such call: its capability comes from the checkout or the webhook.
     *
     * @param array{subscription_id: string, network: 'tron'} $input
     * @return array{network: 'tron', subscription_id: string, state: 'pending'|'active', subscription?: string, next_charge_at?: int, merchant_ref?: string, ...}
     */
    public function subscriptionRegistered(array $input): array
    {
        if (($input['network'] ?? null) !== 'tron') {
            throw new \InvalidArgumentException("subscriptionRegistered is a Tron call: pass 'network' => 'tron'");
        }

        return $this->tronCall('/v1/subscriptions/registered', ['subscription_id' => (string) ($input['subscription_id'] ?? '')]) + ['network' => 'tron'];
    }

    /**
     * Tron: what became of a direct subscription setup, by its setup token - read only, no merchant token needed,
     * also after the token expired. For a cron that missed `subscription.created` (closed tab, site down): mark the
     * signup paid only when `subscribed` (period 0 paid AND confirmed) and no `duplicate_of`; period 0 is
     * `first_charge`. It never returns the capability: get that with redeliverSubscriptionCreated() or
     * subscriptionRegistered() (merchant token). `duplicates`: other subscriptions of the same setup - refund their
     * first payment by hand, never activate them. `payer` only with a merchant token (or partner key). Records are
     * kept 7 days unpaid, 30 days after you fetched an active one (else until its terms end); then `state` 'unknown'.
     * Dual setup: its Tron token or the Base setup token (`p2setup2.`) itself - both ask about its Tron subscription.
     *
     * @return array{network: 'tron', subscribed: bool, state: 'none'|'pending'|'active'|'ended'|'unknown', setup_expires_at: int, subscription_id?: string, payer?: string, start?: int, next_charge_at?: int, first_charge?: array<string, string>|null, duplicate_of?: string, duplicates?: list<array<string, mixed>>, merchant_ref?: string, merchant_ref_verified?: bool, ...}
     */
    public function subscriptionBySetup(string $setup): array
    {
        // A dual setup's Base token (p2setup2.) too: the Tron API answers for its Tron side.
        if (!self::isTronToken($setup) && !str_starts_with($setup, 'p2setup2.')) {
            throw new \InvalidArgumentException('subscriptionBySetup is a Tron call: pass a Tron setup token (p2tsetup1.) or the Base token of a dual setup (p2setup2.)');
        }

        return $this->tronCall('/v1/subscriptions/by-setup', ['setup' => $setup]) + ['network' => 'tron'];
    }

    /**
     * Tron: send the setup's `subscription.created` again - the SAME event (same id, subscription and capability),
     * also after its retries ran out; never a new subscription. Needs this client's merchantToken for the receiving
     * wallet (or a partner key). Refused: EXCHANGE_NOT_SELLER (reason MERCHANT_TOKEN_REQUIRED), PERMISSION_NOT_FOUND
     * (reason NOT_SUBSCRIBED: nothing paid and confirmed yet), INVALID_REQUEST (reason NO_NOTIFY_URL), RATE_LIMITED
     * (3 an hour per subscription). Answer the event with handleSubscriptionCreated(). Dual setup: its Tron token or
     * the Base setup token (`p2setup2.`) - the event of its Tron subscription.
     *
     * @return array{network: 'tron', subscription_id: string, event_id: string, queued: bool}
     */
    public function redeliverSubscriptionCreated(string $setup): array
    {
        // A dual setup's Base token (p2setup2.) too: the Tron API answers for its Tron side.
        if (!self::isTronToken($setup) && !str_starts_with($setup, 'p2setup2.')) {
            throw new \InvalidArgumentException('redeliverSubscriptionCreated is a Tron call: pass a Tron setup token (p2tsetup1.) or the Base token of a dual setup (p2setup2.)');
        }

        return $this->tronCall('/v1/subscriptions/redeliver', ['setup' => $setup]) + ['network' => 'tron'];
    }

    /**
     * The open refund behind a REFUND_IN_PROGRESS from prepareRefund(), else null. A repeat of the SAME amount
     * answers the same refund token instead (no exception); another amount gets this. Show it to the admin (amount,
     * expiry, whether a page reserved it) - never prepare a second refund around it.
     *
     * @return array{reason?: string, refund_amount_units?: string, expires_at?: int, reserved: bool, reconcile_after?: int, refund_tx_id?: string, raw: array<string, mixed>}|null
     */
    public static function refundInProgress(\Throwable $e): ?array
    {
        if (!$e instanceof P2FluxException || $e->status !== 'REFUND_IN_PROGRESS') {
            return null;
        }
        $r = $e->raw;
        $tx = $r['refund_tx_id'] ?? $r['refund_tx_hash'] ?? null;

        return array_filter([
            'reason' => is_string($r['reason'] ?? null) ? $r['reason'] : null,
            'refund_amount_units' => is_string($r['refund_amount_units'] ?? null) ? $r['refund_amount_units'] : null,
            'expires_at' => is_int($r['expires_at'] ?? null) ? $r['expires_at'] : null,
            'reconcile_after' => is_int($r['reconcile_after'] ?? null) ? $r['reconcile_after'] : null,
            'refund_tx_id' => is_string($tx) ? $tx : null,
        ], static fn ($v): bool => $v !== null) + ['reserved' => ($r['reserved'] ?? false) === true, 'raw' => $r];
    }

    /**
     * The Tron API itself, for what this client does not wrap (GasFree, push fee, energy, a self-hosted Tron
     * checkout's finalize): POST `$path` (e.g. '/v1/subscriptions/finalize') and get the body, or a
     * P2FluxException as every other call throws. TRON_NOT_CONFIGURED when this apiUrl has no Tron API.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function tronPost(string $path, array $body = []): array
    {
        // A path only: no host, no `..`, no `//` - the merchant token and partner key go wherever the URL points.
        if (preg_match('~^/v1(/[a-z0-9_-]+)+$~D', $path) !== 1) {
            throw new \InvalidArgumentException("tronPost needs an API path such as '/v1/subscriptions/finalize'");
        }

        return $this->tronCall($path, $body);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function tronSend(string $path, array $payload, string $method = 'POST'): array
    {
        if ($this->tronApiUrl === '') {
            throw new P2FluxException('TRON_NOT_CONFIGURED', 'INVALID_REQUEST', self::notConfigured());
        }
        $this->requireTransport($method);

        return $this->send($this->tronApiUrl, $path, $payload, $method);
    }

    /**
     * A Tron call through a custom transport that would silently drop what it needs - the merchant token / partner
     * key headers (4th argument) or the GET method (5th) - is refused before anything is sent: TRANSPORT_TOO_OLD.
     * Base calls never check this; they are sent exactly as before.
     */
    private function requireTransport(string $method): void
    {
        $needs = $method === 'GET' ? 5 : ($this->limitHeaders !== [] ? 4 : 0);
        if ($needs === 0 || $this->transport === null) {
            return;
        }
        if ($this->transportArity === null) {
            $f = new \ReflectionFunction(\Closure::fromCallable($this->transport));
            $this->transportArity = $f->isVariadic() ? PHP_INT_MAX : $f->getNumberOfParameters();
        }
        if ($this->transportArity >= $needs) {
            return;
        }
        $names = array_slice(['$url', '$payload', '$timeout', '$headers', '$method'], $this->transportArity, $needs - $this->transportArity);
        $detail = 'the transport takes ' . $this->transportArity . ' arguments; this Tron call also needs ' . implode(' and ', $names)
            . ': accept ($url, $payload, $timeout, $headers, $method) and send them (WordPress: wp_remote_request with headers and method)';
        throw new P2FluxException('TRANSPORT_TOO_OLD', 'INVALID_REQUEST', ['error' => 'TRANSPORT_TOO_OLD', 'action' => 'INVALID_REQUEST', 'detail' => $detail], 'TRANSPORT_TOO_OLD: ' . $detail);
    }

    /**
     * As every throwing call: the body, or P2FluxException (a code this SDK does not know keeps the Tron API's action).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function tronCall(string $path, array $payload, string $method = 'POST'): array
    {
        [$httpStatus, $body] = $this->tronSend($path, $payload, $method);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /** A Tron charge or "collect now": charge()'s rules (never throws; unreachable is NETWORK_ERROR). */
    private function tronCharge(string $path, array $payload): ChargeResult
    {
        try {
            [, $body] = $this->tronSend($path, $payload);
        } catch (P2FluxException $e) {
            // A transport refused here is not an outage: its own code, never "retry later".
            return ChargeResult::fromArray($e->status === 'TRANSPORT_TOO_OLD' ? $e->raw : ['status' => 'NETWORK_ERROR'] + $e->raw, 'tron');
        }

        return ChargeResult::fromArray($body, 'tron');
    }

    /* The Tron recurring contract (base58): the Tron setup answer does not name it, capabilities does. A failed
     * ask leaves `contract` '' (asked again next time) rather than failing the subscription. */
    private function tronSubscriptionContract(): string
    {
        if ($this->tronContract === null) {
            try {
                $contract = $this->capabilities('tron')['operations']['subscription']['contract'] ?? null;
            } catch (P2FluxException) {
                return '';
            }
            if (!is_string($contract) || $contract === '') {
                return '';
            }
            $this->tronContract = $contract;
        }

        return $this->tronContract;
    }

    /**
     * The Tron status answer (periods as numbers: current_period, last_charged_period, next_charge_at unix
     * seconds) with Base's keys added. It has no start, but next_charge_at = start + (last + 1) * period, so
     * the current period's bounds follow from the API's own numbers; before the first period they are null.
     * Tron states only whether the allowance covers one renewal now (`allowance_ok`), never "unlimited".
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function tronStatus(array $body): array
    {
        $current = is_int($body['current_period'] ?? null) ? $body['current_period'] : -1;
        $last = is_int($body['last_charged_period'] ?? null) ? $body['last_charged_period'] : -1;
        $period = is_int($body['period'] ?? null) ? $body['period'] : 0;
        $next = is_int($body['next_charge_at'] ?? null) ? $body['next_charge_at'] : null;
        $iso = static fn (int $t): string => gmdate('Y-m-d\TH:i:s.000\Z', $t);
        $start = $next !== null && $period > 0 ? $next - ($last + 1) * $period : null;

        return $body + [
            'active' => ($body['revoked'] ?? false) !== true && ($body['ended'] ?? false) !== true,
            'expired' => ($body['ended'] ?? false) === true,
            'charged_this_period' => $current >= 0 && $last >= $current,
            'period_index' => $current >= 0 ? $current : null,
            'period_start' => $start !== null && $current >= 0 ? $iso($start + $current * $period) : null,
            'period_end' => $start !== null && $current >= 0 ? $iso($start + ($current + 1) * $period) : null,
            'next_period_at' => $next !== null ? $iso($next) : null,
            'allowance_unlimited' => false,
            'network' => 'tron',
        ];
    }

    /**
     * Link payments the Tron way (`tx_id`, `paid_units`, `paid_at`) also get Base's `tx_hash`, `amount_units` and
     * `timestamp`, only where those are missing. A Base payment's `tx_id` is already its 0x hash. A Base link's Tron
     * payment (`network` 'tron', only `tx_hash`) gets `tx_id`, the Tron id without 0x (live Nile run 16 Dec 2026).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function linkPayments(array $body): array
    {
        $fill = static fn (mixed $p): mixed => !is_array($p) ? $p : $p
            + (is_string($p['tx_id'] ?? null) ? ['tx_hash' => '0x' . self::bareTx($p['tx_id'])] : [])
            + (($p['network'] ?? null) === 'tron' && is_string($p['tx_hash'] ?? null) ? ['tx_id' => self::bareTx($p['tx_hash'])] : [])
            + (isset($p['paid_units']) ? ['amount_units' => $p['paid_units']] : [])
            + (isset($p['paid_at']) ? ['timestamp' => $p['paid_at']] : []);
        if (isset($body['payment'])) {
            $body['payment'] = $fill($body['payment']);
        }
        if (is_array($body['payments'] ?? null)) {
            $body['payments'] = array_map($fill, $body['payments']);
        }
        // Manage view of an invoice paid more than once: each duplicate keeps `refund_needed` (false once refunded in full,
        // 0.17+ API), `refunded_units` and `refund_state` as the API sent them.
        if (is_array($body['duplicates'] ?? null)) {
            $body['duplicates'] = array_map($fill, $body['duplicates']);
        }

        return $body;
    }

    /** A Tron push order in the exchange shape: Tron lists `tx_ids` (no 0x) where Base lists `tx_hashes`. */
    private static function tronExchange(array $body): array
    {
        return $body + ['tx_hashes' => is_array($body['tx_ids'] ?? null) ? $body['tx_ids'] : [], 'network' => 'tron'];
    }

    /** A Tron answer naming `tx_id` (no 0x) also gets Base's `tx_hash` (0x + it), unless it has one. */
    private static function withTxHash(array $body): array
    {
        return $body + (is_string($body['tx_id'] ?? null) ? ['tx_hash' => '0x' . self::bareTx($body['tx_id'])] : []);
    }

    /** Is this original a Tron payment (its intent, or a Tron link's manage token)? A Tron renewal is not one. */
    private static function isTronOriginal(array $original): bool
    {
        if (self::isTronToken($original['subscription'] ?? null)) {
            self::refuseBaseOnly(['subscription' => $original['subscription']]);
        }
        $tron = self::isTronToken($original['intent'] ?? $original['manage'] ?? null);
        if ($tron) {
            self::refuseBaseOnly(['period_index' => $original['period_index'] ?? null]);
            /* The Tron API names a payment by its tx_id: a `tron:` refund reference is exactly that. A `base:` one (a Tron
             * order's Base payment) has no Tron route: refused here, nothing sent. */
            $ref = $original['refund_reference'] ?? null;
            if ($ref !== null && !(is_string($ref) && preg_match('/^tron:[0-9a-f]{64}$/D', $ref) === 1)) {
                throw new P2FluxException('INVALID_REQUEST', 'INVALID_REQUEST', ['error' => 'INVALID_REQUEST', 'reason' => 'BASE_ONLY_OPTION', 'options' => ['refund_reference'], 'detail' => 'not available on Tron: a refund reference other than tron:<id> (a Base payment is refunded through the Base API)'], 'not available on Tron: a refund reference other than tron:<id>');
            }
        }

        return $tron;
    }

    /** A Tron refund names the payment (intent) or the link (manage) and the payment's `tx_id`, without 0x. */
    private static function tronRefundBody(array $original): array
    {
        $txId = isset($original['refund_reference']) ? substr((string) $original['refund_reference'], strlen('tron:')) : self::bareTx((string) ($original['tx_hash'] ?? $original['tx_id'] ?? ''));

        return array_intersect_key($original, ['intent' => 1, 'manage' => 1]) + ['tx_id' => $txId];
    }

    /** Does this token belong to the Tron API: its own (`p2t...`), or a payment link carrying a Tron chain id? */
    private static function isTronToken(mixed $token): bool
    {
        if (!is_string($token)) {
            return false;
        }
        if (str_starts_with($token, 'p2t')) {
            return true;
        }

        return (str_starts_with($token, 'p2l1.') || str_starts_with($token, 'p2lm1.'))
            && in_array(self::tokenPayload($token)['c'] ?? null, self::TRON_CHAINS, true);
    }

    private static function isTronAddress(mixed $value): bool
    {
        return is_string($value) && preg_match(self::TRON_ADDRESS, $value) === 1;
    }

    /** Tron transaction ids travel without 0x (the Tron API refuses it); the Base-shaped `tx_hash` carries it. */
    private static function bareTx(string $id): string
    {
        return (string) preg_replace('/^0x/i', '', $id);
    }

    /** @return array<string, mixed> */
    private static function notConfigured(): array
    {
        return ['error' => 'TRON_NOT_CONFIGURED', 'action' => 'INVALID_REQUEST', 'detail' => 'this apiUrl has no known Tron API: set the tronApiUrl option'];
    }

    /**
     * Options the Tron API does not have, named (`options`, `detail`) instead of the Tron API's bare 400 for an
     * unknown field. Null when none of them is set.
     *
     * @param array<string, mixed> $given
     * @return array<string, mixed>|null
     */
    private static function baseOnly(array $given): ?array
    {
        $used = array_keys(array_filter($given, static fn (mixed $v): bool => $v !== null));

        return $used === [] ? null : [
            'error' => 'INVALID_REQUEST', 'action' => 'INVALID_REQUEST', 'reason' => 'BASE_ONLY_OPTION',
            'options' => $used, 'detail' => 'not available on Tron: ' . implode(', ', $used),
        ];
    }

    /** @param array<string, mixed> $given */
    private static function refuseBaseOnly(array $given): void
    {
        $refused = self::baseOnly($given);
        if ($refused !== null) {
            throw new P2FluxException('INVALID_REQUEST', 'INVALID_REQUEST', $refused);
        }
    }

    /** A Base-only call given a Tron token or address: the refusal (TRON_NOT_SUPPORTED_HERE), else null. */
    private static function tronValueIn(string $method, mixed ...$values): ?array
    {
        foreach ($values as $value) {
            if (self::isTronToken($value) || self::isTronAddress($value)) {
                return [
                    'error' => 'INVALID_REQUEST', 'action' => 'INVALID_REQUEST', 'reason' => 'TRON_NOT_SUPPORTED_HERE', 'method' => $method,
                    'detail' => "{$method} is not available on Tron (use tronPost() for the Tron API's own routes)",
                ];
            }
        }

        return null;
    }

    /** Refused here, never sent to the Base API (which would only say the token is invalid). */
    private static function baseOnlyCall(string $method, mixed ...$values): void
    {
        $refused = self::tronValueIn($method, ...$values);
        if ($refused !== null) {
            throw new P2FluxException('INVALID_REQUEST', 'INVALID_REQUEST', $refused);
        }
    }


    /**
     * Lock the terms of a refund the merchant is about to send from their own wallet.
     *
     * A refund is a plain USDC transfer, merchant to buyer. P2Flux never holds the money, never
     * sends it, charges nothing for it, and returns none of its original commission - the merchant
     * absorbs that. Gas is the merchant's.
     *
     * Nothing you pass here decides where the money goes. The payer, the merchant and the maximum
     * are derived from the original settlement on chain, so a compromised plugin cannot turn a
     * refund button into a withdrawal form.
     *
     * `$original` identifies the settlement: `['intent' => ..., 'tx_hash' => ...]` for a one-time
     * payment, or `['subscription' => ..., 'tx_hash' => ..., 'period_index' => ...]` for one
     * recurring period. Refunds are always per charge, never per subscription.
     *
     * `$amountUnits` is micro-USDC as an integer string - "10000000" is 10.00 USDC. Decimals are
     * refused, because a partial refund computed in floating point is a rounding bug.
     *
     * The returned `refund_token` is a SHORT-LIVED browser capability: open
     * `<checkout>/#/refund/<refund_token>` so the merchant's wallet can send the transfer. Do not
     * store it. Reconcile later with `verifyRefund()`, which needs no token.
     *
     * One open refund per payment (APIs from Dec 2026): while one is open, the same amount answers the SAME
     * refund token, and another amount throws REFUND_IN_PROGRESS (action WAIT) - read its terms with
     * P2FluxClient::refundInProgress($e) and show them, never retry blindly. That guards one OPEN refund, not
     * your history: older APIs prepare a second refund happily, and a transfer sent outside P2Flux cannot be
     * stopped. Keep one refund per payment in your own records too - reserve the order row before calling
     * this, not after. The hosted refund page reserves the refund right before the wallet sends
     * (/v1/refunds/reserve, the page's own call: nothing for your server to do).
     *
     * `['intent' => ..., 'refund_reference' => 'tron:<id>'|'base:0x<hash>']` names one payment of a dual order
     * (its Tron payment, or a duplicate) by the `refund_reference` verify/recover gave it. A Base intent's
     * `tron:` payment is prepared on the Base API with this client's merchantToken being the TRON wallet's.
     *
     * @param array{intent?: string, subscription?: string, manage?: string, tx_hash?: string, tx_id?: string, refund_reference?: string, period_index?: int} $original
     * @return array{refund_token: string, refund_amount: string, merchant: string, payer: string, ...}
     */
    public function prepareRefund(array $original, string $amountUnits): array
    {
        if (self::isTronOriginal($original)) {
            $body = $this->tronCall('/v1/refunds/prepare', self::tronRefundBody($original) + ['amount' => $amountUnits]);

            return $body + ['network' => 'tron'];
        }
        [$httpStatus, $body] = $this->post('/v1/refunds/prepare', $original + ['amount' => $amountUnits]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * Did the refund actually happen, and has it settled?
     *
     * Takes the ORIGINAL settlement rather than the prepare token, deliberately: a refund may need
     * reconciling hours or days later, after a crash or a support ticket, and a fifteen-minute
     * bearer token cannot answer that. Everything is re-derived from the chain each time.
     *
     * A transaction hash is not a refund. This checks that the receipt carries exactly one USDC
     * transfer from the original merchant to the original payer for exactly this amount, and that
     * it is settled to the configured depth. The transfer is matched by EVENT, not by transaction
     * sender, so a Safe or smart account executing on the merchant's behalf verifies correctly.
     *
     * Still confirming is `REFUND_CONFIRMING`, which is a waiting state: poll the SAME hash. Never
     * send a second refund because the first has not confirmed yet.
     *
     * @param array{intent?: string, subscription?: string, manage?: string, tx_hash?: string, tx_id?: string, refund_reference?: string, period_index?: int} $original
     * @return array{status?: string, refund_tx_hash?: string, code?: string, error?: string, ...}
     */
    public function verifyRefund(array $original, string $amountUnits, string $refundTxHash): array
    {
        if (self::isTronOriginal($original)) {
            [$httpStatus, $body] = $this->tronSend('/v1/refunds/verify', self::tronRefundBody($original) + ['refund_amount' => $amountUnits, 'refund_tx_id' => self::bareTx($refundTxHash)]);
            // Tron answers a refund still settling as `CONFIRMING`: the same waiting state as Base's REFUND_CONFIRMING.
            if (($body['status'] ?? null) === 'CONFIRMING') {
                // Exactly Base's answer (error/code REFUND_CONFIRMING, action WAIT), which existing refund code checks.
                $body = ['error' => 'REFUND_CONFIRMING', 'code' => 'REFUND_CONFIRMING', 'action' => 'WAIT'] + $body;
            }
            $code = (string) ($body['code'] ?? $body['error'] ?? $body['status'] ?? '');
            if ($httpStatus >= 400 && $code !== 'REFUND_CONFIRMING') {
                $this->throwIfError($httpStatus, $body);
            }

            return $body + (is_string($body['refund_tx_id'] ?? null) ? ['refund_tx_hash' => '0x' . self::bareTx($body['refund_tx_id'])] : []) + ['network' => 'tron'];
        }
        // A Tron refund's id without 0x (a dual order's Tron payment refunded by reference): the Base API needs the 0x.
        if (isset($original['refund_reference']) && preg_match('/^[0-9a-fA-F]{64}$/D', $refundTxHash) === 1) {
            $refundTxHash = '0x' . $refundTxHash;
        }
        [$httpStatus, $body] = $this->post(
            '/v1/refunds/verify',
            $original + ['refund_amount' => $amountUnits, 'refund_tx_hash' => $refundTxHash]
        );

        /* Still confirming is an ANSWER, not an exception - this method's own documentation says so,
         * and it used to throw anyway. A caller forced to catch an exception to learn "wait a
         * moment" is a caller that eventually sends a second refund.
         *
         * The API answers 409 for this as of 2026-08-21, matching PAYMENT_CONFIRMING; it previously
         * answered 400. Keyed on the CODE rather than the status, so both behave identically and an
         * older deployment keeps working. */
        $code = isset($body['code']) ? (string) $body['code'] : (isset($body['error']) ? (string) $body['error'] : '');
        if ($httpStatus >= 400 && $code !== 'REFUND_CONFIRMING') {
            $this->throwIfError($httpStatus, $body);
        }

        return $body;
    }

    /**
     * What a refund token authorizes, read back by the page that holds it. The browser-facing
     * counterpart of prepareRefund(); reconciliation still uses verifyRefund(), which needs no
     * token at all.
     *
     * @return array<string, mixed>
     */
    public function resolveRefund(string $refundToken): array
    {
        if (self::isTronToken($refundToken)) {
            return $this->tronCall('/v1/refunds/resolve', ['refund_token' => $refundToken]) + ['network' => 'tron'];
        }
        [$httpStatus, $body] = $this->post('/v1/refunds/resolve', ['refund_token' => $refundToken]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * x402 paywall: what an AI agent must pay for one request to `$recipient` at `$price` USDC.
     * Put `accepts`, with the URL, in the `PAYMENT-REQUIRED` header of a 402 - or use
     * {@see Paywall}, which does all of it. Reusable for `ttl` seconds.
     *
     * @return array{x402Version: int, accepts: list<array<string, mixed>>, ttl: int}
     */
    public function paywallChallenge(string $recipient, string $price, bool $usage = false): array
    {
        // $usage: $price is the MOST one request can cost; the agent signs for up to it (x402 `upto`).
        self::baseOnlyCall('paywallChallenge', $recipient);
        [$httpStatus, $body] = $this->post('/x402/paywall/challenge', ['recipient' => $recipient, 'price' => $price] + ($usage ? ['usage' => true] : []));
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * x402 paywall: settle the agent's `PAYMENT-SIGNATURE` header for YOUR wallet and price. Nothing
     * the agent sent decides what is owed. `paid: true` - serve the content, once: a payment is paid
     * one time and the same header again answers `invalid_transaction_state`. A refusal is a normal
     * answer (`paid: false` with `reason`), not an exception.
     *
     * @return array{paid: bool, reason?: string, message?: string, transaction?: string, payer?: string, amount?: string, network?: string, payment_response?: string, scheme?: string, receipt?: string, payment_required?: string}
     */
    public function paywallRedeem(string $recipient, string $price, string $paymentHeader, string $resource = '', ?string $amount = null): array
    {
        // $amount: usage pricing only - what the request cost, at most $price.
        self::baseOnlyCall('paywallRedeem', $recipient);
        [$httpStatus, $body] = $this->post('/x402/paywall/redeem', [
            'recipient' => $recipient,
            'price' => $price,
            'payment' => $paymentHeader,
            'resource' => substr($resource, 0, 2048),
        ] + ($amount !== null ? ['amount' => $amount] : []));
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * x402 paywall, usage pricing: will the agent's payment settle, for up to `$maxPrice`? Nothing
     * moves. Do the work after `valid: true`, then `paywallRedeem(..., $amount)` with what it cost.
     *
     * @return array{valid: bool, payer?: string, reason?: string, message?: string}
     */
    public function paywallVerify(string $recipient, string $maxPrice, string $paymentHeader): array
    {
        self::baseOnlyCall('paywallVerify', $recipient);
        [$httpStatus, $body] = $this->post('/x402/paywall/verify', ['recipient' => $recipient, 'price' => $maxPrice, 'payment' => $paymentHeader]);
        $this->throwIfError($httpStatus, $body);

        return $body;
    }

    /**
     * @param array<string, mixed> $body
     */
    /** The reference inside a P2Flux intent token, read without checking its signature (the API checks that). */
    private static function intentReference(string $intent): string
    {
        $reference = self::tokenPayload($intent)['reference'] ?? null;

        return is_string($reference) ? $reference : '';
    }

    /**
     * The JSON inside a P2Flux token (`<prefix>.<kid>.<payload>.<mac>`), read without checking its signature
     * (the API checks that).
     *
     * @return array<string, mixed>
     */
    private static function tokenPayload(string $token): array
    {
        $part = explode('.', $token)[2] ?? '';
        $json = base64_decode(strtr($part, '-_', '+/'), true);
        $payload = is_string($json) ? json_decode($json, true) : null;

        return is_array($payload) ? $payload : [];
    }

    private function throwIfError(int $httpStatus, array $body): void
    {
        if ($httpStatus < 400) {
            return;
        }
        $status = (string) ($body['error'] ?? 'INTERNAL_ERROR');
        throw new P2FluxException($status, (string) ($body['action'] ?? self::ACTIONS[$status] ?? 'RETRY_LATER'), $body);
    }
}
