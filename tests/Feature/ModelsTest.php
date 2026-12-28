<?php

namespace Tests\Feature;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CatalogProductIndexPrice;
use Laragento\Models\CatalogProductWebsite;
use Laragento\Models\CustomerEntity;
use Laragento\Models\DirectoryCountry;
use Laragento\Models\EavAttribute;
use Laragento\Models\SalesOrder;
use Laragento\Models\SalesOrderStatus;
use Laragento\Models\SalesPaymentTransaction;
use Laragento\Models\UrlRewrite;
use Tests\TestCase;

/** What people do with the models: read, connect, create, change and delete */
class ModelsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_product_with_its_values(): void
    {
        $nameId = EavAttribute::where('entity_type_id', 4)->where('attribute_code', 'name')->value('attribute_id');
        $product = CatalogProductEntity::with('catalog_product_entity_varchars')->firstOrFail();

        $name = $product->catalog_product_entity_varchars->firstWhere('attribute_id', $nameId);
        $this->assertNotEmpty($name->value);
        $this->assertInstanceOf(CarbonInterface::class, $product->created_at);
    }

    public function test_product_is_created_changed_and_deleted(): void
    {
        $product = CatalogProductEntity::create(['sku' => 'laragento-model', 'type_id' => 'simple', 'attribute_set_id' => 4]);
        $this->assertGreaterThan(0, $product->entity_id);

        $product->update(['type_id' => 'virtual']);
        $this->assertSame('virtual', CatalogProductEntity::find($product->entity_id)->type_id);

        $product->delete();
        $this->assertNull(CatalogProductEntity::find($product->entity_id));
    }

    public function test_row_with_a_key_of_several_columns_is_saved_alone(): void
    {
        $price = CatalogProductIndexPrice::query()->firstOrFail();
        $others = fn () => CatalogProductIndexPrice::where('final_price', 12345.67)->count();
        $this->assertSame(0, $others());

        $price->final_price = 12345.67;
        $price->save();

        $this->assertSame(1, $others());
    }

    public function test_row_with_a_key_of_several_columns_is_created_moved_and_deleted_alone(): void
    {
        $product = CatalogProductEntity::create(['sku' => 'laragento-model', 'type_id' => 'simple', 'attribute_set_id' => 4]);
        $rows = CatalogProductWebsite::count();

        $link = CatalogProductWebsite::create(['product_id' => $product->entity_id, 'website_id' => 0]);
        $link->website_id = 1; // a column of the key itself
        $link->save();
        $this->assertSame([1], CatalogProductWebsite::where('product_id', $product->entity_id)->pluck('website_id')->all());

        $link->delete();
        $this->assertSame($rows, CatalogProductWebsite::count());
    }

    public function test_key_that_is_a_text(): void
    {
        $this->assertSame('US', DirectoryCountry::findOrFail('US')->country_id);

        $status = SalesOrderStatus::create(['status' => 'laragento', 'label' => 'Laragento']);
        $this->assertSame('laragento', $status->status);
        $this->assertSame('Laragento', SalesOrderStatus::findOrFail('laragento')->label);
    }

    public function test_password_of_a_customer_is_not_in_json(): void
    {
        $customer = new CustomerEntity(['email' => 'a@example.com']);
        $customer->password_hash = 'secret';

        $this->assertArrayHasKey('email', $customer->toArray());
        $this->assertStringNotContainsString('secret', $customer->toJson());
    }

    public function test_addresses_of_a_product_are_not_those_of_a_category_with_the_same_id(): void
    {
        $this->skipUnlessDatabaseReachable();
        $other = UrlRewrite::where('entity_type', 'category')
            ->whereIn('entity_id', CatalogProductEntity::select('entity_id'))->first();
        $this->assertNotNull($other);

        $rewrites = CatalogProductEntity::with('url_rewrites')->find($other->entity_id)->url_rewrites;

        $this->assertSame([], $rewrites->where('entity_type', '!=', 'product')->all());
    }

    public function test_binary_column_gives_back_what_was_written(): void
    {
        $this->skipUnlessDatabaseReachable();
        $order = SalesOrder::firstOrFail();
        $data = '{"a":"\\u00e9 \\\\ \\"x\\""}'."\0\xff\\x41";
        $row = SalesPaymentTransaction::create([
            'order_id' => $order->entity_id, 'txn_id' => 'laragento', 'txn_type' => 'capture', 'additional_information' => $data,
            'payment_id' => $order->sales_order_payments()->value('entity_id'),
        ]);
        $this->assertSame($data, $row->additional_information);

        $row = SalesPaymentTransaction::find($row->transaction_id);
        $this->assertSame([$data, $data], [$row->additional_information, $row->additional_information]);
        $this->assertFalse($row->isDirty());
        $row->update(['additional_information' => null]);
        $this->assertNull($row->fresh()->additional_information);
    }
}
