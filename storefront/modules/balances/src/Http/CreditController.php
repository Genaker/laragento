<?php

namespace Laragento\Balances\Http;

use App\Format;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Balances\Balances;
use Laragento\Balances\Credits;
use Laragento\Modules\ModuleException;

/** Gift cards, store credit and points in the checkout and in the account */
class CreditController
{
    public function __construct(protected Shop $shop, protected Balances $balances, protected Credits $credits) {}

    /** code is a gift card, remove is the ID of one in the cart, kind with use=1 or use=0 is the store credit or the points */
    public function change(Request $request): JsonResponse|RedirectResponse
    {
        $cart = $this->shop->cart() ?? throw new ModuleException('You have no items in your shopping cart.');
        match (true) {
            $request->filled('kind') => $this->credits->useOwn($cart, $request->string('kind')->toString(), $request->boolean('use')),
            $request->filled('remove') => $this->credits->remove($cart, $request->integer('remove')),
            default => $this->credits->addCard($cart, $request->string('code')->toString()),
        };

        return $request->expectsJson() ? response()->json(['message' => __('The cart is updated.')]) : back();
    }

    public function show(): View
    {
        $kinds = array_filter([Balances::CREDIT, Balances::POINTS], $this->balances->isOn(...));

        return view('enterprise.account', ['balances' => array_map(function (string $kind) {
            $balance = $this->balances->ofCustomer($kind, (int) $this->shop->customer()->entity_id);

            return ['balance' => $balance, 'worth' => $this->balances->worth($balance), 'changes' => $this->balances->changes((int) $balance->id, 50)];
        }, $kinds)]);
    }

    /** How much is on a gift card */
    public function check(Request $request): RedirectResponse
    {
        $card = $this->balances->isOn(Balances::CARD) ? $this->balances->card($request->string('code')->toString()) : null;

        return back()->with('message', $card ? $this->balances->label($card).': '.app(Format::class)->cents((int) $card->amount) : __('This gift card is wrong, empty or expired'));
    }
}
