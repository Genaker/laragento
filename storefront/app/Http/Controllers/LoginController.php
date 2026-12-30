<?php

namespace App\Http\Controllers;

use App\Http\Requests\NewPasswordRequest;
use App\Jobs\SendLetter;
use App\Letters;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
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
        $customer = $this->customers->register(
            $request->string('email')->trim()->toString(), $request->password(),
            $request->string('firstname')->trim()->toString(), $request->string('lastname')->trim()->toString(), $this->shop->store()
        );
        // "Require Emails Confirmation" of Magento: the account works after the link of the letter
        if ($this->customers->needsConfirmation($customer)) {
            $link = URL::signedRoute('confirm', [$customer->entity_id, $customer->confirmation]);
            app(Letters::class)->send(new SendLetter($customer->email, __('Please confirm your account'), __('To confirm your account, open this link: :link', ['link' => $link])));

            return redirect()->route('login')->with('message', __('You must confirm your account. Please check your email for the confirmation link.'));
        }
        $this->shop->login($customer);

        return redirect()->intended(route('account'))->with('message', __('Thank you for registering.'));
    }

    public function confirm(int $id, string $key): RedirectResponse
    {
        $customer = $this->customers->confirm($id, $key);
        if (! $customer) {
            return redirect()->route('login')->withErrors(__('This link does not work any more. If your account is confirmed, sign in.'));
        }
        $this->shop->login($customer);

        return redirect()->route('account')->with('message', __('Thank you for registering.'));
    }

    public function logout(): RedirectResponse
    {
        $this->shop->logout();

        return redirect()->route('home');
    }
}
