<?php

namespace App\Http\Controllers;

use App\Saved;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Laragento\Modules\Comparisons;

class CompareController
{
    use AnswersWithSaved;

    public function __construct(protected Shop $shop, protected Saved $saved, protected Comparisons $comparisons) {}

    public function show(): View
    {
        return view('compare', $this->comparisons->of($this->saved->compared(), $this->shop->group(), $this->shop->store()));
    }

    public function add(int $product): JsonResponse|RedirectResponse
    {
        $this->saved->compare($product);

        return $this->done('The product is in the comparison.');
    }

    public function remove(int $product): JsonResponse|RedirectResponse
    {
        $this->saved->forget($product);

        return $this->done('The product is not in the comparison any more.');
    }

    public function clear(): RedirectResponse
    {
        $this->saved->clear();

        return back();
    }
}
