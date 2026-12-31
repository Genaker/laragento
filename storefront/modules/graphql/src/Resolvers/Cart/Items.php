<?php

namespace Laragento\GraphQl\Resolvers\Cart;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\CartRows;
use Laragento\GraphQl\Data\ProductParts;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Resolvers\Product\Discount;
use Laragento\GraphQl\Uid;
use Laragento\Models\Quote;
use Laragento\Modules\Options;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;

class Items implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return $this->of(CartRows::make()->cartLines((int) $value['quote']->entity_id), $value['quote'], $context, $info->path, $info->getFieldSelection(1));
    }

    private const TYPES = ['configurable' => 'Configurable', 'virtual' => 'Virtual', 'downloadable' => 'Downloadable', 'bundle' => 'Bundle'];

    /** @param object[] $lines from Finder @param array $asked field => what is asked inside it */
    public function of(array $lines, Quote $cart, Context $context, array $path, array $asked): array
    {
        $fields = fn (string $name) => is_array($asked[$name] ?? null) ? array_keys($asked[$name]) : [];
        $products = $context->products([...$path, 'product'], $fields('product'));
        $products->add(array_map(fn ($line) => (int) $line->product_id, $lines));
        $variants = $context->products([...$path, 'configured_variant'], $fields('configured_variant'));
        $variants->add(array_filter(array_map(fn ($line) => $line->variant, $lines)));
        $stock = Stock::make()->many(array_map(fn ($line) => $line->variant ?? (int) $line->product_id, $lines), $context->store());
        $options = $this->customOptions($lines, $context->store());
        // the names of all lines at once, choice() asks for the ones of a line
        $choices = array_map(fn ($line) => $line->choice, $lines);
        Products::make()->attributeLabels(array_merge([], ...array_map('array_keys', $choices)), $context->store());
        Products::make()->optionLabels(array_map('intval', array_merge([], ...array_map('array_values', $choices))), $context->store());
        $bundles = array_column(array_filter($lines, fn ($line) => $line->parts), 'product_id');
        $bundled = $bundles ? ProductParts::make()->bundled(array_map('intval', $bundles), $context->store()) : [];

        return array_map(function ($line) use ($cart, $products, $variants, $stock, $options, $bundled, $context) {
            $of = $stock[$line->variant ?? (int) $line->product_id];
            $isEnough = $of['in_stock'] && ($of['qty'] === null || $of['qty'] >= $line->qty);

            return [
                '__typename' => (self::TYPES[$line->product_type] ?? 'Simple').'CartItem', 'id' => (string) $line->item_id, 'uid' => Uid::of((int) $line->item_id),
                'quantity' => (float) $line->qty, 'product' => $products->one((int) $line->product_id), 'prices' => $this->prices($line, $cart->quote_currency_code),
                'is_available' => $isEnough, 'not_available_message' => $isEnough ? null : 'Not enough items for sale',
                'errors' => $isEnough ? null : [['code' => 'ITEM_QTY', 'message' => $of['in_stock'] ? 'Not enough items for sale' : 'There are no source items with the in stock status']],
                'configurable_options' => $this->choice($line, $context->store()), 'configured_variant' => $line->variant ? $variants->one($line->variant) : null,
                'customizable_options' => $options[$line->item_id] ?? [],
                'bundle_options' => $line->parts ? $this->parts($line->parts, $bundled[(int) $line->product_id] ?? [], $cart->quote_currency_code) : [],
                'links' => $line->links ? array_values(array_filter($products->one((int) $line->product_id)->field('downloadable_product_links'), fn ($one) => in_array($one['id'], $line->links, true))) : [],
            ];
        }, $lines);
    }

    private function prices(object $line, string $currency): array
    {
        $money = fn (float $sum) => ['value' => round($sum, 2), 'currency' => $currency];
        $price = (float) $line->qty > 0 ? (float) $line->row_total / (float) $line->qty : 0.0;
        $rowWithTax = (float) ($line->row_total_incl_tax ?: $line->row_total);
        $none = Discount::between(0, 0);

        return [
            'price' => $money($price), 'price_including_tax' => $money((float) ($line->price_incl_tax ?: $price)), 'row_total' => $money((float) $line->row_total),
            'row_total_including_tax' => $money($rowWithTax), 'total_item_discount' => $money((float) $line->discount_amount), 'original_item_price' => $money($price),
            'original_row_total' => $money((float) $line->row_total), 'catalog_discount' => $none, 'row_catalog_discount' => $none,
            'discounts' => $line->discount_amount > 0 ? [['label' => 'Discount', 'amount' => $money((float) $line->discount_amount)]] : null,
        ];
    }

    /** @param array $parts what is chosen @param array $options what can be chosen, from Finder */
    private function parts(array $parts, array $options, string $currency): array
    {
        $found = [];
        foreach ($options as $option) {
            $of = array_filter($parts, fn ($part) => (int) ($part['option_id'] ?? 0) === $option['option_id']);
            $quantities = array_column($option['options'], 'quantity', 'id');
            $values = array_map(fn ($part) => [
                'id' => $part['selection'], 'uid' => Uid::of('bundle', $option['option_id'], $part['selection'], (int) ($quantities[$part['selection']] ?? $part['qty'])),
                'label' => $part['name'], 'quantity' => (float) $part['qty'], 'price' => (float) $part['price'],
                'priceV2' => $money = ['value' => (float) $part['price'], 'currency' => $currency], 'original_price' => $money,
            ], array_values($of));
            if ($values) {
                $found[] = ['id' => $option['option_id'], 'uid' => Uid::of('bundle', $option['option_id']), 'label' => $option['title'], 'type' => $option['type'], 'values' => $values];
            }
        }

        return $found;
    }

    private function choice(object $line, int $store): array
    {
        $attributes = Products::make()->attributeLabels(array_keys($line->choice), $store);
        $options = Products::make()->optionLabels(array_map('intval', array_values($line->choice)), $store);

        return array_map(fn ($attribute, $option) => [
            'id' => $attribute, 'option_label' => $attributes[$attribute] ?? (string) $attribute, 'value_id' => (int) $option, 'value_label' => $options[$option] ?? (string) $option,
            'configurable_product_option_uid' => Uid::of('configurable', (int) $line->product_id, $attribute),
            'configurable_product_option_value_uid' => Uid::of('configurable', $attribute, (int) $option),
        ], array_keys($line->choice), $line->choice);
    }

    /** @return array<int, array> line => what is written or chosen in the options of its product */
    private function customOptions(array $lines, int $store): array
    {
        $products = array_column($lines, 'product_id', 'item_id');
        $chosen = Options::make()->inCart(array_keys($products));
        if (! $chosen) {
            return [];
        }
        $wanted = array_values(array_unique(array_map('intval', array_intersect_key($products, $chosen))));
        $known = Options::make()->many($wanted, $store);
        $order = ProductParts::make()->optionDetails($wanted)['options'];
        $rows = CartRows::make()->cartOptionRows(array_keys($chosen));
        $found = [];
        foreach ($chosen as $line => $values) {
            foreach ($known[$products[$line]] ?? [] as $option) {
                if (isset($values[$option['id']])) {
                    $found[$line][] = [
                        'id' => $option['id'], 'customizable_option_uid' => Uid::of('custom-option', $option['id']), 'label' => $option['title'], 'type' => $option['type'],
                        'is_required' => $option['is_required'], 'sort_order' => (int) $order[$option['id']]->sort_order,
                        'values' => $this->chosen($option, $values[$option['id']], $rows[$line][$option['id']]),
                    ];
                }
            }
        }

        return $found;
    }

    private function chosen(array $option, string $value, int $row): array
    {
        $one = fn (array $of, string $uid, string $label, string $text) => [
            'id' => $row, 'customizable_option_value_uid' => $uid, 'label' => $label, 'value' => $text,
            'price' => ['type' => $of['percent'] === null ? 'FIXED' : 'PERCENT', 'units' => $of['percent'] === null ? '$' : '%', 'value' => $of['percent'] ?? $of['price'] ?? 0.0],
        ];
        if (! $option['values']) {
            return [$one($option, Uid::of('custom-option', $option['id']), '', $value)];
        }
        $ids = explode(',', $value);

        return array_map(fn ($of) => $one($of, Uid::of('custom-option', $option['id'], $of['id']), $of['title'], (string) $of['id']),
            array_values(array_filter($option['values'], fn ($of) => in_array((string) $of['id'], $ids, true))));
    }
}
