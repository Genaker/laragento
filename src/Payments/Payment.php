<?php

namespace Laragento\Payments;

/** What a provider has to know about an order */
final class Payment
{
    public function __construct(
        public readonly string $number,
        /** the same for a repeated request, and different when the customer tries once more; up to 36 letters */
        public readonly string $key,
        public readonly float $amount,
        public readonly string $currency,
        public readonly string $email,
        /** de_DE */
        public readonly string $locale,
        public readonly string $store,
        /** until when it can be paid, in seconds from 1970 */
        public readonly int $until,
        /** where the customer comes back to: after the payment, and without it */
        public readonly string $back,
        public readonly string $cancel,
        /** where the provider sends its messages */
        public readonly ?string $notify = null,
    ) {}

    public function language(): string
    {
        return strtolower(substr($this->locale, 0, 2));
    }

    public function about(): string
    {
        return "{$this->store}: {$this->number}";
    }
}
