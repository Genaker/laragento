<?php

namespace Laragento\Modules;

/**
 * Stores > Terms and Conditions: what a customer agrees to before an order. They are on with Stores > Configuration > Sales > Checkout >
 * "Enable Terms and Conditions". As in Magento, Checkout::make()->place() does not ask for them: check() goes before it.
 */
class Agreements extends Module
{
    private const BY_HAND = 1;

    /** @return array of ['id', 'name', 'label' for the checkbox, 'html', 'is_required'], where the others only have to be shown */
    public function list(int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        if (! Settings::make()->isOn('checkout/options/enable_agreements', $storeId)) {
            return [];
        }

        return $this->table('checkout_agreement as a')->where('a.is_active', 1)
            ->whereExists(fn ($query) => $query->from('checkout_agreement_store as s')->whereColumn('s.agreement_id', 'a.agreement_id')->whereIn('s.store_id', [0, $storeId]))
            ->orderBy('a.agreement_id')->get()->map(fn ($row) => [
                'id' => (int) $row->agreement_id, 'name' => (string) $row->name, 'label' => (string) ($row->checkbox_text ?: $row->name),
                'html' => $row->is_html ? (string) $row->content : nl2br(htmlspecialchars((string) $row->content)),
                'is_required' => (int) $row->mode === self::BY_HAND,
            ])->all();
    }

    /** @param array $agreed IDs of the ones that the customer has agreed to */
    public function check(array $agreed, int|string|null $store = null): void
    {
        $agreed = array_map('intval', array_filter($agreed, 'is_scalar'));
        foreach ($this->list($store) as $one) {
            if ($one['is_required'] && ! in_array($one['id'], $agreed, true)) {
                throw new ModuleException('Agree to the terms and conditions before you place the order');
            }
        }
    }
}
