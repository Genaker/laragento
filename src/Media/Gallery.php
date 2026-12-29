<?php

namespace Laragento\Media;

use Illuminate\Support\Collection;
use Laragento\Modules\Cache;
use Laragento\Modules\Products;

/**
 * The photos and videos of a product, in the order of the admin panel and without the hidden ones. It is a collection
 * of the same arrays as in Products::gallery(): ['image' => address, 'label', 'is_main', 'video' => address or null]
 *
 * $products = CatalogProductEntity::with('gallery')->limit(20)->get();
 * $products[0]->gallery->main()['image'];
 *
 * It is for reading, a change of it is not saved in the database.
 *
 * @extends Collection<int, array{image: string, label: ?string, is_main: bool, video: ?string}>
 */
class Gallery extends Collection
{
    /**
     * Galleries of many products, read together
     *
     * @param int[] $ids
     * @return array<int, static> ID => gallery, an empty one for a product without pictures
     */
    public static function ofProducts(array $ids, int|string|null $store = null): array
    {
        return Cache::make()->batch(function () use ($ids, $store) {
            $media = Products::make()->media($ids, $store);
            $main = $media ? Products::make()->mainFiles($ids, $store) : [];
            $galleries = [];
            foreach ($ids as $id) {
                $galleries[$id] = new static(array_map(fn ($one) => [
                    'image' => Products::make()->image($one['file'], $store),
                    'label' => $one['label'],
                    'is_main' => $one['file'] === ($main[$id] ?? null),
                    'video' => $one['video'],
                ], $media[$id] ?? []));
            }

            return $galleries;
        });
    }

    /** The main photo, or the first one when no photo is chosen as the main */
    public function main(): ?array
    {
        return $this->firstWhere('is_main', true) ?? $this->first();
    }

    public function photos(): static
    {
        return $this->whereNull('video')->values();
    }

    public function videos(): static
    {
        return $this->whereNotNull('video')->values();
    }
}
