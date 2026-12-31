<?php

namespace Laragento\GraphQl\Data;

use Illuminate\Database\Eloquent\Model;
use Laragento\Eav\Values;
use Laragento\GraphQl\Context;

/**
 * All products, or all categories, of one place in the question. The first one that needs something brings it for all of them:
 * a list of twenty products has as many queries as one product.
 */
abstract class NodeSet
{
    /** @var array<int, Node> */
    private array $nodes = [];

    /** @var array<string, true> attributes that are asked about */
    private array $codes = [];

    /** @var array<string, array<int, mixed>> code => [ID => value] */
    private array $values = [];

    /** @var array<string, array<int, mixed>> */
    private array $parts = [];

    public function __construct(public readonly Context $context) {}

    abstract protected function model(): Model;

    abstract protected function node(int $id): Node;

    /** @return string[] the attributes that a field of the schema is made of */
    abstract protected function codesOf(string $field): array;

    /** @param string[] $fields */
    public function want(array $fields): void
    {
        foreach ($fields as $field) {
            $this->codes += array_fill_keys($this->codesOf($field), true);
        }
    }

    /** @param int[] $ids @return Node[] in the same order */
    public function add(array $ids): array
    {
        return array_map(fn (int $id) => $this->nodes[$id] ??= $this->node($id), array_values($ids));
    }

    public function one(int $id): Node
    {
        return $this->add([$id])[0];
    }

    public function value(int $id, string $code): mixed
    {
        if (! array_key_exists($id, $this->values[$code] ?? [])) {
            $this->codes[$code] = true;
            $missing = array_keys(array_diff_key($this->nodes, $this->values[$code] ?? []));
            $codes = array_keys(array_filter($this->codes, fn ($wanted, $one) => ! isset($this->values[$one]) || ! array_key_exists($id, $this->values[$one]), ARRAY_FILTER_USE_BOTH));
            foreach (Values::read($this->model(), $missing, array_map('strval', $codes), $this->context->store()) as $of => $row) {
                foreach ($row as $one => $value) {
                    $this->values[$one][$of] = $value;
                }
            }
        }

        return $this->values[$code][$id];
    }

    public function part(int $id, string $name, \Closure $read): mixed
    {
        if (! array_key_exists($id, $this->parts[$name] ?? [])) {
            $missing = array_keys(array_diff_key($this->nodes, $this->parts[$name] ?? []));
            $this->parts[$name] = ($this->parts[$name] ?? []) + $read($missing) + array_fill_keys($missing, null);
        }

        return $this->parts[$name][$id];
    }

    /** What part() has read already for all of them. @return array<int, array> */
    public function loaded(string $name): array
    {
        return array_filter($this->parts[$name] ?? [], 'is_array');
    }
}
