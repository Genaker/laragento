<?php

namespace Laragento\Media;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Laragento\Models\CatalogProductEntityMediaGallery;

/**
 * Lets Eloquent load the galleries: with('gallery'), load('gallery') and $product->gallery.
 * Texts of a store: with(['gallery' => fn ($gallery) => $gallery->forStore(1)])
 */
class GalleryRelation extends Relation
{
    private int $storeId = 0;

    public function __construct(Model $product)
    {
        parent::__construct(CatalogProductEntityMediaGallery::on($product->getConnectionName()), $product);
    }

    public function forStore(int $storeId): static
    {
        $this->storeId = $storeId;

        return $this;
    }

    public function getResults()
    {
        $id = $this->parent->getKey();

        return $id === null ? new Gallery() : Gallery::ofProducts([$id], $this->storeId)[$id];
    }

    // for many products match() reads everything itself, because the pictures are in several tables

    public function addConstraints()
    {
    }

    public function addEagerConstraints(array $models)
    {
    }

    public function getEager()
    {
        return new Models();
    }

    /** For has('gallery') and withCount('gallery'). Pictures that are hidden only in one place are counted too. */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        return $query->select($columns)
            ->join('catalog_product_entity_media_gallery_value_to_entity as gallery_of', 'gallery_of.value_id', '=', $query->qualifyColumn('value_id'))
            ->whereColumn('gallery_of.entity_id', $parentQuery->qualifyColumn('entity_id'))->where($query->qualifyColumn('disabled'), 0);
    }

    public function initRelation(array $models, $relation)
    {
        return $models;
    }

    public function match(array $models, Models $results, $relation)
    {
        $galleries = Gallery::ofProducts(array_values(array_unique(array_map(fn ($model) => $model->getKey(), $models))), $this->storeId);
        foreach ($models as $model) {
            $model->setRelation($relation, $galleries[$model->getKey()]);
        }

        return $models;
    }
}
