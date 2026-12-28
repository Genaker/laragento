<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Addresses;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;

class AccountController
{
    public function __construct(private Shop $shop) {}

    public function loginForm(Request $request)
    {
        if ($request->boolean('checkout')) {
            $request->session()->put('url.intended', route('checkout'));
        }

        return $this->shop->customer() ? redirect()->route('account') : view('account.login');
    }

    public function login(Request $request)
    {
        $customer = Customers::login($request->string('email')->trim()->toString(), $request->string('password')->toString(), $this->shop->store())
            ?? throw new ModuleException(__('The account sign-in was incorrect or your account is disabled temporarily. Please wait and try again later.'));
        $this->shop->login($customer);

        return redirect()->intended(route('account'));
    }

    public function createForm()
    {
        return $this->shop->customer() ? redirect()->route('account') : view('account.create');
    }

    public function create(Request $request)
    {
        if ($request->string('password')->toString() !== $request->string('password_again')->toString()) {
            throw new ModuleException(__('Please enter the same value again.'));
        }
        $this->shop->login(Customers::register(
            $request->string('email')->trim()->toString(), $request->string('password')->toString(),
            $request->string('firstname')->trim()->toString(), $request->string('lastname')->trim()->toString(), $this->shop->store()
        ));

        return redirect()->intended(route('account'))->with('message', __('Thank you for registering.'));
    }

    public function logout()
    {
        $this->shop->logout();

        return redirect()->route('home');
    }

    public function account()
    {
        $customer = $this->customer();

        return view('account.index', ['customer' => $customer, 'orders' => Orders::ofCustomer($customer, 1, 5), 'addresses' => Addresses::list($customer)]);
    }

    public function password(Request $request)
    {
        $customer = $this->customer();
        if (! Customers::login($customer->email, $request->string('current_password')->toString(), $this->shop->store())) {
            throw new ModuleException(__("The password doesn't match this account. Verify the password and try again."));
        }
        if ($request->string('password')->toString() !== $request->string('password_again')->toString()) {
            throw new ModuleException(__('Please enter the same value again.'));
        }
        Customers::setPassword($customer, $request->string('password')->toString());
        $this->shop->remember($customer->refresh());

        return back()->with('message', __('You saved the account information.'));
    }

    public function orders(Request $request)
    {
        return view('account.orders', ['orders' => Orders::ofCustomer($this->customer(), max(1, $request->integer('p', 1)))]);
    }

    public function order(string $number)
    {
        return view('account.order', ['order' => Orders::get($this->customer(), $number) ?? abort(404)]);
    }

    public function addresses(?int $id = null)
    {
        $addresses = Addresses::list($this->customer());

        return view('account.addresses', [
            'addresses' => $addresses, 'countries' => Addresses::countries($this->shop->store()),
            'address' => $id === null ? null : (collect($addresses)->firstWhere('id', $id) ?? abort(404)),
        ]);
    }

    public function saveAddress(Request $request, ?int $id = null)
    {
        Addresses::save($this->customer(), (array) $request->input('address'), $id, $request->boolean('is_default'));

        return redirect()->route('addresses')->with('message', __('You saved the address.'));
    }

    public function deleteAddress(int $id)
    {
        Addresses::delete($this->customer(), $id);

        return redirect()->route('addresses')->with('message', __('You deleted the address.'));
    }

    private function customer(): CustomerEntity
    {
        return $this->shop->customer() ?? throw new HttpResponseException(redirect()->guest(route('login')));
    }
}
