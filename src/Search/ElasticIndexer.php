<?php

namespace Laragento\Search;

use Laragento\Eav\Values;
use Laragento\Models\CatalogCategoryEntity;
use Laragento\Models\CatalogProductEntity;
use Laragento\Modules\Catalog;
use Laragento\Modules\Module;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;

/**
 * Fills the search index of Magento in Elasticsearch or OpenSearch without Magento: ElasticIndexer::make()->reindex('default')
 *
 * It is what "bin/magento indexer:reindex catalogsearch_fulltext" does, for the case when Magento has not done it: the same name of the index,
 * the same alias, and documents with the same fields, so Magento and its Luma read the result too. The settings and the fields of the index are
 * taken from the one that Magento has made before; without it, from the defaults of Magento. The new index takes the place of the old one
 * only when it is full, so the search works all the time.
 */
class ElasticIndexer extends Module
{
    private const BATCH = 500;

    /** Magento does not put these into the index */
    private const EXCLUDED = ['price', 'media_gallery', 'tier_price', 'quantity_and_stock_status', 'giftcard_amounts'];

    /** Only of the product itself; the other attributes also have what the products inside a configurable one have */
    private const OWN = ['sku', 'status', 'visibility', 'tax_class_id'];

    private const CHOICES = ['select', 'multiselect', 'boolean'];

    /** @return array<int, int> ID of the store view => how many products are in its index now */
    public function reindexAll(): array
    {
        $done = [];
        foreach ($this->table('store')->where('store_id', '>', 0)->where('is_active', 1)->orderBy('store_id')->pluck('store_id') as $storeId) {
            $done[(int) $storeId] = $this->reindex((int) $storeId);
        }

        return $done;
    }

