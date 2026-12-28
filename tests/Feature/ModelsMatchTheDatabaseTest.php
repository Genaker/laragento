<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laragento\Casts\Blob;
use ReflectionClass;
use ReflectionMethod;
use Laragento\Relations\Part;
use Tests\TestCase;
use Throwable;

/**
 * Compares every class in src/Models with a real Magento database. Each test collects all the
 * differences, so that one run shows the whole list.
 */
class ModelsMatchTheDatabaseTest extends TestCase
{
    /** Magento adds an auto-increment column to these tables, and it is enough to find a row */
    private const ONE_KEY_IS_ENOUGH = ['catalog_category_product', 'quote_id_mask'];

    /** Relations that Magento keeps without a foreign key */
    private const NO_FOREIGN_KEY = [
        'CatalogProductEntity::url_rewrites',
        'CustomerGroupExcludedWebsite::customer_group',
        'CustomerGroupExcludedWebsite::store_website',
    ];

    /** @var array<string,array<string,string>> table -> column -> type */
    private array $columns = [];

    /** @var array<string,string[]> table -> columns of the primary key */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        $schema = DB::getDriverName() === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $rows = DB::select("SELECT table_name AS t, column_name AS c, data_type AS d
            FROM information_schema.columns WHERE table_schema = {$schema}");
        foreach ($rows as $row) {
            $this->columns[$row->t][$row->c] = $row->d;
        }
        $rows = DB::select("SELECT k.table_name AS t, k.column_name AS c
            FROM information_schema.table_constraints x
            JOIN information_schema.key_column_usage k ON k.constraint_name = x.constraint_name
                AND k.table_schema = x.table_schema AND k.table_name = x.table_name
            WHERE x.constraint_type = 'PRIMARY KEY' AND x.table_schema = {$schema}
            ORDER BY k.ordinal_position");
        foreach ($rows as $row) {
            $this->keys[$row->t][] = $row->c;
        }
    }

    public function test_every_table_and_column_exists(): void
    {
        $wrong = [];
        foreach ($this->models() as $name => $model) {
            $columns = $this->columns[$model->getTable()] ?? null;
            if ($columns === null) {
                $wrong[] = "{$name}: no table {$model->getTable()}";

                continue;
            }
            $used = array_merge($model->getFillable(), $model->getHidden(), array_keys($model->getCasts()));
            if ($model->usesTimestamps()) {
                array_push($used, ...array_filter([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()]));
            }
            foreach (array_diff($used, array_keys($columns), ['id']) as $column) {
                $wrong[] = "{$name}: no column {$column}";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_primary_key_is_the_one_of_the_table(): void
    {
        $wrong = [];
        foreach ($this->models() as $name => $model) {
            $table = $model->getTable();
            $key = $this->keys[$table] ?? [];
            if (count($key) > 1 && ! in_array($table, self::ONE_KEY_IS_ENOUGH, true)) {
                $inModel = (fn () => $this->compositeKey ?? [])->call($model);
                sort($inModel);
                sort($key);
                if ($inModel !== $key) {
                    $wrong[] = "{$name}: the key is ".implode(', ', $key);
                }
            } elseif ($key && ! in_array($model->getKeyName(), $key, true)) {
                $wrong[] = "{$name}: the key is {$key[0]}, not {$model->getKeyName()}";
            } elseif ($key) {
                $isNumber = str_contains($this->columns[$table][$model->getKeyName()], 'int');
                if ($isNumber !== ($model->getKeyType() === 'int')) {
                    $wrong[] = "{$name}: wrong type of the key {$model->getKeyName()}";
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_date_is_a_date_object(): void
    {
        $wrong = [];
        foreach ($this->models() as $name => $model) {
            foreach ($this->columns[$model->getTable()] ?? [] as $column => $type) {
                if (! preg_match('/^(date|datetime|timestamp.*)$/', $type)) {
                    continue;
                }
                $cast = $model->getCasts()[$column] ?? '';
                if (! str_starts_with($cast, 'date') && ! in_array($column, $model->getDates(), true)) {
                    $wrong[] = "{$name}.{$column}";
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_column_is_in_the_model(): void
    {
        $wrong = [];
        foreach ($this->models() as $name => $model) {
            $known = array_merge($model->getFillable(), $model->getHidden(), array_keys($model->getCasts()));
            array_push($known, $model->getKeyName(), 'created_at', 'updated_at');
            foreach (array_diff(array_keys($this->columns[$model->getTable()] ?? []), $known) as $column) {
                $wrong[] = "{$name}: {$column} is missing";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_cast_fits_the_type_of_its_column(): void
    {
        $wrong = [];
        foreach ($this->models() as $name => $model) {
            foreach ($this->columns[$model->getTable()] ?? [] as $column => $type) {
                $cast = $model->getCasts()[$column] ?? null;
                $isRight = match (true) {
                    (bool) preg_match('/bytea|blob|binary/', $type) => $cast === Blob::class,
                    in_array($cast, ['int', 'integer', 'bool', 'boolean'], true) => str_contains($type, 'int'),
                    in_array($cast, ['float', 'double', 'real'], true) => (bool) preg_match('/int|decimal|numeric|float|double|real/', $type),
                    str_starts_with((string) $cast, 'date') => (bool) preg_match('/date|time/', $type),
                    default => true,
                };
                if (! $isRight) {
                    $wrong[] = "{$name}.{$column}: {$type} is ".($cast ?? 'without a cast');
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_model_reads_the_rows_of_its_table(): void
    {
        $wrong = [];
        foreach ($this->models() as $name => $model) {
            try {
                $rows = $model->newQuery()->limit(3)->get();
                $rows->toJson(JSON_THROW_ON_ERROR);
                if ($rows->count() !== min(3, DB::table($model->getTable())->count())) {
                    $wrong[] = "{$name}: not all rows";
                }
            } catch (Throwable $e) {
                $wrong[] = "{$name}: ".substr($e->getMessage(), 0, 150);
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_no_relation_is_hidden_by_a_column_with_the_same_name(): void
    {
        $wrong = [];
        foreach ($this->relations() as $name => $relation) {
            $table = $relation->getParent()->getTable();
            if (isset($this->columns[$table][substr($name, strpos($name, ':') + 2)])) {
                $wrong[] = $name;
            }
        }

        $this->assertSame([], $wrong);
    }

    /** A relation with a wrong column still gives rows, but of something else. Foreign keys tell which column is right. */
    public function test_relations_are_the_foreign_keys_of_the_database(): void
    {
        $keys = $unique = $wrong = [];
        foreach ($this->models() as $model) {
            $table = $model->getTable();
            foreach (Schema::getForeignKeys($table) as $key) {
                $to = $key['foreign_table'].'.'.implode(',', $key['foreign_columns']);
                $keys["{$table}.".implode(',', $key['columns'])." -> {$to}"] = [];
            }
            foreach (Schema::getIndexes($table) as $index) {
                if ($index['unique']) {
                    $unique["{$table}.".implode(',', $index['columns'])] = true;
                }
            }
        }
        foreach ($this->relations() as $name => $relation) {
            if ($relation instanceof Part) {
                continue; // it is in several tables, see ProductPartsTest
            }
            $table = $relation->getParent()->getTable();
            $related = $relation->getRelated()->getTable();
            if ($relation instanceof BelongsTo) {
                $used = ["{$table}.{$relation->getForeignKeyName()} -> {$related}.{$relation->getOwnerKeyName()}" => 'belongsTo'];
            } elseif ($relation instanceof BelongsToMany) {
                $pivot = $relation->getTable();
                $used = [
                    "{$pivot}.{$relation->getForeignPivotKeyName()} -> {$table}.{$relation->getParentKeyName()}" => 'has',
                    "{$pivot}.{$relation->getRelatedPivotKeyName()} -> {$related}.{$relation->getRelatedKeyName()}" => '',
                ];
            } else {
                $column = "{$related}.{$relation->getForeignKeyName()}";
                $used = ["{$column} -> {$table}.{$relation->getLocalKeyName()}" => 'has'];
                if ($relation instanceof HasOne && ! isset($unique[$column])) {
                    $wrong[] = "{$name}: hasOne, but there can be many";
                } elseif ($relation instanceof HasMany && isset($unique[$column])) {
                    $wrong[] = "{$name}: hasMany, but there can be only one";
                }
            }
            foreach ($used as $key => $side) {
                if (isset($keys[$key])) {
                    $keys[$key][$side] = true;
                } elseif (! in_array($name, self::NO_FOREIGN_KEY, true)) {
                    $wrong[] = "{$name}: no foreign key {$key}";
                }
            }
        }
        $tables = array_map(fn ($model) => $model->getTable(), iterator_to_array($this->models()));
        foreach ($keys as $key => $sides) {
            $isOtherModelled = in_array(strtok(substr($key, strpos($key, '> ') + 2), '.'), $tables, true);
            foreach ($isOtherModelled ? ['belongsTo', 'has'] : [] as $side) {
                if (! isset($sides[$side])) {
                    $wrong[] = "no relation {$side} for {$key}";
                }
            }
        }

        $this->assertGreaterThan(350, count($keys));
        $this->assertSame([], $wrong);
    }

    public function test_every_relation_works(): void
    {
        $wrong = [];
        $count = 0;
        foreach ($this->relations() as $name => $relation) {
            $count++;
            $model = $relation->getParent();
            $method = substr($name, strpos($name, ':') + 2);
            try {
                // a transaction, because PostgreSQL refuses everything after an error
                DB::transaction(function () use ($model, $method, $relation) {
                    $model->newQuery()->with($method)->limit(2)->get();
                    if ($relation instanceof Part && ! $relation->canBeAsked()) {
                        return;
                    }
                    DB::select('EXPLAIN '.$model->newQuery()->whereHas($method)->limit(1)->toRawSql());
                });
            } catch (Throwable $e) {
                $wrong[] = "{$name}() ".substr($e->getMessage(), 0, 150);
            }
        }

        $this->assertSame([], $wrong);
        $this->assertGreaterThan(750, $count);
    }

    /** @return iterable<string,Relation> */
    private function relations(): iterable
    {
        foreach ($this->models() as $name => $model) {
            foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class !== $model::class || $method->getNumberOfParameters() || $method->isStatic()) {
                    continue;
                }
                $relation = $method->invoke($model);
                if ($relation instanceof Relation) {
                    yield "{$name}::{$method->name}" => $relation;
                }
            }
        }
    }

    /** @return iterable<string,Model> */
    private function models(): iterable
    {
        foreach (glob(dirname(__DIR__, 2).'/src/Models/*.php') as $file) {
            $name = basename($file, '.php');
            $class = "Laragento\\Models\\{$name}";
            yield $name => new $class;
        }
    }
}
