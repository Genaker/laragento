<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Overrides;
use App\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laragento\Modules\Currencies;
use LogicException;
use Tests\TestCase;

/** Your classes instead of the ones of the store; for templates see ThemesTest and SlotsTest */
class OverridesTest extends TestCase
{
    public function test_a_class_that_extends_the_original(): void
    {
        $overrides = [ProductController::class => MyProductController::class, Shop::class => MyShop::class];
        Overrides::replace($overrides, base_path());
        Overrides::bind($this->app, $overrides);
        $this->get('/stock/1')->assertOk()->assertExactJson(['mine' => 1]);
        $this->assertSame(3, app(Shop::class)->group());
        $this->assertSame(app(Shop::class), app(Shop::class));
    }

    public function test_static_functions_in_the_configuration(): void
    {
        $file = 'class Currencies extends \Laragento\Modules\Module { public static function base($store = null): string { return "UAH"; } }';
        $check = 'echo Laragento\Modules\Currencies::base();';
        $this->assertSame('UAH', $this->inProcess(['own.php' => "<?php namespace My\\Shop; {$file}"],
            'require "$folder/own.php"; App\Overrides::replace([Laragento\Modules\Currencies::class => My\Shop\Currencies::class], $folder);'.$check));
        $this->assertSame('UAH', $this->inProcess(['any/place.php' => "<?php namespace Laragento\\Modules; {$file}"],
            'App\Overrides::replace([Laragento\Modules\Currencies::class => "any/place.php"], $folder);'.$check), 'a path');
    }

    public function test_the_folder_needs_no_configuration(): void
    {
        $this->assertSame('UAH laragento none', $this->inProcess(
            ['Laragento/Modules/Currencies.php' => '<?php namespace Laragento\Modules; class Currencies extends Module { public static function base($store = null): string { return "UAH"; } }'],
            'App\Overrides::from($folder, "$folder/cache"); echo Laragento\Modules\Currencies::base(), " ", App\Theme::DEFAULT, " ", class_exists("App\None") ? "wrong" : "none";'));
    }

    /** The agreement: the class that was there has "Original" at the end of its name */
    public function test_the_original_has_another_name(): void
    {
        // "convert" of the original uses the new "rate"
        $body = 'extends \Laragento\Modules\CurrenciesOriginal { public static function rate(string $code, $store = null): float { return 3; } }';
        $check = 'echo Laragento\Modules\Currencies::convert(2, "UAH"), " ", get_parent_class(Laragento\Modules\Currencies::class);';
        $from = 'App\Overrides::from($folder, "$folder/cache");';
        $answer = '6 Laragento\Modules\CurrenciesOriginal';
        $this->assertSame($answer, $this->inProcess(['Laragento/Modules/Currencies.php' => "<?php namespace Laragento\\Modules; class Currencies {$body}"], $from.$check));
        $this->assertSame($answer, $this->inProcess(['own.php' => "<?php namespace My\\Shop; class Money {$body}"],
            $from.'spl_autoload_register(fn ($class) => $class === "My\Shop\Money" && require "$folder/own.php");'
            .'App\Overrides::replace([Laragento\Modules\Currencies::class => My\Shop\Money::class], $folder);'.$check), 'in the configuration');
    }

    public function test_mistakes_in_the_configuration(): void
    {
        foreach ([
            'There is no class App\None' => [ProductController::class => 'App\None'],
            'is used already' => [ProductController::class => Shop::class],
            'its functions are static' => [Currencies::class => MyCurrencies::class],
        ] as $text => $overrides) {
            try {
                Overrides::replace($overrides, base_path());
                $this->fail("Nothing was said: {$text}");
            } catch (LogicException $e) {
                $this->assertStringContainsString($text, $e->getMessage());
            }
        }
    }

    /** In a process of its own, because a class that is loaded cannot be replaced */
    private function inProcess(array $files, string $code): string
    {
        $folder = sys_get_temp_dir().'/overrides-'.bin2hex(random_bytes(6));
        foreach ($files as $name => $text) {
            File::ensureDirectoryExists(dirname("{$folder}/{$name}"));
            File::put("{$folder}/{$name}", $text);
        }
        try {
            $answer = Process::run([PHP_BINARY, '-r', 'require $argv[1]; $folder = $argv[2]; '.$code, base_path('vendor/autoload.php'), $folder]);
        } finally {
            File::deleteDirectory($folder);
        }

        return $answer->output().$answer->errorOutput();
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

class MyCurrencies extends Currencies {}
