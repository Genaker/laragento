<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\Admin\Websites;
use Laragento\B2B\CustomerPrices;

/** Sets what a product costs for one customer or company. The right is the one for products in Magento */
class AdminPriceController
{
    use FindsOwners;

    public function __construct(protected Panel $panel, protected CustomerPrices $prices) {}

    /**
     * Who: the owner with its ID, or "for" with the email or the name of the company. For what: the scope with the ID of the product or
     * the basket as target, or "what" with the SKU or the name of the basket. How much: the value, which is a price or a percent
     */
    public function save(Request $request): RedirectResponse
    {
        $this->allow();
        $fields = $request->validate([
            'owner' => 'required_without:for|in:customer,company', 'owner_id' => 'required_with:owner|integer|max:999999999', 'for' => 'nullable|string',
            'scope' => 'required|in:product,basket,all', 'target' => 'nullable|integer|max:999999999', 'what' => 'nullable|string',
            'qty' => 'nullable|numeric|gt:0|max:99999999', 'kind' => 'required|in:price,percent', 'value' => 'required|numeric|min:0|max:999999999999',
            'from' => 'nullable|date_format:Y-m-d', 'to' => ['nullable', 'date_format:Y-m-d', ...$request->filled('from') ? ['after_or_equal:from'] : []],
        ]);
        $value = (float) $fields['value'];
        $qty = (float) ($fields['qty'] ?? 1);
        [$price, $percent] = $fields['kind'] === 'price' ? [$value, null] : [null, $value];
        if (! $this->prices->isRight($fields['scope'], $qty, $price, $percent)) {
            throw ValidationException::withMessages(['value' => $price === null ? __('A discount is more than 0 and not more than 100') : __('For all products only a discount can be set')]);
        }
        [$owner, $id] = $this->owner($fields);
        $what = isset($fields['target']) ? (int) $fields['target'] : (string) ($fields['what'] ?? '');
        $target = match ($fields['scope']) {
            CustomerPrices::PRODUCT => $this->find('catalog_product_entity', 'entity_id', is_int($what) ? 'entity_id' : 'sku', $what, 'what'),
            CustomerPrices::BASKET => $this->find('laragento_basket', 'id', is_int($what) ? 'id' : 'name', $what, 'what'),
            default => 0,
        };
        $this->prices->save($owner, $id, $fields['scope'], $target, $price, $percent, $qty, $this->panel->admin()->username, app(Websites::class)->chosen($request), $fields['from'] ?? null, $fields['to'] ?? null);

        return back()->with('message', __('Saved'));
    }

    public function remove(int $id): RedirectResponse
    {
        $this->allow();
        $this->prices->remove($id);

        return back()->with('message', __('Removed'));
    }

    protected function allow(): void
    {
        abort_unless($this->panel->isAllowed('Magento_Catalog::products'), 403);
    }
}
