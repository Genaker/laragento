<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CatalogCategoryEntity;
use Laragento\Models\CustomerEntity;
use Laragento\Models\SalesCreditmemo;
use Laragento\Models\SalesInvoice;
use Laragento\Models\SalesOrder;
use Laragento\Models\SalesShipment;
use Laragento\Modules\Categories;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Tests\TestCase;

/** Categories, customers and orders with everything about them, as models and as arrays */
class FullModelsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_categories(): void
    {
        $ids = CatalogCategoryEntity::where('level', '>', 1)->orderBy('entity_id')->pluck('entity_id')->all();
        $categories = CatalogCategoryEntity::full()->whereIn('entity_id', $ids)->get();
        $this->assertGreaterThan(20, count($categories));
        foreach ($categories as $category) {
            $this->assertSame(Categories::make()->parents($category->entity_id), $category->parents->all());
            $this->assertSame(Categories::make()->children($category->entity_id), $category->children->all());
        }
        $this->assertGreaterThan(5, $categories->filter(fn ($one) => $one->parents->isNotEmpty())->count());
        $this->assertGreaterThan(5, $categories->filter(fn ($one) => $one->children->isNotEmpty())->count());
    }

    public function test_as_many_queries_for_all_categories_as_for_two(): void
    {
        // the ones with something above and under them
        $ids = CatalogCategoryEntity::where('level', '>', 2)->where('children_count', '>', 0)->orderBy('entity_id')->pluck('entity_id')->all();
        $this->assertGreaterThan(3, count($ids));
        $count = function (array $ids): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            CatalogCategoryEntity::full()->whereIn('entity_id', $ids)->get();

            return count(DB::getQueryLog());
        };
        $count($ids);
        $this->assertSame($count(array_slice($ids, 0, 2)), $count($ids));
    }

    public function test_a_customer(): void
    {
        $customer = CustomerEntity::orderBy('entity_id')->firstOrFail();
        $full = Customers::make()->full((int) $customer->entity_id);
        $this->assertSame($customer->email, $full['email']);
        $this->assertSame(array_slice(array_keys($full), -4), Customers::PARTS);
        $this->assertCount(DB::table('customer_address_entity')->where('parent_id', $customer->entity_id)->where('is_active', 1)->count(), $full['addresses']);
        $this->assertStringNotContainsString((string) $customer->password_hash, json_encode($full));
        $this->assertArrayNotHasKey('orders', Customers::make()->get($customer));
        $this->assertNull(Customers::make()->full(999999));
        $model = CustomerEntity::full()->find($customer->entity_id);
        $this->assertTrue($model->relationLoaded('addresses') && $model->relationLoaded('orders'));
        $this->expectException(ModuleException::class);
        Customers::make()->get($customer, ['password']);
    }

    public function test_an_order_with_its_documents(): void
    {
        $id = (int) SalesShipment::orderBy('entity_id')->value('order_id');
        DB::table('sales_shipment_track')->insert([
            'parent_id' => SalesShipment::where('order_id', $id)->value('entity_id'), 'order_id' => $id, 'carrier_code' => 'ups', 'title' => 'UPS', 'track_number' => '1Z999',
        ]);
        $order = Orders::make()->full($id);
        $model = SalesOrder::full()->find($id);
        $this->assertSame($order, Orders::make()->full($model->increment_id));
        $this->assertSame((float) $model->grand_total, $order['grand_total']);
        $this->assertSame($model->items->whereNull('parent_item_id')->pluck('sku')->all(), array_column($order['items'], 'sku'));
        $this->assertSame($model->invoices->pluck('increment_id')->all(), array_column($order['invoices'], 'number'));
        $this->assertSame($model->invoices[0]->items->pluck('sku')->unique()->values()->all(), array_column($order['invoices'][0]['items'], 'sku'));
        $this->assertSame('1Z999', $order['shipments'][0]['tracks'][0]['number']);
        $this->assertSame('1Z999', $model->shipments[0]->tracks[0]->track_number);
        $this->assertSame($model->payments[0]->method, $order['payment']['method']);
        $this->assertCount(count($model->history), $order['history']);
        $this->assertSame($model->addresses->firstWhere('address_type', 'billing')->city, $order['addresses']['billing']['city']);
        $this->assertSame($order['invoices'][0], Orders::make()->invoice($order['invoices'][0]['number']));
        $this->assertSame($order['shipments'][0], Orders::make()->shipment($order['shipments'][0]['number']));
        $this->assertSame($order['number'], $order['invoices'][0]['order']);
        $this->assertSame('paid', $order['invoices'][0]['state']);
    }

    public function test_an_order_by_its_number_and_of_a_customer(): void
    {
        $customer = CustomerEntity::orderBy('entity_id')->first();
        $order = SalesOrder::orderBy('entity_id')->first();
        $order->newQuery()->whereKey($order->entity_id)->update(['customer_id' => $customer->entity_id]);
        $this->assertSame((int) $order->entity_id, Orders::make()->get($order->increment_id)['id']);
        $this->assertSame(Orders::make()->full($order->increment_id), Orders::make()->get($order->increment_id, Orders::PARTS));
        $this->assertSame($order->increment_id, Orders::make()->get($customer, $order->increment_id)['number']);
        $order->newQuery()->whereKey($order->entity_id)->update(['customer_id' => null]);
        $this->assertNull(Orders::make()->get($customer, $order->increment_id));
        $this->assertNotNull(Orders::make()->get($order->increment_id));
        $this->expectException(ModuleException::class);
        Orders::make()->get($customer);
    }

    public function test_a_credit_memo(): void
    {
        $memo = SalesCreditmemo::full()->orderBy('entity_id')->firstOrFail();
        $array = Orders::make()->creditmemo($memo->increment_id);
        $this->assertSame((float) $memo->grand_total, $array['grand_total']);
        $this->assertSame('refunded', $array['state']);
        $this->assertContains($array, Orders::make()->find((int) $memo->order_id, ['creditmemos'])['creditmemos']);
        $this->assertSame($memo->order->increment_id, $array['order']);
    }

    public function test_the_choice_and_what_is_not_there(): void
    {
        $id = SalesOrder::orderBy('entity_id')->value('entity_id');
        $options = ['attributes_info' => [['label' => 'Size', 'value' => 'XS'], ['label' => 'Color', 'value' => 'Red']], 'options' => [['label' => 'Name on it', 'value' => 'Anna']]];
        $row = ['order_id' => $id, 'sku' => 'WS03-XS-Red', 'name' => 'Iris', 'qty_ordered' => 2, 'price' => 29, 'row_total' => 58, 'base_price' => 29, 'base_row_total' => 58];
        $parent = DB::table('sales_order_item')->insertGetId($row + ['product_type' => 'configurable', 'product_options' => json_encode($options)], 'item_id');
        DB::table('sales_order_item')->insert(['price' => 0, 'base_price' => 0, 'row_total' => 0, 'base_row_total' => 0] + $row + ['product_type' => 'simple', 'parent_item_id' => $parent]);
        $item = array_values(array_filter(Orders::make()->find((int) $id, ['items'])['items'], fn ($one) => $one['id'] === (int) $parent))[0];
        $this->assertSame(['Size' => 'XS', 'Color' => 'Red', 'Name on it' => 'Anna'], $item['choice']);
        $this->assertSame([2.0, 58.0], [$item['qty'], $item['total']]);
        $this->assertCount(1, $item['inside']);
        $this->assertNull(Orders::make()->full('no such order'));
        $this->assertNull(Orders::make()->invoice('no such invoice'));
        $this->assertNotNull(SalesInvoice::full()->first()->order);
        $this->expectExceptionMessage('An order has no part "card"');
        Orders::make()->find((int) $id, ['card']);
    }
}
