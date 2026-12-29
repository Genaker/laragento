<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;

/** "Orders and Returns" of Magento: an order for somebody without an account */
class GuestOrderController
{
    public function __construct(protected Shop $shop, protected Orders $orders) {}

    public function form(): View
    {
        return view('guest-order-form');
    }

    public function find(Request $request): RedirectResponse
    {
        $answers = array_map(fn (string $field) => $request->string($field)->toString(), ['number', 'lastname', 'proof']);
        if (! $this->order($answers)) {
            // the same words for every mistake, so that nobody can find out numbers of orders
            throw new ModuleException('You entered incorrect data. Please try again.');
        }
        $request->session()->put('guest_order', $answers);

        return redirect()->route('guest.order');
    }

    public function show(Request $request): View|RedirectResponse
    {
        $order = $this->order($request->session()->get('guest_order', ['', '', '']));

        return $order ? view('guest-order', ['order' => $order]) : redirect()->route('guest.form');
    }

    protected function order(array $answers): ?array
    {
        return $this->orders->ofGuest(...$answers, store: $this->shop->store(), with: array_keys(Orders::DOCUMENTS));
    }
}
