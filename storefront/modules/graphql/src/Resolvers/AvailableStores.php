<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Stores;

class AvailableStores implements Resolver
{
    public function __construct(private readonly StoreConfig $config) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $group = ($args['useCurrentGroup'] ?? false) ? $context->view['group'] : null;
        $views = array_filter(Stores::make()->views($context->store()), fn ($view) => $group === null || $view['group'] === $group);

        return array_map(fn ($view) => $this->config->of($view['id']), array_values($views));
    }
}
