<?php

namespace Laragento\ShoppingLists;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;

/** "My Shopping Lists" in the account; every list is looked for among the own ones */
class ShoppingListController
{
    private const NAME = ['name' => 'required|string|max:255'];

    /** What was chosen on the page of a product, while the customer says in which list */
    private const WAITING = 'shopping-list.product';

    public function __construct(protected Shop $shop, protected ShoppingLists $lists) {}

    public function index(): View
    {
        return view('lists.index', ['lists' => $this->lists->ofCustomer($this->customer()), 'shared' => $this->lists->shared($this->customer())]);
    }

    public function create(Request $request): RedirectResponse
    {
        return redirect()->route('lists.show', $this->lists->create($this->customer(), $request->validate(self::NAME)['name']));
    }

    public function show(int $list): View
    {
        return view('lists.show', ['list' => $this->findSeen($list), 'canShare' => $this->lists->canShare(), 'items' => $this->lists->items($list)]);
    }

    /** The name and the quantities */
    public function update(Request $request, int $list): RedirectResponse
    {
        $this->find($list);
        if ($request->has('name')) {
            $this->lists->rename($list, $request->validate(self::NAME)['name']);
            $this->lists->canShare() && $this->lists->share($list, $request->boolean('is_shared'));
        }
        foreach ($request->validate(['items' => 'array', 'items.*' => 'numeric|min:0|max:99999999'])['items'] ?? [] as $item => $qty) {
            $this->lists->setQty($list, (int) $item, (float) $qty);
        }

        return back()->with('message', __('Saved'));
    }

    public function remove(int $list): RedirectResponse
    {
        $this->find($list);
        $this->lists->remove($list);

        return redirect()->route('lists')->with('message', __('Removed'));
    }

    public function toCart(int $list): RedirectResponse
    {
        $this->findSeen($list);
        $missed = $this->lists->toCart($list, $this->shop->openCart());
        $answer = redirect()->route('cart');

        return $missed ? $answer->withErrors(__('These products cannot be bought now: :names', ['names' => implode(', ', $missed)])) : $answer;
    }

    /** The cart becomes a new list */
    public function fromCart(Request $request): RedirectResponse
    {
        $name = $request->validate(self::NAME)['name'];
        $cart = $this->shop->cart();
        if (! $cart?->items_count) {
            throw new ModuleException(__('You have no items in your shopping cart.'));
        }
        // without an empty list when a product of the cart is not sold any more
        $list = DB::transaction(function () use ($name, $cart) {
            $list = $this->lists->create($this->customer(), $name);
            $this->lists->addCart($list, $cart);

            return $list;
        });

        return redirect()->route('lists.show', $list);
    }

    /** From the page of a product, with the fields of its form: at once when there is nothing to choose from */
    public function add(Request $request): RedirectResponse
    {
        $product = $request->validate(['product' => 'required|integer', 'qty' => 'nullable|numeric', 'options' => 'array', 'custom' => 'array']) + ['back' => url()->previous()];
        $lists = $this->lists->ofCustomer($this->customer());
        if (count($lists) > 1) {
            $request->session()->put(self::WAITING, $product);

            return redirect()->route('lists.choose');
        }

        return DB::transaction(fn () => $this->put($lists->first()->id ?? $this->lists->create($this->customer(), __('My list')), $product));
    }

    public function choose(Request $request): View|RedirectResponse
    {
        return $request->session()->has(self::WAITING) ? view('lists.choose', ['lists' => $this->lists->ofCustomer($this->customer())]) : redirect()->route('lists');
    }

    public function chosen(Request $request): RedirectResponse
    {
        $product = $request->session()->get(self::WAITING) ?? abort(404);
        $fields = $request->validate(['list' => 'nullable|integer', 'name' => 'required_without:list|nullable|string|max:255']);
        $request->session()->forget(self::WAITING);

        return DB::transaction(fn () => $this->put(isset($fields['list']) ? $this->find((int) $fields['list'])->id : $this->lists->create($this->customer(), $fields['name']), $product));
    }

    protected function put(int $list, array $product): RedirectResponse
    {
        $this->lists->add($list, (int) $product['product'], (float) ($product['qty'] ?? 1), array_filter($product['options'] ?? []), $product['custom'] ?? []);

        return redirect()->to($product['back'])->with('message', __('The product is in the list ":name".', ['name' => $this->find($list)->name]));
    }

    protected function find(int $list): object
    {
        return $this->lists->find($this->customer(), $list) ?? abort(404);
    }

    protected function findSeen(int $list): object
    {
        return $this->lists->findSeen($this->customer(), $list) ?? abort(404);
    }

    protected function customer(): int
    {
        return (int) $this->shop->customer()->entity_id;
    }
}
