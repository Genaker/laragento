<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Product;
use Laragento\GraphQl\Resolver;

class MediaGallery implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return array_map(fn ($one) => $this->one($one, $value, $value->value('name')), $value->media());
    }

    private const TYPES = ['image', 'small_image', 'thumbnail', 'swatch_image'];

    public function one(array $one, Product $product, ?string $name): array
    {
        return [
            '__typename' => $one['video'] ? 'ProductVideo' : 'ProductImage', 'url' => $product->picture($one['file']), 'label' => $one['label'] ?? $name ?? '',
            'position' => $one['position'], 'disabled' => false, 'video_content' => $one['video'],
            'types' => array_values(array_filter(self::TYPES, fn ($type) => $product->value($type) === $one['file'])),
        ];
    }
}
