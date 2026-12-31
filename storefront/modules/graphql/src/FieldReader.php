<?php

namespace Laragento\GraphQl;

use GraphQL\Type\Definition\ResolveInfo;

/** Gives the value of a field: from its resolver, or from the product, category or array it is asked of */
class FieldReader
{
    /** @var array<string, Resolver> */
    private array $made = [];

    /** @param array<string, class-string<Resolver>> $resolvers "Type.field" => class */
    public function __construct(private readonly array $resolvers) {}

    public function __invoke(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $class = $this->resolvers["{$info->parentType->name}.{$info->fieldName}"] ?? null;

        return $class ? ($this->made[$class] ??= app($class))->resolve($value, $args, $context, $info) : $this->read($value, $info->fieldName);
    }

    public function hasResolver(string $type, string $field): bool
    {
        return isset($this->resolvers["{$type}.{$field}"]);
    }

    /** A field without a class of its own: a key of the array, or the field of a product or a category */
    public function read(mixed $value, string $field): mixed
    {
        return $value instanceof Data\Node ? $value->field($field) : (is_array($value) ? $value[$field] ?? null : null);
    }
}
