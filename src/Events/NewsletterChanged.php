<?php

namespace Laragento\Events;

/** Somebody subscribed to the newsletter or left it */
class NewsletterChanged
{
    public function __construct(
        public readonly string $email,
        public readonly bool $isSubscribed,
        public readonly int $store,
    ) {}
}
