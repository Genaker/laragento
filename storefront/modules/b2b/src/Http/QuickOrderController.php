<?php

namespace Laragento\B2B\Http;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\QuickOrder;

/** A page with a field for many SKUs, or a file with them */
class QuickOrderController
{
    public function __construct(protected Shop $shop, protected QuickOrder $order) {}

    public function show(): View
    {
        return view('b2b.quick-order');
    }

    public function add(Request $request): RedirectResponse
    {
        $request->validate(['lines' => 'nullable|string|max:50000', 'file' => 'nullable|file|max:512|mimes:csv,txt']);
        $text = trim($request->string('lines')."\n".$request->file('file')?->get());
        if ($text === '' || ! mb_check_encoding($text, 'UTF-8')) {
            throw ValidationException::withMessages(['lines' => __('Write a SKU and a quantity in every line')]);
        }
        ['added' => $added, 'mistakes' => $mistakes] = $this->order->add($text, $this->shop->openCart());
        if (! $mistakes) {
            return redirect()->route('cart')->with('message', __('Added to the cart: :count', ['count' => $added]));
        }
        // only the wrong lines stay in the field, the others are in the cart already
        $answer = back()->withInput(['lines' => implode("\n", array_column($mistakes, 'line'))])
            ->withErrors(array_map(fn ($mistake) => "{$mistake['line']}: {$mistake['text']}", array_values($mistakes)));

        return $added ? $answer->with('message', __('Added to the cart: :count', ['count' => $added])) : $answer;
    }
}
