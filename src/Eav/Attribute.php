<?php

namespace Laragento\Eav;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Laragento\Modules\Cache;
use WeakMap;

/** What the table eav_attribute knows about an attribute */
class Attribute
{
    /** @var WeakMap|null connection -> entity type -> code -> attribute */
    private static ?WeakMap $found = null;

    /** @var WeakMap|null connection -> entity type -> code -> row of eav_attribute */
    private static ?WeakMap $rows = null;

    /** Attributes that are columns in every Magento, there is no need to ask the database about them */
    private const COLUMNS = ['sku', 'created_at', 'updated_at'];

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
        self::$rows ??= new WeakMap();
        $found = self::$found[$connection] ?? [];
        $type = $model->getEavEntityType();
        if (! isset($found[$type][$code])) {
            // the rows of all attributes come with one query
            $rows = self::$rows[$connection][$type] ?? Cache::make()->remember(
                Cache::DATA, 'attributes.'.$connection->getName().'.'.$connection->getDatabaseName().'.'.$type, fn () => self::read($model), ['eav']
            );
            // an attribute that is not there can be new
            $rows = isset($rows[$code]) ? $rows : self::read($model);
            self::$rows[$connection] = [$type => $rows] + (self::$rows[$connection] ?? []);
            $found[$type][$code] = self::make($model, $code, isset($rows[$code]) ? (object) $rows[$code] : null);
            self::$found[$connection] = $found;
        }

        return $found[$type][$code];
    }

    /** @return array code => row */
    private static function read(Model $model): array
    {
        return $model->getConnection()->table('eav_attribute as a')
            ->join('eav_entity_type as t', 't.entity_type_id', '=', 'a.entity_type_id')
            ->where('t.entity_type_code', $model->getEavEntityType())
            ->get(['a.attribute_code', 'a.attribute_id', 'a.backend_type', 'a.backend_table', 'a.frontend_input', 'a.source_model'])
            ->mapWithKeys(fn ($row) => [$row->attribute_code => array_diff_key((array) $row, ['attribute_code' => 1])])->all();
    }

    private static function make(Model $model, string $code, ?object $row): self
    {
        // not $model->getTable(), a relation of a table with itself gives it another name
        $table = (new $model())->getTable();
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
        if (! ($row && in_array($code, self::COLUMNS, true)) && ! $model->getConnection()->getSchemaBuilder()->hasColumn($table, $code)) {
            throw new InvalidArgumentException("{$model->getEavEntityType()} has no attribute \"{$code}\" with a value of its own");
        }

        return new self($code, 0, 'static', $table, false);
    }
}
