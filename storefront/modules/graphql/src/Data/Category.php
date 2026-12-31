<?php

namespace Laragento\GraphQl\Data;

use Laragento\GraphQl\Uid;
use Laragento\Modules\Catalog;
use Laragento\Modules\Settings;
use Laragento\Modules\Urls;

class Category extends Node
{
    public function type(): string
    {
        return 'CategoryTree';
    }

    protected function read(string $name): mixed
    {
        $store = $this->set->context->store();

        return match ($name) {
            'id' => $this->id,
            'uid' => Uid::of($this->id),
            'url_suffix' => Settings::make()->get('catalog/seo/category_url_suffix', '.html', $store),
            'canonical_url' => Settings::make()->isOn('catalog/seo/category_canonical_tag', $store) ? $this->address($store) : null,
            'relative_url' => $this->address($store),
            'redirect_code' => 0,
            // only these right under it, the column of the table counts the ones deeper too
            'children_count' => (string) count($this->children()),
            'type' => 'CATEGORY',
            'image' => $this->picture((string) $this->value('image'), $store),
            'available_sort_by' => ((string) $this->value('available_sort_by')) === '' ? null : explode(',', $this->value('available_sort_by')),
            'landing_page' => $this->value('landing_page') ?: null,
            // Magento has this field in the schema and never fills it
            'path_in_store' => null,
            default => $this->value($name),
        };
    }

    /** @return int[] */
    public function children(): array
    {
        return $this->part('children', function (array $ids) {
            $store = $this->set->context->store();
            $all = Finder::make()->categories(['parents' => $ids], $store);
            $found = [];
            foreach (array_intersect_key($all, array_flip(Catalog::make()->shownCategories(array_keys($all), $store))) as $id => $parent) {
                $found[$parent][] = $id;
            }

            return $found;
        }) ?? [];
    }

    private function address(int $store): ?string
    {
        return $this->part('url', fn (array $ids) => Urls::make()->many('category', $ids, $store));
    }

    /** New versions keep the whole path, old ones only the name of the file */
    private function picture(string $file, int $store): ?string
    {
        return $file === '' ? null : Urls::make()->media(preg_replace('~^/?(media/)?~', '', str_contains($file, '/') ? $file : "catalog/category/{$file}"), $store);
    }
}
