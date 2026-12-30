<?php

namespace App;

use Closure;
use Illuminate\Support\Facades\File;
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

    /** @var array<string, array<string, true>> folder of templates => the slots that have a file in it. Read once: a page has dozens of slots, and most themes no files for them */
    protected array $files = [];

    public function add(string $slot, string|Closure $content): void
    {
        $this->added[$slot][] = $content;
    }

    /** @param  array  $variables  of the template around */
    public function show(string $slot, array $variables = []): HtmlString
    {
        $html = '';
        foreach ([...$this->hasFile($slot) ? ["slots.{$slot}"] : [], ...$this->added[$slot] ?? []] as $content) {
            $html .= $content instanceof Closure ? $content($variables) : view($content, $variables)->render();
        }

        return new HtmlString($html);
    }

    protected function hasFile(string $slot): bool
    {
        foreach (view()->getFinder()->getPaths() as $folder) {
            if (isset(($this->files[$folder] ??= $this->filesIn("{$folder}/slots"))[$slot])) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> "product/price.blade.php" is the slot "product.price" */
    protected function filesIn(string $folder): array
    {
        $slots = [];
        foreach (is_dir($folder) ? File::allFiles($folder) : [] as $file) {
            $slots[str_replace(['/', '\\'], '.', preg_replace('/\.(blade\.php|php|html|css)$/', '', $file->getRelativePathname()))] = true;
        }

        return $slots;
    }
}
