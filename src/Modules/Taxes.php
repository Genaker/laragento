<?php

namespace Laragento\Modules;

/**
 * Stores > Taxes, for prices with a tax inside and without it, by the methods "Total" and "Row Total". Checkout uses it.
 * The order of the roundings is the one of Magento, so the last cent is the same too.
 */
class Taxes extends Module
{
    /** Throws when the settings of the shop need another way of counting */
    public function checkSettings(int $storeId): void
    {
        $settings = Settings::make()->many([
            'tax/calculation/algorithm', 'tax/calculation/apply_after_discount', 'tax/calculation/based_on', 'tax/weee/enable',
        ], $storeId);
        if (! in_array($settings['tax/calculation/algorithm'], ['TOTAL_BASE_CALCULATION', 'ROW_BASE_CALCULATION'], true)
            || ! $settings['tax/calculation/apply_after_discount'] || $settings['tax/calculation/based_on'] === 'origin' || $settings['tax/weee/enable']
        ) {
            throw new ModuleException('The taxes of this shop can be counted only by Magento: see Stores > Configuration > Sales > Tax');
        }
    }

    /** Are the prices of the catalog entered with a tax inside? */
    public function isInside(int|string|null $store = null): bool
    {
        return Settings::make()->isOn('tax/calculation/price_includes_tax', $this->storeId($store));
    }

    /**
     * What is needed to count the taxes for one address
     *
     * @param int[] $classes product tax classes
     * @param array $address country_id, region_id, postcode
     * @return array class => ['groups' => see rates(), 'percent' => all of them together, 'inside' => percent that is in the prices of the shop]
     */
    public function forAddress(array $classes, array $address, int $group, int $storeId): array
    {
        $customerClass = (int) $this->table('customer_group')->where('customer_group_id', $group)->value('tax_class_id');
        $settings = Settings::make()->many([
            'tax/calculation/price_includes_tax', 'tax/calculation/shipping_includes_tax', 'tax/calculation/cross_border_trade_enabled',
            'tax/classes/default_customer_tax_class', 'shipping/origin/country_id', 'shipping/origin/region_id', 'shipping/origin/postcode',
        ], $storeId);
        // the price has the tax of the place of the shop, and a customer from another place pays another one
        $isOther = ($settings['tax/calculation/price_includes_tax'] || $settings['tax/calculation/shipping_includes_tax'])
            && ! $settings['tax/calculation/cross_border_trade_enabled'];
        $origin = [
            'country_id' => $settings['shipping/origin/country_id'], 'region_id' => $settings['shipping/origin/region_id'],
            'postcode' => $settings['shipping/origin/postcode'],
        ];
        $result = [];
        foreach (array_unique($classes) as $class) {
            $groups = $class ? $this->rates($customerClass, $class, $address, $storeId) : [];
            $percent = array_sum(array_column($groups, 'percent'));
            $result[$class] = ['groups' => $groups, 'percent' => $percent, 'inside' => $class && $isOther
                ? array_sum(array_column($this->rates((int) $settings['tax/classes/default_customer_tax_class'], $class, $origin, $storeId), 'percent')) : ($isOther ? 0 : $percent)];
        }

        return $result;
    }

    /**
     * @param array $sums key => ['price' => as it is in the shop, 'qty', 'discount', 'class' => product tax class, 'is_inside' => the price has a tax]
     * @param array $rates of forAddress()
     * @return array key => ['tax', 'percent', 'before' => the tax without the discount, 'inside' => a part of the discount that is a tax,
     *   'price' and 'row' without a tax, 'price_with_tax', 'row_with_tax', 'applied' => of ['rates', 'percent', 'amount']]
     */
    public function count(array $sums, array $rates, int $storeId): array
    {
        $isTotal = Settings::make()->get('tax/calculation/algorithm', null, $storeId) !== 'ROW_BASE_CALCULATION';
        $rest = $result = [];
        // Magento begins with a small number, so that a half of a cent always goes up
        $withRest = function (float $amount, string $key) use (&$rest): float {
            if (! $amount) {
                return 0.0;
            }
            $amount += $rest[$key] ?? 0.000001;
            $rounded = $this->cents($amount);
            $rest[$key] = $amount - $rounded;

            return $rounded;
        };
        $round = fn (float $amount, string $key) => $isTotal ? $withRest($amount, $key) : $this->cents($amount);
        foreach ($sums as $key => $sum) {
            $result[$key] = $sum['is_inside'] ? $this->inside($sum, $rates[$sum['class']], $round, $withRest) : $this->outside($sum, $rates[$sum['class']], $round);
        }

        return $result;
    }

