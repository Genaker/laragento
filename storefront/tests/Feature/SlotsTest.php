<?php

namespace Tests\Feature;

use App\Slots;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/** Places in the templates where a theme or a package puts its own content */
class SlotsTest extends TestCase
{
    public function test_an_empty_slot_shows_nothing(): void
    {
        $this->assertSame('', (string) app(Slots::class)->show('product.price'));
        $this->get('/joust-duffle-bag.html')->assertOk()->assertDontSee('@slots', false);
    }

    public function test_a_file_of_a_theme_and_a_package_together(): void
    {
        $folder = sys_get_temp_dir().'/slots-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists("{$folder}/slots/product");
        File::put("{$folder}/slots/product/price.blade.php", '<p>Three parts of {{ $product["price"] / 2 }}</p>');
        View::getFinder()->prependLocation($folder);
        app(Slots::class)->add('product.price', fn (array $variables) => "<p>Pay {$variables['product']['sku']} later</p>");
        try {
            $this->get('/joust-duffle-bag.html')->assertOk()->assertSeeInOrder(['<p>Three parts of 17</p>', '<p>Pay 24-MB01 later</p>'], false);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    public function test_the_slots_of_every_page(): void
    {
        $slots = [];
        foreach (File::allFiles(base_path('themes/laragento/views')) as $file) {
            preg_match_all("/@slots\('([a-z.]+)'\)/", $file->getContents(), $found);
            $slots = [...$slots, ...$found[1]];
        }
        $this->assertSame(array_unique($slots), $slots, 'every slot is in one place');
        foreach ($slots as $slot) {
            $this->assertStringContainsString("`{$slot}`", File::get(base_path('README.md')), 'README has all slots');
            app(Slots::class)->add($slot, fn () => "<!-- {$slot} -->");
        }
        $seen = '';
        $this->post('/checkout/cart', ['product' => 1, 'qty' => 1])->assertRedirect();
        foreach (['/', '/joust-duffle-bag.html', '/gear/bags.html', '/checkout/cart', '/checkout', route('login'), route('create')] as $url) {
            $seen .= $this->get($url)->assertOk()->getContent();
        }
        $missed = array_filter($slots, fn ($slot) => ! str_contains($seen, "<!-- {$slot} -->"));
        // these are after an order, in the account and in the admin panel
        $this->assertSame([], array_values(array_diff($missed, ['order.success', 'account.menu', 'account.home', 'account.order', 'admin.customer', 'admin.order', 'admin.product'])));
    }
}
