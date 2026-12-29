<?php

namespace App\Http\Controllers;

use App\Listing;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Laragento\Modules\Search;

class SearchController
{
    public function __construct(protected Shop $shop, protected Search $search) {}

    public function show(Request $request, Listing $listing): View
    {
        $text = $request->string('q')->trim()->toString();

        return view('listing', $listing->find(fn ($filters, $sort, $page, $size) => $this->search($text, $filters, $sort, $page, $size)) + [
            'title' => __("Search results for: ':text'", ['text' => $text]), 'parents' => [], 'category' => null, 'position' => 'Relevance',
        ]);
    }

    /** What is found while the visitor is typing */
    public function suggest(Request $request): View
    {
        $text = $request->string('q')->trim()->toString();
        $found = $this->search($text, [], 'position', 1, 5);

        return view('components.found', ['items' => $found['items'], 'total' => $found['total'], 'text' => $text]);
    }

    protected function search(string $text, array $filters, string $sort, int $page, int $size): array
    {
        return $this->search->products($text, $filters, $sort, $page, $size, $this->shop->group(), $this->shop->store());
    }
}
