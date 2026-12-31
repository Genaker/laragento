<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Attributes;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;

class CustomAttributeMetadata implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $items = [];
        foreach ($args['attributes'] as $input) {
            $code = $input['attribute_code'] ?? null;
            $entity = $input['entity_type'] ?? null;
            if ($code === null || $entity === null) {
                $items[] = new GraphQlException('Missing '.($code === null ? 'attribute_code' : 'entity_type').' for the input.');

                continue;
            }
            $attribute = Attributes::make()->all(is_numeric($entity) ? Attributes::make()->entity((int) $entity) : $entity)[$code] ?? null;
            $items[] = ['attribute_code' => $code, 'entity_type' => $entity] + ($attribute === null ? ['attribute_type' => 'AnyType'] : [
                'attribute_type' => ['int' => 'Int', 'decimal' => 'Float'][$attribute['backend']] ?? 'String', 'input_type' => $attribute['input'],
                'attribute_options' => $this->options($attribute, $context->store()),
                'storefront_properties' => [
                    'position' => $attribute['position'], 'visible_on_catalog_pages' => $attribute['is_visible_on_front'],
                    'use_in_search_results_layered_navigation' => $attribute['is_filterable_in_search'], 'use_in_product_listing' => $attribute['used_in_product_listing'],
                    'use_in_layered_navigation' => ['NO', 'FILTERABLE_WITH_RESULTS', 'FILTERABLE_NO_RESULT'][$attribute['is_filterable']],
                ],
            ]);
        }

        return ['items' => $items];
    }

    private function options(array $attribute, int $store): array
    {
        $options = Attributes::make()->options($attribute, $store);

        return array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($options), $options);
    }
}