    /** @return int how many products are in the index now */
    public function reindex(int|string|null $store = null): int
    {
        $storeId = $this->storeId($store);
        $server = ElasticServer::make();
        if (! $server->isUsed()) {
            throw new ModuleException('Magento does not search in Elasticsearch or OpenSearch: see Stores > Configuration > Catalog > Catalog Search');
        }
        $alias = $server->alias($storeId);
        $old = array_keys(array_filter($server->send('GET', "_alias/{$alias}") ?? throw new ModuleException('The search server does not answer'), fn ($one) => isset($one['aliases'])));
        $version = max([0, ...array_map(fn ($name) => (int) preg_replace('/^.*_v(\d+)$|^.*$/', '$1', $name), $old)]) + 1;
        $index = "{$alias}_v{$version}";
        $this->check($server->send('PUT', $index, $this->definition($old[0] ?? null), 60), "The index {$index} is not made");
        try {
            $count = 0;
            $last = 0;
            while ($products = $this->products($storeId, $last)) {
                $lines = '';
                foreach ($this->documents($products, $storeId) as $id => $document) {
                    $lines .= json_encode(['index' => ['_index' => $index, '_id' => (string) $id]])."\n".json_encode($document, JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                }
                $answer = $this->check($server->send('POST', '_bulk', $lines, 120), 'The products are not written');
                if (! empty($answer['errors'])) {
                    $wrong = array_values(array_filter(array_column($answer['items'], 'index'), fn ($one) => isset($one['error'])))[0];
                    throw new ModuleException("The product {$wrong['_id']} is not written: ".json_encode($wrong['error']));
                }
                $count += count($products);
                $last = array_key_last($products);
            }
            $this->check($server->send('POST', "{$index}/_refresh", null, 60), 'The index is not refreshed');
            // at once: the search never sees an empty or a half-filled index
            $this->check($server->send('POST', '_aliases', ['actions' => [
                ...array_map(fn ($name) => ['remove' => ['index' => $name, 'alias' => $alias]], $old), ['add' => ['index' => $index, 'alias' => $alias]],
            ]], 60), 'The new index is not put in the place of the old one');
        } catch (\Throwable $failure) {
            $server->send('DELETE', $index, null, 60);
            throw $failure;
        }
        foreach ($old as $name) {
            $server->send('DELETE', $name, null, 60);
        }

        return $count;
    }

    protected function check(?array $answer, string $message): array
    {
        if ($answer === null || isset($answer['error'])) {
            throw new ModuleException($message.': '.($answer === null ? 'the search server does not answer' : json_encode($answer['error']['reason'] ?? $answer['error'])));
        }

        return $answer;
    }

    /** The settings and the fields: of the index that Magento has made, or the ones that Magento starts with */
    protected function definition(?string $like): array
    {
        $made = $like === null ? null : (ElasticServer::make()->send('GET', $like)[$like] ?? null);
        if ($made) {
            return ['settings' => ['index' => array_intersect_key($made['settings']['index'], ['analysis' => 1, 'mapping' => 1])], 'mappings' => $made['mappings']];
        }
        $stems = ['lowercase', 'keyword_repeat', 'asciifolding', 'default_stemmer', 'unique_stem'];
        $text = fn (array $more = []) => ['type' => 'text', 'copy_to' => ['_search']] + $more;
        $fields = [];
        foreach ($this->attributes() as $code => $attribute) {
            // only what Magento searches in goes to the common field of the search
            $words = $attribute->is_searchable && $attribute->frontend_input !== 'boolean' ? $text() : ['type' => 'text'];
            if (in_array($attribute->frontend_input, self::CHOICES, true)) {
                // several chosen options are filtered as words
                $fields += [$code => ['type' => $attribute->frontend_input === 'multiselect' ? 'keyword' : 'integer'], "{$code}_value" => $words];
            } else {
                $fields[$code] = $words;
            }
        }

        return [
            'settings' => ['index' => ['mapping' => ['total_fields' => ['limit' => 2000]], 'analysis' => [
                'filter' => ['default_stemmer' => ['type' => 'stemmer', 'language' => 'english'], 'unique_stem' => ['type' => 'unique', 'only_on_same_position' => true]],
                'char_filter' => ['default_char_filter' => ['type' => 'html_strip']],
                'normalizer' => ['folding' => ['type' => 'custom', 'filter' => ['asciifolding', 'lowercase']]],
                'tokenizer' => ['default_tokenizer' => ['type' => 'standard']],
                'analyzer' => [
                    'default' => ['type' => 'custom', 'tokenizer' => 'default_tokenizer', 'filter' => $stems, 'char_filter' => ['default_char_filter']],
                    'prefix_search' => ['type' => 'custom', 'tokenizer' => 'default_tokenizer', 'filter' => ['lowercase', 'asciifolding'], 'char_filter' => ['default_char_filter']],
                    'sku' => ['type' => 'custom', 'tokenizer' => 'keyword', 'filter' => $stems],
                    'sku_prefix_search' => ['type' => 'custom', 'tokenizer' => 'keyword', 'filter' => ['lowercase', 'asciifolding']],
                ],
            ]]],
            'mappings' => [
                'dynamic_templates' => [
                    ['price_mapping' => ['match' => 'price_\d+_\d+', 'match_pattern' => 'regex', 'match_mapping_type' => 'string', 'mapping' => ['type' => 'double', 'store' => true]]],
                    ['category_name_mapping' => ['match' => 'name_category_*', 'match_mapping_type' => 'string', 'mapping' => ['type' => 'text', 'index' => false]]],
                    ['position_mapping' => ['match' => 'position_*', 'match_mapping_type' => 'string', 'mapping' => ['type' => 'integer', 'index' => true]]],
                    ['string_mapping' => ['match' => '*', 'match_mapping_type' => 'string', 'mapping' => ['type' => 'text', 'index' => true, 'copy_to' => '_search']]],
                    ['integer_mapping' => ['match_mapping_type' => 'long', 'mapping' => ['type' => 'integer']]],
                ],
                'properties' => [
                    '_search' => ['type' => 'text'],
                    'store_id' => ['type' => 'text'],
                    'category_ids' => ['type' => 'integer', 'fields' => ['keyword' => ['type' => 'keyword']]],
                    'name' => $text(['fields' => ['keyword' => ['type' => 'keyword'], 'sort_name' => ['type' => 'keyword', 'index' => false, 'normalizer' => 'folding']]]),
                    'sku' => $text(['analyzer' => 'sku', 'fields' => ['keyword' => ['type' => 'keyword']]]),
                ] + $fields,
            ],
        ];
    }

    /** @return array<int, string> ID => type of the next products that Magento shows somewhere, in the order of the IDs */
    protected function products(int $storeId, int $after): array
    {
        return CatalogProductEntity::forStore($storeId)->where('entity_id', '>', $after)
            ->whereAttribute('status', 1)->whereAttributeIn('visibility', [2, 3, 4])
            ->whereIn('entity_id', $this->table('catalog_product_website')->select('product_id')->where('website_id', $this->websiteId($storeId)))
            ->orderBy('entity_id')->limit(self::BATCH)->toBase()->pluck('type_id', 'entity_id')->all();
    }

    /**
     * @param  array<int, string>  $products
     * @return array<int, array> ID => what Magento writes about the product
     */
    protected function documents(array $products, int $storeId): array
    {
        $ids = array_keys($products);
        $attributes = $this->attributes();
        $inside = $this->inside($products, $storeId);
        $values = Values::read(new CatalogProductEntity, [...$ids, ...array_merge([], ...array_values($inside))], array_keys($attributes), $storeId);
        $options = $this->options($attributes, $values);
        $labels = $this->labels($attributes, $options, $storeId);
        $order = Products::make()->optionOrder($options, $storeId);
        $documents = array_fill_keys($ids, ['store_id' => (string) $storeId]);
        foreach ($ids as $id) {
            foreach ($attributes as $code => $attribute) {
                $found = [];
                foreach (in_array($code, self::OWN, true) ? [$id] : [$id, ...$inside[$id] ?? []] as $one) {
                    $value = $values[$one][$code] ?? null;
                    if ($value !== null && $value !== '') {
                        array_push($found, ...$attribute->frontend_input === 'multiselect' ? explode(',', (string) $value) : [$value]);
                    }
                }
                if (! $found) {
                    continue;
                }
                if (in_array($attribute->frontend_input, self::CHOICES, true)) {
                    $found = array_values(array_unique(array_map('intval', $found)));
                    $documents[$id][$code] = $this->oneOrMany($found);
                    // the names go in the order of the options in the admin panel, as Magento writes them
                    usort($found, fn ($one, $other) => [$order[$one] ?? 0, $labels[$code][$one] ?? ''] <=> [$order[$other] ?? 0, $labels[$code][$other] ?? '']);
                    $names = array_values(array_filter(array_map(fn ($option) => $labels[$code][$option] ?? null, $found), fn ($name) => $name !== null));
                    if ($names && $code !== 'visibility') {
                        $documents[$id]["{$code}_value"] = $this->oneOrMany($names);
                    }
                    continue;
                }
                // a search reads words, not HTML
                $found = array_map(fn ($value) => is_string($value) ? trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? $value) : $value, $found);
                if ($code === 'name') {
                    // the names of what is inside find the product too; small letters are for the order by name
                    $documents[$id][$code] = mb_strtolower(trim(mb_substr(implode("\n", $found), 0, 32766)));
                } else {
                    $documents[$id][$code] = $this->oneOrMany(array_values(array_unique($found, SORT_REGULAR)));
                }
            }
        }
        foreach ($this->categories($ids, $storeId) as $id => $categories) {
            $documents[$id]['category_ids'] = array_keys($categories);
            foreach ($categories as $category => [$position, $name]) {
                $documents[$id]["position_category_{$category}"] = (string) $position;
                $documents[$id]["name_category_{$category}"] = $name;
            }
        }
        $websiteId = $this->websiteId($storeId);
        foreach ($this->table('catalog_product_index_price')->whereIntegerInRaw('entity_id', $ids)->where('website_id', $websiteId)
            ->orderBy('customer_group_id')->get(['entity_id', 'customer_group_id', 'min_price']) as $row) {
            $documents[$row->entity_id]["price_{$row->customer_group_id}_{$websiteId}"] = sprintf('%.6F', $row->min_price);
        }

        return $documents;
    }

