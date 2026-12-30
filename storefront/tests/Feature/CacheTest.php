<?php

namespace Tests\Feature;

use App\Http\Middleware\VisitorSession;
use App\Shop;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Cache;
use Tests\TestCase;

/** What is kept, what is not, and how it is cleared */
class CacheTest extends TestCase
{
    private const BAG = '/joust-duffle-bag.html';

    protected function setUp(): void
    {
        parent::setUp();
        $this->wait();
    }

    /** Settings that were changed a moment ago are not kept, so here the change was long ago */
    private function wait(): void
    {
        DB::table('core_config_data')->update(['updated_at' => '2020-01-01 00:00:00']);
    }

    public function test_a_page_is_kept_for_everybody_and_the_cart_is_not(): void
    {
        // a new visitor: no session, no cookie, no token
        $first = $this->visit(self::BAG, 'MISS')->assertSee('name="csrf-token" content=""', false)->assertSee('You have no items in your shopping cart.');
        $this->assertSame([], $first->headers->getCookies());
        foreach (['/stock/'.$this->id('24-MB01'), '/swatches?ids='.$this->id('24-MB01'), '/search/suggest?q=bag'] as $after) {
            $this->assertSame([], $this->get($after)->assertOk()->headers->getCookies(), $after);
        }
        $this->assertSame([], $this->app['session']->all());

        // with a cart the page is the same, and the cart comes with /parts
        $this->add('24-MB04', 2)->assertOk()->assertCookie(VisitorSession::COOKIE, 'guest', false);
        $second = $this->visit(self::BAG, 'HIT')->assertDontSee('data-sku="24-MB04"', false)->assertDontSee(csrf_token());
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame([], $second->headers->getCookies());
        $parts = $this->getJson('/parts')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson(['token' => csrf_token(), 'cart' => 2]);
        $this->assertStringContainsString('data-sku="24-MB04"', $parts->json('html.minicart'));
        $this->assertStringContainsString('>2</span></a>', $parts->json('html.account'));
        $this->assertStringContainsString('Sign In', $parts->json('html.links'));
    }

    public function test_a_page_says_to_a_cache_in_front_of_the_store_that_it_can_keep_it(): void
    {
        $this->visit(self::BAG, 'MISS')->assertHeaderMissing('Cache-Tag');
        config(['store.edge.seconds' => 600]);
        $page = $this->visit(self::BAG, 'HIT')->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=600, stale-while-revalidate=30');
        $tags = explode(',', $page->headers->get('Cache-Tag'));
        $this->assertContains('cat_p_'.$this->id('24-MB01'), $tags);
        $this->assertContains('review_block', $tags);
        // the menu is cleared by any category, the root category by a store
        $this->assertEqualsCanonicalizing(['cat_c', 'store_group'], array_values(array_intersect($tags, ['cat_c', 'store_group', 'menu', 'stores'])));
        // cookies of somebody else, such as the ones of an analytics script, do not make a visitor special
        $this->assertSame($page->getContent(), $this->withUnencryptedCookie('_ga', 'GA1.1.1')->get(self::BAG)->assertHeader('Cache-Tag')->getContent());
        $this->assertSame([], $this->app['session']->all());
        // not what is counted each time
        $this->visit('/gear/bags.html?price[from]=17', 'SKIP')->assertHeaderMissing('Cache-Tag');
    }

    public function test_a_customer_has_his_parts_in_the_page(): void
    {
        $customer = CustomerEntity::query()->where('email', 'roni_cost@example.com')->firstOrFail();
        app(Shop::class)->login($customer);
        $this->visit(self::BAG, 'MISS')->assertSee(csrf_token())->assertSee('My Orders');
        config(['store.edge.seconds' => 600]);
        $page = $this->visit(self::BAG, 'HIT')->assertSee(csrf_token())->assertSee('My Orders')->assertHeaderMissing('Cache-Tag')
            ->assertCookie(VisitorSession::COOKIE, 'own', false);
        $this->assertStringNotContainsString('public', (string) $page->headers->get('Cache-Control'));
    }

    public function test_what_is_compared_is_not_kept(): void
    {
        $id = $this->id('24-MB04');
        $this->postJson("/compare/{$id}")->assertOk();
        $this->visit(self::BAG, 'MISS')->assertSee('"compared":[]', false);
        $this->getJson('/parts')->assertJsonPath('saved.compared', [$id]);
        $this->app['session']->invalidate();
        $this->visit(self::BAG, 'HIT')->assertSee('"compared":[]', false);
        $this->getJson('/parts')->assertJsonPath('saved.compared', []);
    }

    public function test_the_first_visitor_leaves_nothing_in_the_page(): void
    {
        $this->add('24-MB04')->assertOk();
        $this->visit(self::BAG, 'MISS')->assertDontSee('data-sku="24-MB04"', false)->assertDontSee(csrf_token());
        $this->app['session']->invalidate();
        $this->visit(self::BAG, 'HIT')->assertDontSee('data-sku="24-MB04"', false);
    }

