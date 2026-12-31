<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;

/**
 * "Customizable Options" of a product: an engraving, a gift wrapping, the date of a ticket. Any simple, virtual or configurable
 * product can have them:
 *
 * Options::make()->of('TICKET');                                             // what to show, with the prices
 * Carts::make()->add($cart, 'TICKET', 1, [], ['Date' => '2027-01-15', 'Seat' => 'A1']);  // by the title or by the ID
 *
 * A file cannot be sent from here: a product where it is required is sold only in Magento.
 */
class Options extends Module
{
    private const LISTS = ['drop_down', 'radio', 'checkbox', 'multiple'];

    private const SEVERAL = ['checkbox', 'multiple'];

    private const DATES = ['date', 'date_time', 'time'];

    /**
     * @return array of ['id', 'title', 'type', 'is_required', 'max' => letters in a text or null, 'price', 'percent', 'sku', 'values'].
     *   The type is field, area, drop_down, radio, checkbox, multiple, date, date_time or time. A list has 'values' (of ['id', 'title',
     *   'price', 'percent', 'sku']), and its own price is null. With 'percent' the price depends on the one of the product, see cost()
     */
    public function of(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = $this->productId($product);

        return $this->many([$id], $store)[$id] ?? [];
    }

    /** @param int[] $ids @return array ID of the product => the same as of(), without the products that have no options */
    public function many(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return array_filter(Cache::make()->each("custom.{$storeId}", $ids, fn ($missing) => $this->read($missing, $storeId)));
    }

    /**
     * What an option adds to the price of the product
     *
     * @param array $one an option or one of its values
     */
    public function cost(array $one, float $price): float
    {
        return $one['percent'] === null ? (float) $one['price'] : $price * $one['percent'] / 100;
    }

    /**
     * Checks what the customer has chosen
     *
     * @param array $input ID or title => a text, a date ("2027-01-15", "2027-01-15 18:30", "18:30"), an ID or a title of a value, or several of them
     * @return array<int, string> ID of the option => value, as Magento keeps it in the cart
     */
    public function check(int $product, array $input, int|string|null $store = null): array
    {
        $chosen = [];
        $wrong = $input;
        foreach ($this->of($product, $store) as $option) {
            $key = array_key_exists($option['id'], $input) ? $option['id'] : $option['title'];
            $value = $input[$key] ?? null;
            unset($wrong[$key]);
            $value = is_array($value) ? array_filter($value, fn ($one) => is_scalar($one) && (string) $one !== '') : trim((string) $value);
            if ($value === '' || $value === []) {
                if ($option['is_required']) {
                    throw new ModuleException($option['type'] === 'file' ? 'This product needs a file, it can be bought only in Magento' : "Choose \"{$option['title']}\"");
                }
                continue;
            }
            if (is_array($value) && ! in_array($option['type'], self::SEVERAL, true)) {
                throw new ModuleException("\"{$option['title']}\" has only one value");
            }
            $chosen[$option['id']] = match (true) {
                in_array($option['type'], self::LISTS, true) => $this->choose($option, $value),
                in_array($option['type'], self::DATES, true) => $this->date($option, $value),
                $option['type'] === 'file' => throw new ModuleException('A file can be sent only in Magento'),
                default => $this->text($option, $value),
            };
        }
        if ($wrong) {
            throw new ModuleException('The product has no option "'.array_key_first($wrong).'"');
        }

        return $chosen;
    }

    /**
     * The price of a product with its options
     *
     * @param array<int, string> $chosen of check()
     */
    public function price(int $product, float $price, array $chosen, int|string|null $store = null): float
    {
        $sum = $price;
        foreach ($this->parts($product, $chosen, $store) as [$option, , $values]) {
            foreach ($values ?: [$option] as $one) {
                $sum += $this->cost($one, $price);
            }
        }

        return max(0, $sum);
    }

    /** What the chosen options add to the SKU: TICKET-VIP */
    public function sku(int $product, string $sku, array $chosen, int|string|null $store = null): string
    {
        foreach ($this->parts($product, $chosen, $store) as [$option, , $values]) {
            $own = $values ? implode('-', array_map(fn ($one) => (string) $one['sku'], $values)) : (string) $option['sku'];
            $sku .= $own === '' ? '' : "-{$own}";
        }

        return $sku;
    }

