<?php

namespace Laragento\GraphQl;

use GraphQL\Type\Definition\ResolveInfo;

/** Gives one field of an answer. Its class is named in a file of the schema: @resolver(class: "App\\GraphQl\\Name") */
interface Resolver
{
    /** @param mixed $value the answer of the field above: null, an array, Data\Product or Data\Category */
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed;
}
