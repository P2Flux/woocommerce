<?php

declare(strict_types=1);

namespace P2FluxWC\Vendor\P2Flux;

/**
 * The outcome of one charge attempt, normalized.
 *
 * $ok is true for CHARGED and ALREADY_CHARGED: both mean "this billing period is paid". Treating
 * ALREADY_CHARGED as anything other than success is the classic integration bug - it is exactly
 * what a retry after a timeout or a crashed worker returns.
 *
 * CONFIRMING is neither: the transaction is on chain but not settled to the required depth, so $ok
 * is false and $retryable is true. Nothing local may be marked paid, and nothing may be charged
 * again - $txHash names the transaction the next call will reconcile.
 */
final class ChargeResult
{
    private function __construct(
        public readonly string $status,
        public readonly bool $ok,
        public readonly bool $alreadyPaid,
        public readonly string $action,
        public readonly bool $retryable,
        public readonly ?string $txHash,
        public readonly ?string $amount,
        public readonly ?string $subscriptionId,
        public readonly ?int $periodIndex,
        public readonly ?string $nextPeriodAt,
        /** @var array<string, mixed> The raw API body, for logs and forward compatibility. */
        public readonly array $raw,
        /** The charge's own merchant_ref (charge($ref, $merchantRef)), else the subscription's, when the API echoes one. */
        public readonly ?string $merchantRef = null,
        /** With merchantRef on an API that sends it: true only when the creator proved control of the receiving wallet. */
        public readonly ?bool $merchantRefVerified = null,
        /** 'base' or 'tron': the network, and so the P2Flux API, this charge is about. */
        public readonly string $network = 'base',
        /** The network's own transaction id: Base the 0x hash, Tron 64 hex digits without 0x ($txHash is then 0x + it). */
        public readonly ?string $txId = null,
        /** Tron renewals: what the charge settled (decimal USDT) and the period it paid for (ISO 8601), when stated. */
        public readonly ?string $net = null,
        public readonly ?string $fee = null,
        public readonly ?string $fixedFee = null,
        public readonly ?string $gasReimbursement = null,
        public readonly ?string $periodStart = null,
        public readonly ?string $periodEnd = null,
        /** The API's reason for a refusal, e.g. DUPLICATE_SETUP_USE with PERMISSION_REVOKED (STOP_SUBSCRIPTION). */
        public readonly ?string $reason = null,
        /** Tron: this subscription is a second one of the same setup (`duplicateOf` = the first): never renewed. */
        public readonly ?string $duplicateOf = null,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @param string $network the API that answered ('base' or 'tron'), unless the body names its own network
     */
    public static function fromArray(array $body, string $network = 'base'): self
    {
        $network = ($body['network'] ?? null) === 'tron' || ($body['network'] ?? null) === 'base' ? $body['network'] : $network;
        // Tron names its transaction tx_id (no 0x); the Base-shaped txHash carries the 0x.
        $id = $body['tx_id'] ?? $body['tx_hash'] ?? null;
        $id = is_string($id) ? ($network === 'tron' ? (string) preg_replace('/^0x/i', '', $id) : $id) : null;
        $str = static fn (string $key): ?string => is_string($body[$key] ?? null) ? $body[$key] : null;

        $status = (string) ($body['status'] ?? $body['error'] ?? 'INTERNAL_ERROR');
        $action = (string) ($body['action'] ?? P2FluxClient::ACTIONS[$status] ?? 'RETRY_LATER');

        return new self(
            status: $status,
            ok: $status === 'CHARGED' || $status === 'ALREADY_CHARGED',
            alreadyPaid: $status === 'ALREADY_CHARGED',
            action: $action,
            // WAIT is retryable in the only sense that matters: ask the same question again.
            retryable: $action === 'RETRY_LATER' || $action === 'WAIT',
            txHash: isset($body['tx_hash']) ? (string) $body['tx_hash'] : ($network === 'tron' && $id !== null ? '0x' . $id : null),
            amount: isset($body['amount']) ? (string) $body['amount'] : null,
            subscriptionId: isset($body['subscription_id']) ? (string) $body['subscription_id'] : null,
            periodIndex: isset($body['period_index']) ? (int) $body['period_index'] : null,
            nextPeriodAt: isset($body['next_period_at']) ? (string) $body['next_period_at'] : null,
            raw: $body,
            merchantRef: is_string($body['merchant_ref'] ?? null) ? $body['merchant_ref'] : null,
            merchantRefVerified: is_bool($body['merchant_ref_verified'] ?? null) ? $body['merchant_ref_verified'] : null,
            network: $network,
            txId: $id,
            net: $str('net'),
            fee: $str('fee'),
            fixedFee: $str('fixed_fee'),
            gasReimbursement: $str('gas_reimbursement'),
            periodStart: $str('period_start'),
            periodEnd: $str('period_end'),
            reason: $str('reason'),
            duplicateOf: $str('duplicate_of'),
        );
    }
}
