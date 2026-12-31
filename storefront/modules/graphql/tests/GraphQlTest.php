<?php

namespace Tests\Feature;

use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Facades\DB;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Tokens;
use Tests\Enterprise;
use Tests\TestCase;

/** The answers are the ones that Magento 2.4 gives to the same questions with the sample products */
class GraphQlTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'graphql';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Tokens::make()->useKey(str_repeat('k', 32));
    }

    private function ask(string $query, array $variables = [], array $headers = [])
    {
        return $this->postJson('/graphql', ['query' => $query, 'variables' => $variables], $headers);
    }

    private function data(string $query, array $variables = [], array $headers = []): array
    {
        $answer = $this->ask($query, $variables, $headers)->assertOk()->json();
        $this->assertArrayNotHasKey('errors', $answer, json_encode($answer['errors'] ?? null));

        return $answer['data'];
    }

    private function message(string $query, array $variables = []): string
    {
        return $this->ask($query, $variables)->json('errors.0.message');
    }

    private function customer(): CustomerEntity
    {
        return CustomerEntity::query()->where('email', 'roni_cost@example.com')->firstOrFail();
    }

    public function test_a_configurable_product_with_its_variants(): void
    {
        $product = $this->data('{products(filter:{sku:{eq:"MH01"}}){total_count items{__typename id uid sku url_key stock_status
            price_range{minimum_price{final_price{value currency} discount{amount_off percent_off}}} image{url label} description{html}
            ...on ConfigurableProduct{configurable_options{attribute_code label values{uid value_index label swatch_data{__typename value}}}
                variants{attributes{code label value_index} product{sku}}}}}}')['products'];
        $this->assertSame(1, $product['total_count']);
        $one = $product['items'][0];
        $id = $this->id('MH01');
        $this->assertSame(['ConfigurableProduct', $id, base64_encode((string) $id), 'chaz-kangeroo-hoodie', 'IN_STOCK'],
            [$one['__typename'], $one['id'], $one['uid'], $one['url_key'], $one['stock_status']]);
        $this->assertEquals(['final_price' => ['value' => 52, 'currency' => 'USD'], 'discount' => ['amount_off' => 0, 'percent_off' => 0]], $one['price_range']['minimum_price']);
        $this->assertStringEndsWith('.jpg', $one['image']['url']);
        $this->assertStringContainsString('<', $one['description']['html']);
        $this->assertSame(['size', 'color'], array_column($one['configurable_options'], 'attribute_code'));
        $black = $one['configurable_options'][1]['values'][0];
        $this->assertSame(['Black', 'ColorSwatchData', '#000000'], [$black['label'], $black['swatch_data']['__typename'], $black['swatch_data']['value']]);
        $this->assertMatchesRegularExpression('~^configurable/\d+/'.$black['value_index'].'$~', base64_decode($black['uid']));
        $this->assertCount(15, $one['variants']);
        $this->assertContains('MH01-M-Black', array_column(array_column($one['variants'], 'product'), 'sku'));
    }

    public function test_the_chosen_options_leave_one_variant(): void
    {
        $uid = fn (string $code, string $label) => base64_encode('configurable/'.($attribute = DB::table('eav_attribute')->where('attribute_code', $code)->value('attribute_id')).'/'
            .DB::table('eav_attribute_option_value as v')->join('eav_attribute_option as o', 'o.option_id', '=', 'v.option_id')->where('o.attribute_id', $attribute)->where('v.value', $label)->value('v.option_id'));
        $query = 'query($chosen:[ID!]){products(filter:{sku:{eq:"MH01"}}){items{...on ConfigurableProduct{configurable_product_options_selection(configurableOptionValueUids:$chosen){
            options_available_for_selection{attribute_code option_value_uids} configurable_options{attribute_code} variant{sku}}}}}}';
        $selection = fn (array $chosen) => $this->data($query, ['chosen' => $chosen])['products']['items'][0]['configurable_product_options_selection'];
        $black = $selection([$uid('color', 'Black')]);
        $this->assertNull($black['variant']);
        $this->assertSame(['size'], array_column($black['configurable_options'], 'attribute_code'));
        $this->assertCount(5, $black['options_available_for_selection'][0]['option_value_uids']);
        $this->assertSame('MH01-M-Black', $selection([$uid('color', 'Black'), $uid('size', 'M')])['variant']['sku']);
    }

    public function test_the_other_types_of_products(): void
    {
        $of = fn (string $sku, string $fields) => $this->data("{products(filter:{sku:{eq:\"{$sku}\"}}){items{__typename {$fields}}}}")['products']['items'][0];
        $grouped = $of('24-WG085_Group', '...on GroupedProduct{items{qty position product{sku}}}');
        $this->assertSame(['24-WG085', '24-WG086', '24-WG087'], array_map(fn ($one) => $one['product']['sku'], $grouped['items']));
        $this->assertEquals([1, 1, 1], array_column($grouped['items'], 'qty'));

        $bundle = $of('24-WG080', 'price_range{minimum_price{final_price{value}} maximum_price{final_price{value}}}
            ...on BundleProduct{dynamic_price price_view items{title type required options{uid label quantity product{sku}}}}');
        $this->assertEquals([61, 77], [$bundle['price_range']['minimum_price']['final_price']['value'], $bundle['price_range']['maximum_price']['final_price']['value']]);
        $this->assertSame([true, 'PRICE_RANGE'], [$bundle['dynamic_price'], $bundle['price_view']]);
        $this->assertCount(4, $bundle['items']);
        $this->assertSame(['24-WG081-blue', '24-WG082-blue', '24-WG083-blue'], array_map(fn ($one) => $one['product']['sku'], $bundle['items'][0]['options']));
        $this->assertStringStartsWith('bundle/', base64_decode($bundle['items'][0]['options'][0]['uid']));

        $film = $of('240-LV05', '...on DownloadableProduct{links_title downloadable_product_links{title price} downloadable_product_samples{title sample_url}}');
        $this->assertEquals([['title' => 'LifeLong Fitness IV', 'price' => 14]], $film['downloadable_product_links']);
        $this->assertStringContainsString('/downloadable/download/sample/sample_id/', $film['downloadable_product_samples'][0]['sample_url']);
    }

    public function test_a_category_with_filters_sorts_and_pages(): void
    {
        $query = 'query($filter:ProductAttributeFilterInput,$sort:ProductAttributeSortInput,$page:Int=1){products(filter:$filter,sort:$sort,pageSize:5,currentPage:$page){
            total_count page_info{current_page page_size total_pages} items{sku} aggregations{attribute_code label count options{label value count}} sort_fields{default options{value}}}}';
        $found = $this->data($query, ['filter' => ['category_id' => ['eq' => '4']]])['products'];
        $this->assertSame(['current_page' => 1, 'page_size' => 5, 'total_pages' => (int) ceil($found['total_count'] / 5)], $found['page_info']);
        // all bags have the same position, and the newest is first, as in Magento
        $ids = array_map(fn ($one) => $this->id($one['sku']), $found['items']);
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids);
        $this->assertSame(['price', 'category_uid'], array_slice(array_column($found['aggregations'], 'attribute_code'), 0, 2));
        $this->assertSame($found['total_count'], array_sum(array_column($found['aggregations'][0]['options'], 'count')));
        $this->assertContains('price', array_column($found['sort_fields']['options'], 'value'));

        $tops = ['category_uid' => ['eq' => base64_encode('12')], 'color' => ['eq' => '49']];
        $black = $this->data($query, ['filter' => $tops, 'sort' => ['name' => 'ASC']])['products'];
        $names = DB::table('catalog_product_entity')->whereIn('sku', array_column($black['items'], 'sku'))->count();
        $this->assertSame(5, $names);
        // a chosen color counts only what is left: there are as many black ones as products
        $colors = array_column(array_column($black['aggregations'], null, 'attribute_code')['color']['options'], 'count', 'value');
        $this->assertSame($black['total_count'], $colors['49']);
        $this->assertLessThanOrEqual($black['total_count'], max($colors));

        $cheap = $this->data($query, ['filter' => $tops + ['price' => ['from' => '30', 'to' => '50']]])['products'];
        $this->assertLessThan($black['total_count'], $cheap['total_count']);
        $this->assertGreaterThan(0, $cheap['total_count']);
        $second = $this->data($query, ['filter' => $tops, 'sort' => ['name' => 'ASC'], 'page' => 2])['products'];
        $this->assertSame([], array_intersect(array_column($black['items'], 'sku'), array_column($second['items'], 'sku')));
        $this->assertSame('currentPage value 99 specified is greater than the '.$black['page_info']['total_pages'].' page(s) available.', $this->message($query, ['filter' => $tops, 'page' => 99]));
    }

    public function test_search(): void
    {
        $found = $this->data('query($s:String!){products(search:$s,sort:{name:ASC}){total_count items{sku name}}}', ['s' => 'duffle'])['products'];
        $this->assertContains('24-MB01', array_column($found['items'], 'sku'));
        $this->assertSame("'search' or 'filter' input argument is required.", $this->message('{products{total_count}}'));
        $this->assertSame(0, $this->data('{products(search:"qwertyzzz"){total_count items{sku}}}')['products']['total_count']);
    }

    public function test_categories(): void
    {
        $root = $this->data('{categoryList{id children{name url_path position children_count children{name}}}}')['categoryList'][0];
        $positions = array_column($root['children'], 'position');
        $this->assertSame(collect($positions)->sort()->values()->all(), $positions);
        $gear = array_column($root['children'], null, 'name')['Gear'];
        $this->assertSame((string) count($gear['children']), $gear['children_count']);
        $bags = $this->data('{categories(filters:{url_path:{eq:"gear/bags"}}){total_count items{uid name breadcrumbs{category_name category_url_path} products(pageSize:2){total_count items{sku}}}}}')['categories'];
        $this->assertSame([1, 'Bags', [['category_name' => 'Gear', 'category_url_path' => 'gear']]], [$bags['total_count'], $bags['items'][0]['name'], $bags['items'][0]['breadcrumbs']]);
        $this->assertCount(2, $bags['items'][0]['products']['items']);
        $this->assertGreaterThan(2, $bags['items'][0]['products']['total_count']);
    }

    public function test_where_an_address_leads(): void
    {
        $query = 'query($url:String!){route(url:$url){__typename relative_url redirect_code type ...on SimpleProduct{sku} ...on CategoryTree{name} ...on CmsPage{identifier}}}';
        $route = fn (string $url) => $this->data($query, ['url' => $url])['route'];
        $this->assertSame(['__typename' => 'SimpleProduct', 'relative_url' => 'joust-duffle-bag.html', 'redirect_code' => 0, 'type' => 'PRODUCT', 'sku' => '24-MB01'], $route('joust-duffle-bag.html'));
        $this->assertSame('Bags', $route('gear/bags.html')['name']);
        $this->assertSame('about-us', $route('about-us')['identifier']);
        $this->assertNull($route('nope.html'));
    }

    public function test_the_store_its_pages_and_countries(): void
    {
        $this->setting('general/store_information/name', 'x');
        $data = $this->data('{storeConfig{store_code locale weight_unit is_guest_checkout_enabled base_media_url} currency{base_currency_code available_currency_codes}
            countries{id full_name_locale available_regions{code name}} cmsPage(identifier:"about-us"){title content} productReviewRatingsMetadata{items{name values{value}}}}');
        $this->assertSame(['default', 'en_US', 'lbs', true], [$data['storeConfig']['store_code'], $data['storeConfig']['locale'], $data['storeConfig']['weight_unit'], $data['storeConfig']['is_guest_checkout_enabled']]);
        $this->assertSame('USD', $data['currency']['base_currency_code']);
        $countries = array_column($data['countries'], null, 'id');
        $this->assertContains(['code' => 'MI', 'name' => 'Michigan'], $countries['US']['available_regions']);
        // the Netherlands Antilles are not there since 2010
        $this->assertArrayNotHasKey('AN', $countries);
        // who asks can be at another address
        $this->assertStringNotContainsString('href="/', $data['cmsPage']['content']);
        $this->assertStringNotContainsString('{{', $data['cmsPage']['content']);
        $this->assertStringContainsString('ID doesn\'t exist', $this->message('{cmsPage(identifier:"nope"){title}}'));
    }

    public function test_a_customer_logs_in_and_out(): void
    {
        $login = 'mutation($email:String!,$password:String!){generateCustomerToken(email:$email,password:$password){token}}';
        $this->assertStringStartsWith('The account sign-in was incorrect', $this->message($login, ['email' => 'roni_cost@example.com', 'password' => 'wrong']));
        $token = $this->data($login, ['email' => 'roni_cost@example.com', 'password' => 'roni_cost3@example.com'])['generateCustomerToken']['token'];
        $this->assertCount(3, explode('.', $token));
        $as = ['Authorization' => "Bearer {$token}"];
        $this->assertSame(['firstname' => 'Veronica', 'email' => 'roni_cost@example.com'], $this->data('{customer{firstname email}}', headers: $as)['customer']);
        $this->assertSame("The current customer isn't authorized.", $this->message('{customer{email}}'));
        $this->assertTrue($this->data('mutation{revokeCustomerToken{result}}', headers: $as)['revokeCustomerToken']['result']);
        // a token that is not good any more is told, and is not the prices of a guest in silence
        $this->ask('{storeConfig{store_code}}', headers: $as)->assertUnauthorized()->assertJsonPath('errors.0.extensions.category', 'graphql-authentication');
    }

    public function test_a_customer_sees_the_prices_of_the_group(): void
    {
        $customer = $this->customer();
        DB::table('catalog_product_entity_tier_price')->insert(['entity_id' => $this->id('24-MB01'), 'all_groups' => 0, 'customer_group_id' => $customer->group_id, 'qty' => 1, 'value' => 20, 'website_id' => 0]);
        DB::table('catalog_product_index_price')->where('entity_id', $this->id('24-MB01'))->where('customer_group_id', $customer->group_id)->update(['final_price' => 20, 'min_price' => 20, 'max_price' => 20]);
        $query = '{products(filter:{sku:{eq:"24-MB01"}}){items{price_range{minimum_price{regular_price{value} final_price{value} discount{amount_off}}}}}}';
        $price = fn (array $headers) => $this->data($query, headers: $headers)['products']['items'][0]['price_range']['minimum_price'];
        $this->assertEquals(34, $price([])['final_price']['value']);
        $this->assertEquals(['regular_price' => ['value' => 34], 'final_price' => ['value' => 20], 'discount' => ['amount_off' => 14]], $price(['Authorization' => 'Bearer '.Tokens::make()->issue($customer)]));
    }

    public function test_a_cart_is_read(): void
    {
        $cart = $this->postJson('/api/carts')->assertCreated()->json('id');
        $this->postJson("/api/carts/{$cart}/items", ['sku' => 'MH01', 'qty' => 2, 'options' => ['size' => 'M', 'color' => 'Black']])->assertOk();
        $query = 'query($id:String!){cart(cart_id:$id){id total_quantity items{__typename quantity product{sku} prices{row_total{value}}
            ...on ConfigurableCartItem{configurable_options{option_label value_label} configured_variant{sku}}} prices{grand_total{value currency} subtotal_excluding_tax{value}}}}';
        $found = $this->data($query, ['id' => $cart])['cart'];
        $this->assertSame([$cart, 'ConfigurableCartItem', 'MH01', 'MH01-M-Black'], [$found['id'], $found['items'][0]['__typename'], $found['items'][0]['product']['sku'], $found['items'][0]['configured_variant']['sku']]);
        $this->assertEqualsCanonicalizing([['option_label' => 'Size', 'value_label' => 'M'], ['option_label' => 'Color', 'value_label' => 'Black']], $found['items'][0]['configurable_options']);
        $this->assertEquals([2, 104, 104], [$found['total_quantity'], $found['items'][0]['prices']['row_total']['value'], $found['prices']['grand_total']['value']]);
        $this->assertSame('Could not find a cart with ID "nope"', $this->message($query, ['id' => 'nope']));
    }

    public function test_nobody_reads_the_cart_of_a_customer(): void
    {
        $customer = $this->customer();
        $as = ['Authorization' => 'Bearer '.Tokens::make()->issue($customer)];
        $id = $this->data('{customerCart{id}}', headers: $as)['customerCart']['id'];
        $this->assertSame($id, $this->data('query($id:String!){cart(cart_id:$id){id}}', ['id' => $id], $as)['cart']['id']);
        $this->assertSame("The current user cannot perform operations on cart \"{$id}\"", $this->message('query($id:String!){cart(cart_id:$id){id}}', ['id' => $id]));
        $this->assertSame('The request is allowed for logged in customer', $this->message('{customerCart{id}}'));
    }

    public function test_the_limits_of_a_question(): void
    {
        $this->assertStringStartsWith('Cannot query field "nope"', $this->message('{products(search:"bag"){nope}}'));
        $this->assertStringStartsWith('Syntax Error', $this->message('{products('));
        // "cost" is the secret of the shop
        $this->assertStringStartsWith('Cannot query field "cost"', $this->message('{products(search:"bag"){items{cost}}}'));
        config(['graphql.depth' => 2]);
        $this->assertStringStartsWith('Max query depth should be 2', $this->message('{categoryList{children{children{children{id}}}}}'));
        config(['graphql.introspection' => false]);
        $this->assertStringContainsString('introspection', $this->message('{__schema{types{name}}}'));
        $this->getJson('/graphql?query='.urlencode('{storeConfig{store_code}}'))->assertOk()->assertJsonPath('data.storeConfig.store_code', 'default');
        $this->getJson('/graphql?query='.urlencode('mutation{revokeCustomerToken{result}}'))->assertJsonPath('errors.0.message', 'Mutation requests allowed only for POST requests');
    }

    public function test_the_store_view_is_a_header(): void
    {
        $this->assertSame('Requested store is not found', $this->ask('{storeConfig{store_code}}', headers: ['Store' => 'nope'])->json('errors.0.message'));
        $this->ask('{storeConfig{store_code}}', headers: ['Store' => 'default'])->assertJsonPath('data.storeConfig.store_code', 'default');
    }

    public function test_a_field_of_your_own(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gql');
        file_put_contents($file, 'interface ProductInterface { letters: Int }');
        config(['graphql.schemas' => [$file], 'graphql.resolvers' => ['ProductInterface.letters' => LettersOfTheName::class]]);
        try {
            $this->assertSame(16, $this->data('{products(filter:{sku:{eq:"24-MB01"}}){items{letters}}}')['products']['items'][0]['letters']);
        } finally {
            unlink($file);
        }
    }

    public function test_more_products_do_not_make_more_queries(): void
    {
        $price = 'price_range{minimum_price{final_price{value}}}';
        $list = "{products(filter:{category_id:{eq:\"4\"}},pageSize:%d){items{name stock_status {$price} image{url} media_gallery{url} price_tiers{quantity}
            categories{name product_count breadcrumbs{category_name}} related_products{name} reviews{items{summary}} ...on CustomizableProductInterface{options{title}}}}}";
        $options = "{products(filter:{category_id:{eq:\"12\"}},pageSize:%d){items{sku ...on ConfigurableProduct{configurable_options{label values{label swatch_data{value}}}
            configurable_product_options_selection{media_gallery{url}} variants{product{sku stock_status {$price}} attributes{label}}}}}}";
        foreach ([$list, $options] as $query) {
            $this->assertLessThanOrEqual($this->queries(sprintf($query, 3)) + 3, $this->queries(sprintf($query, 20)));
        }
    }

    public function test_more_categories_do_not_make_more_queries(): void
    {
        // the counts of products are not in the tables, so only the list of a category itself is a query of its own
        $of = fn (string $ids) => $this->queries("{categories(filters:{ids:{in:[{$ids}]}}){items{name breadcrumbs{category_name} children{name} cms_block{title} products(pageSize:2){items{sku image{url}}}}}}");
        $this->assertLessThanOrEqual($of('"12","14"') + 4 * 3, $of('"12","14","15","16","21","23"'));
    }

    private function queries(string $query): int
    {
        // the settings and the options are kept after the first time
        $this->data($query);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->data($query);

        return count(DB::getQueryLog());
    }

    public function test_the_products_inside_a_list_of_categories(): void
    {
        $inside = $this->data('{categories(filters:{ids:{in:["12","21"]}}){items{id products(pageSize:3,sort:{name:DESC}){total_count page_info{total_pages} items{sku}}}}}')['categories']['items'];
        foreach ($inside as $category) {
            $alone = $this->data('query($id:String){products(filter:{category_id:{eq:$id}},pageSize:3,sort:{name:DESC}){total_count page_info{total_pages} items{sku}}}', ['id' => (string) $category['id']]);
            $this->assertSame($alone['products'], $category['products']);
        }
        $this->assertStringContainsString('is greater than', $this->message('{categories(filters:{ids:{in:["12"]}}){items{products(currentPage:999){items{sku}}}}}'));
    }

    public function test_a_question_that_was_right_is_not_checked_again(): void
    {
        $query = '{storeConfig{store_code}}';
        $this->data($query);
        $this->data($query);
        // the settings are a part of what was checked
        config(['graphql.depth' => 1]);
        $this->assertStringStartsWith('Max query depth', $this->message('{categoryList{children{children{id}}}}'));
        config(['graphql.depth' => 20]);
        $this->data('{categoryList{children{children{id}}}}');
        config(['graphql.depth' => 1]);
        $this->assertStringStartsWith('Max query depth', $this->message('{categoryList{children{children{id}}}}'));
        config(['graphql.depth' => 20, 'graphql.complexity' => 2]);
        // the variables change it, so it is counted always
        $this->assertStringStartsWith('Max query complexity', $this->message('{categoryList{children{children{id}}}}'));
        // a wrong one stays wrong
        $this->assertSame($this->message('{nope}'), $this->message('{nope}'));
    }
}

class LettersOfTheName implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return strlen($value->value('name'));
    }
}
