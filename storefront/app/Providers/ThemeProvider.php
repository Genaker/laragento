<?php

namespace App\Providers;

use App\Theme;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class ThemeProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_dir(app(Theme::class)->path())) {
            throw new RuntimeException('There is no folder themes/'.app(Theme::class)->name().', look at STORE_THEME in .env');
        }
        config(['view.paths' => app(Theme::class)->views()]);
        // the words of the theme are more important than the ones in lang/
        $this->callAfterResolving('translation.loader', fn ($loader) => $loader->addPath(app(Theme::class)->path('lang')));
    }
}
