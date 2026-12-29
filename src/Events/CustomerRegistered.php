<?php

namespace Laragento\Events;

use Laragento\Models\CustomerEntity;

/** There is a new account */
class CustomerRegistered
{
    public function __construct(
        public readonly CustomerEntity $customer,
    ) {}
}
