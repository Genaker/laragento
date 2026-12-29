<?php

namespace Laragento\Events;

/** Before a customer gets an account. A ModuleException in a listener refuses, and the visitor sees its text */
class CustomerRegistering
{
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly int $store,
    ) {}
}