    public function test_every_customer_group_has_its_own_page(): void
    {
        $id = $this->id('24-MB01');
        DB::table('catalog_product_entity_tier_price')->insert([
            'entity_id' => $id, 'all_groups' => 0, 'customer_group_id' => 2, 'qty' => 1, 'value' => 11.5, 'website_id' => 0,
        ]);
        $this->visit(self::BAG, 'MISS')->assertSee('$34.00')->assertDontSee('$11.50');

        $customer = CustomerEntity::query()->where('email', 'roni_cost@example.com')->firstOrFail();
        DB::table('customer_entity')->where('entity_id', $customer->entity_id)->update(['group_id' => 2]);
        $this->app->make(Shop::class)->remember($customer->refresh());
        $this->visit(self::BAG, 'MISS')->assertSee('$11.50')->assertSee('Veronica Costello');
        $this->visit(self::BAG, 'HIT')->assertSee('$11.50')->assertSee('Veronica Costello');

        $this->post('/customer/logout');
        $this->get('/');
        $this->visit(self::BAG, 'HIT')->assertSee('$34.00')->assertDontSee('$11.50')->assertDontSee('Veronica');
    }

    public function test_every_language_and_currency_has_its_own_page(): void
    {
        $this->secondStoreView();
        $this->wait();
        $this->visit('/gear/bags.html', 'MISS')->assertSee('$34.00');
        $this->post('/change', ['currency' => 'EUR', 'path' => '']);
        $this->visit('/gear/bags.html', 'MISS')->assertSee('€17.00');
        $this->post('/change', ['store' => 'uk', 'path' => '']);
        $this->visit('/gear/bags.html', 'MISS')->assertSee('Спортивна сумка');
        $this->post('/change', ['store' => 'default', 'path' => '']);
        $this->visit('/gear/bags.html', 'HIT')->assertSee('$34.00')->assertDontSee('Спортивна сумка');
    }

    public function test_what_is_not_kept(): void
    {
        foreach (['/catalogsearch/result?q=bag', '/checkout/cart', '/customer/login', '/gear/bags.html?price[from]=17', '/gear/bags.html?sort=nothing', '/gear/bags.html?p=0'] as $path) {
            $this->get($path);
            $this->assertNotSame('HIT', $this->get($path)->headers->get('X-Laragento-Cache'), $path);
        }
        $this->get('/there-is-no-such-page')->assertNotFound();
        $this->get('/there-is-no-such-page')->assertNotFound();

        // sorting and pages are, and an advertisement gets the page without its own marks
        $this->visit('/gear/bags.html?sort=price', 'MISS');
        $this->visit('/gear/bags.html?sort=price', 'HIT');
        $this->visit(self::BAG.'?utm_source=letter', 'SKIP');
        $this->visit(self::BAG, 'MISS')->assertDontSee('utm_source');
        $this->visit(self::BAG.'?utm_source=letter&gclid=1', 'HIT')->assertDontSee('utm_source');
    }

    public function test_a_message_is_shown_once(): void
    {
        $this->visit(self::BAG, 'MISS');
        $this->from(self::BAG)->post('/newsletter', ['email' => 'somebody@example.com'])->assertRedirect(self::BAG);
        $this->visit(self::BAG, 'SKIP')->assertSee('note-good', false);
        $this->visit(self::BAG, 'HIT')->assertDontSee('note-good', false);
    }

    public function test_magento_clears_what_it_has_changed(): void
    {
        $id = $this->id('24-MB01');
        $this->visit(self::BAG, 'MISS');
        $this->visit('/gear/bags.html', 'MISS');
        $this->visit('/about-us', 'MISS');
        $this->setName($id, 'A New Bag');
        $this->visit(self::BAG, 'HIT')->assertDontSee('A New Bag');

        $this->purge("((^|,)cat_p_{$id}(,|$))|((^|,)cat_p_999999(,|$))")->assertOk();
        $this->visit(self::BAG, 'MISS')->assertSee('A New Bag');
        $this->visit('/gear/bags.html', 'MISS')->assertSee('A New Bag');
        $this->visit('/about-us', 'HIT');

        // a color of a configurable product changes the page of the product
        $this->visit('/chaz-kangeroo-hoodie.html', 'MISS');
        $this->purge('((^|,)cat_p_'.$this->id('MH01-M-Black').'(,|$))');
        $this->visit('/chaz-kangeroo-hoodie.html', 'MISS');

        // a category is in the menu of every page
        $category = DB::table('url_rewrite')->where(['request_path' => 'gear/bags.html', 'store_id' => 1])->value('entity_id');
        $attribute = DB::table('eav_attribute')->where(['entity_type_id' => 3, 'attribute_code' => 'name'])->value('attribute_id');
        DB::table('catalog_category_entity_varchar')->where(['entity_id' => $category, 'attribute_id' => $attribute, 'store_id' => 0])->update(['value' => 'Sacks']);
        $this->visit('/about-us', 'HIT')->assertDontSee('Sacks');
        $this->purge("((^|,)cat_c_{$category}(,|$))");
        $this->visit('/about-us', 'MISS')->assertSee('Sacks');

        $this->visit('/about-us', 'HIT');
        $this->purge('.*');
        $this->visit('/about-us', 'MISS');
    }

