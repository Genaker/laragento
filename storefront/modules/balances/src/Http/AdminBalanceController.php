<?php

namespace Laragento\Balances\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Balances\Admin\BalanceGrid;
use Laragento\Balances\Admin\GiftCardGrid;
use Laragento\Balances\Balances;
use Laragento\Balances\Credits;

/** Makes gift cards and changes balances. Every change is kept with the name of the admin */
class AdminBalanceController
{
    public function __construct(protected Panel $panel, protected Balances $balances, protected Credits $credits) {}

    public function create(Request $request): RedirectResponse
    {
        $this->allow(Balances::CARD);
        $fields = $request->validate(['amount' => 'required|numeric|min:0.01|max:100000', 'email' => 'nullable|email', 'until' => 'nullable|date_format:Y-m-d|after:today', 'comment' => 'nullable|string|max:255']);
        $id = $this->balances->giftCard((int) round($fields['amount'] * 100), $fields['email'] ?? null, isset($fields['until']) ? "{$fields['until']} 23:59:59" : null, $fields['comment'] ?? null, $this->panel->admin()->username);
        $this->credits->sendCard($id);

        return redirect()->route('admin.show', ['gift-cards', $id]);
    }

    public function change(Request $request, int $id): RedirectResponse
    {
        $balance = $this->balances->find($id) ?? abort(404);
        $this->allow($balance->kind);
        if ($request->has('active')) {
            $this->balances->switch($id, $request->boolean('active'));

            return back();
        }
        $fields = $request->validate(['amount' => 'required|numeric|not_in:0|between:-1000000,1000000', 'comment' => 'required|string|max:255']);
        $amount = (int) round($fields['amount'] * ($balance->kind === Balances::POINTS ? 1 : 100));
        $this->balances->change($id, $amount, 'changed', comment: $fields['comment'], author: $this->panel->admin()->username);

        return back();
    }

    /** From the page of a customer to the store credit or the points, also when there is nothing yet */
    public function customer(int $customer, string $kind): RedirectResponse
    {
        $this->allow($kind);
        abort_unless(DB::table('customer_entity')->where('entity_id', $customer)->exists(), 404);

        return redirect()->route('admin.show', ['balances', $this->balances->ofCustomer($kind, $customer)->id]);
    }

    protected function allow(string $kind): void
    {
        abort_unless($this->balances->isOn($kind), 404);
        abort_unless($this->panel->isAllowed(app($kind === Balances::CARD ? GiftCardGrid::class : BalanceGrid::class)->resource()), 403);
    }
}
