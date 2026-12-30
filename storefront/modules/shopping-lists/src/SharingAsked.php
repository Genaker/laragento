<?php

namespace Laragento\ShoppingLists;

/**
 * Whose shared lists may this customer see? A listener adds the IDs of these customers. Without a listener nothing can be shared:
 *
 * Event::listen(function (SharingAsked $asked) { $asked->customers = [...$asked->customers, 17, 18]; });
 */
class SharingAsked
{
    /** @var int[] */
    public array $customers = [];

    public function __construct(public readonly int $customer) {}
}
