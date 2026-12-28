<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laragento\Category;
use Laragento\Models\CatalogProductEntity;
use Laragento\Order;
use Laragento\Product;
use Tests\TestCase;

/** src/Product.php and the others: short names of the models */
class ShortNamesTest extends TestCase
{
    public function test_every_name_is_a_model(): void
    {
        $names = array_diff(array_map(fn ($file) => basename($file, '.php'), glob(dirname(__DIR__, 2).'/src/*.php')), ['DB', 'Api', 'ApiDocs', 'Fields']);
        $this->assertGreaterThan(30, count($names));
        foreach ($names as $name) {
            $model = (new \ReflectionClass("Laragento\\{$name}"))->getName();
            $this->assertTrue(is_subclass_of($model, Model::class), $name);
            $this->assertStringStartsWith('Laragento\\Models\\', $model, 'it must be the same class, not a child');
            // Mage::model('store') looks for a table first, it must be the same model
            $table = "Laragento\\Models\\{$name}";
            $this->assertTrue(! class_exists($table) || $table === $model || (new $table)->getTable() !== Str::snake($name), $name);
        }
    }

    public function test_long_and_short_names_are_the_same(): void
    {
        $this->skipUnlessDatabaseReachable();

        $this->assertInstanceOf(CatalogProductEntity::class, Product::firstOrFail());
        $order = Order::has('sales_order_items')->with('sales_order_items')->firstOrFail();
        $this->assertInstanceOf(\Laragento\OrderItem::class, $order->items[0]);
        $this->assertEquals($order->sales_order_items, $order->items);
    }

    public function test_products_of_a_category_with_their_attributes(): void
    {
        $this->skipUnlessDatabaseReachable();
        $category = Category::has('products')->firstOrFail();

        $product = $category->products()->selectAttributes(['name'])->whereAttribute('name', '!=', '')->firstOrFail();

        $this->assertNotEmpty($product->name);
        $this->assertContains($category->entity_id, $product->categories->pluck('entity_id')->all());
        $this->assertNotNull($product->pivot->position);
    }
}
