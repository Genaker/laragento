<?php

namespace Laragento\Events;

use Laragento\Models\CustomerEntity;

/**
 * The addresses that a customer can choose from at the checkout: the own address book, and what a listener adds, such as a shop of the company:
 *
 * $found->addresses[] = ['id' => 'shop-7', 'firstname' => ..., 'street' => ..., 'country_id' => 'US'];
 *
 * The ID is a text that no other address has. In the address book itself there is nothing new.
 */
class AddressesFound
{
    public function __construct(
        /** @var array[] as Addresses::list() */
        public array $addresses,
        public readonly CustomerEntity $customer,
    ) {}
}
