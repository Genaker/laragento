<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Enterprise;
use Tests\TestCase;

/** Many products by their SKU at once */
class QuickOrderTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'quick-order';
    }

    public function test_lines_go_to_the_cart(): void
    {
        $this->get('/quick-order')->assertOk()->assertSee('SKU and quantity');
        $this->post('/quick-order', ['lines' => "sku,qty\n24-MB01, 5\n\n24-mb04\t2\nMH01-M-Black 3\n24-WG085"])->assertSessionHasNoErrors()->assertRedirect('/checkout/cart');
        $this->assertSame(['24-MB01' => 5.0, '24-MB04' => 2.0, 'MH01-M-Black' => 3.0, '24-WG085' => 1.0], $this->inCart());
        // the color and the size are chosen, as from the page of the product
        $this->get('/checkout/cart')->assertOk()->assertSee('Chaz Kangeroo Hoodie')->assertSee('Black');
        $this->assertSame('configurable', DB::table('quote_item')->where('sku', 'MH01-M-Black')->whereNull('parent_item_id')->orderByDesc('item_id')->value('product_type'));
    }

    public function test_wrong_lines_stay_in_the_field(): void
    {
        $this->from('/quick-order')->post('/quick-order', ['lines' => "24-MB01, 1\nnothing, 2\n24-MB04, 0\nMH01, 1"])->assertRedirect('/quick-order')->assertSessionHasErrors();
        $this->assertSame("nothing, 2\n24-MB04, 0\nMH01, 1", session()->getOldInput('lines'));
        $this->assertStringContainsString('nothing, 2: There is no such SKU', implode("\n", session('errors')->all()));
        $this->assertSame(['24-MB01' => 1.0], $this->inCart());
        $this->get('/quick-order')->assertOk()->assertSee('nothing, 2');
    }

    public function test_a_file_and_limits(): void
    {
        $this->post('/quick-order', ['file' => UploadedFile::fake()->createWithContent('order.csv', "\xEF\xBB\xBFSKU;Qty\n\"24-MB01\";2\n")])->assertSessionHasNoErrors();
        $this->assertSame(['24-MB01' => 2.0], $this->inCart());
        $this->post('/quick-order', [])->assertSessionHasErrors('lines');
        $this->post('/quick-order', ['lines' => str_repeat("24-MB01\n", 201)])->assertSessionHasErrors();
        $this->assertSame(['24-MB01' => 2.0], $this->inCart());
    }

    /** @return array<string, float> SKU => quantity */
    private function inCart(): array
    {
        $cart = DB::table('quote')->orderByDesc('entity_id')->value('entity_id');

        return DB::table('quote_item')->where('quote_id', $cart)->whereNull('parent_item_id')->orderBy('item_id')->pluck('qty', 'sku')->map(fn ($qty) => (float) $qty)->all();
    }
}
