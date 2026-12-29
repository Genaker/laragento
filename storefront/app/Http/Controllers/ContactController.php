<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Emails;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Settings;

/** "Contact Us": the message goes to the address in Stores > Configuration > General > Contacts */
class ContactController
{
    public function __construct(protected Shop $shop, protected Emails $emails, protected Settings $settings) {}

    public function show(): View
    {
        abort_unless($this->settings->isOn('contact/contact/enabled', $this->shop->store()), 404);

        return view('contact', ['customer' => $this->shop->customer()]);
    }

    public function send(Request $request): RedirectResponse
    {
        // people do not see this field, robots fill it in
        if ($request->string('hideit')->isEmpty()) {
            try {
                $this->emails->sendContact($request->string('name'), $request->string('email'), $request->string('comment'), $request->string('telephone'), $this->shop->store(), url('/'));
            } catch (ModuleException $e) {
                throw $e;
            } catch (\Throwable $e) {
                report($e);

                throw new ModuleException('An error occurred while processing your form. Please try again later.');
            }
        }

        return redirect()->route('contact')->with('message', __("Thanks for contacting us with your comments and questions. We'll respond to you very soon."));
    }
}
