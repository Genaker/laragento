<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Products;
use Laragento\Modules\Seo;
use Laragento\Modules\Sitemap;
use Tests\TestCase;

class SeoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
    }

    public function test_titles(): void
    {
        $this->setting('design/head/default_title', 'Our shop');
        $this->assertSame(['Bag', 'Our shop'], [Seo::make()->title('Bag'), Seo::make()->title('')]);
        $this->setting('design/head/title_prefix', 'New:');
        $this->setting('design/head/title_suffix', '| Shop');
        $this->assertSame('New: Bag | Shop', Seo::make()->title('Bag'));
        $this->setting('design/head/default_description', 'Bags for everybody');
        $this->assertSame(['Bags for everybody', 'A <new> & bag'], [Seo::make()->description(null), Seo::make()->description("<p>A &lt;new&gt;</p>\n<p>&amp; bag</p>")]);
        $this->assertSame(320, mb_strlen(Seo::make()->description(str_repeat('сумка ', 100))) + 0);
    }

    public function test_robots(): void
    {
        $this->assertSame("Disallow: /x\n\nSitemap: https://a.b/sitemap.xml\n", Seo::make()->robotsFile('Disallow: /x', 'https://a.b/sitemap.xml'));
        $this->setting('design/search_engine_robots/custom_instructions', "User-agent: *\nDisallow: /");
        $this->assertSame("User-agent: *\nDisallow: /\n", Seo::make()->robotsFile('Disallow: /x'));
        $this->assertSame('INDEX,FOLLOW', Seo::make()->robots());
        $this->setting('design/search_engine_robots/default_robots', 'NOINDEX,NOFOLLOW');
        $this->assertSame('NOINDEX,NOFOLLOW', Seo::make()->robots());
    }

    public function test_a_product(): void
    {
        $this->setting('web/secure/base_url', '{{base_url}}');
        $product = Products::make()->get('24-MB01', with: ['gallery']);
        $data = Seo::make()->product($product, 'https://a.b/bag.html', 'EUR', 0.5, null, fn ($image) => "https://a.b{$image}");
        $this->assertSame(['@type' => 'Offer', 'price' => '17.00', 'priceCurrency' => 'EUR', 'url' => 'https://a.b/bag.html'], array_slice($data['offers'], 0, 4));
        $this->assertStringStartsWith('https://a.b/media/', $data['image'][0]);
        $this->assertStringNotContainsString('<', $data['description']);

        $product = Products::make()->get('MH01', with: ['configurations']);
        foreach ($product['configurations']['variants'] as $number => &$variant) {
            $variant['price'] = $number ? 60.0 : 50.0;
        }
        $data = Seo::make()->product(['reviews' => 3, 'rating' => 90, 'in_stock' => false] + $product, 'x');
        $this->assertSame(['AggregateOffer', '50.00', '60.00', 'https://schema.org/OutOfStock'],
            [$data['offers']['@type'], $data['offers']['lowPrice'], $data['offers']['highPrice'], $data['offers']['availability']]);
        $this->assertSame(['@type' => 'AggregateRating', 'ratingValue' => '4.5', 'reviewCount' => 3], $data['aggregateRating']);
        $this->assertStringNotContainsString('</script>', Seo::make()->json(['name' => '</script><b>']));
    }

    public function test_the_sitemap(): void
    {
        $this->assertSame(['pages', 'categories', 'products-1'], Sitemap::make()->parts());
        $products = array_column(Sitemap::make()->urls('products-1'), null, 'url');
        $bag = $products['joust-duffle-bag.html'];
        $this->assertSame(['daily', '1'], [$bag['often'], $bag['priority']]);
        $this->assertStringContainsString('/media/catalog/product/m/b/mb01-blue-0', $bag['images'][0]['image']);
        $this->assertSame('Joust Duffle Bag', $bag['images'][0]['title']);
        // a variant has no page of its own
        $this->assertEmpty(array_filter(array_keys($products), fn ($url) => str_contains($url, 'hoodie-m-black')));
        $id = DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $this->setAttribute('product', $id, 'status', 2);
        $this->assertArrayNotHasKey('joust-duffle-bag.html', array_column(Sitemap::make()->urls('products-1'), null, 'url'));

        $categories = array_column(Sitemap::make()->urls('categories'), 'url');
        $this->assertContains('men/tops-men.html', $categories);
        $pages = array_column(Sitemap::make()->urls('pages'), 'url');
        $this->assertSame('', $pages[0]);
        $this->assertContains('about-us', $pages);
        $this->assertSame([], array_intersect(['home', 'no-route', 'enable-cookies'], $pages));
        $this->assertNull(Sitemap::make()->urls('products-2'));
        $this->assertNull(Sitemap::make()->urls('secret'));
    }

    public function test_the_settings_of_the_sitemap(): void
    {
        $this->setting('sitemap/product/image_include', 'none');
        $this->setting('sitemap/product/changefreq', 'weekly');
        $one = Sitemap::make()->urls('products-1')[0];
        $this->assertSame(['weekly', []], [$one['often'], $one['images']]);
        $this->setting('sitemap/product/image_include', 'base');
        $this->assertCount(1, Sitemap::make()->urls('products-1')[0]['images']);
    }

    private function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
        Cache::make()->clear();
    }
}
