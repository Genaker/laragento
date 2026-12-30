<?php

namespace App;

use Illuminate\Support\HtmlString;
use Laragento\Modules\Settings;
use Laragento\Modules\Urls;

/**
 * The look of the store is a folder in themes/, STORE_THEME is its name. What a theme does not have is taken from the default one, so a
 * theme of your own has only the files that are different, and an update of the store does not touch it.
 */
class Theme
{
    public const DEFAULT = 'laragento';

    public function name(): string
    {
        return config('store.theme') ?: self::DEFAULT;
    }

    public function path(string $file = ''): string
    {
        return rtrim(base_path('themes/'.$this->name()."/{$file}"), '/');
    }

    /** @return string[] where the templates are looked for, the first one that is found is used */
    public function views(): array
    {
        return array_values(array_unique(array_filter([$this->path('views'), base_path('themes/'.self::DEFAULT.'/views')], 'is_dir')));
    }

    /** The address of css/store.css and other files: public/themes/{name}/css/store.css, if there is one, or public/css/store.css */
    public function url(string $file): string
    {
        $own = 'themes/'.$this->name()."/{$file}";

        return is_file(public_path($own)) ? "/{$own}" : "/{$file}";
    }

    /** The small picture of a browser tab: "Favicon Icon" from Content > Design > Configuration, or favicon.svg of the theme */
    public function icon(int|string|null $store = null): string
    {
        $file = Settings::make()->get('design/head/shortcut_icon', store: $store);

        return $file ? Urls::make()->media("favicon/{$file}", $store) : $this->url('favicon.svg');
    }

    /** theme.css: colors and other small changes. It is written into the page, so it needs neither Node.js nor another request */
    public function css(): ?HtmlString
    {
        $file = $this->path('theme.css');

        return is_file($file) ? new HtmlString('<style>'.trim(file_get_contents($file)).'</style>') : null;
    }
}
