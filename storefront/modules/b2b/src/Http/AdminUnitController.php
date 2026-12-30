<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\B2B\Admin\UnitGrid;
use Laragento\B2B\Units;

/** Units of one product */
class AdminUnitController
{
    public function __construct(protected Panel $panel, protected Units $units) {}

    public function save(Request $request, int $product): RedirectResponse
    {
        $this->allow($product);
        $fields = $request->validate(['name' => 'required|string|max:100', 'qty' => 'required|numeric|gt:0|max:99999999', 'price' => 'nullable|numeric|min:0|max:999999999999']);
        $this->units->save($product, $fields['name'], (float) $fields['qty'], isset($fields['price']) ? (float) $fields['price'] : null);

        return back()->with('message', __('Saved'));
    }

    public function remove(Request $request, int $product): RedirectResponse
    {
        $this->allow($product);
        $this->units->remove($product, $request->validate(['name' => 'required|string'])['name']);

        return back()->with('message', __('Removed'));
    }

    protected function allow(int $product): void
    {
        abort_unless($this->panel->isAllowed(app(UnitGrid::class)->resource()), 403);
        abort_unless(DB::table('catalog_product_entity')->where('entity_id', $product)->exists(), 404);
    }
}
