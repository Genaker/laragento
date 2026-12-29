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
    public function __construct(protected Shop $shop, protected Addresses $addresses) {}

    public function show(?int $id = null): View
    {
        $addresses = $this->addresses->list($this->shop->customer());

        return view('account.addresses', [
            'addresses' => $addresses, 'countries' => $this->addresses->countries($this->shop->store()),
            'address' => $id === null ? null : (collect($addresses)->firstWhere('id', $id) ?? abort(404)),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $this->addresses->save($this->shop->customer(), (array) $request->input('address'), $id, $request->boolean('is_default'));

        return redirect()->route('addresses')->with('message', __('You saved the address.'));
    }

    public function delete(int $id): RedirectResponse
    {
        $this->addresses->delete($this->shop->customer(), $id);

        return redirect()->route('addresses')->with('message', __('You deleted the address.'));
    }
}
