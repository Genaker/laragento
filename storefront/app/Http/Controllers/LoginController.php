<?php

namespace App\Http\Controllers;

use App\Http\Requests\NewPasswordRequest;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;

/** Login, registration and logout */
class LoginController
{
    public function __construct(protected Shop $shop, protected Customers $customers) {}

    public function show(Request $request): View|RedirectResponse
    {
        if ($request->boolean('checkout')) {
            $request->session()->put('url.intended', route('checkout'));
        }

        return $this->shop->customer() ? redirect()->route('account') : view('account.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $customer = $this->customers->login($request->string('email')->trim()->toString(), $request->string('password')->toString(), $this->shop->store())
            ?? throw new ModuleException(__('The account sign-in was incorrect or your account is disabled temporarily. Please wait and try again later.'));
        $this->shop->login($customer);

        return redirect()->intended(route('account'));
    }

    public function create(): View|RedirectResponse
    {
        return $this->shop->customer() ? redirect()->route('account') : view('account.create');
    }

    public function register(NewPasswordRequest $request): RedirectResponse
    {
        $this->shop->login($this->customers->register(
            $request->string('email')->trim()->toString(), $request->password(),
            $request->string('firstname')->trim()->toString(), $request->string('lastname')->trim()->toString(), $this->shop->store()
        ));

        return redirect()->intended(route('account'))->with('message', __('Thank you for registering.'));
    }

    public function logout(): RedirectResponse
    {
        $this->shop->logout();

        return redirect()->route('home');
    }
}
