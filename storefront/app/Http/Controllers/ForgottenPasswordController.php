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
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Customers;

/** A letter with a link, and a new password at that link */
class ForgottenPasswordController
{
    public function __construct(protected Shop $shop, protected Customers $customers) {}

    public function show(): View
    {
        return view('account.forgot');
    }

    /** The answer is the same when there is no such account */
    public function send(Request $request): RedirectResponse
    {
        $email = $request->string('email')->trim()->toString();
        $customer = $this->customers->find($email, $this->shop->store());
        if ($customer && $customer->is_active) {
            app(Letters::class)->send(new SendLetter($customer->email, __('Set a New Password'),
                __('To set a new password, open this link: :link', ['link' => $this->link($customer)])."\n\n".__('It works for two hours and only once. If it was not you, do nothing.')));
        }

        return redirect()->route('login')->with('message', __('If there is an account associated with :email you will receive an email with a link to reset your password.', ['email' => $email]));
    }

    public function edit(int $id, string $mark): View
    {
        $this->owner($id, $mark);

        return view('account.reset');
    }

    public function update(NewPasswordRequest $request, int $id, string $mark): RedirectResponse
    {
        $this->customers->setPassword($this->owner($id, $mark), $request->password());

        return redirect()->route('login')->with('message', __('You updated your password.'));
    }

    /** The address of the store is from the settings: the one of the request can be made up by somebody else */
    protected function link(CustomerEntity $customer): string
    {
        return rtrim(config('app.url'), '/').URL::temporarySignedRoute('reset', now()->addHours(2),
            ['id' => $customer->entity_id, 'mark' => $this->shop->mark($customer)], absolute: false);
    }

    /** The link of a customer; after a change of the password it is not good any more */
    protected function owner(int $id, string $mark): CustomerEntity
    {
        $customer = CustomerEntity::find($id);

        return $customer && $customer->is_active && hash_equals($this->shop->mark($customer), $mark) ? $customer : abort(403);
    }
}
