<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportProductsCommandTest extends TestCase
{
    use DatabaseTransactions;

    private const SKU_PREFIX = 'LARAGENTO-TEST-';

    private const FIXTURE = __DIR__.'/../fixtures/synthetic_products.csv';

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    public function test_import_creates_products_and_eav_values(): void
    {
        $this->skipUnlessDatabaseReachable();
        $this->artisan('magmi:import', ['file' => self::FIXTURE])->assertExitCode(0);

        $count = DB::table('catalog_product_entity')->where('sku', 'like', self::SKU_PREFIX.'%')->count();
        $this->assertSame(20, $count, 'all 20 fixture rows should have been created');

        $name = DB::table('catalog_product_entity_varchar as v')
            ->join('catalog_product_entity as p', 'p.entity_id', '=', 'v.entity_id')
            ->join('eav_attribute as a', 'a.attribute_id', '=', 'v.attribute_id')
            ->where('p.sku', self::SKU_PREFIX.'0000')
            ->where('a.attribute_code', 'name')
            ->value('v.value');
        $this->assertSame('Laragento Test Product 0', $name);
    }

    public function test_reimport_updates_in_place_instead_of_duplicating(): void
    {
        $this->artisan('magmi:import', ['file' => self::FIXTURE])->assertExitCode(0);
        $firstRunVarcharCount = DB::table('catalog_product_entity_varchar as v')
            ->join('catalog_product_entity as p', 'p.entity_id', '=', 'v.entity_id')
            ->where('p.sku', 'like', self::SKU_PREFIX.'%')
            ->count();

        $this->artisan('magmi:import', ['file' => self::FIXTURE])->assertExitCode(0);
        $secondRunVarcharCount = DB::table('catalog_product_entity_varchar as v')
            ->join('catalog_product_entity as p', 'p.entity_id', '=', 'v.entity_id')
            ->where('p.sku', 'like', self::SKU_PREFIX.'%')
            ->count();

        $productCount = DB::table('catalog_product_entity')->where('sku', 'like', self::SKU_PREFIX.'%')->count();

        $this->assertSame(20, $productCount, 'second import must not create duplicate entities');
        $this->assertSame($firstRunVarcharCount, $secondRunVarcharCount, 'upsert must update rows in place, not insert duplicates');
    }

    public function test_missing_file_fails_cleanly(): void
    {
        $this->artisan('magmi:import', ['file' => '/nonexistent/path.csv'])
            ->assertExitCode(1);
    }

    public function test_values_belong_to_the_product_of_their_row(): void
    {
        $this->artisan('magmi:import', ['file' => self::FIXTURE, '--batch-size' => 3])->assertExitCode(0);

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame("Laragento Test Product {$i}", $this->value(sprintf(self::SKU_PREFIX.'%04d', $i), 'name'));
        }
    }

    public function test_sku_in_another_letter_case_is_the_same_product(): void
    {
        $this->import("sku,name\nlaragento-case,First\n");
        $this->import("sku,name\nLARAGENTO-Case,Second\n");

        $this->assertSame(1, $this->productsWith('laragento-case'));
        $this->assertSame('Second', $this->value('laragento-case', 'name'));
    }

    public function test_product_that_is_twice_in_the_file_is_created_once_and_the_last_value_wins(): void
    {
        $this->import("sku,name,price\nlaragento-twice,First,5\nLaragento-Twice,Second,\n");

        $this->assertSame(1, $this->productsWith('laragento-twice'));
        $this->assertSame('Second', $this->value('laragento-twice', 'name'));
        $this->assertEquals(5, $this->value('laragento-twice', 'price'), 'an empty cell does not erase the value');
    }

    public function test_sku_of_digits_is_not_a_number(): void
    {
        $this->import("sku,name\n0099887766,With zeros\n99887766,Without zeros\n");

        $this->assertSame('With zeros', $this->value('0099887766', 'name'));
        $this->assertSame('Without zeros', $this->value('99887766', 'name'));
    }

    public function test_sku_with_an_accent_is_another_product(): void
    {
        $this->import("sku,name\nlaragento-cafe,Plain\n");
        $this->import("sku,name\nlaragento-café,Accent\n");

        $names = DB::table('catalog_product_entity')->where('sku', 'like', 'laragento-caf%')->count();
        $this->assertSame(2, $names);
    }

    public function test_file_of_excel_with_a_byte_order_mark_and_empty_lines(): void
    {
        $this->import("\xEF\xBB\xBFsku, name\r\n\r\nlaragento-excel,\"Two\r\nlines, one name\"\r\n\r\n");

        $this->assertSame("Two\r\nlines, one name", $this->value('laragento-excel', 'name'));
    }

    public function test_wrong_value_changes_nothing(): void
    {
        try {
            $this->import("sku,name,price\nlaragento-good,Good,5\nlaragento-bad,Bad,cheap\n");
            $this->fail('The text "cheap" is not a price');
        } catch (QueryException) {
            $this->assertSame(0, $this->productsWith('laragento-good'));
            $this->assertSame(0, $this->productsWith('laragento-bad'));
        }
    }

    public function test_file_without_sku_or_without_anything_fails(): void
    {
        $this->import("name,price\nA,1\n", 1);
        $this->import('', 1);
        $this->artisan('magmi:import', ['file' => __DIR__])->assertExitCode(1);
    }

    private function import(string $csv, int $exitCode = 0): void
    {
        $this->skipUnlessDatabaseReachable();
        $this->file ??= tempnam(sys_get_temp_dir(), 'laragento');
        file_put_contents($this->file, $csv);
        $this->artisan('magmi:import', ['file' => $this->file])->assertExitCode($exitCode)->run();
    }

    private function productsWith(string $sku): int
    {
        return DB::table('catalog_product_entity')->whereRaw('LOWER(sku) = ?', [$sku])->count();
    }

    private function value(string $sku, string $code): mixed
    {
        $attribute = DB::table('eav_attribute')->where('entity_type_id', 4)->where('attribute_code', $code)->first();

        return DB::table('catalog_product_entity_'.$attribute->backend_type.' as v')
            ->join('catalog_product_entity as p', 'p.entity_id', '=', 'v.entity_id')
            ->where('p.sku', $sku)
            ->where('v.attribute_id', $attribute->attribute_id)
            ->value('v.value');
    }
}
