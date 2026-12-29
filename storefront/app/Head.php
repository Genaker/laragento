<?php

namespace App;

use Laragento\Modules\Seo;

/** What the head of a page tells to search engines, see components/head.blade.php */
class Head
{
    public function __construct(protected Shop $shop) {}

    /**
     * @param  string|null  $type  product, category or cms-page; null is the home page
     * @param  array  $more  what is special on this page
     * @param  array  $query  what belongs to its address
     */
    public function of(string $path, ?string $type = null, int $id = 0, array $more = [], array $query = []): array
    {
        return $more + [
            'robots' => Seo::make()->robots($this->shop->store()), 'canonical' => $this->shop->address($path, $query), 'languages' => $query ? [] : $this->shop->languages($type, $id),
        ];
    }

    /** @param  array  $places  categories, and the page itself is the last one */
    public function breadcrumbs(array $places): array
    {
        $names = [$this->shop->address('') => __('Home')];
        foreach ($places as $place) {
            $names[$this->shop->address((string) $place['url'])] = $place['name'];
        }

        return Seo::make()->breadcrumbs($names);
    }
}
