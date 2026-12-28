<?php

namespace Laragento\Modules;

/** Stores > Taxes, for prices without a tax and the method "Total", as it is after an installation. Checkout uses it. */
class Taxes extends Module
{
    /** Throws when the settings of the shop need another way of counting */
    public static function checkSettings(int $storeId): void
    {
        $settings = Settings::many([
            'tax/calculation/price_includes_tax', 'tax/calculation/shipping_includes_tax', 'tax/calculation/algorithm',
            'tax/calculation/apply_after_discount', 'tax/calculation/based_on', 'tax/weee/enable',
        ], $storeId);
        if ($settings['tax/calculation/price_includes_tax'] || $settings['tax/calculation/shipping_includes_tax']
            || $settings['tax/calculation/algorithm'] !== 'TOTAL_BASE_CALCULATION' || ! $settings['tax/calculation/apply_after_discount']
            || $settings['tax/calculation/based_on'] === 'origin' || $settings['tax/weee/enable']
        ) {
            throw new ModuleException('The taxes of this shop can be counted only by Magento: see Stores > Configuration > Sales > Tax');
        }
    }

    /**
     * @param array $sums key => ['row' => sum without a discount, 'qty', 'discount', 'class' => product tax class]
     * @param array $address country_id, region_id, postcode
     * @return array key => ['tax', 'percent', 'before' => the tax without the discount, 'applied' => of ['rates', 'percent', 'amount']]
     */
    public static function count(array $sums, array $address, int $group, int $storeId): array
    {
        $customerClass = (int) static::table('customer_group')->where('customer_group_id', $group)->value('tax_class_id');
        $groups = $rest = $result = [];
        $round = function (float $amount, string $key) use (&$rest): float {
            if (! $amount) {
                return 0.0;
            }
            // Magento begins with a small number, so that a half of a cent always goes up
            $amount += $rest[$key] ?? 0.000001;
            $rounded = round($amount, 2);
            $rest[$key] = $amount - $rounded;

            return $rounded;
        };
        foreach ($sums as $key => $sum) {
            $groups[$sum['class']] ??= $sum['class'] ? static::rates($customerClass, $sum['class'], $address, $storeId) : [];
            $result[$key] = ['tax' => 0.0, 'percent' => 0.0, 'before' => 0.0, 'applied' => []];
            foreach ($groups[$sum['class']] as $id => $group) {
                $before = $round($sum['row'] * $group['percent'] / 100, "before {$id}");
                $amount = $round(max($sum['row'] - $sum['discount'], 0) * $group['percent'] / 100, "after {$id}");
                $result[$key]['applied'][$id] = $group + ['amount' => $amount];
                $result[$key]['tax'] = round($result[$key]['tax'] + $amount, 2);
                $result[$key]['before'] = round($result[$key]['before'] + $before, 2);
                $result[$key]['percent'] += $group['percent'];
            }
        }

        return $result;
    }

    /**
     * Rates of one priority are added up, the ones of the next priority are taken from the sum with the tax
     *
     * @return array codes => ['percent', 'rates' => of ['code', 'title', 'percent', 'priority', 'position']]
     */
    private static function rates(int $customerClass, int $productClass, array $address, int $storeId): array
    {
        $postcode = (string) ($address['postcode'] ?? '');
        // 90001-1234 is in the range of 90001
        $short = ($address['country_id'] ?? '') === 'US' && preg_match('/^(\d+)-\d{4}$/', $postcode, $parts) ? $parts[1] : $postcode;
        $templates = ['*', '', $short, $postcode, $short.'*'];
        for ($length = strlen($short) - 1; $length > 0; $length--) {
            $templates[] = substr($short, 0, $length).'*';
        }
        $rows = static::table('tax_calculation as c')
            ->join('tax_calculation_rule as l', 'l.tax_calculation_rule_id', '=', 'c.tax_calculation_rule_id')
            ->join('tax_calculation_rate as r', 'r.tax_calculation_rate_id', '=', 'c.tax_calculation_rate_id')
            ->leftJoin('tax_calculation_rate_title as t', fn ($join) => $join
                ->on('t.tax_calculation_rate_id', '=', 'r.tax_calculation_rate_id')->where('t.store_id', $storeId))
            ->where('c.customer_tax_class_id', $customerClass)->where('c.product_tax_class_id', $productClass)
            ->where('r.tax_country_id', $address['country_id'] ?? '')->whereIn('r.tax_region_id', [0, (int) ($address['region_id'] ?? 0)])
            ->where(fn ($zip) => $zip
                ->where(fn ($one) => $one->whereNull('r.zip_is_range')
                    ->where(fn ($code) => $code->whereNull('r.tax_postcode')->orWhereIn('r.tax_postcode', $templates)))
                ->when(is_numeric($short) && strlen($short) < 10, fn ($all) => $all->orWhere(fn ($range) => $range->whereNotNull('r.zip_is_range')
                    ->where('r.zip_from', '<=', (int) $short)->where('r.zip_to', '>=', (int) $short))))
            ->orderBy('l.priority')->orderBy('l.tax_calculation_rule_id')
            ->orderByDesc('r.tax_region_id')->orderByDesc('r.tax_postcode')->orderByDesc('r.rate')
            ->get(['l.tax_calculation_rule_id as rule', 'l.priority', 'l.position', 'l.calculate_subtotal', 'r.code', 'r.rate', 't.value as title']);
        $groups = [];
        $total = 0;
        // one rate of a rule, the most exact one
        foreach ($rows->unique('rule')->groupBy('priority') as $rates) {
            $percent = $rates->sum(fn ($rate) => (float) $rate->rate);
            if (! $rates->last()->calculate_subtotal) {
                $percent = (100 + $total) * $percent / 100;
            }
            $total += $percent;
            $groups[$rates->pluck('code')->implode('')] = ['percent' => $percent, 'rates' => $rates->map(fn ($rate) => [
                'code' => $rate->code, 'title' => $rate->title ?? $rate->code, 'percent' => (float) $rate->rate,
                'priority' => (int) $rate->priority, 'position' => (int) $rate->position,
            ])->values()->all()];
        }

        return $groups;
    }
}
