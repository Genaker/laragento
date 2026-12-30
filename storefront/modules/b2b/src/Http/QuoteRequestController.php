<?php

namespace Laragento\B2B\Http;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\B2B\Companies;
use Laragento\B2B\QuoteRequests;
use Laragento\Modules\ModuleException;

/** "My Price Requests" in the account; only the own ones */
class QuoteRequestController
{
    public function __construct(protected Shop $shop, protected QuoteRequests $quotes) {}

    public function index(): View
    {
        return view('b2b.quotes', ['quotes' => $this->quotes->ofCustomer($this->customer())]);
    }

    public function show(int $id): View
    {
        $quote = $this->find($id);

        return view('b2b.quote', ['quote' => $quote, 'items' => $this->quotes->items($id), 'isOpen' => $this->quotes->isOpen($quote)]);
    }

    /** For everything that is in the cart */
    public function ask(Request $request): RedirectResponse
    {
        $message = $request->validate(['message' => 'nullable|string|max:5000'])['message'] ?? null;
        $cart = $this->shop->cart() ?? throw new ModuleException(__('You have no items in your shopping cart.'));
        // who cannot order has no use for an offer
        if (app(Companies::class)->ofCustomer($this->customer())?->role->canOrder() === false) {
            throw new ModuleException(__('In your company you can only look at orders, not make them.'));
        }

        return redirect()->route('quotes.show', $this->quotes->ask($this->customer(), $cart, $message))->with('message', __('We have your request and will answer by e-mail.'));
    }

    public function buy(int $id): RedirectResponse
    {
        abort_unless($this->quotes->isOpen($this->find($id)), 404);
        $missed = $this->quotes->toCart($id, $this->shop->openCart());
        $answer = redirect()->route('cart');

        return $missed ? $answer->withErrors(__('These products cannot be bought now: :names', ['names' => implode(', ', $missed)])) : $answer;
    }

    protected function find(int $id): object
    {
        return $this->quotes->find($id, $this->customer()) ?? abort(404);
    }

    protected function customer(): int
    {
        return (int) $this->shop->customer()->entity_id;
    }
}
