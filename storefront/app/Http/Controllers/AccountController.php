<?php

namespace App\Http\Controllers;

use App\Http\Requests\NewPasswordRequest;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Addresses;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Orders;

/** The pages of a customer, see App\Http\Middleware\SignedIn */
class AccountController
{
    public function __construct(
        protected Shop $shop,
        protected Addresses $addresses,
        protected Customers $customers,
        protected Newsletter $newsletter,
        protected Orders $orders,
    ) {}

    public function show(): View
    {
        $customer = $this->shop->customer();

        return view('account.index', ['customer' => $customer, 'orders' => $this->orders->ofCustomer($customer, 1, 5), 'addresses' => $this->addresses->list($customer),
            'isSubscribed' => $this->newsletter->isSubscribed($customer, $this->shop->store())]);
    }

    public function profile(Request $request): RedirectResponse
    {
        $customer = $this->shop->customer();
        $email = $request->string('email')->trim()->toString();
        if (strcasecmp($email, $customer->email) !== 0) {
            $this->checkPassword($request);
        }
        $this->customers->change($customer, $request->string('firstname'), $request->string('lastname'), $email);

        return back()->with('message', __('You saved the account information.'));
    }

    public function password(NewPasswordRequest $request): RedirectResponse
    {
        $this->checkPassword($request);
        $customer = $this->shop->customer();
        $this->customers->setPassword($customer, $request->password());
        $this->shop->remember($customer->refresh());

        return back()->with('message', __('You saved the account information.'));
    }

    public function orders(Request $request): View
    {
        return view('account.orders', ['orders' => $this->orders->ofCustomer($this->shop->customer(), max(1, $request->integer('p', 1)))]);
    }

    public function order(string $number): View
    {
        return view('account.order', ['order' => $this->orders->get($this->shop->customer(), $number, array_keys(Orders::DOCUMENTS)) ?? abort(404)]);
    }

    /** The products of an old order go to the cart */
    public function again(string $number): RedirectResponse
    {
        $missed = $this->orders->again($this->shop->customer(), $number, $this->shop->openCart());
        $answer = redirect()->route('cart');

        return $missed ? $answer->withErrors(__('These products cannot be bought now: :names', ['names' => implode(', ', $missed)])) : $answer;
    }

    protected function checkPassword(Request $request): void
    {
        $this->customers->checkPassword($this->shop->customer()->email, $request->string('current_password')->toString(), $this->shop->store())
            ?? throw new ModuleException(__("The password doesn't match this account. Verify the password and try again."));
    }
}
