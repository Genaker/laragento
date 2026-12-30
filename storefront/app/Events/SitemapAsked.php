<?php

namespace App\Events;

/**
 * sitemap.xml is asked for. With $part null it is the list of the parts: a listener adds a name to $parts, letters only, and the store links
 * sitemap-<name>.xml. With a $part that the store does not have, the listener that knows it gives $urls:
 * [['url' => 'blog/my-post', 'changed' => '2026-12-29' or null, 'often' => 'weekly', 'priority' => '0.5', 'images' => []]].
 */
class SitemapAsked
{
    /** @var string[] */
    public array $parts = [];

    public ?array $urls = null;

    public function __construct(public readonly int $store, public readonly ?string $part = null) {}
}
