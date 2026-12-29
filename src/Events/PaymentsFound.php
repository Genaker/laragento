<?php

namespace Laragento\Events;

/**
 * The ways to pay in a store. A listener may remove or rename them; for a new one see "Payments" in README
 */
class PaymentsFound
{
    public function __construct(
        /** @var array<string, array> code => ['code', 'title', 'text', 'fields'] */
        public array $methods,
        public readonly int $store,
        public readonly ?string $currency,
    ) {}
}
