<?php

namespace Laragento\B2B\Http;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\B2B\AccountRequests;

/** In place of the registration, with "approval" in STORE_ENTERPRISE */
class AccountRequestController
{
    public const RULES = ['email' => 'required|email|max:255', 'firstname' => 'required|string|max:255', 'lastname' => 'required|string|max:255', 'company' => 'nullable|string|max:255|not_regex:/@/'];

    public function __construct(protected Shop $shop, protected AccountRequests $requests) {}

    public function show(): View|RedirectResponse
    {
        return $this->shop->customer() ? redirect()->route('account') : view('b2b.account-request');
    }

    public function send(Request $request): RedirectResponse
    {
        $this->requests->ask($request->validate(self::RULES + ['telephone' => 'nullable|string|max:255', 'message' => 'nullable|string|max:5000']), $this->shop->store());

        return redirect()->route('login')->with('message', __('Thank you. We will look at your request and write to you.'));
    }
}
