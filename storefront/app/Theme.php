<?php

namespace App;

use Illuminate\Support\HtmlString;

/**
 * The look of the store is a folder in themes/, STORE_THEME is its name. What a theme does not have is taken from the default one, so a
 * theme of your own has only the files that are different, and an update of the store does not touch it.
 */
class Theme
{
    public const DEFAULT = 'laragento';

    public static function name(): string
    {
        return config('store.theme') ?: self::DEFAULT;
    }

    public static function path(string $file = ''): string
    {
        return rtrim(base_path('themes/'.self::name()."/{$file}"), '/');
    }

    /** @return string[] where the templates are looked for, the first one that is found is used */
    public static function views(): array
    {
        return array_values(array_unique(array_filter([self::path('views'), base_path('themes/'.self::DEFAULT.'/views')], 'is_dir')));
    }

    /** The address of css/store.css and other files: public/themes/{name}/css/store.css, if there is one, or public/css/store.css */
    public static function url(string $file): string
    {
        $own = 'themes/'.self::name()."/{$file}";

        return is_file(public_path($own)) ? "/{$own}" : "/{$file}";
    }

    /** theme.css: colors and other small changes. It is written into the page, so it needs neither Node.js nor another request */
    public static function css(): ?HtmlString
    {
        $file = self::path('theme.css');

        return is_file($file) ? new HtmlString('<style>'.trim(file_get_contents($file)).'</style>') : null;
    }
}
