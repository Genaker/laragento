<?php

namespace App;

use Closure;
use Illuminate\Support\HtmlString;

/**
 * Places in the templates for your own content: @slots('product.price'). Two ways to fill one:
 *
 * - the file views/slots/product/price.blade.php in your theme;
 * - app(Slots::class)->add('product.price', 'my-package::price') in a service provider, the name of a view or a function that returns HTML.
 *
 * Both have the variables of the template around, and all that is added is shown, one after another.
 */
class Slots
{
    /** @var array<string, array<string|Closure>> */
    protected array $added = [];

    /** @var array<string, string[]> the file of the theme, when there is one: it is looked for once, a list of products has the same slots many times */
    protected array $files = [];

    public function add(string $slot, string|Closure $content): void
    {
        $this->added[$slot][] = $content;
    }

    /** @param  array  $variables  of the template around */
    public function show(string $slot, array $variables = []): HtmlString
    {
        $file = "slots.{$slot}";
        $this->files[$slot] ??= view()->exists($file) ? [$file] : [];
        $html = '';
        foreach ([...$this->files[$slot], ...$this->added[$slot] ?? []] as $content) {
            $html .= $content instanceof Closure ? $content($variables) : view($content, $variables)->render();
        }

        return new HtmlString($html);
    }
}
