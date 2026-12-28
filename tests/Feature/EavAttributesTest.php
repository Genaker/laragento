<?php

namespace Tests\Feature;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laragento\Eav\Attribute;
use Laragento\Eav\Values;
use Laragento\Models\CatalogCategoryEntity;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CustomerAddressEntity;
use Laragento\Models\CustomerEntity;
use Laragento\Models\EavAttribute;
use Laragento\Models\SalesOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Attributes by their codes: Laragento\Eav\Builder */
class EavAttributesTest extends TestCase
{
    use DatabaseTransactions;

    /** @var int[] three new products */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        foreach ([1 => 10, 2 => 60, 3 => 70] as $number => $price) {
            $id = CatalogProductEntity::create(['sku' => "laragento-eav-{$number}", 'type_id' => 'simple', 'attribute_set_id' => 4])->entity_id;
            $this->value('catalog_product', 'name', 'varchar', $id, "Name {$number}", 0);
            $this->value('catalog_product', 'price', 'decimal', $id, $price, 0);
            $this->ids[$number] = $id;
        }
    }

    public function test_value_of_the_store_or_of_all_stores(): void
    {
        $this->value('catalog_product', 'name', 'varchar', $this->ids[1], 'Store name', 1);
        $this->value('catalog_product', 'name', 'varchar', $this->ids[2], null, 1);

        $this->assertSame(['Store name', null, 'Name 3'], $this->products()->forStore(1)->selectAttributes(['name'])->pluck('name')->all());
        $this->assertSame(['Store name', null, 'Name 3'], $this->products()->forStore('default')->selectAttributes(['name'])->get()->pluck('name')->all());
        $this->assertSame(['Name 1', 'Name 2', 'Name 3'], $this->products()->selectAttributes(['name'])->get()->pluck('name')->all());
    }

    public function test_types_and_columns(): void
    {
        $this->value('catalog_product', 'special_from_date', 'datetime', $this->ids[1], '2026-01-02 00:00:00', 0);
        $product = $this->products()->selectAttributes(['sku', 'price', 'status', 'special_from_date'])->first();

        $this->assertSame(['laragento-eav-1', 10.0, null, 4], [$product->sku, $product->price, $product->status, $product->attribute_set_id]);
        $this->assertInstanceOf(CarbonInterface::class, $product->special_from_date);
        $this->assertFalse($product->isDirty());

        $product = $this->products()->select('entity_id')->selectAttributes(['sku', 'price'])->first();
        $this->assertSame(['entity_id', 'sku', 'price'], array_keys($product->getAttributes()));
    }

    public function test_conditions_and_order(): void
    {
        $this->value('catalog_product', 'price', 'decimal', $this->ids[1], 99, 1);
        $numbers = fn ($query) => $query->pluck('sku')->map(fn ($sku) => (int) substr($sku, -1))->all();
        $new = fn () => CatalogProductEntity::whereIn('entity_id', $this->ids);

        $this->assertSame([2, 3], $numbers($new()->whereAttribute('price', '>', 50)->orderBy('entity_id')));
        $this->assertSame([3, 2, 1], $numbers($new()->orderByAttribute('price', 'desc')));
        $this->assertSame([1, 3, 2], $numbers($new()->forStore(1)->orderByAttribute('price', 'desc')));
        $this->assertSame([2], $numbers($new()->whereAttribute('name', 'Name 2')));
        $this->assertSame([2], $numbers($new()->whereAttribute('sku', 'laragento-eav-2')));
        $this->assertSame([1, 3], $numbers($new()->whereAttributeIn('name', ['Name 1', 'Name 3'])->orderBy('entity_id')));
        $this->assertSame([1, 2, 3], $numbers($new()->whereAttribute('special_price', null)->orderBy('entity_id')));
        $this->assertSame(
            [1, 2],
            $numbers($new()->forStore(1)->where(fn ($query) => $query->whereAttribute('price', '>', 90)
                ->orWhereAttribute('name', 'Name 2'))->orderBy('entity_id')),
            'a group of conditions is for the same store'
        );
        $this->assertSame(2, $new()->selectAttributes(['name'])->whereAttribute('price', '>', 50)->count());
        $this->assertCount(1, $new()->selectAttributes(['name'])->whereAttribute('price', '>', 50)->paginate(1)->items());
    }

    public function test_through_a_relation(): void
    {
        $category = CatalogCategoryEntity::firstOrFail();
        DB::table('catalog_category_product')->insert(['category_id' => $category->entity_id, 'product_id' => $this->ids[2], 'position' => 1]);

        $found = CatalogCategoryEntity::whereHas(
            'catalog_category_products.catalog_product_entity',
            fn ($query) => $query->whereAttribute('name', 'Name 2')->whereIn('entity_id', $this->ids)
        )->pluck('entity_id')->all();

        $this->assertSame([$category->entity_id], $found);
    }

    public function test_label_of_an_option(): void
    {
        $id = EavAttribute::where('entity_type_id', 4)->where('attribute_code', 'color')->value('attribute_id');
        $option = DB::table('eav_attribute_option')->insertGetId(['attribute_id' => $id], 'option_id');
        DB::table('eav_attribute_option_value')->insert([
            ['option_id' => $option, 'store_id' => 0, 'value' => 'Red'], ['option_id' => $option, 'store_id' => 1, 'value' => 'Crimson'],
        ]);
        $this->value('catalog_product', 'color', 'int', $this->ids[1], $option, 0);

        $this->assertSame(['Red', null, null], $this->products()->selectLabels(['color'])->get()->pluck('color_label')->all());
        $product = $this->products()->forStore(1)->selectAttributes(['color'])->selectLabels(['color'])->first();
        $this->assertSame([$option, 'Crimson'], [$product->color, $product->color_label]);

        $this->value('catalog_product', 'color', 'int', $this->ids[1], null, 1);
        $this->assertNull($this->products()->forStore(1)->selectLabels(['color'])->first()->color_label);

        $this->expectException(InvalidArgumentException::class);
        $this->products()->selectLabels(['status']);
    }

    public function test_categories(): void
    {
        $category = CatalogCategoryEntity::selectAttributes(['name', 'is_active'])->whereAttribute('is_active', 1)
            ->where('level', 2)->firstOrFail();

        $this->assertNotEmpty($category->name);
        $this->assertSame(1, $category->is_active);
    }

    #[DataProvider('customers')]
    public function test_customers_and_addresses_have_columns_and_own_attributes(string $class, string $type, string $column): void
    {
        $typeId = DB::table('eav_entity_type')->where('entity_type_code', $type)->value('entity_type_id');
        DB::table('eav_attribute')->insert([
            'entity_type_id' => $typeId, 'attribute_code' => 'laragento_note', 'backend_type' => 'varchar', 'frontend_input' => 'text',
        ]);
        $row = $class::firstOrFail();
        $this->value($type, 'laragento_note', 'varchar', $row->entity_id, 'VIP', null);

        $found = $class::selectAttributes([$column, 'laragento_note'])->whereAttribute('laragento_note', 'VIP')->get();

        $this->assertSame([[$row->entity_id, $row->$column, 'VIP']], $found->map(
            fn ($one) => [$one->entity_id, $one->$column, $one->laragento_note]
        )->all());
    }

    public static function customers(): array
    {
        return [
            'customer' => [CustomerEntity::class, 'customer', 'email'],
            'address' => [CustomerAddressEntity::class, 'customer_address', 'city'],
        ];
    }

    public function test_attributes_of_an_order_are_its_columns(): void
    {
        $order = SalesOrder::firstOrFail();

        $found = SalesOrder::select('entity_id')->selectAttributes(['increment_id', 'grand_total'])
            ->whereAttribute('increment_id', $order->increment_id)->orderByAttribute('created_at')->get();

        $this->assertSame([$order->only('entity_id', 'increment_id', 'grand_total')], $found->toArray());
    }

    #[DataProvider('unknown')]
    public function test_attribute_that_does_not_exist(string $class, string $code): void
    {
        $this->expectException(InvalidArgumentException::class);
        $class::selectAttributes([$code]);
    }

    public static function unknown(): array
    {
        return [[CatalogProductEntity::class, 'no_such'], [CatalogProductEntity::class, 'category_ids'], [SalesOrder::class, 'no_such']];
    }

    public function test_store_that_does_not_exist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CatalogProductEntity::forStore('no_such');
    }

    private function products()
    {
        return CatalogProductEntity::whereIn('catalog_product_entity.entity_id', $this->ids)->orderBy('catalog_product_entity.entity_id');
    }

    private function value(string $type, string $code, string $backend, int $id, mixed $value, ?int $store): void
    {
        $attribute = DB::table('eav_attribute as a')->join('eav_entity_type as t', 't.entity_type_id', '=', 'a.entity_type_id')
            ->where('t.entity_type_code', $type)->where('a.attribute_code', $code)->value('a.attribute_id');
        DB::table("{$type}_entity_{$backend}")->insert(
            ['attribute_id' => $attribute, 'entity_id' => $id, 'value' => $value] + ($store === null ? [] : ['store_id' => $store])
        );
    }

    public function test_values_of_many_products_with_one_query(): void
    {
        $codes = ['sku', 'name', 'price', 'special_price', 'special_from_date', 'status', 'color', 'description', 'tax_class_id'];
        $ids = CatalogProductEntity::orderBy('entity_id')->limit(200)->pluck('entity_id')->all();
        DB::enableQueryLog();
        foreach ([0, 1] as $store) {
            $models = CatalogProductEntity::forStore($store)->select('entity_id')->selectAttributes($codes)->whereIn('entity_id', $ids)->get()->keyBy('entity_id');
            DB::flushQueryLog();
            $values = Values::read(new CatalogProductEntity(), $ids, $codes, $store);
            $this->assertCount(1, DB::getQueryLog());
            foreach ($ids as $id) {
                foreach ($codes as $code) {
                    $this->assertEquals($models[$id]->$code, $values[$id][$code], "{$id} {$code}");
                }
            }
        }
    }

    public function test_an_empty_value_of_the_store_wins_in_values(): void
    {
        $id = CatalogProductEntity::orderBy('entity_id')->value('entity_id');
        $name = Attribute::find(new CatalogProductEntity(), 'name');
        DB::table($name->table)
            ->updateOrInsert(['attribute_id' => $name->id, 'store_id' => 1, 'entity_id' => $id], ['value' => null]);
        $read = fn (int $store) => Values::read(new CatalogProductEntity(), [$id], ['name'], $store)[$id]['name'];
        $this->assertNull($read(1));
        $this->assertNotNull($read(0));
        $this->assertSame([], Values::read(new CatalogProductEntity(), [], ['name']));
    }

    public function test_all_attributes_are_described_with_one_query(): void
    {
        // a connection that has not asked anything yet, as in a new request
        config(['database.connections.fresh' => config('database.connections.'.config('database.default'))]);
        DB::connection('fresh')->enableQueryLog();
        $model = (new CatalogProductEntity())->setConnection('fresh');
        foreach (['name', 'price', 'color', 'sku', 'status'] as $code) {
            $this->assertSame($code, Attribute::find($model, $code)->code);
        }
        $this->assertCount(1, DB::connection('fresh')->getQueryLog());
        DB::purge('fresh');
    }
}
