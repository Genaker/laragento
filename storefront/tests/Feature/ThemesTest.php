<?php

namespace Tests\Feature;

use App\Providers\ThemeProvider;
use App\Theme;
use Tests\TestCase;

/** The theme "forest" has a logo, colors and one text of its own, everything else is from the default theme */
class ThemesTest extends TestCase
{
    protected function setUp(): void
    {
        // more important than .env and phpunit.xml
        $_SERVER['STORE_THEME'] = 'forest';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['STORE_THEME']);
        parent::tearDown();
    }

    public function test_a_theme_has_only_what_is_different(): void
    {
        $this->get('/joust-duffle-bag.html')->assertOk()->assertViewIs('product')->assertSee('Joust Duffle Bag')
            ->assertSee('forest <span class="text-accent">store</span>', false)
            ->assertSee('<style>:root { --ink: 23 53 42;', false)
            ->assertSee('Put in the basket')->assertDontSee('Add to Cart')->assertSee('Add to Wish List')
            ->assertSee('href="/css/store.css"', false);
    }

    public function test_a_file_of_the_theme_is_used_when_there_is_one(): void
    {
        $file = public_path('themes/forest/css/store.css');
        mkdir(dirname($file), recursive: true);
        touch($file);
        try {
            $this->assertSame(['/themes/forest/css/store.css', '/js/store.js'], [app(Theme::class)->url('css/store.css'), app(Theme::class)->url('js/store.js')]);
        } finally {
            unlink($file);
            rmdir(public_path('themes/forest/css'));
            rmdir(public_path('themes/forest'));
            rmdir(public_path('themes'));
        }
    }

    public function test_a_wrong_name(): void
    {
        config(['store.theme' => 'there-is-none']);
        $this->expectExceptionMessage('There is no folder themes/there-is-none');
        (new ThemeProvider($this->app))->register();
    }
}