    protected function outside(array $sum, array $rates, \Closure $round): array
    {
        $row = $this->cents($sum['price'] * $sum['qty']);
        $line = ['tax' => 0.0, 'percent' => 0.0, 'before' => 0.0, 'inside' => 0.0, 'price' => $sum['price'], 'row' => $row, 'applied' => []];
        foreach ($rates['groups'] as $id => $group) {
            $before = $round($row * $group['percent'] / 100, "before {$id}");
            $amount = $round(max($row - $sum['discount'], 0) * $group['percent'] / 100, "after {$id}");
            $line['applied'][$id] = $group + ['amount' => $amount];
            $line['tax'] = $this->cents($line['tax'] + $amount);
            $line['before'] = $this->cents($line['before'] + $before);
            $line['percent'] += $group['percent'];
        }
        $line['row_with_tax'] = $this->cents($row + $line['before']);
        $line['price_with_tax'] = $this->cents($line['row_with_tax'] / $sum['qty']);

        return $line;
    }

    protected function inside(array $sum, array $rates, \Closure $round, \Closure $withRest): array
    {
        $percent = $rates['percent'];
        $price = $this->cents($sum['price']);
        if (abs($percent - $rates['inside']) >= 0.00001) {
            $price = $this->cents($price / (1 + $rates['inside'] / 100) * (1 + $percent / 100));
        }
        $row = $this->cents($price * $sum['qty']);
        $part = 1 - 1 / (1 + $percent / 100);
        $before = $round($row * $part, "before {$percent} inside");
        $tax = $round(max($row - $sum['discount'], 0) * $part, "after {$percent} inside");
        $line = [
            'tax' => $tax, 'percent' => $percent, 'before' => $before, 'inside' => $this->cents($before - $tax),
            'price' => $this->cents(($row - $before) / $sum['qty']), 'row' => $this->cents($row - $before), 'price_with_tax' => $price, 'row_with_tax' => $row,
            'applied' => [],
        ];
        $applied = 0.0;
        foreach ($rates['groups'] as $id => $group) {
            if ($group['percent']) {
                $amount = min($withRest($tax / $percent * $group['percent'], "applied {$id}"), $this->cents($tax - $applied));
                $applied += $amount;
                $line['applied'][$id] = $group + ['amount' => $amount];
            }
        }

        return $line;
    }

    /**
     * Rates of one priority are added up, the ones of the next priority are taken from the sum with the tax
     *
     * @return array codes => ['percent', 'rates' => of ['code', 'title', 'percent']]
     */
    protected function rates(int $customerClass, int $productClass, array $address, int $storeId): array
    {
        $postcode = (string) ($address['postcode'] ?? '');
        // 90001-1234 is in the range of 90001
        $short = ($address['country_id'] ?? '') === 'US' && preg_match('/^(\d+)-\d{4}$/', $postcode, $parts) ? $parts[1] : $postcode;
        $templates = ['*', '', $short, $postcode, $short.'*'];
        for ($length = strlen($short) - 1; $length > 0; $length--) {
            $templates[] = substr($short, 0, $length).'*';
        }
        $rows = $this->table('tax_calculation as c')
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
            ->orderByDesc('r.tax_region_id')
            // a rate for a postcode before one for all of them: without this line PostgreSQL would have "nothing" first and MySQL last
            ->orderByRaw('case when r.tax_postcode is null then 1 else 0 end')->orderByDesc('r.tax_postcode')->orderByDesc('r.rate')
            ->get(['l.tax_calculation_rule_id as rule', 'l.priority', 'l.calculate_subtotal', 'r.code', 'r.rate', 't.value as title']);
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
            ])->values()->all()];
        }

        return $groups;
    }
}
