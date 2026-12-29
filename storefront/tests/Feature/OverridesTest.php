<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Overrides;
use App\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Prices;
use LogicException;
use Tests\TestCase;

/** Your classes instead of the ones of the store; for templates see ThemesTest and SlotsTest */
class OverridesTest extends TestCase
{
    public function test_a_controller_and_the_shop(): void
    {
        config(['overrides' => [ProductController::class => MyProductController::class, Shop::class => MyShop::class]]);
        (new Overrides)->bind($this->app);
        $this->get('/stock/1')->assertOk()->assertExactJson(['mine' => 1]);
        $this->assertSame(3, app(Shop::class)->group());
        $this->assertSame(app(Shop::class), app(Shop::class));
    }

    public function test_a_module_is_replaced_everywhere(): void
    {
        config(['overrides' => [Prices::class => MyPrices::class]]);
        (new Overrides)->bind($this->app);
        $this->assertInstanceOf(MyPrices::class, Prices::make());
        $this->assertSame(Prices::make(), app(Prices::class));
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('$134.00');
        $this->post('/checkout/cart', ['product' => 1, 'qty' => 2])->assertRedirect();
        $this->get('/checkout/cart')->assertOk()->assertSee('$268.00');
        $this->getJson('/api/products/1')->assertOk()->assertJsonPath('price', 134);
    }

    public function test_a_file_in_the_folder_needs_no_configuration(): void
    {
        $file = base_path('overrides/Laragento/Modules/Newsletter.php');
        try {
            $this->assertSame(0, Artisan::call('laragento:override', ['class' => 'Newsletter']));
            $this->assertStringContainsString('class Newsletter extends Original', File::get($file));
            $this->assertSame(1, Artisan::call('laragento:override', ['class' => 'Newsletter']), 'your file is not written again');
            (new Overrides)->bind($this->app);
            $this->assertSame('Overrides\Laragento\Modules\Newsletter', Newsletter::make()::class);
            Artisan::call('laragento:override');
            $this->assertStringContainsString('Overrides\Laragento\Modules\Newsletter', Artisan::output());
        } finally {
            File::delete($file);
            @rmdir(dirname($file));
            @rmdir(dirname($file, 2));
        }
        $this->assertSame(1, Artisan::call('laragento:override', ['class' => 'ThereIsNone']));
    }

    public function test_a_wrong_class(): void
    {
        config(['overrides' => [ProductController::class => Shop::class]]);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('App\Shop has to be a class that extends App\Http\Controllers\ProductController');
        (new Overrides)->bind($this->app);
    }
}

class MyProductController extends ProductController
{
    public function stock(int $id): JsonResponse
    {
        return response()->json(['mine' => $id]);
    }
}

class MyShop extends Shop
{
    public function group(): int
    {
        return 3;
    }
}

class MyPrices extends Prices
{
    public function many(array $ids, int $group = 0, float|array $qty = 1, int|string|null $store = null): array
    {
        return array_map(fn ($price) => $price + 100, parent::many($ids, $group, $qty, $store));
    }
}
