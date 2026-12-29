<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;

class NewsletterController
{
    public function __construct(protected Shop $shop, protected Newsletter $newsletter) {}

    /** From the bottom of every page, and from the account, where it can be switched off */
    public function __invoke(Request $request): RedirectResponse
    {
        $customer = $this->shop->customer();
        if ($request->boolean('off')) {
            $customer ? $this->newsletter->unsubscribe($customer, $this->shop->store()) : throw new ModuleException(__('Log in first'));

            return back()->with('message', __('We have removed your newsletter subscription.'));
        }
        $email = $request->string('email')->trim()->toString();
        $this->newsletter->subscribe($customer && ($email === '' || strcasecmp($email, $customer->email) === 0) ? $customer : $email, $this->shop->store());

        return back()->with('message', __('Thank you for your subscription.'));
    }
}
