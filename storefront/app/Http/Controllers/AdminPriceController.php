<?php

namespace App\Http\Controllers;

use App\Admin\Panel;
use App\Enterprise\CustomerPrices;
use App\Enterprise\PriceFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laragento\Modules\ModuleException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sets what a product costs for one customer or company. The right is the one for products in Magento */
class AdminPriceController
{
    public function __construct(protected Panel $panel, protected CustomerPrices $prices) {}

    /** From the page of a customer or a company comes the SKU; from the page of a product the email or the name of the company */
    public function save(Request $request): RedirectResponse
    {
        $this->allow();
        $fields = $request->validate([
            'owner' => 'required_without:for|in:customer,company', 'owner_id' => 'required_with:owner|integer', 'for' => 'nullable|string',
            'product' => 'required_without:sku|integer', 'sku' => 'nullable|string',
            'qty' => 'nullable|numeric|gt:0|max:99999999', 'price' => 'required|numeric|min:0|max:999999999999',
        ]);
        $owner = $fields['owner'] ?? (str_contains((string) $fields['for'], '@') ? CustomerPrices::CUSTOMER : CustomerPrices::COMPANY);
        $id = match (true) {
            isset($fields['owner']) => $this->ownerId($owner, (int) $fields['owner_id']),
            $owner === CustomerPrices::CUSTOMER => $this->find('customer_entity', 'entity_id', 'email', $fields['for'], 'for'),
            default => $this->find('laragento_company', 'id', 'name', $fields['for'], 'for'),
        };
        $this->prices->save(
            $owner, $id,
            isset($fields['product']) ? $this->find('catalog_product_entity', 'entity_id', 'entity_id', $fields['product'], 'sku') : $this->find('catalog_product_entity', 'entity_id', 'sku', $fields['sku'], 'sku'),
            (float) $fields['price'], (float) ($fields['qty'] ?? 1), $this->panel->admin()->username
        );

        return back()->with('message', __('Saved'));
    }

    /** A CSV file, see PriceFile. On the page of a customer or a company it is only for them */
    public function import(Request $request, PriceFile $file): RedirectResponse
    {
        $this->allow();
        $fields = $request->validate(['file' => 'required|file', 'owner' => 'nullable|in:customer,company', 'owner_id' => 'required_with:owner|integer']);
        $owner = isset($fields['owner']) ? [$fields['owner'], $this->ownerId($fields['owner'], (int) $fields['owner_id'])] : null;
        try {
            $done = $file->import($request->file('file')->getRealPath(), $owner, $this->panel->admin()->username);
        } catch (ModuleException $e) {
            throw ValidationException::withMessages(['file' => explode("\n", $e->getMessage())]);
        }

        return back()->with('message', __('Prices saved: :saved, removed: :removed', $done));
    }

    public function export(PriceFile $file): StreamedResponse
    {
        $this->allow();

        return response()->streamDownload(function () use ($file) {
            $out = fopen('php://output', 'w');
            foreach ($file->export() as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
        }, 'customer-prices.csv', ['Content-Type' => 'text/csv']);
    }

    public function remove(int $id): RedirectResponse
    {
        $this->allow();
        $this->prices->remove($id);

        return back()->with('message', __('Removed'));
    }

    /** The same email can be in two websites; then the price is set on the page of the customer */
    protected function find(string $table, string $key, string $column, mixed $value, string $field): int
    {
        $found = DB::table($table)->where($column, is_string($value) ? trim($value) : $value)->limit(2)->pluck($key);

        return count($found) === 1 ? (int) $found[0] : throw ValidationException::withMessages([$field => $field === 'sku' ? __('There is no such product') : __('There is no such customer or company')]);
    }

    protected function ownerId(string $owner, int $id): int
    {
        return $owner === CustomerPrices::CUSTOMER ? $this->find('customer_entity', 'entity_id', 'entity_id', $id, 'for') : $this->find('laragento_company', 'id', 'id', $id, 'for');
    }

    protected function allow(): void
    {
        abort_unless($this->panel->isAllowed('Magento_Catalog::products'), 403);
    }
}
