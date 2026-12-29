<?php

namespace Laragento\Payments;

/** What a provider says about a payment */
final class Result
{
    /** the customer has not paid yet, and still can */
    public const OPEN = 'open';

    /** the customer has done everything, and the bank thinks */
    public const PROCESSING = 'processing';

    public const PAID = 'paid';

    /** declined, canceled or too late: there will be no money */
    public const FAILED = 'failed';

    /** @param array<string, string> $details for the admin panel: the card, the payer. Never a whole card number */
    private function __construct(
        public readonly string $state,
        public readonly ?string $transaction = null,
        public readonly float $amount = 0,
        public readonly string $currency = '',
        public readonly array $details = [],
        public readonly string $reason = '',
    ) {}

    public static function open(): self
    {
        return new self(self::OPEN);
    }

    public static function processing(): self
    {
        return new self(self::PROCESSING);
    }

    public static function paid(string $transaction, float $amount, string $currency, array $details = []): self
    {
        return new self(self::PAID, $transaction, $amount, strtoupper($currency), array_filter(array_map(strval(...), $details), fn ($text) => $text !== ''));
    }

    public static function failed(string $reason = ''): self
    {
        return new self(self::FAILED, reason: $reason);
    }
}
