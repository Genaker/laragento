<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Laragento\Modules\Reviews;
use Laragento\Modules\Search;
use Laragento\Modules\Tokens;
use Tests\TestCase;

/** Reviews, search, categories around, and everything that needs a login */
class CustomerApiTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'laragento-api@example.com';
    private const PASSWORD = 'Strong-pass-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        Tokens::make()->useKey("the-old-key\nthe-key-of-the-tests");
    }

    // categories

    public function test_categories_around(): void
    {
        $this->assertSame(['Men', 'Tops'], array_column(Categories::make()->parents(14), 'name'));
        $this->assertSame('Tops', Categories::make()->parent(14)['name']);
        $men = Categories::make()->parents(14)[0];
        $this->assertNull(Categories::make()->parent($men['id']));
        $this->assertSame([], Categories::make()->parents(99999));
        $this->assertSame(['Tops', 'Bottoms'], array_column(Categories::make()->children($men['id']), 'name'));
        $this->assertSame(Categories::make()->children($men['id']), Categories::make()->get($men['id'])['children']);
        $this->assertContains('Jackets', array_column(Categories::make()->tree(from: $men['id'])[0]['children'], 'name'));
        $this->assertSame([], Categories::make()->children(14));
    }

    // search

    public function test_search(): void
    {
        $names = fn (string $text) => array_column(Search::make()->products($text, perPage: 100)['items'], 'name');
        $this->assertContains('Chaz Kangeroo Hoodie', $names('kangeroo'));
        $this->assertSame($names('hoodie'), $names('HOODIES'));
        $this->assertSame('Chaz Kangeroo Hoodie', $names('hoodie chaz')[0]);
        $this->assertContains('Chaz Kangeroo Hoodie', $names('MH01-M-Black'), 'the SKU of a product inside it');
        $this->assertSame([], $names('hoodie nothinglikethis'));
        foreach (['', ' ', '%', '_', "'", '\\', 'a'] as $text) {
            $this->assertSame([], $names($text), $text);
        }
        $found = Search::make()->products('hoodie', ['price' => [50, null]], 'price', 1, 5);
        $this->assertLessThanOrEqual(5, count($found['items']));
        $this->assertGreaterThanOrEqual(50, $found['items'][0]['price']);
        $this->getJson('/api/search?q=hoodie&price=50-&sort=price&per_page=5')->assertOk()->assertJsonPath('total', $found['total']);
        // what is not a filter of the shop is not a filter: links from letters and ads have their own parameters
        $this->getJson('/api/search?q=hoodie&utm_source=mail&_=1')->assertOk()->assertJsonPath('total', $this->getJson('/api/search?q=hoodie')->json('total'));
        $this->getJson('/api/search?q=hoodie&filter[nothing]=1')->assertStatus(422);
        $this->getJson('/api/search?q[]=hoodie')->assertOk()->assertJsonPath('total', 0);
    }

    // reviews

    public function test_review_waits_for_an_approval(): void
    {
        $before = Reviews::make()->list('24-MB01');
        $this->assertGreaterThan(0, $before['summary']['count']);
        $this->assertSame($before['summary']['count'], $before['total']);
        $this->assertGreaterThan(0, $before['items'][0]['ratings'][0]['stars']);

        $id = Reviews::make()->add('24-MB01', 'Great bag', "It's <b>light</b>", 'Anna', ['Rating' => 4]);
        $this->assertSame($before, Reviews::make()->list('24-MB01'));
        DB::table('review')->where('review_id', $id)->update(['status_id' => 1]);
        $review = Reviews::make()->list('24-MB01')['items'][0];
        $this->assertSame([$id, 'Great bag', "It's <b>light</b>", 'Anna', 4],
            [$review['id'], $review['title'], $review['text'], $review['nickname'], $review['ratings'][0]['stars']]);
        $this->assertCount(1, Reviews::make()->list('24-MB01', 2, 1)['items']);
        $this->assertSame(['count' => 0, 'percent' => 0], Reviews::make()->summaries([99999])[99999]);
    }

    public function test_reviews_are_not_counted_and_not_asked_for_when_there_are_none(): void
    {
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            $asked[] = $query->sql;
        });
        $id = (int) DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $known = Reviews::make()->summary($id);

        $asked = [];
        $list = Reviews::make()->list($id, summary: $known);
        $this->assertSame($known['count'], $list['total']);
        $this->assertNotEmpty($list['items']);
        $this->assertSame([], preg_grep('/count\\(|review_entity_summary/i', $asked));

        $asked = [];
        $none = Reviews::make()->list($id, summary: ['count' => 0, 'percent' => 0]);
        $this->assertSame([[], 0, 1], [$none['items'], $none['total'], $none['pages']]);
        $this->assertSame([], preg_grep('/review/i', $asked));
    }

    public function test_wrong_reviews(): void
    {
        $count = DB::table('review')->count();
        foreach ([
            ['24-MB01', ' ', 'text', 'Anna'], ['24-MB01', 'title', '', 'Anna'], ['24-MB01', 'title', 'text', str_repeat('a', 129)],
            ['24-MB01', 'title', 'text', 'Anna', ['Rating' => 6]], ['24-MB01', 'title', 'text', 'Anna', ['Nothing' => 5]],
            ['nothing', 'title', 'text', 'Anna'], ['MH01-M-Black', 'title', 'text', 'Anna'],
        ] as $review) {
            try {
                Reviews::make()->add(...$review);
                $this->fail(json_encode($review));
            } catch (ModuleException) {
            }
        }
        $this->setting('catalog/review/allow_guest', 0);
        $id = DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $review = ['title' => 'Great', 'text' => 'Light', 'nickname' => 'Anna', 'stars' => ['Rating' => 5]];
        $this->postJson("/api/products/{$id}/reviews", $review)->assertStatus(422);
        $this->assertSame($count, DB::table('review')->count());

        $customer = $this->customer();
        $review = $this->withToken(Tokens::make()->issue($customer))->postJson("/api/products/{$id}/reviews", $review)->assertCreated()->json('id');
        $this->assertEquals($customer->entity_id, DB::table('review_detail')->where('review_id', $review)->value('customer_id'));
        $this->getJson("/api/products/{$id}/reviews")->assertOk()->assertJsonMissing(['id' => $review]);
        $this->getJson('/api/ratings')->assertOk()->assertJsonPath('0.code', 'Rating');
    }

    // tokens

    public function test_token(): void
    {
        $customer = $this->customer();
        $token = Tokens::make()->issue($customer);
        $this->assertSame($customer->entity_id, Tokens::make()->customer($token)->entity_id);
        [$header, $claims, $sign] = explode('.', $token);
        $encode = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $other = $encode(['uid' => 1, 'utypid' => 3, 'iat' => time(), 'exp' => time() + 60]);
        foreach ([
            null, '', 'a.b', 'a.b.c', "{$header}.{$other}.{$sign}", "{$header}.{$claims}.", "{$header}.{$claims}.{$sign}A",
            $encode(['alg' => 'none']).".{$claims}.", $encode(['alg' => 'none']).".{$claims}.{$sign}", "{$header}..{$sign}",
        ] as $wrong) {
            $this->assertNull(Tokens::make()->customer($wrong), (string) $wrong);
        }
        Tokens::make()->useKey('the-old-key');
        $this->assertNull(Tokens::make()->customer($token), 'signed with another key');
        Tokens::make()->useKey('the-key-of-the-tests');

        $this->setting('webapi/jwtauth/customer_expiration', 0);
        $this->assertNull(Tokens::make()->customer(Tokens::make()->issue($customer)), 'its time is over');
        $this->setting('webapi/jwtauth/customer_expiration', 60);
        $this->assertNotNull(Tokens::make()->customer($token));
        Tokens::make()->revoke($customer);
        Tokens::make()->revoke($customer);
        $this->assertNull(Tokens::make()->customer($token));
        DB::table('jwt_auth_revoked')->where('user_id', $customer->entity_id)->delete();
        DB::table('customer_entity')->where('entity_id', $customer->entity_id)->update(['is_active' => 0]);
        $this->assertNull(Tokens::make()->customer($token));

        $this->setting('webapi/jwtauth/jwt_alg', 'A128KW');
        $this->expectException(ModuleException::class);
        Tokens::make()->issue($customer);
    }

    public function test_token_of_an_admin_is_not_of_a_customer(): void
    {
        $this->customer();
        $sign = new \ReflectionMethod(Tokens::class, 'sign');
        $encode = fn (string $data) => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $body = $encode('{"kid":"1","alg":"HS256"}').'.'.$encode(json_encode(['uid' => 1, 'utypid' => 2, 'iat' => time(), 'exp' => time() + 60]));
        $this->assertNull(Tokens::make()->customer($body.'.'.$encode($sign->invoke(Tokens::make(), $body, 'HS256'))));
    }

    // the API with a login

    public function test_from_a_visitor_to_a_customer(): void
    {
        $customer = $this->customer();
        Carts::make()->add(Carts::make()->create($customer), '24-MB01', 1);
        $guest = $this->postJson('/api/carts')->assertCreated()->json('id');
        $this->postJson("/api/carts/{$guest}/items", ['sku' => '24-MB01', 'qty' => 2])->assertOk();
        $this->postJson("/api/carts/{$guest}/items", ['sku' => 'MH01', 'options' => ['color' => 'Black', 'size' => 'M']])->assertOk();

        $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => 'wrong'])->assertUnauthorized();
        $this->postJson('/api/customer/token')->assertUnauthorized();
        $token = $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => self::PASSWORD, 'cart' => $guest])
            ->assertOk()->assertJsonPath('customer.email', self::EMAIL)->json('token');
        $this->getJson("/api/carts/{$guest}")->assertNotFound();
        $this->getJson('/api/carts/mine')->assertUnauthorized();

        $this->withToken($token);
        $this->getJson('/api/customer')->assertOk()->assertJsonPath('first_name', 'Anna')->assertJsonMissingPath('password_hash');
        $cart = $this->getJson('/api/carts/mine')->assertOk()->json();
        $this->assertEquals([['24-MB01', 3], ['MH01-M-Black', 1]], array_map(fn ($item) => [$item['sku'], $item['qty']], $cart['items']));
        $this->putJson('/api/carts/mine/items/24-MB01', ['qty' => 1])->assertOk()->assertJsonPath('qty', 2);
        $this->deleteJson('/api/carts/mine/items/MH01-M-Black')->assertOk()->assertJsonCount(1, 'items');
        $this->assertSame('mine', $this->postJson('/api/carts')->json('id'));

        $this->deleteJson('/api/customer/token')->assertNoContent();
        $this->getJson('/api/customer')->assertUnauthorized();
        $this->getJson('/api/products/1')->assertUnauthorized();
    }

    public function test_registration(): void
    {
        $data = ['email' => self::EMAIL, 'password' => self::PASSWORD, 'first_name' => 'Anna', 'last_name' => 'Bond'];
        $this->postJson('/api/customer', ['password' => 'weak'] + $data)->assertStatus(422);
        $token = $this->postJson('/api/customer', $data)->assertCreated()->json('token');
        $this->postJson('/api/customer', $data)->assertStatus(422);
        $this->withToken($token)->getJson('/api/customer')->assertOk()->assertJsonPath('last_name', 'Bond');
        // other capitals are the same account
        $this->postJson('/api/customer', ['email' => ucfirst(self::EMAIL)] + $data)->assertStatus(422);
        $this->postJson('/api/customer/token', ['email' => strtoupper(self::EMAIL), 'password' => self::PASSWORD])->assertOk();
    }

    public function test_registration_with_a_confirmation(): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'customer/create_account/confirm'], ['value' => 1]);
        $data = ['email' => self::EMAIL, 'password' => self::PASSWORD, 'first_name' => 'Anna', 'last_name' => 'Bond'];
        $this->postJson('/api/customer', $data)->assertStatus(202)->assertJsonMissingPath('token')->assertJsonPath('customer.email', self::EMAIL);
        $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertStatus(401);
        $customer = Customers::make()->find(self::EMAIL);
        $this->assertNull(Customers::make()->confirm((int) $customer->entity_id, 'wrong'));
        $this->assertNotNull(Customers::make()->confirm((int) $customer->entity_id, $customer->confirmation));
        $this->assertNull(Customers::make()->confirm((int) $customer->entity_id, $customer->confirmation), 'only once');
        $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk();
    }

    public function test_a_new_password_ends_the_tokens(): void
    {
        $customer = Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $token = $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk()->json('token');
        // the tokens use the true clock; a login in the same second as the new password stays good
        sleep(2);
        Customers::make()->setPassword($customer, 'Another-pass-2');
        $this->withToken($token)->getJson('/api/customer')->assertStatus(401);
    }

    public function test_prices_of_the_group(): void
    {
        $id = DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $customer = $this->customer();
        DB::table('customer_entity')->where('entity_id', $customer->entity_id)->update(['group_id' => 2]);
        DB::table('catalog_product_entity_tier_price')->insert([
            'entity_id' => $id, 'all_groups' => 0, 'customer_group_id' => 2, 'qty' => 1, 'value' => 7, 'website_id' => 0,
        ]);
        $this->assertNotEquals(7, $this->getJson("/api/products/{$id}")->json('price'));
        $this->withToken(Tokens::make()->issue($customer))->getJson("/api/products/{$id}")->assertOk()->assertJsonPath('price', 7);
    }

    public function test_orders(): void
    {
        $order = DB::table('sales_order')->whereNotNull('customer_id')->orderByDesc('entity_id')->first()
            ?? DB::table('sales_order')->orderByDesc('entity_id')->first();
        $customer = $this->customer();
        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['customer_id' => $customer->entity_id]);
        $list = Orders::make()->ofCustomer($customer);
        $this->assertSame([1, $order->increment_id], [$list['total'], $list['items'][0]['number']]);
        $this->withToken(Tokens::make()->issue($customer));
        $this->getJson('/api/customer/orders')->assertOk()->assertJsonPath('total', 1);
        $full = $this->getJson("/api/customer/orders/{$order->increment_id}")->assertOk()->json();
        $this->assertNotEmpty($full['items']);
        $this->assertEqualsWithDelta((float) $order->subtotal, array_sum(array_column($full['items'], 'total')), 0.01);

        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['customer_id' => null]);
        $this->getJson("/api/customer/orders/{$order->increment_id}")->assertNotFound();
    }

    private function customer(): CustomerEntity
    {
        return Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
    }

    private function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
    }

    public function test_a_product_with_its_parts(): void
    {
        $id = DB::table('catalog_product_entity')->where('sku', 'MH01')->value('entity_id');
        $main = $this->getJson("/api/products/{$id}")->assertOk()->json();
        $this->assertArrayNotHasKey('gallery', $main);
        $gallery = $this->getJson("/api/products/{$id}/gallery")->json();
        $this->assertSame($main + ['gallery' => $gallery], $this->getJson("/api/products/{$id}?with=gallery")->json());
        $this->assertSame(\Laragento\Modules\Products::PARTS, array_slice(array_keys($this->getJson("/api/products/{$id}?with=all")->json()), -count(\Laragento\Modules\Products::PARTS)));
        $this->getJson("/api/products/{$id}?with=secret")->assertStatus(422);
    }
}
