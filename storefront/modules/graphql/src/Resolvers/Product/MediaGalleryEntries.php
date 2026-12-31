<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;

class MediaGalleryEntries implements Resolver
{
    public function __construct(private readonly MediaGallery $gallery) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return array_map(fn ($one) => [
            'id' => $one['id'], 'uid' => Uid::of($one['id']), 'file' => $one['file'], 'media_type' => $one['media_type'],
        ] + $this->gallery->one($one, $value, null), $value->media());
    }
}
