<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Alerts;

/** "Tell me when it is back in stock", "when the price is lower". Magento sends the e-mails */
class AlertController
{
    public function __construct(protected Shop $shop, protected Alerts $alerts) {}

    public function show(): View
    {
        return view('account.alerts', ['items' => $this->alerts->list($this->shop->customer(), $this->shop->store())]);
    }

    public function add(Request $request, string $type, int $product): RedirectResponse
    {
        if (! $this->shop->customer()) {
            // back to the product after the login
            $request->session()->put('url.intended', url()->previous());

            return redirect()->route('login')->with('message', __('Sign in, and press the button once more.'));
        }
        $this->alerts->add($this->shop->customer(), $product, $type, $this->shop->store());

        return back()->with('message', __('Alert subscription has been saved.'));
    }

    public function remove(string $type, int $product): RedirectResponse
    {
        $this->alerts->remove($this->shop->customer(), $type, $product);

        return redirect()->route('alerts')->with('message', __('You will no longer receive this message.'));
    }
}
