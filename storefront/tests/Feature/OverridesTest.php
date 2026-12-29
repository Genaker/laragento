<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Overrides;
use App\Providers\AppServiceProvider;
use App\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** The three ways to change the code of the store without editing it; for templates see ThemesTest */
class OverridesTest extends TestCase
{
    public function test_a_class_of_your_own_in_the_provider(): void
    {
        $this->app->register(new class($this->app) extends AppServiceProvider
        {
            public array $bindings = [ProductController::class => MyProductController::class];

            public function register(): void
            {
                $this->app->scoped(Shop::class, MyShop::class);
            }
        });
        $this->get('/stock/1')->assertOk()->assertExactJson(['mine' => 1]);
        $this->assertSame(3, app(Shop::class)->group());
        $this->assertSame(app(Shop::class), app(Shop::class));
    }

    /** In a process of its own, because a class that is loaded cannot be replaced */
    public function test_a_file_in_the_folder_replaces_a_class_with_static_functions(): void
    {
        $folder = sys_get_temp_dir().'/overrides-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists("{$folder}/Laragento/Modules");
        File::put("{$folder}/Laragento/Modules/Currencies.php", '<?php
            namespace Laragento\Modules;
            class Currencies extends Module { public static function base($store = null): string { return "UAH"; } }');
        $code = 'require $argv[1]; App\Overrides::from($argv[2]); echo Laragento\Modules\Currencies::base(), " ", App\Theme::DEFAULT, " ", class_exists("App\None") ? "wrong" : "none";';
        try {
            $answer = Process::run([PHP_BINARY, '-r', $code, base_path('vendor/autoload.php'), $folder]);
        } finally {
            File::deleteDirectory($folder);
        }
        $this->assertSame('UAH laragento none', $answer->output(), $answer->errorOutput());
    }

    public function test_the_store_uses_the_folder(): void
    {
        $this->assertDirectoryExists(base_path('overrides'));
        $loaders = array_filter(spl_autoload_functions(), fn ($loader) => $loader instanceof \Closure
            && (new \ReflectionFunction($loader))->getClosureScopeClass()?->name === Overrides::class);
        $this->assertNotEmpty($loaders);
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
