<?php

namespace Laragento\Events;

use Laragento\Models\CustomerEntity;

/** A customer came in with the right password, in the store or through the API */
class CustomerLoggedIn
{
    public function __construct(
        public readonly CustomerEntity $customer,
    ) {}
}
