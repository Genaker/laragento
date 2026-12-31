<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Attributes;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Products;

class CustomAttributeMetadataV2 implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        if (empty($args['attributes'])) {
            throw new GraphQlException('Required parameters "attribute_code" and "entity_type" of type String.');
        }
        $items = $errors = [];
        foreach ($args['attributes'] as $input) {
            foreach (['attribute_code', 'entity_type'] as $field) {
                isset($input[$field]) || throw new GraphQlException("The {$field} is required to retrieve the metadata");
            }
            $entity = strtolower($input['entity_type']);
            $attributes = in_array($entity, self::ENTITIES, true) ? Attributes::make()->all($entity) : null;
            if ($attributes === null) {
                $errors[] = ['type' => 'ENTITY_NOT_FOUND', 'message' => "Entity \"{$input['entity_type']}\" could not be found."];
            } elseif (! isset($attributes[$input['attribute_code']])) {
                $errors[] = ['type' => 'ATTRIBUTE_NOT_FOUND', 'message' => "Attribute code \"{$input['attribute_code']}\" could not be found."];
            } else {
                $items[] = $this->one($attributes[$input['attribute_code']], $entity, $context->store());
            }
        }

        return ['items' => $items, 'errors' => $errors];
    }

    private const ENTITIES = ['catalog_product', 'catalog_category', 'customer', 'customer_address'];

    private const FLAGS = [
        'is_comparable', 'is_filterable', 'is_filterable_in_search', 'is_html_allowed_on_front', 'is_searchable', 'is_used_for_price_rules', 'is_used_for_promo_rules',
        'is_visible_in_advanced_search', 'is_visible_on_front', 'is_wysiwyg_enabled', 'used_in_product_listing',
    ];

    private function one(array $attribute, string $entity, int $store): array
    {
        $chosen = explode(',', (string) $attribute['default']);
        $options = Attributes::make()->options($attribute, $store);
        $more = $attribute['more'];

        return [
            '__typename' => str_starts_with($entity, 'catalog') ? 'CatalogAttributeMetadata' : 'AttributeMetadata',
            'code' => $attribute['code'], 'label' => Products::make()->attributeLabels([$attribute['id']], $store)[$attribute['id']] ?? $attribute['label'],
            'default_value' => $attribute['default'], 'entity_type' => strtoupper($entity), 'frontend_class' => $attribute['class'],
            'frontend_input' => strtoupper($attribute['input'] ?: 'undefined'), 'is_required' => $attribute['is_required'], 'is_unique' => $attribute['is_unique'],
            'options' => array_map(fn ($value, $label) => [
                '__typename' => 'AttributeOptionMetadata', 'value' => (string) $value, 'label' => $label, 'is_default' => in_array((string) $value, $chosen, true),
            ], array_keys($options), $options),
            'apply_to' => array_map('strtoupper', array_values($attribute['apply_to'])) ?: null,
            'swatch_input_type' => isset($more['swatch_input_type']) ? strtoupper($more['swatch_input_type']) : null,
            'update_product_preview_image' => isset($more['update_product_preview_image']) ? (bool) $more['update_product_preview_image'] : null,
            'use_product_image_for_swatch' => isset($more['use_product_image_for_swatch']) ? (bool) $more['use_product_image_for_swatch'] : null,
        ] + array_map(fn ($flag) => $flag === 1, array_intersect_key($attribute, array_flip(self::FLAGS)));
    }
}
