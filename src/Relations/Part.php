<?php

namespace Laragento\Relations;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use LogicException;

/**
 * A part of a model that is in many tables and has rules, as the prices or stock of a product. The modules read it, for all
 * models of a list at once, and Eloquent uses it as any other relation: with('prices'), load('prices') and $product->prices.
 *
 * For a store view and a group of customers: with(['prices' => fn ($prices) => $prices->forStore(1)->forGroup(2)])
 */
class Part extends Relation
{
    /** Without forStore() it is the main store view, as in the modules */
    private ?int $storeId = null;

    private int $group = 0;

    /**
     * @param Closure $read (array $ids, int $group, ?int $storeId) => array ID => Collection
     * @param Closure|null $exists (Builder $query, string $id) for has(), the query is from the table of $related
     */
    public function __construct(Model $parent, private readonly Closure $read, ?Model $related = null, private readonly ?Closure $exists = null)
    {
        parent::__construct(($related ?? $parent)->newQueryWithoutRelationships(), $parent);
    }

    public function forStore(int $storeId): static
    {
        $this->storeId = $storeId;

        return $this;
    }

    public function forGroup(int $group): static
    {
        $this->group = $group;

        return $this;
    }

    public function getResults()
    {
        return $this->ofModels([$this->parent])[$this->parent->getKey()] ?? new Collection();
    }

    public function match(array $models, Models $results, $relation)
    {
        $found = $this->ofModels($models);
        foreach ($models as $model) {
            $model->setRelation($relation, $found[$model->getKey()] ?? new Collection());
        }

        return $models;
    }

    private function ofModels(array $models): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($model) => $model->getKey(), $models))));

        return $ids ? ($this->read)($ids, $this->group, $this->storeId) : [];
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        if (! $this->canBeAsked()) {
            throw new LogicException('This part is counted in PHP, a query cannot look for it');
        }
        ($this->exists)($query->select($columns), $parentQuery->qualifyColumn('entity_id'));

        return $query;
    }

    /** Do has() and withCount() work? */
    public function canBeAsked(): bool
    {
        return $this->exists !== null;
    }

    // match() reads everything itself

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

    public function initRelation(array $models, $relation)
    {
        return $models;
    }
}