    /** @return array of ['id', 'type', 'label', 'value' => in words, 'raw' => as it is in the cart] */
    public function words(int $product, array $chosen, int|string|null $store = null): array
    {
        if (! $chosen) {
            return [];
        }
        $locale = (string) Settings::make()->get('general/locale/code', 'en_US', $store);

        return array_map(fn ($part) => [
            'id' => $part[0]['id'], 'type' => $part[0]['type'], 'label' => $part[0]['title'], 'raw' => $part[1],
            'value' => match (true) {
                (bool) $part[2] => implode(', ', array_column($part[2], 'title')),
                in_array($part[0]['type'], self::DATES, true) => $this->dateInWords($part[0]['type'], $part[1], $locale),
                default => $part[1],
            },
        ], $this->parts($product, $chosen, $store));
    }

    /** What Magento keeps as the request of the customer: a date is there in parts */
    public function request(int $product, array $chosen, int|string|null $store = null): array
    {
        $request = [];
        foreach ($this->parts($product, $chosen, $store) as [$option, $value]) {
            if (in_array($option['type'], self::DATES, true)) {
                $time = new \DateTimeImmutable($value);
                $request[$option['id']] = ($option['type'] === 'time' ? [] : ['month' => $time->format('n'), 'day' => $time->format('j'), 'year' => $time->format('Y')])
                    + ($option['type'] === 'date' ? [] : ['hour' => $time->format('g'), 'minute' => $time->format('i'), 'day_part' => $time->format('a')])
                    + ['date_internal' => $value];
            } else {
                $request[$option['id']] = in_array($option['type'], self::SEVERAL, true) ? explode(',', $value) : $value;
            }
        }

        return $request;
    }

    /**
     * What is chosen in the lines of a cart
     *
     * @param int[] $items IDs from quote_item
     * @return array<int, array<int, string>> ID of the line => ID of the option => value
     */
    public function inCart(array $items): array
    {
        return Cache::make()->each('options.cart', array_map('intval', $items), $this->readCart(...), isLive: true);
    }

    protected function readCart(array $items): array
    {
        $rows = $this->table('quote_item_option')->whereIntegerInRaw('item_id', $items)->where('code', 'like', 'option%')->orderBy('option_id')->get(['item_id', 'code', 'value']);
        $result = [];
        foreach ($rows as $row) {
            if (preg_match('/^option_(\d+)$/', $row->code, $found)) {
                $result[(int) $row->item_id][(int) $found[1]] = (string) $row->value;
            }
        }

        return $result;
    }

    // inside

    /** @return array of [option, value, the chosen ones from its list], in the order of the options; what is not in the shop any more is left out */
    protected function parts(int $product, array $chosen, int|string|null $store): array
    {
        $parts = [];
        foreach ($chosen ? $this->of($product, $store) : [] as $option) {
            if (isset($chosen[$option['id']])) {
                $values = array_column($option['values'], null, 'id');
                $ids = $values ? array_filter(explode(',', $chosen[$option['id']]), fn ($id) => isset($values[$id])) : [];
                if ($option['values'] && ! $ids) {
                    continue;
                }
                $parts[] = [$option, $chosen[$option['id']], array_map(fn ($id) => $values[$id], array_values($ids))];
            }
        }

        return $parts;
    }

    protected function choose(array $option, mixed $value): string
    {
        if (! is_array($value)) {
            // "12,13" is how Magento writes several values
            $value = in_array($option['type'], self::SEVERAL, true) && preg_match('/^\d+(,\d+)+$/', $value) ? explode(',', $value) : [$value];
        }
        $ids = [];
        foreach ($value as $one) {
            $found = array_filter($option['values'], fn ($row) => (string) $row['id'] === (string) $one)
                ?: array_filter($option['values'], fn ($row) => mb_strtolower($row['title']) === mb_strtolower((string) $one));
            $ids[] = reset($found)['id'] ?? throw new ModuleException("\"{$option['title']}\" has no value \"{$one}\"");
        }

        return implode(',', array_unique($ids));
    }

    protected function text(array $option, string $value): string
    {
        $value = str_replace(["\r\n", "\n\r", "\r"], "\n", $value);
        if ($option['max'] && mb_strlen($value) > $option['max']) {
            throw new ModuleException("\"{$option['title']}\" has a place for {$option['max']} letters");
        }
        // an order keeps it four times in one text of 64 KB
        if (strlen(json_encode($value)) > 14000) {
            throw new ModuleException("The text in \"{$option['title']}\" is too long");
        }

        return $value;
    }

