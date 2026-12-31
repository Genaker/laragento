<?php

namespace Tests\Feature;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laragento\Modules\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Enterprise;
use Tests\TestCase;

/**
 * The same question to a real Magento and to Laragento must give the same values.
 *
 * The questions are magento/*.graphql, the answer of Magento is next to each of them. With MAGENTO_URL, the address of a Magento
 * on the same database, Magento is asked now and its answers are written again.
 */
class SameAsMagentoTest extends TestCase
{
    use Enterprise;

    private const FOLDER = __DIR__.'/magento/';

    /** Magento does not promise an order here: reviews of one second, options of a product, attributes; regions are sorted by the database */
    private const ANY_ORDER = ['reviews.items', 'configurable_options', 'variants.*.attributes', 'customAttributeMetadataV2.items', 'available_regions'];

    /** What a change of a product in changeShop() touches, with the column of the product */
    private const CHANGED = ['catalog_product_entity_decimal' => 'entity_id', 'catalog_product_entity_datetime' => 'entity_id', 'catalog_product_entity_int' => 'entity_id',
        'catalog_product_entity_tier_price' => 'entity_id', 'catalog_product_index_price' => 'entity_id', 'cataloginventory_stock_item' => 'product_id', 'cataloginventory_stock_status' => 'product_id'];

    private ?array $filters = null;

    private ?array $options = null;

    private const LOGIN = 'mutation { generateCustomerToken(email: "roni_cost@example.com", password: "roni_cost3@example.com") { token } }';

    protected function features(): string
    {
        return 'graphql';
    }

    /** The shop stays as Magento sees it */
    protected function prepareShop(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Tokens::make()->useKey(str_repeat('k', 32));
    }

    public static function questions(): iterable
    {
        foreach (glob(self::FOLDER.'*.graphql') as $file) {
            $name = basename($file, '.graphql');
            in_array($name, ['cart', 'customer', 'words']) || str_starts_with($name, 'changed-') || yield $name => [$name];
        }
    }

    #[DataProvider('questions')]
    public function test_a_question_has_the_answer_of_magento(string $name): void
    {
        $this->assertSameValues($this->magento($name), $this->laragento($name));
    }

    public function test_a_customer_has_the_answer_of_magento(): void
    {
        $magento = $this->magento('customer', fn () => [[], $this->token($this->askMagento(self::LOGIN))]);
        $token = $this->token($this->postJson('/graphql', ['query' => self::LOGIN])->json());

        $this->assertSameValues($magento, $this->laragento('customer', [], $token));
    }

