<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Enterprise;
use Tests\TestCase;

/** A table of sizes and colors on the page of a product, and an order from it */
class MatrixTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'matrix';
    }

    public function test_a_cell_for_every_variant(): void
    {
        DB::table('cataloginventory_stock_item')->where('product_id', $this->id('MH01-L-Gray'))->update(['qty' => 0, 'is_in_stock' => 0]);
        DB::table('cataloginventory_stock_status')->where('product_id', $this->id('MH01-L-Gray'))->update(['qty' => 0, 'stock_status' => 0]);
        $page = $this->get('/chaz-kangeroo-hoodie.html')->assertOk()->assertSee('data-matrix', false)->getContent();
        foreach (['MH01-M-Black', 'MH01-XS-Orange', 'MH01-XL-Gray'] as $sku) {
            $this->assertSame(1, substr_count($page, "name=\"qty[{$this->id($sku)}]\""), $sku);
        }
        $this->assertStringNotContainsString("name=\"qty[{$this->id('MH01-L-Gray')}]\"", $page);
        // three colors across, five sizes down, and a name for every field
        $this->assertStringContainsString("name=\"qty[{$this->id('MH01-M-Black')}]\" aria-label=\"M Black\"", $page);
        $this->get('/joust-duffle-bag.html')->assertOk()->assertDontSee('data-matrix', false);
    }

    public function test_the_order(): void
    {
        [$black, $orange] = [$this->id('MH01-M-Black'), $this->id('MH01-XS-Orange')];
        $this->post('/matrix', ['qty' => [$black => '2', $orange => '3', $this->id('MH01-S-Gray') => '', $this->id('MH01-M-Gray') => '0']])->assertRedirect('/checkout/cart')->assertSessionHasNoErrors();
        $this->assertEquals(['MH01-M-Black' => 2, 'MH01-XS-Orange' => 3], $this->inCart());
        $this->get('/checkout/cart')->assertOk()->assertSee('Black')->assertSee('Orange');

        // what cannot be bought does not stop the others
        $this->post('/matrix', ['qty' => [$black => '1', 999999 => '1']])->assertRedirect('/checkout/cart')->assertSessionHasErrors();
        $this->assertEquals(3, $this->inCart()['MH01-M-Black']);
        $this->from('/chaz-kangeroo-hoodie.html')->post('/matrix', ['qty' => [$black => '']])->assertRedirect('/chaz-kangeroo-hoodie.html')->assertSessionHasErrors('qty');
        $this->post('/matrix', ['qty' => [$black => '-1']])->assertSessionHasErrors();
        $this->post('/matrix', [])->assertSessionHasErrors('qty');
    }

    private function inCart(): array
    {
        return DB::table('quote_item')->where('quote_id', DB::table('quote')->max('entity_id'))->whereNull('parent_item_id')->pluck('qty', 'sku')->map(fn ($qty) => (float) $qty)->all();
    }
}