    /**
     * @param  array<int, string>  $products
     * @return array<int, int[]> ID => the enabled products inside a configurable, a grouped or a bundle one: their words find it too
     */
    protected function inside(array $products, int $storeId): array
    {
        $catalog = Catalog::make();
        $inside = $catalog->children(array_keys($products, 'configurable', true), 'configurable', $storeId)
            + $catalog->children(array_keys($products, 'grouped', true), 'grouped', $storeId);
        $rows = $this->table('catalog_product_bundle_selection')->whereIntegerInRaw('parent_product_id', array_keys($products, 'bundle', true))
            ->orderBy('selection_id')->get(['parent_product_id', 'product_id']);
        $shown = array_flip($catalog->shown($rows->pluck('product_id')->unique()->all(), $storeId));
        foreach ($rows as $row) {
            if (isset($shown[$row->product_id]) && ! in_array((int) $row->product_id, $inside[$row->parent_product_id] ?? [], true)) {
                $inside[(int) $row->parent_product_id][] = (int) $row->product_id;
            }
        }

        return $inside;
    }

    /** One value is written alone, several as a list */
    protected function oneOrMany(array $values): mixed
    {
        return count($values) === 1 ? $values[0] : $values;
    }

    /** @return array<string, object> code => the attributes that Magento searches, filters or sorts by */
    protected function attributes(): array
    {
        return $this->table('eav_attribute as a')->join('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where('a.entity_type_id', $this->table('eav_entity_type')->where('entity_type_code', 'catalog_product')->value('entity_type_id'))
            ->where(fn ($used) => $used->whereIn('a.attribute_code', ['status', 'visibility'])->orWhere('c.is_searchable', 1)->orWhere('c.is_visible_in_advanced_search', 1)->orWhereIn('c.is_filterable', [1, 2])
                ->orWhere('c.is_filterable_in_search', 1)->orWhere('c.used_for_sort_by', 1))
            ->whereNotIn('a.attribute_code', self::EXCLUDED)->where('a.backend_type', '!=', 'datetime')
            ->orderBy('a.attribute_id')->get(['a.attribute_code', 'a.frontend_input', 'c.is_searchable'])->keyBy('attribute_code')->all();
    }

    /** @return int[] the options that the products have chosen */
    protected function options(array $attributes, array $values): array
    {
        $options = [];
        foreach ($attributes as $code => $attribute) {
            if (in_array($attribute->frontend_input, ['select', 'multiselect'], true)) {
                foreach (array_column($values, $code) as $value) {
                    array_push($options, ...array_map('intval', explode(',', (string) $value)));
                }
            }
        }

        return array_values(array_unique(array_filter($options)));
    }

    /** @return array<string, array<int, string>> code => [value => what a customer reads] */
    protected function labels(array $attributes, array $options, int $storeId): array
    {
        $names = Products::make()->optionLabels($options, $storeId);
        $labels = ['status' => [1 => 'Enabled', 2 => 'Disabled'], 'tax_class_id' => $this->table('tax_class')->pluck('class_name', 'class_id')->all()];
        foreach ($attributes as $code => $attribute) {
            $labels[$code] ??= $attribute->frontend_input === 'boolean' ? [0 => 'No', 1 => 'Yes'] : $names;
        }

        return $labels;
    }

    /** @return array<int, array<int, array{int, string}>> ID of the product => [ID of the category => its position there and the name of the category] */
    protected function categories(array $ids, int $storeId): array
    {
        $index = "catalog_category_product_index_store{$storeId}";
        $index = $this->db()->getSchemaBuilder()->hasTable($index) ? $index : 'catalog_category_product_index';
        $rows = $this->table($index)->whereIntegerInRaw('product_id', $ids)->where('store_id', $storeId)->orderBy('category_id')->get(['product_id', 'category_id', 'position']);
        $names = CatalogCategoryEntity::forStore($storeId)->select('entity_id')->selectAttributes(['name'])
            ->whereIntegerInRaw('entity_id', $rows->pluck('category_id')->unique()->all())->pluck('name', 'entity_id');
        $categories = [];
        foreach ($rows as $row) {
            $categories[(int) $row->product_id][(int) $row->category_id] = [(int) $row->position, (string) ($names[$row->category_id] ?? '')];
        }

        return $categories;
    }
}
