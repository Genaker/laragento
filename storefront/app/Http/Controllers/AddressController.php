<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Addresses;

/** The address book, see App\Http\Middleware\SignedIn */
class AddressController
{
    public function __construct(private Shop $shop) {}

    public function show(?int $id = null): View
    {
        $addresses = Addresses::list($this->shop->customer());

        return view('account.addresses', [
            'addresses' => $addresses, 'countries' => Addresses::countries($this->shop->store()),
            'address' => $id === null ? null : (collect($addresses)->firstWhere('id', $id) ?? abort(404)),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        Addresses::save($this->shop->customer(), (array) $request->input('address'), $id, $request->boolean('is_default'));

        return redirect()->route('addresses')->with('message', __('You saved the address.'));
    }

    public function delete(int $id): RedirectResponse
    {
        Addresses::delete($this->shop->customer(), $id);

        return redirect()->route('addresses')->with('message', __('You deleted the address.'));
    }
}
