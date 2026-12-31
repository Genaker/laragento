<?php

namespace Laragento\GraphQl;

use GraphQL\Executor\ReferenceExecutor;
use GraphQL\Type\Definition\LeafType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\ObjectType;

/**
 * Most fields of a big answer are a number or a text that is there already: twenty products with their variants have thousands of them.
 * They are read here at once, without what the library prepares for a resolver. Every other field, and every mistake, goes the usual way.
 */
class QuickExecutor extends ReferenceExecutor
{
    /** @var array<string, LeafType|false> "Type.field" => the type of the value, false when the field is not that simple */
    private array $simple = [];

    protected function resolveField(ObjectType $parentType, $rootValue, \ArrayObject $fieldNodes, string $responseName, array $path, array $unaliasedPath, $contextValue)
    {
        $field = $fieldNodes[0]->name->value;
        if ($type = $this->simple["{$parentType->name}.{$field}"] ??= $this->simpleType($parentType, $field)) {
            try {
                $value = $this->exeContext->fieldResolver->read($rootValue, $field);
                if ($value !== null) {
                    return $type->serialize($value);
                }
            } catch (\Throwable) {
                // the library reads it again and tells where the mistake is
            }
        }

        return parent::resolveField($parentType, $rootValue, $fieldNodes, $responseName, $path, $unaliasedPath, $contextValue);
    }

    private function simpleType(ObjectType $parent, string $field): LeafType|false
    {
        $reader = $this->exeContext->fieldResolver;
        $definition = $parent->findField($field);
        if (! $reader instanceof FieldReader || ! $definition || ! $definition->isVisible() || $definition->resolveFn || $parent->resolveFieldFn || $reader->hasResolver($parent->name, $field)) {
            return false;
        }
        $type = $definition->getType();
        $type = $type instanceof NonNull ? $type->getWrappedType() : $type;

        return $type instanceof LeafType ? $type : false;
    }
}
