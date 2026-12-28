<?php

namespace Laragento\Search;

use Laragento\Modules\Settings;

/**
 * The index of Genaker_PgSearch, the search module of PostGento, read without Magento
 *
 * Magento fills the index, so a search here takes as long as one query. It knows the forms of words in the language of the
 * store view. Typos and search by meaning stay in Magento's search.
 */
class PostgresEngine extends Engine
{
    private const LIMIT = 1000;
    private const WORDS = 32;

    public function isReady(int $storeId): bool
    {
        return static::index($storeId) !== null;
    }

    public function ids(string $text, int $storeId): array
    {
        $index = static::index($storeId);
        if (! $index) {
            return [];
        }
        $words = static::words($text);
        if (mb_strlen(implode('', $words)) < 2) {
            return [];
        }
        // products with all the words; when there are none, with any of them
        $found = static::find($index, implode(' & ', $words));

        return $found || count($words) < 2 ? $found : static::find($index, implode(' | ', $words));
    }

    private static function index(int $storeId): ?object
    {
        if (static::db()->getDriverName() !== 'pgsql' || Settings::get('catalog/search/engine') !== 'postgres'
            || ! static::db()->getSchemaBuilder()->hasTable('pgsearch_index')
        ) {
            // no index, or it is in a database of its own
            return null;
        }
        $row = static::table('pgsearch_index')->where('alias', Settings::get('catalog/search/postgres_index_prefix', 'magento2')."_product_{$storeId}")
            ->orderByDesc('created_at')->first(['name', 'meta']);

        return $row ? (object) ['table' => static::textTable($row->name), 'meta' => json_decode($row->meta, true)] : null;
    }

    /** The name that the search module gives to the table with the texts */
    private static function textTable(string $index): string
    {
        $name = preg_replace('/[^a-z0-9_]/', '_', strtolower($index));
        if (strlen($name) > 40) {
            $name = substr(hash('sha256', $index), 0, 16).'_'.substr($name, -22);
        }

        return "pgsearch_{$name}_x";
    }

    /** @return string[] split as the search module does it: only letters and digits, "crème" is "creme" */
    private static function words(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');
        if (preg_match('/[\x{C0}-\x{24F}\x{1E00}-\x{1EFF}\x{300}-\x{36F}]/u', $text) && class_exists(\Transliterator::class)) {
            $text = \Transliterator::create('NFC; Latin-ASCII')?->transliterate($text) ?: $text;
        }

        return array_slice(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::WORDS);
    }

    /** @return int[] */
    private static function find(object $index, string $words): array
    {
        $weights = ($index->meta['weights'] ?? []) + ['A' => 1.0, 'B' => 0.4, 'C' => 0.2, 'D' => 0.1];
        $weights = sprintf('{%F,%F,%F,%F}', $weights['D'], $weights['C'], $weights['B'], $weights['A']);
        $config = $index->meta['cfg'] ?? 'simple';

        return static::table($index->table)->whereRaw('fts @@ to_tsquery(?::regconfig, ?)', [$config, $words])
            ->when(! empty($index->meta['hidden']), fn ($query) => $query->whereRaw('NOT hidden'))
            ->orderByRaw('ts_rank_cd(?::float4[], fts, to_tsquery(?::regconfig, ?), 33) DESC', [$weights, $config, $words])
            ->orderByDesc('id')->limit(self::LIMIT)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
