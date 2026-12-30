<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Tests\TestCase;

/** What search engines see */
class SeoTest extends TestCase
{
    private const URL = 'http://localhost';

    private function data(string $url): array
    {
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $this->get($url)->getContent(), $found);

        return array_map(fn ($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $found[1]);
    }

    public function test_a_product(): void
    {
        $this->setting('design/head/title_suffix', '| Bags');
        Cache::make()->clear();
        $page = $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('<title>Joust Duffle Bag | Bags</title>', false)
            ->assertSee('<link rel="canonical" href="'.self::URL.'/joust-duffle-bag.html">', false)->assertSee('content="INDEX,FOLLOW"', false)
            ->assertSee('<meta property="og:type" content="product">', false)->assertDontSee('hreflang', false);
        $this->assertMatchesRegularExpression('~og:image" content="http[^"]+mb01-blue-0~', $page->getContent());
        [$product, $crumbs] = $this->data('/joust-duffle-bag.html');
        $this->assertSame(['Product', '24-MB01', '34.00', 'USD', 'https://schema.org/InStock'],
            [$product['@type'], $product['sku'], $product['offers']['price'], $product['offers']['priceCurrency'], $product['offers']['availability']]);
        $this->assertSame(['Home', 'Joust Duffle Bag'], array_column($crumbs['itemListElement'], 'name'));
        // through a category it is the same page
        if ($path = DB::table('url_rewrite')->where('entity_type', 'product')->where('store_id', 1)->where('entity_id', $this->id('24-MB01'))->whereNotNull('metadata')->value('request_path')) {
            $this->get("/{$path}")->assertSee('<link rel="canonical" href="'.self::URL.'/joust-duffle-bag.html">', false);
        }
    }

    public function test_a_category(): void
    {
        $canonical = fn (string $url) => preg_match('~rel="canonical" href="([^"]+)"~', $this->get($url)->assertOk()->getContent(), $found) ? html_entity_decode($found[1]) : null;
        $address = self::URL.'/men/tops-men.html';
        $this->assertSame([$address, $address.'?p=2', $address, $address], array_map(
            $canonical, ['/men/tops-men.html', '/men/tops-men.html?p=2', '/men/tops-men.html?sort=price', '/men/tops-men.html?utm_source=x']
        ));
        $this->get('/men/tops-men.html')->assertSee('INDEX,FOLLOW')->assertDontSee('NOINDEX');
        $color = DB::table('eav_attribute_option_value')->where('value', 'Black')->where('store_id', 0)->value('option_id');
        $this->get("/men/tops-men.html?color={$color}")->assertSee('NOINDEX,FOLLOW');
        $this->assertSame($address, $canonical("/men/tops-men.html?color={$color}&p=2"));
    }

    public function test_pages_that_are_not_for_search(): void
    {
        foreach (['/checkout/cart', '/customer/login', '/catalogsearch/result?q=bag', '/no-such-page'] as $url) {
            $this->get($url)->assertSee('NOINDEX,FOLLOW')->assertDontSee('rel="canonical"', false);
        }
        $this->setting('design/search_engine_robots/default_robots', 'NOINDEX,NOFOLLOW');
        Cache::make()->clear();
        $this->get('/')->assertSee('NOINDEX,NOFOLLOW');
        $this->assertSame('Organization', $this->data('/')[0]['@type']);
    }

    public function test_languages(): void
    {
        $this->secondStoreView();
        $uk = self::URL.'/sportyvna-sumka.html?___store=uk';
        $links = ['<link rel="alternate" hreflang="en-US" href="'.self::URL.'/joust-duffle-bag.html">', "<link rel=\"alternate\" hreflang=\"uk-UA\" href=\"{$uk}\">"];
        $this->get('/joust-duffle-bag.html')->assertSee($links, false);
        // a search engine has no session: the address opens the language
        $this->get('/sportyvna-sumka.html?___store=uk')->assertOk()->assertSee('Спортивна сумка')->assertSee('<html lang="uk">', false)
            ->assertSee("<link rel=\"canonical\" href=\"{$uk}\">", false)->assertSee($links, false);
        $this->flushSession();
        $this->get('/joust-duffle-bag.html?___store=nothing')->assertOk()->assertSee('<html lang="en">', false);
    }

    public function test_robots_and_the_sitemap(): void
    {
        $this->assertStringStartsWith('text/plain', $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /checkout')->assertSee('Sitemap: '.self::URL.'/sitemap.xml')->headers->get('Content-Type'));
        $index = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=utf-8')->getContent());
        $this->assertSame([self::URL.'/sitemap-pages.xml', self::URL.'/sitemap-categories.xml', self::URL.'/sitemap-products-1.xml'], array_slice(array_map(fn ($one) => (string) $one->loc, iterator_to_array($index->sitemap, false)), 0, 3));   // a module can add its own after them
        $addresses = [];
        foreach ($index->sitemap as $part) {
            $xml = simplexml_load_string($this->get((string) $part->loc)->assertOk()->getContent());
            foreach ($xml->url as $one) {
                $addresses[] = (string) $one->loc;
            }
        }
        foreach (['/', '/about-us', '/men/tops-men.html', '/joust-duffle-bag.html'] as $path) {
            $this->assertContains(self::URL.($path === '/' ? '' : $path), array_map(fn ($one) => rtrim($one, '/'), $addresses));
        }
        // what is in the sitemap can be opened, and it is the main address of the page
        mt_srand(3);
        shuffle($addresses);
        foreach (array_slice($addresses, 0, 12) as $url) {
            $this->get($url)->assertOk()->assertSee('rel="canonical" href="'.e($url).'"', false);
        }
        $this->get('/sitemap-secret.xml')->assertNotFound();
    }
}
