<?php

namespace Laragento\GraphQl\Data;

/** A product or a category in an answer. It knows its set, so what is asked about it is read for all of them at once */
abstract class Node
{
    /** @param array<string, mixed> $own fields that only this place has, such as the address of a redirect */
    final public function __construct(public readonly int $id, public readonly NodeSet $set, private readonly array $own = []) {}

    public function with(array $own): static
    {
        return new static($this->id, $this->set, $own + $this->own);
    }

    public function field(string $name): mixed
    {
        return array_key_exists($name, $this->own) ? $this->own[$name] : $this->read($name);
    }

    /** The name of the type in the schema */
    abstract public function type(): string;

    abstract protected function read(string $name): mixed;

    /** An attribute as the database has it */
    public function value(string $code): mixed
    {
        $value = $this->set->value($this->id, $code);

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
    }

    /** @param \Closure(int[]): array $read ID => anything, for all the products or categories of the set that do not have it */
    public function part(string $name, \Closure $read): mixed
    {
        return $this->set->part($this->id, $name, $read);
    }
}
