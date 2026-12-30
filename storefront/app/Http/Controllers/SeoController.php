<?php

namespace App\Http\Controllers;

use App\Events\SitemapAsked;
use App\Shop;
use Illuminate\Http\Response;
use Laragento\Modules\Cache;
use Laragento\Modules\Seo;
use Laragento\Modules\Sitemap;

/** robots.txt and sitemap.xml, always of now: there is nothing to generate */
class SeoController
{
    private const RULES = "User-agent: *\nDisallow: /checkout\nDisallow: /customer/\nDisallow: /wishlist\nDisallow: /sales/\nDisallow: /alerts/\nDisallow: /catalog/product_compare\nDisallow: /search/suggest\nDisallow: /swatches\nDisallow: /stock/\nDisallow: /api/";

    public function __construct(protected Shop $shop, protected Cache $cache, protected Seo $seo, protected Sitemap $sitemap) {}

    public function robots(): Response
    {
        return response($this->seo->robotsFile(self::RULES, url('sitemap.xml'), $this->shop->store()))->header('Content-Type', 'text/plain; charset=utf-8');
    }

    public function index(): Response
    {
        $store = $this->shop->store();
        $parts = $this->cache->remember(Cache::DATA, "sitemap.{$store}", fn () => $this->sitemap->parts($store), ['sitemap']);

        // the parts of modules, such as a blog
        event($asked = new SitemapAsked($store));

        return $this->xml('sitemap.index', ['addresses' => array_map(fn ($part) => $this->shop->address("sitemap-{$part}.xml"), [...$parts, ...$asked->parts])]);
    }

    public function part(string $part): Response
    {
        $store = $this->shop->store();
        $urls = $this->cache->remember(Cache::DATA, "sitemap.{$store}.{$part}", fn () => $this->sitemap->urls($part, $store), ['sitemap']);
        if ($urls === null) {
            event($asked = new SitemapAsked($store, $part));
            $urls = $asked->urls ?? abort(404);
        }

        return $this->xml('sitemap.part', ['urls' => $urls]);
    }

    protected function xml(string $view, array $data): Response
    {
        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n".view($view, $data)->render())->header('Content-Type', 'application/xml; charset=utf-8');
    }
}