    public function test_a_cart_has_the_answer_of_magento(): void
    {
        $magento = $this->magento('cart', function () {
            $cart = $this->askMagento('mutation { createEmptyCart }')['data']['createEmptyCart'];
            $this->askMagento('mutation ($cart: String!) { addProductsToCart(cartId: $cart, cartItems: [
                {sku: "24-MB01", quantity: 2}, {sku: "MH01", quantity: 1, selected_options: ["Y29uZmlndXJhYmxlLzkzLzQ5", "Y29uZmlndXJhYmxlLzE0NC8xNjg="]}, {sku: "24-UG06", quantity: 3}
            ]) { user_errors { message } } }', ['cart' => $cart]);

            return [['cart' => $cart], []];
        });
        $cart = $this->postJson('/api/carts')->json('id');
        foreach ([['24-MB01', 2, []], ['MH01', 1, ['size' => 'M', 'color' => 'Black']], ['24-UG06', 3, []]] as [$sku, $qty, $options]) {
            $this->postJson("/api/carts/{$cart}/items", ['sku' => $sku, 'qty' => $qty, 'options' => $options])->assertOk();
        }

        $this->assertSameValues($magento, $this->laragento('cart', ['cart' => $cart]));
    }

    /** Discounts, prices for a quantity and for a group, sold out products, variants that are sold out or switched off: the demo store has almost none */
    #[TestWith(['changed-prices'])]
    #[TestWith(['changed-prices-of-a-customer', true])]
    #[TestWith(['changed-variants'])]
    public function test_a_changed_shop_has_the_answer_of_magento(string $name, bool $isCustomer = false): void
    {
        $magento = $this->magentoOfAChangedShop($name, $isCustomer);
        $this->changeShop();
        $headers = $isCustomer ? $this->token($this->postJson('/graphql', ['query' => self::LOGIN])->json()) : [];

        $this->assertSameValues($magento, $this->laragento($name, [], $headers));
    }

    private function changeShop(): void
    {
        $this->discount('24-MB02', 40);
        $this->discount('24-WB03', 10, until: '2020-01-01 00:00:00');
        $this->tierPrice('24-MB05', 5, 30);
        $this->tierPrice('24-MB06', 1, 20, group: 1);
        $this->discount('WH01-XS-Green', 30);
        DB::table('catalog_product_index_price')->where('entity_id', $this->id('WH01'))->update(['min_price' => 30]);
        foreach (['24-WB05', 'WH01-S-Green'] as $soldOut) {
            DB::table('cataloginventory_stock_item')->where('product_id', $this->id($soldOut))->update(['qty' => 0, 'is_in_stock' => 0]);
            DB::table('cataloginventory_stock_status')->where('product_id', $this->id($soldOut))->update(['qty' => 0, 'stock_status' => 0]);
        }
        DB::table('catalog_product_entity_int')->where('entity_id', $this->id('WH01-M-Green'))->where('attribute_id', $this->attribute('status'))->update(['value' => 2]);
        DB::table('catalog_product_index_price')->where('entity_id', $this->id('WH01-M-Green'))->delete();
    }

    private function discount(string $sku, float $price, ?string $until = null): void
    {
        $row = fn (string $code) => ['entity_id' => $this->id($sku), 'store_id' => 0, 'attribute_id' => $this->attribute($code)];
        DB::table('catalog_product_entity_decimal')->updateOrInsert($row('special_price'), ['value' => $price]);
        if ($until) {
            DB::table('catalog_product_entity_datetime')->updateOrInsert($row('special_to_date'), ['value' => $until]);
        } else {
            $this->indexPrice($sku, $price);
        }
    }

    private function tierPrice(string $sku, int $qty, float $price, ?int $group = null): void
    {
        DB::table('catalog_product_entity_tier_price')->insert(['entity_id' => $this->id($sku), 'all_groups' => (int) ($group === null), 'customer_group_id' => $group ?? 0, 'qty' => $qty, 'value' => $price, 'website_id' => 0]);
        $qty > 1 || $this->indexPrice($sku, $price, $group);
    }

    private function indexPrice(string $sku, float $price, ?int $group = null): void
    {
        DB::table('catalog_product_index_price')->where('entity_id', $this->id($sku))->when($group !== null, fn ($rows) => $rows->where('customer_group_id', $group))
            ->update(['final_price' => $price, 'min_price' => $price, 'max_price' => $price]);
    }

    private function attribute(string $code): int
    {
        return (int) DB::table('eav_attribute')->where('entity_type_id', 4)->where('attribute_code', $code)->value('attribute_id');
    }

    /** Magento sees only what is committed, so the products are changed for the time of its answer and get their rows back */
    private function magentoOfAChangedShop(string $name, bool $isCustomer): array
    {
        if (! getenv('MAGENTO_URL')) {
            return $this->magento($name);
        }
        $products = DB::table('catalog_product_entity')->where('sku', 'like', '24-%')->orWhere('sku', 'like', 'WH01%')->pluck('entity_id');
        $rows = fn (string $table) => DB::table($table)->whereIn(self::CHANGED[$table], $products);
        $before = array_map(fn ($table) => $rows($table)->get()->map(fn ($row) => (array) $row), array_combine($tables = array_keys(self::CHANGED), $tables));
        $this->changeShop();
        DB::commit();
        try {
            return $this->magento($name, fn () => [[], $isCustomer ? $this->token($this->askMagento(self::LOGIN)) : []]);
        } finally {
            DB::beginTransaction();
            foreach ($before as $table => $old) {
                $rows($table)->delete();
                $old->chunk(200)->each(fn ($some) => DB::table($table)->insert($some->values()->all()));
            }
            DB::commit();
            DB::beginTransaction();
        }
    }

    /** /api has a shorter form of its own, so its values are put next to the ones of Magento */
    #[TestWith(['product-simple', '24-MB01'])]
    #[TestWith(['product-configurable', 'MH01'])]
    #[TestWith(['product-grouped', '24-WG085_Group'])]
    #[TestWith(['product-bundle', '24-WG080'])]
    #[TestWith(['product-downloadable', '240-LV05'])]
    public function test_a_product_of_the_api_has_the_values_of_magento(string $name, string $sku): void
    {
        $magento = $this->magento($name)['data']['products']['items'][0];
        $product = $this->getJson("/api/products/sku/{$sku}")->assertOk()->json();

        $this->assertSameValues([$this->card($magento)], [$this->apiCard($product)]);
        $this->assertSame($magento['description']['html'], $product['description']);
    }

    #[TestWith(['category-second-page', '/api/categories/4/products?sort=-name&per_page=5&page=2'])]
    #[TestWith(['category-color', '/api/categories/12/products?color=49&sort=name'])]
    #[TestWith(['search', '/api/search?q=tank&sort=name&per_page=50'])]
    public function test_a_list_of_the_api_has_the_products_of_magento(string $name, string $address): void
    {
        $magento = $this->magento($name)['data']['products'];
        $list = $this->getJson($address)->assertOk()->json();

        $this->assertSame($magento['total_count'], $list['total']);
        $this->assertSameValues(array_map($this->card(...), $magento['items']), array_map($this->apiCard(...), $list['items']));
    }

    /** The search is not the one of Magento: without a search server "bag" finds "baggy" too. More products may not be missing or odd than now */
    #[TestWith(['bag', 0, 2])]
    #[TestWith(['tank', 0, 0])]
    #[TestWith(['yoga', 3, 0])]
    #[TestWith(['hoodie', 1, 0])]
    #[TestWith(['pant', 13, 1])]
    public function test_the_search_finds_almost_the_products_of_magento(string $word, int $missing, int $odd): void
    {
        $magento = array_column($this->magento('words')['data'][$word]['items'], 'sku');
        $laragento = array_column($this->laragento('words')['data'][$word]['items'], 'sku');

        $this->assertLessThanOrEqual($odd, count(array_diff($laragento, $magento)));
        $this->assertLessThanOrEqual($missing, count(array_diff($magento, $laragento)));
    }

    public function test_filters_of_the_api_count_as_magento(): void
    {
        $magento = $api = [];
        foreach ($this->magento('category-by-price')['data']['products']['aggregations'] as $filter) {
            // the steps of the price and the categories have places of their own in the API
            if (! in_array($filter['attribute_code'], ['price', 'category_uid'])) {
                $magento[$filter['attribute_code']] = array_column($filter['options'], 'count', 'value');
            }
        }
        foreach ($this->getJson('/api/categories/12/filters')->assertOk()->json('filters') as $filter) {
            $api[$filter['code']] = array_column($filter['options'], 'count', 'id');
        }

        $this->assertSameValues($magento, array_intersect_key($api, $magento));
    }

    public function test_the_menu_of_the_api_is_the_one_of_magento(): void
    {
        $magento = $this->menu($this->magento('menu')['data']['categoryList'][0]['children']);

        $this->assertSameValues($magento, $this->getJson('/api/categories')->assertOk()->json());
    }

    private function menu(array $categories): array
    {
        return array_map(fn ($one) => [
            'id' => (int) base64_decode($one['uid']), 'name' => $one['name'], 'url' => $one['url_path'].'.html', 'children' => $this->menu($one['children'] ?? []),
        ], array_values(array_filter($categories, fn ($one) => $one['include_in_menu'])));
    }

    private function card(array $product): array
    {
        return [
            'type' => strtolower(str_replace('Product', '', $product['__typename'])), 'id' => (int) base64_decode($product['uid']), 'sku' => $product['sku'],
            'name' => $product['name'], 'url' => $product['url_key'].'.html', 'in_stock' => $product['stock_status'] === 'IN_STOCK',
            'price' => $product['price_range']['minimum_price']['final_price']['value'], 'image' => $product['small_image']['url'],
        ];
    }

    private function apiCard(array $product): array
    {
        return $this->withoutAddresses(array_intersect_key($product, array_flip(['type', 'id', 'sku', 'name', 'url', 'in_stock', 'price', 'image'])));
    }

    /** What Magento answers to a question of the folder; $prepare gives the variables and the headers when Magento is asked now */
    private function magento(string $name, ?callable $prepare = null): array
    {
        $file = self::FOLDER.$name.'.json';
        if (getenv('MAGENTO_URL')) {
            [$variables, $headers] = $prepare ? $prepare() : [[], []];
            $answer = $this->withoutAddresses($this->askMagento($this->question($name), $variables, $headers));
            file_put_contents($file, json_encode($answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $answer = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        // two equal mistakes would look like two equal answers
        $this->assertSame(str_starts_with($name, 'mistake-'), isset($answer['errors']), 'Magento: '.json_encode($answer['errors'] ?? 'no mistake'));

        return $answer;
    }

    private function askMagento(string $query, array $variables = [], array $headers = []): array
    {
        return Http::withHeaders($headers)->post(rtrim(getenv('MAGENTO_URL'), '/').'/graphql', ['query' => $query, 'variables' => (object) $variables])->json();
    }

    private function laragento(string $name, array $variables = [], array $headers = []): array
    {
        return $this->withoutAddresses($this->postJson('/graphql', ['query' => $this->question($name), 'variables' => $variables], $headers)->json());
    }

    private function question(string $name): string
    {
        return file_get_contents(self::FOLDER.$name.'.graphql');
    }

    private function token(array $answer): array
    {
        return ['Authorization' => 'Bearer '.$answer['data']['generateCustomerToken']['token']];
    }

    /** The host of the shop, the folder of resized pictures, and where in Magento's code a mistake was found, say nothing about the values */
    private function withoutAddresses(array $answer): array
    {
        array_walk_recursive($answer, function (&$value) {
            $value = is_string($value) ? preg_replace(['~https?://(localhost|127\.0\.0\.1)(:\d+)?/~', '~/cache/[0-9a-f]{32}/~', '~(href="[^"?]*)/"~'], ['/', '/', '$1"'], $value) : $value;
        });
        foreach ($answer['errors'] ?? [] as $i => $error) {
            $answer['errors'][$i] = ['message' => $error['message']];
        }

        return $answer;
    }

    private function assertSameValues(array $magento, array $laragento): void
    {
        $this->assertSame($this->values($magento), $this->values($laragento));
    }

    /** Filters and options with the same position in the admin panel, and categories with as many products, come in any order; all the others in the order of these */
    private function sortedWhereEqual(array $list): array
    {
        $this->filters ??= DB::table('catalog_eav_attribute as c')->join('eav_attribute as a', 'a.attribute_id', '=', 'c.attribute_id')->pluck('c.position', 'a.attribute_code')->all();
        $this->options ??= DB::table('eav_attribute_option')->pluck('sort_order', 'option_id')->all();
        $place = fn (array $one) => match (true) {
            isset($one['attribute_code']) => $one['attribute_code'] === 'price' ? 'price' : $this->filters[$one['attribute_code']] ?? $one['attribute_code'],
            // a step of the price, "20_30"
            str_contains($one['value'], '_') => $one['value'],
            default => $this->options[$one['value']] ?? "{$one['count']} products",
        };

        return collect($list)->chunkWhile(fn ($one, $key, $chunk) => $place($one) === $place($chunk->last()))
            ->flatMap(fn ($equal) => $equal->sortBy(fn ($one) => $one['attribute_code'] ?? $one['value'])->values())->all();
    }

    /** One line for every value: "data.products.items.0.sku" => "MH01". 45 and 45.0 are the same value, "45" is another one */
    private function values(mixed $answer, string $path = ''): array
    {
        if (! is_array($answer)) {
            return [$path => is_int($answer) || is_float($answer) ? (string) round($answer, 4) : json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }
        if ($answer === []) {
            return [$path => '[]'];
        }
        if (! array_is_list($answer)) {
            ksort($answer);
        } elseif (array_filter(self::ANY_ORDER, fn ($end) => preg_match('~\.'.strtr($end, ['.' => '\.', '*' => '\d+']).'$~', $path))) {
            usort($answer, fn ($a, $b) => json_encode($this->values($a, "{$path}.0")) <=> json_encode($this->values($b, "{$path}.0")));
        }
        $values = [];
        if (preg_match('~\.aggregations(\.\d+\.options)?$~', $path)) {
            $answer = $this->sortedWhereEqual($answer);
        }
        foreach ($answer as $key => $value) {
            $values += $this->values($value, ltrim("{$path}.{$key}", '.'));
        }

        return $values;
    }
}
