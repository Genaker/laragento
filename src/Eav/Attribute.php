<?php

namespace Laragento\Eav;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use WeakMap;

/** What the table eav_attribute knows about an attribute */
class Attribute
{
    /** @var WeakMap|null connection -> entity type and code -> attribute */
    private static ?WeakMap $found = null;

    private function __construct(
        public readonly string $code,
        public readonly int $id,
        public readonly string $type,
        public readonly string $table,
        public readonly bool $hasOptions,
    ) {
    }

    /** It is a column of the table of the entity, as the SKU of a product and everything in an order */
    public function isColumn(): bool
    {
        return $this->type === 'static';
    }

    public function cast(): ?string
    {
        return ['decimal' => 'float', 'int' => 'int', 'datetime' => 'datetime'][$this->type] ?? null;
    }

    public static function find(Model $model, string $code): self
    {
        $connection = $model->getConnection();
        self::$found ??= new WeakMap();
        $found = self::$found[$connection] ?? [];
        $key = $model->getEavEntityType().' '.$code;
        if (! isset($found[$key])) {
            $found[$key] = self::read($model, $code);
            self::$found[$connection] = $found;
        }

        return $found[$key];
    }

    private static function read(Model $model, string $code): self
    {
        // not $model->getTable(), a relation of a table with itself gives it another name
        $table = (new $model())->getTable();
        $row = $model->getConnection()->table('eav_attribute as a')
            ->join('eav_entity_type as t', 't.entity_type_id', '=', 'a.entity_type_id')
            ->where('t.entity_type_code', $model->getEavEntityType())->where('a.attribute_code', $code)
            ->first(['a.attribute_id', 'a.backend_type', 'a.backend_table', 'a.frontend_input', 'a.source_model']);
        if ($row && $row->backend_type !== 'static') {
            return new self(
                $code,
                (int) $row->attribute_id,
                $row->backend_type,
                $row->backend_table ?: $table.'_'.$row->backend_type,
                $row->backend_type === 'int' && $row->frontend_input === 'select'
                    && (! $row->source_model || str_ends_with($row->source_model, 'Attribute\Source\Table')),
            );
        }
        if (! $model->getConnection()->getSchemaBuilder()->hasColumn($table, $code)) {
            throw new InvalidArgumentException("{$model->getEavEntityType()} has no attribute \"{$code}\" with a value of its own");
        }

        return new self($code, 0, 'static', $table, false);
    }
}
