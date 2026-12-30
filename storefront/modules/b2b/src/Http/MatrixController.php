<?php

namespace Laragento\B2B\Http;

use App\Shop;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\SoldProducts;
use Laragento\Modules\ModuleException;

/** The table of sizes and colors on the page of a product: everything with a quantity goes to the cart */
class MatrixController
{
    protected const LINES = 100;

    public function __construct(protected Shop $shop, protected SoldProducts $sold) {}

    /** What is right goes to the cart, and for the rest there is a reason */
    public function add(Request $request): RedirectResponse
    {
        $qty = array_filter($request->validate(['qty' => 'required|array|max:500', 'qty.*' => 'nullable|numeric|min:0|max:99999999'])['qty'], fn ($one) => $one > 0);
        $qty || throw ValidationException::withMessages(['qty' => __('Write a quantity for one of them at least')]);
        // every line counts the cart again
        count($qty) > self::LINES && throw ValidationException::withMessages(['qty' => __('Not more than :count variants at once', ['count' => self::LINES])]);
        $this->sold->load(array_map(intval(...), array_keys($qty)));
        $mistakes = [];
        foreach ($qty as $id => $one) {
            try {
                $this->sold->toCart($this->shop->openCart(), (int) $id, (float) $one);
            } catch (ModelNotFoundException) {
                $mistakes[] = __('This product is not sold');
            } catch (ModuleException $e) {
                $mistakes[] = __($e->getMessage());
            }
        }
        $added = count($qty) - count($mistakes);
        $answer = $added ? redirect()->route('cart')->with('message', __('Added to the cart: :count', ['count' => $added])) : back();

        return $mistakes ? $answer->withErrors(array_values(array_unique($mistakes))) : $answer;
    }
}
