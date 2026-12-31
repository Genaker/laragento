<?php

namespace Laragento;

use Laragento\Modules\ModuleException;

/**
 * Which fields of an answer are needed: "name,price,gallery.image" is the name, the price and only the pictures of the gallery.
 *
 * In a list it is the fields of every element. The modules ask needs() and do not read from the database what nobody wants.
 */
final class Fields
{
    /** @param array<string, self>|null $tree null is everything */
    private function __construct(private ?array $tree)
    {
    }

    /** @param string|string[]|self|null $fields null or an empty string is everything */
    public static function of(string|array|self|null $fields): self
    {
        if ($fields instanceof self) {
            return $fields;
        }
        $paths = array_filter(array_map('trim', is_string($fields) ? explode(',', $fields) : $fields ?? []), 'strlen');
        $under = [];
        foreach ($paths as $path) {
            [$key, $rest] = explode('.', $path, 2) + [1 => ''];
            $under[$key][] = $rest;
        }

        // "gallery,gallery.image" is the whole gallery
        return new self($under ? array_map(fn ($rest) => self::of(in_array('', $rest, true) ? null : $rest), $under) : null);
    }

    public function isAll(): bool
    {
        return $this->tree === null;
    }

    /** Is at least one of them wanted? */
    public function needs(string ...$keys): bool
    {
        return $this->tree === null || array_intersect($keys, array_map('strval', array_keys($this->tree)));
    }

    /** Is this field wanted and nothing else? */
    public function isOnly(string $key): bool
    {
        return $this->tree !== null && array_map('strval', array_keys($this->tree)) === [$key];
    }

    /** With these fields too, whole */
    public function plus(string ...$keys): self
    {
        return $this->tree === null ? $this : new self(array_fill_keys($keys, new self(null)) + $this->tree);
    }

    /** What is wanted inside of this field */
    public function under(string $key): self
    {
        return $this->tree[$key] ?? new self(null);
    }

    /** @param string[] $known @throws ModuleException when there is another one */
    public function check(array $known): void
    {
        foreach (array_keys($this->tree ?? []) as $key) {
            if (! in_array((string) $key, $known, true)) {
                throw new ModuleException("There is no field \"{$key}\", there are ".implode(', ', $known));
            }
        }
    }

    /** Leaves only the wanted fields, in the order of the data */
    public function pick(mixed $data): mixed
    {
        if ($this->tree === null || $data === null || $data === []) {
            return $data;
        }
        if (! is_array($data)) {
            throw new ModuleException('There are no fields in "'.(is_scalar($data) ? $data : gettype($data)).'"');
        }
        // a list, or a map with IDs: ID => data
        if (array_filter(array_keys($data), 'is_int')) {
            return array_map($this->pick(...), $data);
        }
        $this->check(array_map('strval', array_keys($data)));
        $picked = [];
        foreach (array_intersect_key($data, $this->tree) as $key => $value) {
            $picked[$key] = $this->tree[$key]->pick($value);
        }

        return $picked;
    }
}
