<?php

namespace Laragento\Events;

use Laragento\Models\CustomerEntity;

/** A customer has another name or e-mail now */
class CustomerChanged
{
    public function __construct(
        public readonly CustomerEntity $customer,
    ) {}
}
