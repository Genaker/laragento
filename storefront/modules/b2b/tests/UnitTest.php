<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laragento\B2B\Units;
use Laragento\Modules\ModuleException;
use Tests\Enterprise;
use Tests\TestCase;

/** A product by the piece and in boxes; the cart and the order have pieces */
class UnitTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'units';
    }

    public function test_a_box_is_its_pieces(): void
    {
        app(Units::class)->save($this->id('24-MB01'), 'Box', 4, 30);
        app(Units::class)->save($this->id('24-MB01'), 'Pair', 2);
        $box = DB::table('laragento_unit')->where('name', 'Box')->value('id');
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Box, 4 pcs, $30.00 each')->assertSee('Pair, 2 pcs')->assertSee('Buy 4 for $30.00 each');
        $this->postJson('/checkout/cart', ['product' => $this->id('24-MB01'), 'qty' => 2, 'unit' => $box])->assertOk();
        $line = DB::table('quote_item')->where('sku', '24-MB01')->orderByDesc('item_id')->first();
        $this->assertEquals([8, 30], [$line->qty, $line->base_price]);
        $this->get('/checkout/cart')->assertOk()->assertSee('= 2 × Box');

        $this->postJson('/checkout', ['email' => 'box@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'key' => 'box'])->assertOk();
        $order = DB::table('sales_order')->where('increment_id', session('order'))->value('entity_id');
        $this->assertEquals(8, DB::table('sales_order_item')->where('order_id', $order)->value('qty_ordered'));
        $this->assertTrue(DB::table('sales_order_status_history')->where('parent_id', $order)->where('comment', '24-MB01: 2 × Box')->exists());
    }

    public function test_pieces_and_wrong_units(): void
    {
        app(Units::class)->save($this->id('24-MB04'), 'Box', 4, 1);
        $other = DB::table('laragento_unit')->value('id');
        $add = fn (array $fields) => $this->postJson('/checkout/cart', ['product' => $this->id('24-MB01')] + $fields);
        $add(['qty' => 3, 'unit' => 0])->assertOk();
        $this->assertEquals(3, DB::table('quote_item')->where('sku', '24-MB01')->orderByDesc('item_id')->value('qty'));
        $this->assertEquals(34, DB::table('quote_item')->where('sku', '24-MB01')->orderByDesc('item_id')->value('base_price'));
        $add(['qty' => 1, 'unit' => $other])->assertStatus(422)->assertSee('no such unit');
        // more boxes than there are pieces
        $this->postJson('/checkout/cart', ['product' => $this->id('24-MB04'), 'qty' => 3, 'unit' => $other])->assertStatus(422);
        $units = app(Units::class);
        $this->assertSame(['2 × Box', null, null], [$units->text($this->id('24-MB04'), 8), $units->text($this->id('24-MB04'), 9), $units->text($this->id('24-MB04'), 2)]);
        $this->assertThrows(fn () => $units->save($this->id('24-MB04'), 'Box', 0), ModuleException::class);
    }

    public function test_units_of_a_configurable_product_are_for_its_variants(): void
    {
        app(Units::class)->save($this->id('MH01'), 'Pack', 5, 40);
        $pack = DB::table('laragento_unit')->value('id');
        $this->get('/chaz-kangeroo-hoodie.html')->assertOk()->assertSee('Pack, 5 pcs');
        $this->postJson('/checkout/cart', ['product' => $this->id('MH01'), 'qty' => 1, 'unit' => $pack, 'options' => ['size' => 'M', 'color' => 'Black']])->assertOk();
        $line = DB::table('quote_item')->where('sku', 'MH01-M-Black')->whereNull('parent_item_id')->orderByDesc('item_id')->first();
        $this->assertEquals([5, 40], [$line->qty, $line->base_price]);
    }

    public function test_a_list_does_not_ask_for_every_product(): void
    {
        $ids = DB::table('catalog_product_entity')->where('type_id', 'configurable')->orderBy('entity_id')->limit(36)->pluck('entity_id');
        $queries = function (int $count) use ($ids) {
            $page = '/swatches?ids='.$ids->take($count)->implode(',');
            $this->get($page)->assertOk();
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get($page)->assertOk();

            return count(DB::getQueryLog());
        };
        // the list of stores is read once, by the first visit
        $queries(1);
        $this->assertSame($queries(2), $queries(36));
    }

    public function test_an_admin_and_a_file(): void
    {
        $page = "/manage/products/{$this->id('24-MB01')}";
        $this->post("{$page}/units", ['name' => 'Box', 'qty' => 4])->assertRedirect('/manage/login');
        $this->admin();
        $this->post("{$page}/units", ['name' => 'Box', 'qty' => 0])->assertSessionHasErrors('qty');
        $this->post("{$page}/units", ['name' => 'Box', 'qty' => 4, 'price' => 30])->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee('Units of sale')->assertSee('Box');
        $this->get('/manage/units')->assertOk()->assertSee('Units of sale');
        $this->getJson('/manage/units/data')->assertOk()->assertSee('24-MB01');
        $this->get('/manage/units/'.DB::table('laragento_unit')->value('id'))->assertOk()->assertSee('24-MB01: Box');
        $send = fn (string $text) => $this->post('/manage/units/import', ['file' => UploadedFile::fake()->createWithContent('units.csv', $text)]);
        $send("sku;unit;qty;price\n24-MB04;Box;12;17,50\n24-MB01;Box;;\n")->assertSessionHasNoErrors();
        $this->assertSame("sku,unit,qty,price\n24-MB04,Box,12,17.5\n", $this->get('/manage/units/export')->streamedContent());
        $send("sku,unit,qty\nnone,Box,1\n24-MB01,,1\n24-MB01,Box,x\n")->assertSessionHasErrors('file');
        $this->assertCount(3, session('errors')->get('file'));
        $this->delete("/manage/products/{$this->id('24-MB04')}/units", ['name' => 'Box'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('laragento_unit')->count());
    }
}
