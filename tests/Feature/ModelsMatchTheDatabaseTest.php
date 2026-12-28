<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use ReflectionMethod;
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

    public function test_every_relation_works(): void
    {
        $wrong = [];
        $count = 0;
        foreach ($this->models() as $name => $model) {
            foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class !== $model::class || $method->getNumberOfParameters() || $method->isStatic()) {
                    continue;
                }
                try {
                    if (! $method->invoke($model) instanceof Relation) {
                        continue;
                    }
                    $count++;
                    // a transaction, because PostgreSQL refuses everything after an error
                    DB::transaction(function () use ($model, $method) {
                        $model->newQuery()->with($method->name)->limit(2)->get();
                        DB::select('EXPLAIN '.$model->newQuery()->whereHas($method->name)->limit(1)->toRawSql());
                    });
                } catch (Throwable $e) {
                    $wrong[] = "{$name}::{$method->name}() ".substr($e->getMessage(), 0, 150);
                }
            }
        }

        $this->assertSame([], $wrong);
        $this->assertGreaterThan(700, $count);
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
