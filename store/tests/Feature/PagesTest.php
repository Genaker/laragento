<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PagesTest extends TestCase
{
    public function test_home_and_text_pages(): void
    {
        $this->get('/')->assertOk()->assertViewIs('home')->assertSee('Add to Cart');
        $this->get('/about-us')->assertOk()->assertViewIs('page')->assertSee('<h1', false);
        $this->get('/there-is-no-such-page')->assertNotFound();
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
            'title' => 'A test of the store', 'text' => 'Good', 'nickname' => 'Anna', 'stars' => array_fill_keys(array_column(\Laragento\Modules\Reviews::ratings(), 'code'), 5),
        ])->assertRedirect('/joust-duffle-bag.html')->assertSessionHas('message');
        $this->assertSame(1, DB::table('review_detail')->where('title', 'A test of the store')->count());
        $this->get('/joust-duffle-bag.html')->assertDontSee('A test of the store');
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
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory(config('store.root'));
        }
    }
}
