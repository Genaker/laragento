<?php

namespace Laragento\GraphQl\Schema;

use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\InputObjectTypeDefinitionNode;
use GraphQL\Language\AST\InterfaceTypeDefinitionNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
use GraphQL\Utils\BuildSchema;
use Laragento\GraphQl\Data\Attributes;
use Laragento\GraphQl\Data\Node;

/**
 * Puts the files of the schema together, as Magento does it: a type that is in several files has the fields of all of them, a type has the
 * fields of its interfaces, and the attributes of products are fields too. The result is a PHP file, so OPcache keeps it in the memory.
 */
class SchemaBuilder
{
    private const FORMAT = 1;

    private ?Schema $schema = null;

    private array $resolvers = [];

    private string $version = '';

    public function schema(): Schema
    {
        if (! $this->schema) {
            [$document, $this->resolvers] = $this->compiled();
            $this->schema = BuildSchema::build(AST::fromArray($document), function (array $config, $definition) {
                if ($definition instanceof InterfaceTypeDefinitionNode) {
                    $config['resolveType'] = fn (mixed $value) => $value instanceof Node ? $value->type() : $value['__typename'];
                }

                return $config;
            }, ['assumeValid' => true, 'assumeValidSDL' => true]);
        }

        return $this->schema;
    }

    /** @return array<string, class-string> "ProductInterface.name" and also the same for every type of products */
    public function resolvers(): array
    {
        return $this->resolvers;
    }

    /** Another one when a file or an attribute has changed */
    public function version(): string
    {
        return $this->version;
    }

    /** @return string[] */
    private function files(): array
    {
        return [...glob(__DIR__.'/../../schema/*.graphqls'), ...config('graphql.schemas')];
    }

    private function compiled(): array
    {
        $attributes = Attributes::make()->fields();
        $own = config('graphql.resolvers');
        $this->version = $key = hash('xxh128', serialize([self::FORMAT, $attributes, $own, array_map(fn ($file) => [$file, filemtime($file)], $this->files())]));
        $folder = storage_path('framework/cache/graphql');
        $file = "{$folder}/{$key}.php";
        if (is_file($file)) {
            return require $file;
        }
        $compiled = $this->compile($attributes, $own);
        is_dir($folder) || @mkdir($folder, 0775, true);
        // another request must never see a half of it
        $draft = "{$file}.".bin2hex(random_bytes(6));
        if (@file_put_contents($draft, '<?php return '.var_export($compiled, true).';') !== false) {
            @rename($draft, $file);
            $this->sweep($folder, $file);
        }

        return $compiled;
    }

    /** A schema that nobody has made again for a day is of an old version. Another store of the same folder makes its own again, once */
    private function sweep(string $folder, string $current): void
    {
        foreach (glob("{$folder}/*.php*") ?: [] as $old) {
            $old !== $current && @filemtime($old) < time() - 86400 && @unlink($old);
        }
    }

    private function compile(array $attributes, array $own): array
    {
        $types = [];
        foreach ($this->files() as $file) {
            foreach (Parser::parse(file_get_contents($file), ['noLocation' => true])->definitions as $type) {
                $name = $type->name->value;
                if (isset($types[$name]) && isset($type->fields)) {
                    $this->add($types[$name], $type->fields);
                } else {
                    $types[$name] = $type;
                }
            }
        }
        foreach ($attributes as $name => $fields) {
            $kind = $types[$name] instanceof InputObjectTypeDefinitionNode ? 'input' : 'type';
            $this->add($types[$name], Parser::parse("{$kind} T { {$fields} }", ['noLocation' => true])->definitions[0]->fields);
        }
        foreach ($types as $type) {
            foreach ($type instanceof ObjectTypeDefinitionNode ? $type->interfaces : [] as $interface) {
                $this->add($type, $types[$interface->name->value]->fields, isOver: false);
            }
        }
        $resolvers = [];
        foreach ($types as $name => $type) {
            foreach ($type->fields ?? [] as $field) {
                foreach ($field->directives as $at => $directive) {
                    if ($directive->name->value === 'resolver') {
                        $resolvers["{$name}.{$field->name->value}"] = $directive->arguments[0]->value->value;
                        // clients do not have to know our classes
                        $field->directives = new NodeList([]);
                    }
                }
            }
        }
        foreach ($own as $field => $class) {
            [$name, $field] = explode('.', $field);
            foreach ($types as $type) {
                if ($type->name->value === $name || $type instanceof ObjectTypeDefinitionNode && in_array($name, array_map(fn ($one) => $one->name->value, [...$type->interfaces]), true)) {
                    $resolvers["{$type->name->value}.{$field}"] = $class;
                }
            }
        }

        return [AST::toArray(new DocumentNode(['definitions' => new NodeList(array_values($types))])), $resolvers];
    }

    /** @param bool $isOver a field that is there already is replaced, or stays */
    private function add(object $type, iterable $fields, bool $isOver = true): void
    {
        $all = [];
        foreach ($type->fields as $field) {
            $all[$field->name->value] = $field;
        }
        foreach ($fields as $field) {
            if ($isOver || ! isset($all[$field->name->value])) {
                $all[$field->name->value] = $field->cloneDeep();
            }
        }
        $type->fields = new NodeList(array_values($all));
    }
}