    protected function date(array $option, string $value): string
    {
        $date = '(\d{4})-(\d{1,2})-(\d{1,2})';
        $time = '(\d{1,2}):(\d{2})(?::\d{2})?';
        $isDate = $option['type'] !== 'time';
        $isTime = $option['type'] !== 'date';
        $pattern = $isDate && $isTime ? "{$date}[ T]{$time}" : ($isDate ? "{$date}(?:[ T]00:00(?::00)?)?" : "(?:{$date}[ T])?{$time}");
        if (! preg_match("/^{$pattern}$/", $value, $found)) {
            throw new ModuleException("\"{$option['title']}\" is ".['date' => 'a date: 2027-01-15', 'date_time' => 'a date with a time: 2027-01-15 18:30', 'time' => 'a time: 18:30'][$option['type']]);
        }
        [$year, $month, $day] = $isDate || $found[1] !== '' ? array_map('intval', array_slice($found, 1, 3)) : array_map('intval', explode('-', gmdate('Y-n-j')));
        [$hour, $minute] = $isTime ? array_map('intval', array_slice($found, 4, 2)) : [0, 0];
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59) {
            throw new ModuleException("\"{$option['title']}\" is not a real date");
        }

        return sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute);
    }

    protected function dateInWords(string $type, string $value, string $locale): string
    {
        $time = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        if (! class_exists(\IntlDateFormatter::class)) {
            return $time->format(['date' => 'Y-m-d', 'date_time' => 'Y-m-d H:i', 'time' => 'H:i'][$type]);
        }
        [$date, $clock] = [
            'date' => [\IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE], 'date_time' => [\IntlDateFormatter::SHORT, \IntlDateFormatter::SHORT],
            'time' => [\IntlDateFormatter::NONE, \IntlDateFormatter::SHORT],
        ][$type];

        return str_replace("\u{202F}", ' ', (string) (new \IntlDateFormatter($locale, $date, $clock, 'UTC'))->format($time));
    }

    protected function read(array $ids, int $storeId): array
    {
        $options = $this->table('catalog_product_option as o')->join('catalog_product_entity as p', 'p.entity_id', '=', 'o.product_id')
            ->whereIntegerInRaw('o.product_id', $ids)->where('p.has_options', 1)->get(['o.*'])->all();
        if (! $options) {
            return [];
        }
        $lists = $this->table('catalog_product_option_type_value')->whereIntegerInRaw('option_id', array_column($options, 'option_id'))->get()->all();
        $own = $this->texts('catalog_product_option', 'option_id', array_column($options, 'option_id'), $storeId);
        $ofValues = $this->texts('catalog_product_option_type', 'option_type_id', array_column($lists, 'option_type_id'), $storeId);
        $price = fn (?array $text) => [
            'price' => ($text['price_type'] ?? null) === 'percent' ? null : (float) ($text['price'] ?? 0),
            'percent' => ($text['price_type'] ?? null) === 'percent' ? (float) $text['price'] : null,
        ];
        $values = [];
        foreach ($this->sorted($lists, 'option_type_id', $ofValues) as $row) {
            $text = $ofValues[$row->option_type_id] ?? [];
            $values[$row->option_id][] = ['id' => (int) $row->option_type_id, 'title' => $text['title'] ?? ''] + $price($text) + ['sku' => $row->sku];
        }
        $result = [];
        foreach ($this->sorted($options, 'option_id', $own) as $row) {
            $isList = in_array($row->type, self::LISTS, true);
            $result[(int) $row->product_id][] = [
                'id' => (int) $row->option_id, 'title' => $own[$row->option_id]['title'] ?? '', 'type' => $row->type, 'is_required' => (bool) $row->is_require,
                'max' => (int) $row->max_characters ?: null,
            ] + ($isList ? ['price' => null, 'percent' => null, 'sku' => null] : $price($own[$row->option_id] ?? null) + ['sku' => $row->sku])
              + ['values' => $isList ? $values[$row->option_id] ?? [] : []];
        }

        return $result;
    }

    /** @return array ID => ['title', 'price', 'price_type'], of this store or the common ones */
    protected function texts(string $table, string $key, array $ids, int $storeId): array
    {
        $result = [];
        foreach (['title' => ['title'], 'price' => ['price', 'price_type']] as $kind => $fields) {
            $rows = $this->table("{$table}_{$kind}")->whereIntegerInRaw($key, $ids)->whereIn('store_id', [0, $storeId])->orderBy('store_id')->get();
            foreach ($rows as $row) {
                foreach ($fields as $field) {
                    $result[$row->$key][$field] = $row->$field;
                }
            }
        }

        return $result;
    }

    protected function sorted(array $rows, string $key, array $texts): array
    {
        usort($rows, fn ($a, $b) => [(int) $a->sort_order, mb_strtolower($texts[$a->$key]['title'] ?? ''), (int) $a->$key]
            <=> [(int) $b->sort_order, mb_strtolower($texts[$b->$key]['title'] ?? ''), (int) $b->$key]);

        return $rows;
    }
}
