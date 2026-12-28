<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** DatabaseTransactions connects before a test can skip itself, so the check has to be here */
    protected function setUpTraits()
    {
        if (in_array(DatabaseTransactions::class, class_uses_recursive(static::class), true)) {
            $this->skipUnlessDatabaseReachable();
        }

        return parent::setUpTraits();
    }

    /** Writes an attribute of a product or a category for all stores */
    protected function setAttribute(string $entity, int $id, string $code, mixed $value): void
    {
        $attribute = DB::table('eav_attribute')
            ->where('entity_type_id', $entity === 'product' ? 4 : 3)
            ->where('attribute_code', $code)
            ->first(['attribute_id', 'backend_type']);
        DB::table("catalog_{$entity}_entity_{$attribute->backend_type}")->updateOrInsert(
            ['entity_id' => $id, 'attribute_id' => $attribute->attribute_id, 'store_id' => 0],
            ['value' => $value]
        );
    }

    /**
     * These tests run against a real Magento database (there is no
     * disposable schema Laravel owns to migrate/seed -- see the README's
     * Configuration section), so every test that touches it skips
     * gracefully rather than failing when that database isn't reachable --
     * the same convention this project's Go and Rust reimplementations
     * both use for their own DB-touching tests. On GitHub there is a database,
     * and a skipped test fails the run (--fail-on-skipped).
     */
    protected function skipUnlessDatabaseReachable(): void
    {
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Magento database not reachable: '.$e->getMessage());
        }
    }
}