    public function test_only_magento_can_clear_it(): void
    {
        $this->visit('/about-us', 'MISS');
        $this->purge('.*', ['REMOTE_ADDR' => '10.0.0.7'])->assertStatus(405);
        $this->purge('.*', ['HTTP_X_FORWARDED_FOR' => '10.0.0.7'])->assertStatus(405);
        $this->purge('')->assertStatus(400);
        $this->visit('/about-us', 'HIT');
    }

    public function test_the_same_tags_from_php_and_from_the_command_line(): void
    {
        $tag = 'cat_p_'.$this->id('24-MB01');
        foreach ([fn () => Cache::make()->clearTags([$tag]), fn () => $this->artisan('laragento:cache:clean', ['--tag' => [$tag]])->assertSuccessful(),
            fn () => $this->artisan('laragento:cache:clean', ['types' => ['FPC'], '--tag' => [$tag]])->expectsOutput("Cleaned: FPC with {$tag}")->assertSuccessful()] as $clear) {
            $this->visit(self::BAG, 'MISS');
            $this->get('/about-us');
            $clear();
            $this->visit('/about-us', 'HIT');
        }
        $this->visit(self::BAG, 'MISS');
        foreach ([['types' => ['FPC']], []] as $what) {
            $this->artisan('laragento:cache:clean', $what)->assertSuccessful();
            $this->visit('/about-us', 'MISS');
            $this->visit('/about-us', 'HIT');
        }
        $this->artisan('laragento:cache:clean', ['types' => ['config', 'data']])->expectsOutput('Cleaned: config, data')->assertSuccessful();
        $this->visit('/about-us', 'HIT');
        $this->artisan('laragento:cache:status')->expectsTable(['type', 'is on'], [['config', 'yes'], ['data', 'yes'], ['FPC', 'yes']]);
    }

    public function test_a_change_of_the_settings_is_seen_at_once(): void
    {
        $this->visit('/about-us', 'MISS');
        $this->visit('/about-us', 'HIT');
        $this->secondStoreView();
        $this->get('/about-us')->assertSee('data-switcher="store"', false);
        $this->setting('general/locale/code', 'uk_UA');
        $this->get('/about-us')->assertSee('<html lang="uk"', false);
    }

    public function test_the_last_one_is_sold(): void
    {
        $this->setting('cataloginventory/options/show_out_of_stock', 1);
        $this->wait();
        DB::table('cataloginventory_stock_item')->where('product_id', $this->id('24-MB04'))->update(['qty' => 1]);
        $path = '/'.DB::table('url_rewrite')->where(['entity_type' => 'product', 'entity_id' => $this->id('24-MB04'), 'store_id' => 1])
            ->whereNull('metadata')->value('request_path');
        $this->visit($path, 'MISS');
        $this->visit($path, 'HIT');
        $this->add('24-MB04')->assertOk();
        $this->postJson('/checkout', ['email' => 'guest@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertSuccessful();
        $this->assertNotSame('HIT', $this->get($path)->headers->get('X-Laragento-Cache'));
    }

    public function test_it_can_be_switched_off(): void
    {
        foreach ([['config', 'data'], []] as $types) {
            Cache::make()->using($types ? cache()->store() : null, 3600, $types);
            $this->visit(self::BAG, 'SKIP');
            $this->visit(self::BAG, 'SKIP')->assertSee('Joust Duffle Bag');
            $this->visit('/gear/bags.html', 'SKIP')->assertSee('$34.00');
        }
    }

    private function visit(string $path, string $state)
    {
        $response = $this->get($path)->assertOk();
        $this->assertSame($state, $response->headers->get('X-Laragento-Cache'), $path);

        return $response;
    }

    private function purge(string $pattern, array $server = [])
    {
        return $this->call('PURGE', '/', server: ['HTTP_X_MAGENTO_TAGS_PATTERN' => $pattern] + $server + ['REMOTE_ADDR' => '127.0.0.1']);
    }

    private function setName(int $id, string $name): void
    {
        $attribute = DB::table('eav_attribute')->where(['entity_type_id' => 4, 'attribute_code' => 'name'])->value('attribute_id');
        DB::table('catalog_product_entity_varchar')->where(['entity_id' => $id, 'attribute_id' => $attribute, 'store_id' => 0])->update(['value' => $name]);
    }
}
