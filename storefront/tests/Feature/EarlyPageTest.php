<?php

namespace Tests\Feature;

use App\EarlyPage;
use App\Http\Middleware\VisitorSession;
use App\MagentoCache;
use App\Shop;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Cache;
use Tests\TestCase;

/** The answer before Laravel starts, and the pages of customer groups that are the same for many */
class EarlyPageTest extends TestCase
{
    private const BAG = '/joust-duffle-bag.html';

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('core_config_data')->update(['updated_at' => '2020-01-01 00:00:00']);
        $this->folder = sys_get_temp_dir().'/early-'.uniqid();
        mkdir("{$this->folder}/framework", 0700, true);
        $this->app->useStoragePath($this->folder);
        config(['cache.stores.early' => ['driver' => 'file', 'path' => "{$this->folder}/cache"]]);
        Cache::make()->using(cache()->store('early'), 3600);
    }

    protected function tearDown(): void
    {
        Cache::make()->using(null);
        (new Filesystem)->deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_the_same_page_comes_without_laravel(): void
    {
        config(['store.edge.seconds' => 600]);
        $this->assertNull($this->early(self::BAG));
        $first = $this->get(self::BAG)->assertOk();
        $page = $this->early(self::BAG);
        $this->assertSame($first->getContent(), gzdecode($page['body']));
        $this->assertSame([$first->headers->get('Cache-Tag')], $page['headers']['Cache-Tag']);
        $this->assertStringContainsString('s-maxage=600', $page['headers']['Cache-Control'][0]);
        $this->assertArrayNotHasKey('Set-Cookie', $page['headers']);
        // an advertisement and a cookie of somebody else change nothing
        $this->assertSame($page, $this->early(self::BAG.'?gclid=1', ['_ga' => 'GA1']));
        // another page, address of the store or filter is another thing
        foreach ([self::BAG.'?p=2', self::BAG.'?color=5', self::BAG.'?p[]=1', self::BAG.'?___store=uk', '/gear/bags.html'] as $path) {
            $this->assertNull($this->early($path), $path);
        }
        $this->assertNull($this->early(self::BAG, server: ['HTTP_HOST' => 'other.test']));
        $this->assertNull($this->early(self::BAG, server: ['REQUEST_METHOD' => 'POST']));
        // nobody trusts this header when no proxy is set
        $this->assertSame($page, $this->early(self::BAG, server: ['HTTP_X_FORWARDED_HOST' => 'evil.test']));
    }

    public function test_only_who_has_no_pages_of_his_own_gets_it(): void
    {
        $this->get(self::BAG)->assertOk();
        $session = [config('session.cookie') => 'x'];
        $this->assertNotNull($this->early(self::BAG, $session + ['store_visitor' => 'guest']));
        $this->assertNull($this->early(self::BAG, $session + ['store_visitor' => 'own']));
        $this->assertNull($this->early(self::BAG, $session));
        $this->assertNull($this->early(self::BAG, $session + ['store_visitor' => 'own', VisitorSession::VARY => 'made up']));
        $this->assertNull($this->early(self::BAG, [VisitorSession::VARY => 'made up']));
    }

    public function test_what_is_cleared_is_not_answered(): void
    {
        $clear = [
            fn () => Cache::make()->clearTags(['cat_p_'.$this->id('24-MB01')]),
            fn () => Cache::make()->clearType('FPC', ['cat_p_'.$this->id('24-MB01')]),
            fn () => Cache::make()->clearType('FPC'),
            fn () => Cache::make()->clear(),
            fn () => cache()->store('early')->forget('laragento.cleared'),
        ];
        foreach ($clear as $number => $change) {
            $this->get(self::BAG)->assertOk();
            $this->assertNotNull($this->early(self::BAG), "before {$number}");
            $change();
            $this->assertNull($this->early(self::BAG), "after {$number}");
        }
        $this->get(self::BAG)->assertOk();
        Cache::make()->clearTags(['cat_p_'.$this->id('24-MB04')]);
        $this->assertNotNull($this->early(self::BAG));
    }

    public function test_a_page_from_the_cache_is_not_younger_than_it_is(): void
    {
        config(['store.cache_early' => false]);
        $this->get(self::BAG)->assertHeader('X-Laragento-Cache', 'MISS');
        $this->assertFileDoesNotExist($this->folder.EarlyPage::FILE);
        config(['store.cache_early' => true, 'store.cache_seconds' => 1]);
        usleep(1_100_000);
        $this->get(self::BAG)->assertHeader('X-Laragento-Cache', 'HIT');
        $this->assertNull($this->early(self::BAG));
    }

    public function test_once_in_a_minute_laravel_looks_at_the_settings(): void
    {
        $this->get(self::BAG)->assertOk();
        touch($this->folder.EarlyPage::FILE, time() - 61);
        clearstatcache();
        $this->assertNull($this->early(self::BAG));
        clearstatcache();
        // the others do not wait for it
        $this->assertNotNull($this->early(self::BAG));
        $this->setting('general/store_information/name', 'Another name');
        DB::table('core_config_data')->where('path', 'general/store_information/name')->update(['updated_at' => '2021-01-01 00:00:00']);
        $this->get('/gear/bags.html')->assertOk();
        $this->assertNull($this->early(self::BAG));
        // a change right now: nobody knows which settings a page has
        DB::table('core_config_data')->where('path', 'general/store_information/name')->update(['updated_at' => DB::raw('localtimestamp')]);
        $this->get(self::BAG)->assertOk();
        $this->assertFileDoesNotExist($this->folder.EarlyPage::FILE);
    }

    public function test_redis_and_the_redis_of_magento(): void
    {
        $redis = $this->redis();
        config(['cache.stores.early-redis' => ['driver' => 'redis', 'connection' => 'early']]);
        foreach ([cache()->store('early-redis'), new MagentoCache($redis, 'm1_'), new MagentoCache($redis, 'm1_', MagentoCache::ZEND)] as $number => $store) {
            $this->emptyRedis($redis);
            if ($store instanceof MagentoCache) {
                $store->watch('menu', fn () => ['cat_c_4']);
                $store->lost();
            }
            Cache::make()->using($store, 3600);
            $first = $this->get(self::BAG)->assertOk();
            $this->assertSame($first->getContent(), gzdecode($this->early(self::BAG)['body'] ?? ''), "store {$number}");
            if ($store instanceof MagentoCache) {
                // Magento has deleted it: the menu is old
                $store->delete('watch.menu');
                $this->assertNull($this->early(self::BAG), "store {$number}");
            }
            Cache::make()->clearTags(['cat_p_'.$this->id('24-MB01')]);
            $this->assertNull($this->early(self::BAG), "store {$number}");
        }
        $this->emptyRedis($redis);
    }

    public function test_the_customers_of_a_group_share_a_page(): void
    {
        config(['store.parts' => 'all', 'store.edge.seconds' => 600]);
        $this->get(self::BAG)->assertOk();
        $customer = CustomerEntity::query()->where('email', 'roni_cost@example.com')->firstOrFail();
        app(Shop::class)->login($customer);
        // the first page is his own and says which group he is in
        $own = $this->get(self::BAG)->assertSee('My Orders')->assertHeaderMissing('Cache-Tag')->assertCookie(VisitorSession::COOKIE, 'own', false);
        $vary = $own->getCookie(VisitorSession::VARY, false)->getValue();
        $this->assertSame(64, strlen($vary));

        $this->withCookie(config('session.cookie'), app('session')->getId())->withUnencryptedCookie(VisitorSession::COOKIE, 'own');
        $page = $this->withUnencryptedCookie(VisitorSession::VARY, $vary)->get(self::BAG)->assertHeader('Cache-Tag')
            ->assertDontSee('My Orders')->assertDontSee(csrf_token())->assertDontSee('Veronica');
        $this->assertSame([], $page->headers->getCookies());
        $cookies = [config('session.cookie') => 'x', 'store_visitor' => 'own', VisitorSession::VARY => $vary];
        $this->assertSame($page->getContent(), gzdecode($this->early(self::BAG, $cookies)['body']));
        $this->withCredentials()->getJson('/parts')->assertCookie(VisitorSession::VARY, $vary, false);

        // a made up group: his own page and the right cookie again
        $this->withUnencryptedCookie(VisitorSession::VARY, 'made up')->get(self::BAG)->assertHeaderMissing('Cache-Tag')->assertCookie(VisitorSession::VARY, $vary, false);

        // a guest with the cookie of a customer gets nothing that others could get after him, and loses it
        app(Shop::class)->logout();
        $this->withUnencryptedCookie(VisitorSession::VARY, $vary)->get(self::BAG)->assertHeaderMissing('Cache-Tag')->assertCookieExpired(VisitorSession::VARY);
    }

    public function test_a_waiting_message_makes_the_next_page_his_own(): void
    {
        $this->get(self::BAG);
        $this->from(self::BAG)->post('/customer/login', ['email' => 'nobody', 'password' => ''])->assertRedirect(self::BAG)->assertCookie(VisitorSession::COOKIE, 'own', false);
        $this->get(self::BAG)->assertHeader('X-Laragento-Cache', 'SKIP')->assertCookie(VisitorSession::COOKIE, 'guest', false);
    }

    public function test_fastly_gets_its_own_names(): void
    {
        config(['store.edge.seconds' => 600, 'store.edge.for' => 'fastly']);
        $keys = explode(' ', $this->get(self::BAG)->assertHeaderMissing('Cache-Tag')->headers->get('Surrogate-Key'));
        $this->assertContains('p'.$this->id('24-MB01'), $keys);
        $this->assertContains('text', $keys);
        $menu = DB::table('catalog_category_entity')->where('level', 2)->min('entity_id');
        $this->assertContains("c{$menu}", $keys);
        $this->assertSame([], preg_grep('/^(cat_p_|cat_c_|cms_)/', $keys));
    }

    private function early(string $path, array $cookies = [], array $server = []): ?array
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        // as the test client asks
        $server += ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path] + request()->server->all();

        return (new EarlyPage($this->folder, $server, $cookies, $query))->find();
    }

    /** A real server: its answers are read without Laravel here */
    private function redis(): Connection
    {
        if (! extension_loaded('redis')) {
            $this->markTestSkipped('The PHP extension redis is needed');
        }
        config(['database.redis.client' => 'phpredis', 'database.redis.early' => ['prefix' => 'early-test:'] + config('database.redis.cache')]);
        try {
            $redis = app('redis')->connection('early');
            $redis->ping();
        } catch (\RedisException) {
            $this->markTestSkipped('Redis is needed at REDIS_HOST');
        }

        return $redis;
    }

    /** Only what this test has written */
    private function emptyRedis(Connection $redis): void
    {
        foreach ($redis->client()->keys('*') as $name) {
            $redis->client()->del(substr($name, strlen('early-test:')));
        }
    }
}
