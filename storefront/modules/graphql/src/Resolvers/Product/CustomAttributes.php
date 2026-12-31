<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Attributes;
use Laragento\GraphQl\Resolver;

class CustomAttributes implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $flags = array_filter($args['filters'] ?? [], fn ($flag) => $flag !== null);
        $items = [];
        foreach (Attributes::make()->all('catalog_product') as $code => $one) {
            $isWanted = $one['is_visible'] && $one['backend'] !== 'static' && ! in_array($code, self::HIDDEN, true)
                && ! array_filter($flags, fn ($flag, $name) => (bool) $one[$name] !== $flag, ARRAY_FILTER_USE_BOTH);
            if ($isWanted) {
                $wanted[$code] = $one;
            }
        }
        $value->set->want(array_keys($wanted ?? []));
        foreach ($wanted ?? [] as $code => $one) {
            $text = $value->value($code);
            if ($text !== null) {
                $items[] = $this->one($one, is_float($text) ? number_format($text, 6, '.', '') : (string) $text, $context->store());
            }
        }

        return ['items' => $items, 'errors' => []];
    }

    /** The secrets of the shop, and what has a field of its own */
    private const HIDDEN = ['cost', 'quantity_and_stock_status', 'media_gallery', 'gallery', 'tier_price', 'category_ids'];

    private function one(array $attribute, string $text, int $store): array
    {
        if (! in_array($attribute['input'], ['select', 'multiselect'], true)) {
            return ['__typename' => 'AttributeValue', 'code' => $attribute['code'], 'value' => $text];
        }
        $options = Attributes::make()->options($attribute, $store);
        $chosen = array_filter(explode(',', $text), fn ($id) => isset($options[$id]));

        // a list of a class of Magento: only the value is known here
        return ! $options ? ['__typename' => 'AttributeValue', 'code' => $attribute['code'], 'value' => $text] : [
            '__typename' => 'AttributeSelectedOptions', 'code' => $attribute['code'],
            'selected_options' => array_map(fn ($id) => ['__typename' => 'AttributeSelectedOption', 'value' => (string) $id, 'label' => $options[$id]], array_values($chosen)),
        ];
    }
}
