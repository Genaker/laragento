<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laragento\Events\OrderPlaced;
use Laragento\Modules\ModuleException;
use Laragento\Payments\Manual;
use MyShop\Pickup\PickupProvider;
use ReflectionClass;
use Tests\TestCase;

/** The module from examples/pickup, which docs/extending.md explains */
class ModuleTest extends TestCase
{
    /** As a package that Composer has installed: it is there before the providers of the store start */
    public function createApplication(): Application
    {
        $root = Application::inferBasePath();
        (require "{$root}/vendor/autoload.php")->addPsr4('MyShop\\Pickup\\', "{$root}/examples/pickup/src");
        $app = require "{$root}/bootstrap/app.php";
        $app->registered(function (Application $app) {
            config(['payments.methods.companyinvoice' => ['class' => CompanyInvoice::class, 'title' => 'Invoice'], 'payments.on' => ['companyinvoice']]);
            $app->register(PickupProvider::class);
        });
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_its_page_and_its_place_on_the_page_of_a_product(): void
    {
        config(['pickup.address' => 'Khreshchatyk 1']);
        $this->get('/pickup')->assertOk()->assertSee('Pick up in the shop')->assertSee('Khreshchatyk 1');
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Pick it up at Khreshchatyk 1');
        app()->setLocale('de');
        $this->assertSame('Abholung im Laden', __('Pick up in the shop'));
    }

    public function test_an_order(): void
    {
        config(['pickup.price' => 2.5]);
        $said = [];
        Log::listen(function (MessageLogged $message) use (&$said) {
            $said[] = $message->message;
        });
        $this->add('24-MB01');
        $order = ['email' => 'pickup@example.com', 'address' => self::ADDRESS, 'method' => 'pickup_shop', 'payment' => 'companyinvoice'];
        $total = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => 'pickup_shop'])->assertOk()->json('total');
        $this->postJson('/checkout', $order + ['total' => $total, 'details' => ['number' => '']])->assertStatus(422)->assertSee('Write the number of your order');
        $this->postJson('/checkout', $order + ['total' => $total, 'details' => ['number' => 'PO-7']])->assertOk();
        $row = DB::table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')->where('o.customer_email', 'pickup@example.com')->first();
        $this->assertEquals(['pickup_shop', 'Pick up in the shop', 2.5, 'companyinvoice', 'PO-7'],
            [$row->shipping_method, $row->shipping_description, $row->shipping_amount, $row->method, $row->po_number]);
        $this->assertContains("Anna Bond picks up the order {$row->increment_id}", $said);
    }

    public function test_the_document_names_what_there_is(): void
    {
        $text = File::get(base_path('docs/extending.md'));
        foreach (File::files(dirname((new ReflectionClass(OrderPlaced::class))->getFileName())) as $file) {
            $event = $file->getFilenameWithoutExtension();
            $this->assertStringContainsString("`{$event}`", $text);
            foreach ((new ReflectionClass("Laragento\\Events\\{$event}"))->getProperties() as $property) {
                $this->assertMatchesRegularExpression("/`{$event}`[^\n]*`{$property->getName()}`/", $text);
            }
        }
        foreach (['src/PickupProvider.php', 'src/AddPickup.php'] as $file) {
            $this->assertStringContainsString(trim(Str::after(File::get(base_path("examples/pickup/{$file}")), "\nclass ")), $text, "{$file} is in the document as it is");
        }
    }
}

/** A way to pay of the shop, as in the document */
class CompanyInvoice extends Manual
{
    public function code(): string
    {
        return 'companyinvoice';
    }

    public function fields(): array
    {
        return ['number' => ['label' => 'Number of your order']];
    }

    public function read(array $details): array
    {
        $number = trim((string) ($details['number'] ?? ''));
        if ($number === '') {
            throw new ModuleException('Write the number of your order');
        }

        return ['row' => ['po_number' => $number], 'about' => ['number' => $number]];
    }
}
