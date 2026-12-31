<?php

namespace Tests\Feature;

use App\Pictures;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Reviews;
use Laragento\Modules\Stock;
use Tests\TestCase;

class PagesTest extends TestCase
{
    public function test_a_visitor_without_a_login_and_a_cart_is_not_looked_for(): void
    {
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            $asked[] = $query->sql;
        });
        $this->get('/')->assertOk();
        $this->assertNotEmpty($asked);
        $this->assertSame([], array_values(array_filter($asked, fn ($sql) => preg_match('/customer_entity\b|quote_id_mask|from .quote.? /', $sql))));
    }

    public function test_home_and_text_pages(): void
    {
        $this->get('/')->assertOk()->assertViewIs('home')->assertSee('Add to Cart');
        $this->get('/about-us')->assertOk()->assertViewIs('page')->assertSee('<h1', false);
        $this->get('/there-is-no-such-page')->assertNotFound();
    }

    public function test_the_icon_of_the_store(): void
    {
        $this->get('/')->assertSee('<link rel="icon" href="/favicon.svg">', false);
        $this->assertFileExists(public_path('favicon.svg'));

        DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => 'design/head/shortcut_icon', 'value' => 'default/my.png']);
        Cache::make()->newRequest();
        $this->get('/')->assertSee('media/favicon/default/my.png">', false);
    }

    public function test_how_many_are_left(): void
    {
        $id = $this->id('24-MB01');
        $this->get('/joust-duffle-bag.html')->assertSee('data-left', false)->assertDontSee('data-warehouses', false);
        $this->assertSame([['id' => $id, 'qty' => (int) Stock::make()->available('24-MB01'), 'sources' => []]], $this->getJson("/stock/{$id}")->assertOk()->json());
        // with every variant
        $this->assertGreaterThan(10, count($this->getJson('/stock/'.$this->id('MH01'))->assertOk()->json()));
        $this->getJson('/stock/999999')->assertNotFound();

        // this shop has no warehouses
        config(['store.quantity' => 'warehouses']);
        $this->get('/joust-duffle-bag.html')->assertSee('data-warehouses', false);
        $this->assertSame([], $this->getJson("/stock/{$id}")->json('0.sources'));

        config(['store.quantity' => 'no']);
        $this->get('/joust-duffle-bag.html')->assertDontSee("stock\/{$id}", false);
        $this->getJson("/stock/{$id}")->assertNotFound();
    }

    public function test_a_category_with_filters(): void
    {
        $all = $this->get('/gear/bags.html')->assertOk()->assertViewIs('listing')->assertSee('Joust Duffle Bag')->viewData('found');
        $this->assertGreaterThan(12, $all['total']);
        $this->assertCount(12, $all['items']);

        $cheap = $this->get('/gear/bags.html?price[from]=30&price[to]=35')->assertOk()->viewData('found');
        $this->assertLessThan($all['total'], $cheap['total']);
        foreach ($cheap['items'] as $item) {
            $this->assertTrue($item['price'] >= 30 && $item['price'] <= 35, $item['name']);
        }

        $prices = array_column($this->get('/gear/bags.html?sort=-price')->viewData('found')['items'], 'price');
        $sorted = $prices;
        rsort($sorted);
        $this->assertSame($sorted, $prices);
        $this->assertSame(2, $this->get('/gear/bags.html?p=2')->viewData('found')['page']);

        // a filter of the page, and an address from an advertisement
        $filter = $all['filters'][0];
        $chosen = $this->get("/gear/bags.html?{$filter['code']}={$filter['options'][0]['id']}")->assertOk()->assertSee('Clear All')->viewData('found');
        $this->assertSame($filter['options'][0]['count'], $chosen['total']);
        $this->assertSame($all['total'], $this->get('/gear/bags.html?utm_source=mail')->assertOk()->viewData('found')['total']);
    }

    public function test_a_category_with_its_own_page(): void
    {
        $this->get('/women.html')->assertOk()->assertViewIs('landing')->assertDontSee('{{');
    }

    public function test_products(): void
    {
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Joust Duffle Bag')->assertSee('$34.00')->assertSee('24-MB01');
        $page = $this->get('/chaz-kangeroo-hoodie.html')->assertOk()->assertSee('$52.00');
        $this->assertSame(['color', 'size'], collect($page->viewData('choice')['attributes'])->pluck('code')->sort()->values()->all());
        $this->assertNotEmpty($page->viewData('gallery'));

        $swatches = $this->getJson('/swatches?ids='.$this->id('MH01').','.$this->id('24-MB01'))->assertOk()->json();
        $this->assertSame([$this->id('MH01')], array_keys($swatches));
    }

    public function test_search(): void
    {
        $this->get('/catalogsearch/result?q=duffle')->assertOk()->assertSee('Joust Duffle Bag');
        $this->get('/catalogsearch/result?q=zzzzzz')->assertOk()->assertSee('Your search returned no results.');
        $this->get('/catalogsearch/result?q='.urlencode('<script>alert(1)</script>'))->assertOk()->assertDontSee('<script>alert(1)', false);
        $this->get('/search/suggest?q=duffle')->assertOk()->assertSee('joust-duffle-bag.html');
    }

    public function test_an_old_address_leads_to_the_new_one(): void
    {
        DB::table('url_rewrite')->insert([
            'entity_type' => 'custom', 'entity_id' => 0, 'request_path' => 'old-bag.html', 'target_path' => 'joust-duffle-bag.html', 'redirect_type' => 301, 'store_id' => 1,
        ]);
        $this->get('/old-bag.html')->assertStatus(301)->assertRedirect('/joust-duffle-bag.html');
    }

    public function test_a_review_waits_for_an_approval(): void
    {
        $this->from('/joust-duffle-bag.html')->post('/review/'.$this->id('24-MB01'), [
            'title' => 'A test of the store', 'text' => 'Good', 'nickname' => 'Anna', 'stars' => array_fill_keys(array_column(Reviews::make()->ratings(), 'code'), 5),
        ])->assertRedirect('/joust-duffle-bag.html')->assertSessionHas('message');
        $this->assertSame(1, DB::table('review_detail')->where('title', 'A test of the store')->count());
        $this->get('/joust-duffle-bag.html')->assertDontSee('A test of the store');
    }

    public function test_a_picture_is_made_smaller_in_avif_and_webp(): void
    {
        config(['store.root' => sys_get_temp_dir().'/laragento-pictures-'.getmypid(), 'store.media' => null]);
        $media = config('store.root').'/pub/media';
        mkdir("{$media}/test-pictures", 0777, true);
        imagejpeg(imagecreatetruecolor(1000, 500), "{$media}/test-pictures/b.jpg");
        file_put_contents("{$media}/test-pictures/b.php", 'x');
        try {
            // the width and the format are parameters of the function
            $this->assertSame('/img/480/test-pictures/b.jpg.webp', app(Pictures::class)->url('/media/test-pictures/b.jpg', width: 480));
            $this->assertSame('/img/480/test-pictures/b.jpg.avif', app(Pictures::class)->url('https://shop.example.com/media/test-pictures/b.jpg', width: 480, format: 'avif'));
            $this->assertSame('/media/test-pictures/b.jpg', app(Pictures::class)->url('/media/test-pictures/b.jpg'));
            $this->assertSame('/media/test-pictures/b.gif', app(Pictures::class)->url('/media/test-pictures/b.gif', width: 480));

            foreach (['webp', 'avif'] as $format) {
                $answer = $this->get("/img/480/test-pictures/b.jpg.{$format}")->assertOk()->assertHeader('Content-Type', "image/{$format}");
                $this->assertSame([480, 240], array_slice(getimagesizefromstring($answer->getContent()), 0, 2));
                // the next time the web server gives this file
                $this->assertFileExists(public_path("img/480/test-pictures/b.jpg.{$format}"));
            }
            // a small picture is not made bigger
            $this->assertSame(1000, getimagesizefromstring($this->get('/img/1600/test-pictures/b.jpg.webp')->assertOk()->getContent())[0]);
            foreach (['481/test-pictures/b.jpg.webp', '480/test-pictures/b.jpg.png', '480/test-pictures/b.php.webp', '480/test-pictures/c.jpg.webp', '480/../secret.jpg.webp'] as $path) {
                $this->get("/img/{$path}")->assertNotFound();
            }
            // the picture is on another server, which does not answer
            config(['store.media' => 'http://127.0.0.1:9/media']);
            $this->get('/img/480/test-pictures/c.jpg.webp')->assertNotFound();
            config(['store.pictures' => false, 'store.media' => null]);
            $this->get('/img/480/test-pictures/b.jpg.webp')->assertNotFound();
            $this->assertSame('/media/test-pictures/b.jpg', app(Pictures::class)->url('/media/test-pictures/b.jpg', width: 480));
        } finally {
            $files = new Filesystem;
            $files->deleteDirectory(config('store.root'));
            foreach ([480, 1600] as $width) {
                $files->deleteDirectory(public_path("img/{$width}/test-pictures"));
            }
        }
    }

    public function test_pages_have_small_pictures_a_description_and_are_compressed(): void
    {
        $page = $this->get('/men/tops-men.html')->assertOk();
        $page->assertSee('<source type="image/avif" srcset="/img/240/catalog/product/', false)->assertSee('<source type="image/webp"', false);
        // the first cards are at the top of the page, the others wait
        $this->assertSame(2, substr_count($page->getContent(), 'fetchpriority="high"'));
        foreach (['/', '/men/tops-men.html', '/joust-duffle-bag.html', '/catalogsearch/result?q=bag'] as $address) {
            $this->assertMatchesRegularExpression('/<meta name="description" content="[^"]+">/', $this->get($address)->assertOk()->getContent(), $address);
        }
        $this->assertStringContainsString('<picture><source type="image/avif" srcset="/img/480/a/b.jpg.avif 480w', app(Pictures::class)->html('<p><img src="/media/a/b.jpg" alt=""></p>'));
        // only the first picture of a page of the admin panel is loaded at once, the others wait
        $this->assertSame('<img loading="lazy" decoding="async" src="/media/a/b.gif">', app(Pictures::class)->html('<img src="/media/a/b.gif">'));
        $this->assertSame('<img fetchpriority="high" src="/media/a/b.gif"><img loading="lazy" decoding="async" src="/media/a/c.gif"><img loading="eager" src="/media/a/d.gif">',
            app(Pictures::class)->html('<img src="/media/a/b.gif"><img src="/media/a/c.gif"><img loading="eager" src="/media/a/d.gif">', first: true));
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('~<img\b(?![^>]*\sloading="lazy")[^>]*>~', $home), 'one picture of the home page does not wait');

        $packed = $this->get('/men/tops-men.html', ['Accept-Encoding' => 'gzip, br'])->assertOk()->assertHeader('Content-Encoding', 'gzip');
        $this->assertStringContainsString('</html>', gzdecode($packed->getContent()));
        $this->assertFalse($page->headers->has('Content-Encoding'));
    }

    public function test_pictures_from_another_address(): void
    {
        $this->setting('web/secure/base_url', 'https://magento.example.com/');
        config(['store.media' => 'https://cdn.example.com/media/']);
        foreach (['/media/a/b.jpg', 'https://magento.example.com/media/a/b.jpg'] as $url) {
            $this->assertSame('https://cdn.example.com/media/a/b.jpg', app(Pictures::class)->url($url));
            $this->assertStringContainsString('src="https://cdn.example.com/media/a/b.jpg"', app(Pictures::class)->html("<img src=\"{$url}\">"));
        }
        $this->assertSame('https://other.example.com/media/a/b.jpg', app(Pictures::class)->url('https://other.example.com/media/a/b.jpg'));
    }

    public function test_only_pictures_are_given_from_the_folder_of_magento(): void
    {
        config(['store.root' => sys_get_temp_dir().'/laragento-store-'.getmypid()]);
        $media = config('store.root').'/pub/media';
        mkdir("{$media}/a", 0777, true);
        foreach (["{$media}/a/b.jpg", "{$media}/a/b.php", config('store.root').'/secret.jpg'] as $file) {
            file_put_contents($file, 'x');
        }
        try {
            $this->get('/media/a/b.jpg')->assertOk();
            foreach (['a/b.php', '../../secret.jpg', '%2e%2e/%2e%2e/secret.jpg', 'a/c.jpg'] as $path) {
                $this->get("/media/{$path}")->assertNotFound();
            }
        } finally {
            (new Filesystem)->deleteDirectory(config('store.root'));
        }
    }

    public function test_a_block_in_a_template(): void
    {
        $this->assertStringContainsString('href="/customer-service"', Blade::render('<x-block id="footer_links_block" />'));
        DB::table('cms_block')->where('identifier', 'footer_links_block')->update(['is_active' => 0]);
        Cache::make()->newRequest();
        $this->assertSame('', trim(Blade::render('<x-block id="footer_links_block" />')));
        $this->assertSame('', trim(Blade::render('<x-block id="there_is_no_such_block" />')));
    }

    public function test_the_admin_panel_puts_blocks_on_any_page(): void
    {
        DB::table('cms_block')->where('identifier', 'footer_links_block')->update(['content' => '<ul><li><a href="{{store url="new-link"}}">A new link</a></li></ul>']);
        $this->get('/')->assertSee('href="/new-link"', false);
        $this->get('/customer/login')->assertSee('Try Demo Customer Access');
        $layout = DB::table('layout_update')->where('handle', 'default')->where('xml', 'like', '%cms_footer_links_container%')->first();
        $put = function (string $handle, string $place) use ($layout) {
            $id = DB::table('layout_update')->insertGetId(['handle' => $handle, 'xml' => str_replace('cms_footer_links_container', $place, $layout->xml), 'sort_order' => 0, 'updated_at' => '2026-01-01 00:00:00'], 'layout_update_id');
            DB::table('layout_link')->insert(['layout_update_id' => $id, 'store_id' => 0, 'is_temporary' => 0,
                'theme_id' => DB::table('layout_link')->where('layout_update_id', $layout->layout_update_id)->value('theme_id')]);
        };
        $times = fn (string $page) => substr_count($this->get($page)->getContent(), 'A new link');
        $pages = ['/', '/about-us', '/joust-duffle-bag.html', '/men.html', '/checkout/cart', '/there-is-no-such-page'];
        $this->assertSame(array_fill(0, 6, 1), array_map($times, $pages));
        $put('catalog_product_view_id_1', 'content.bottom');
        $put('cms_page_view_id_about-us', 'content');
        $put('checkout_cart_index', 'content.top');
        $this->assertSame([1, 2, 2, 1, 2, 1], array_map($times, $pages));
        // on all pages, and on each of them once
        $put('default', 'content.top');
        $put('default', 'content');
        $this->assertSame([3, 4, 4, 3, 4, 3], array_map($times, $pages));
    }

    public function test_a_page_without_an_address_and_a_wrong_address(): void
    {
        DB::table('url_rewrite')->where('request_path', 'about-us')->delete();
        $this->get('/about-us')->assertOk()->assertSee('About us');
        $this->get('/there-is-no-such-page')->assertNotFound()->assertSee('Whoops, our bad...')->assertDontSee('{{');
        DB::table('cms_page')->update(['is_active' => 0]);
        $this->get('/about-us')->assertNotFound()->assertSee('Page not found');
        $this->getJson('/about-us')->assertNotFound()->assertJsonStructure(['message']);
    }
}
