<?php

namespace Laragento\Events;

/** There is a new review, it waits for an approval in the admin panel */
class ReviewAdded
{
    public function __construct(
        public readonly int $review,
        public readonly int $product,
        public readonly int $store,
    ) {}
}
