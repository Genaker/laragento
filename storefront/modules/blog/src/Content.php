<?php

namespace Laragento\Blog;

use App\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laragento\Modules\Products;

/**
 * The text of a post for its page: the headings get addresses for the list "In this post", a line "[products 24-MB01, 24-MB04]" becomes
 * the cards of these products with their buttons, and the words are counted for the time to read.
 */
class Content
{
    private const PRODUCTS = '~(?:<p[^>]*>\s*)?\[products?\s+([^\]<]{1,500})\](?:\s*<br\s*/?>)?(?:\s*</p>)?~iu';

    public function __construct(protected Shop $shop) {}

    /**
     * @return array{parts: array, contents: array, minutes: int} 'parts' as the component x-content wants them, 'contents' of
     *                                                            ['level' => 2 or 3, 'id', 'text'], 'minutes' to read
     */
    public function of(string $html): array
    {
        $contents = [];
        $html = (string) preg_replace_callback('~<h([23])\b([^>]*)>(.*?)</h\1>~isu', function (array $heading) use (&$contents) {
            $text = trim(html_entity_decode(strip_tags($heading[3]), ENT_QUOTES | ENT_HTML5));
            if ($text === '') {
                return $heading[0];
            }
            $id = preg_match('~\bid="([^"]+)"~', $heading[2], $own) ? $own[1] : (Str::slug($text) ?: 'part').'-'.(count($contents) + 1);
            $contents[] = ['level' => (int) $heading[1], 'id' => $id, 'text' => $text];

            return isset($own[1]) ? $heading[0] : "<h{$heading[1]}{$heading[2]} id=\"{$id}\">{$heading[3]}</h{$heading[1]}>";
        }, $html);
        $words = preg_match_all('/[\p{L}\p{N}]+/u', strip_tags($html));

        return ['parts' => $this->parts($html), 'contents' => $contents, 'minutes' => max(1, (int) round($words / max(1, (int) config('blog.words_in_minute'))))];
    }

    /** @return string[] the SKUs of the lines "[products ...]" of a text */
    public function skus(string $html): array
    {
        preg_match_all(self::PRODUCTS, $html, $found);

        return array_values(array_unique(array_merge(...array_map($this->list(...), $found[1] ?: ['']))));
    }

    protected function parts(string $html): array
    {
        $skus = $this->skus($html);
        if (! $skus) {
            return [['type' => 'html', 'html' => $html]];
        }
        // all products of the text with one reading
        $ids = DB::table('catalog_product_entity')->whereIn('sku', $skus)->pluck('entity_id', 'sku')->all();
        $cards = array_column(Products::make()->cards(array_values($ids), $this->shop->group(), $this->shop->store()), null, 'sku');
        $parts = [];
        $pieces = preg_split(self::PRODUCTS, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($pieces as $i => $piece) {
            // every second piece is the list of a "[products ...]"
            $part = $i % 2 ? ['type' => 'products', 'title' => '', 'items' => array_values(array_intersect_key($cards, array_flip($this->list($piece))))]
                : ['type' => 'html', 'html' => $piece];
            if (trim($piece) !== '' && ($part['type'] === 'html' || $part['items'])) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    protected function list(string $skus): array
    {
        return array_values(array_filter(array_map('trim', explode(',', html_entity_decode(strip_tags($skus), ENT_QUOTES | ENT_HTML5)))));
    }
}
