<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\Admin\Websites;
use Laragento\B2B\Baskets;
use Laragento\B2B\CustomerCatalog;

/** Hides and shows products and categories. The right is the one for products in Magento */
class AdminCatalogController
{
    use FindsOwners;

    public function __construct(protected Panel $panel, protected CustomerCatalog $catalog) {}

    /** For whom: as in the prices, and nobody is everyone. What: "what" with the SKU, or "categories" with their IDs */
    public function save(Request $request, Baskets $baskets): RedirectResponse
    {
        $this->allow();
        $fields = $request->validate([
            'owner' => 'nullable|in:everyone,customer,company', 'owner_id' => 'required_if:owner,customer,company|integer', 'for' => 'nullable|string',
            'what' => 'required_without:categories|nullable|string', 'categories' => 'array', 'categories.*' => 'integer', 'show' => 'required|boolean',
        ]);
        [$owner, $id] = ($fields['owner'] ?? null) === CustomerCatalog::EVERYONE || (! isset($fields['owner']) && trim((string) ($fields['for'] ?? '')) === '')
            ? [CustomerCatalog::EVERYONE, 0] : $this->owner($fields);
        $categories = $fields['categories'] ?? [];
        if (array_diff_key(array_flip($categories), $categories ? $baskets->allCategories() : [])) {
            throw ValidationException::withMessages(['categories' => __('There is no such category')]);
        }
        $rows = array_map(fn ($category) => [CustomerCatalog::CATEGORY, (int) $category], $categories);
        if (($fields['what'] ?? '') !== '') {
            $rows[] = [CustomerCatalog::PRODUCT, $this->find('catalog_product_entity', 'entity_id', 'sku', $fields['what'], 'what')];
        }
        foreach ($rows as [$scope, $target]) {
            $this->catalog->save($owner, $id, $scope, $target, (bool) $fields['show'], $this->panel->admin()->username, app(Websites::class)->chosen($request));
        }

        return back()->with('message', __('Saved'));
    }

    public function remove(int $id): RedirectResponse
    {
        $this->allow();
        $this->catalog->remove($id);

        return back()->with('message', __('Removed'));
    }

    protected function allow(): void
    {
        abort_unless($this->panel->isAllowed('Magento_Catalog::products'), 403);
    }
}
