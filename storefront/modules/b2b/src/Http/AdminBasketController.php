<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\Admin\BasketGrid;
use Laragento\B2B\Baskets;

/** Baskets of products and categories */
class AdminBasketController
{
    public function __construct(protected Panel $panel, protected Baskets $baskets) {}

    public function create(Request $request): RedirectResponse
    {
        $this->allow();

        return redirect()->route('admin.show', ['baskets', $this->baskets->create($request->validate(['name' => 'required|string|max:255'])['name'])]);
    }

    public function rename(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $this->baskets->rename($id, $request->validate(['name' => 'required|string|max:255'])['name']);

        return back()->with('message', __('Saved'));
    }

    public function remove(int $id): RedirectResponse
    {
        $this->allow($id);
        $this->baskets->remove($id);

        return redirect()->route('admin.grid', 'baskets')->with('message', __('Removed'));
    }

    /** SKUs in lines, or with commas; or IDs of categories */
    public function add(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $fields = $request->validate(['skus' => 'required_without:categories|nullable|string', 'categories' => 'array', 'categories.*' => 'integer']);
        $this->baskets->addCategories($id, $fields['categories'] ?? []);
        $skus = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $fields['skus'] ?? '')), 'strlen'));
        if ($missing = $this->baskets->add($id, $skus)) {
            throw ValidationException::withMessages(['skus' => __('There is no such product').': '.implode(', ', array_slice($missing, 0, 10))]);
        }

        return back()->with('message', __('Saved'));
    }

    /** @param string $kind "products" or "categories" */
    public function takeOut(int $id, string $kind, int $one): RedirectResponse
    {
        $this->allow($id);
        $kind === 'products' ? $this->baskets->takeOut($id, $one) : $this->baskets->takeOutCategory($id, $one);

        return back()->with('message', __('Removed'));
    }

    protected function allow(?int $basket = null): void
    {
        abort_unless($this->panel->isAllowed(app(BasketGrid::class)->resource()), 403);
        abort_if($basket && ! $this->baskets->find($basket), 404);
    }
}
