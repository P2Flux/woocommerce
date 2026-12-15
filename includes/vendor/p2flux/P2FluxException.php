<?php

declare(strict_types=1);

namespace P2FluxWC\Vendor\P2Flux;

/**
 * Thrown by the non-charge calls (status, prepare*) where any failure really is exceptional.
 * charge() never throws for a payment outcome - it returns a ChargeResult instead.
 */
final class P2FluxException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $status,
        public readonly string $action,
        public readonly array $raw = [],
        string $message = '',
    ) {
        // The message is the status unless one is given (a local refusal that must say what to fix).
        parent::__construct($message !== '' ? $message : $status);
    }
}
