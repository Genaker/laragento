<?php

namespace App\Http\Controllers;

use App\Shop;
use Laragento\Modules\Cache;
use Laragento\Modules\Seo;
use Laragento\Modules\Sitemap;

/** robots.txt and sitemap.xml, always of now: there is nothing to generate */
class SeoController
{
    private const RULES = "User-agent: *\nDisallow: /checkout\nDisallow: /customer/\nDisallow: /wishlist\nDisallow: /search/suggest\nDisallow: /swatches\nDisallow: /api/";

    public function __construct(private Shop $shop) {}

    public function robots()
    {
        return response(Seo::robotsFile(self::RULES, url('sitemap.xml'), $this->shop->store()))->header('Content-Type', 'text/plain; charset=utf-8');
    }

    public function index()
    {
        $store = $this->shop->store();
        $parts = Cache::remember(Cache::DATA, "sitemap.{$store}", fn () => Sitemap::parts($store), ['sitemap']);

        return $this->xml('sitemap.index', ['addresses' => array_map(fn ($part) => $this->shop->address("sitemap-{$part}.xml"), $parts)]);
    }

    public function part(string $part)
    {
        $store = $this->shop->store();
        $urls = Cache::remember(Cache::DATA, "sitemap.{$store}.{$part}", fn () => Sitemap::urls($part, $store), ['sitemap']) ?? abort(404);

        return $this->xml('sitemap.part', ['urls' => $urls]);
    }

    private function xml(string $view, array $data)
    {
        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n".view($view, $data)->render())->header('Content-Type', 'application/xml; charset=utf-8');
    }
}
