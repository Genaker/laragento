<?php

namespace Laragento\Eav;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;

/**
 * Attributes of Magento by their codes:
 *
 * CatalogProductEntity::forStore(1)->selectAttributes(['name', 'price'])->whereAttribute('price', '>', 50)->get()
 *
 * A value of the store is used when there is one, also an empty one, otherwise the value for all stores, as in Magento.
 */
class Builder extends EloquentBuilder
{
    private int $eavStore = 0;

    /** Store for the attributes that come after this call: ID or code. Without it, the values for all stores. */
    public function forStore(int|string $store): static
    {
        if (is_string($store)) {
            $id = $this->getConnection()->table('store')->where('code', $store)->value('store_id');
            if ($id === null) {
                throw new InvalidArgumentException("There is no store \"{$store}\"");
            }
            $store = (int) $id;
        }
        $this->eavStore = $store;

        return $this;
    }

    /** Adds the values to the models: $product->name. They are for reading, save() cannot write them. */
    public function selectAttributes(array $codes): static
    {
        $this->selectAllColumnsByDefault();
        foreach ($codes as $code) {
            $attribute = Attribute::find($this->model, $code);
            if (! $attribute->isColumn()) {
                $this->query->selectSub($this->valueOf($attribute), $code);
                if ($attribute->cast()) {
                    $this->withCasts([$code => $attribute->cast()]);
                }
            } elseif (! array_intersect(['*', $this->model->qualifyColumn('*')], $this->query->columns)) {
                $this->query->addSelect($this->model->qualifyColumn($code));
            }
        }

        return $this;
    }

    /** Adds the texts of the chosen options: $product->color_label is "Red" */
    public function selectLabels(array $codes): static
    {
        $this->selectAllColumnsByDefault();
        foreach ($codes as $code) {
            $attribute = Attribute::find($this->model, $code);
            if (! $attribute->hasOptions) {
                throw new InvalidArgumentException("\"{$code}\" is not an attribute with one option from a list in the database");
            }
            // a left join: an empty value of the store has no label, and must not become the one for all stores
            $label = $this->valueOf($attribute)->select('eav_label.value')
                ->leftJoin('eav_attribute_option_value as eav_label', fn ($join) => $join
                    ->on('eav_label.option_id', '=', 'eav_value.value')
                    ->whereIntegerInRaw('eav_label.store_id', array_unique([0, $this->eavStore])))
                ->orderByDesc('eav_label.store_id');
            $this->query->selectSub($label, $code.'_label');
        }

        return $this;
    }

    /** As where(), but with the code of an attribute */
    public function whereAttribute(string $code, $operator = null, $value = null, string $boolean = 'and'): static
    {
        if (func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }
        $this->query->where($this->attributeColumn($code), $operator, $value, $boolean);

        return $this;
    }

    public function orWhereAttribute(string $code, $operator = null, $value = null): static
    {
        return func_num_args() === 2
            ? $this->whereAttribute($code, '=', $operator, 'or')
            : $this->whereAttribute($code, $operator, $value, 'or');
    }

    public function whereAttributeIn(string $code, $values, string $boolean = 'and', bool $not = false): static
    {
        $this->query->whereIn($this->attributeColumn($code), $values, $boolean, $not);

        return $this;
    }

    public function orderByAttribute(string $code, string $direction = 'asc'): static
    {
        $this->query->orderBy($this->attributeColumn($code), $direction);

        return $this;
    }

    /** A group of conditions, where(fn ($query) => ...), is for the same store */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        $arguments = func_get_args();
        if ($column instanceof Closure && $operator === null) {
            $arguments[0] = function ($query) use ($column) {
                if ($query instanceof self) {
                    $query->eavStore = $this->eavStore;
                }
                $column($query);
            };
        }

        return parent::where(...$arguments);
    }

    private function selectAllColumnsByDefault(): void
    {
        if ($this->query->columns === null) {
            $this->query->select($this->model->qualifyColumn('*'));
        }
    }

    private function attributeColumn(string $code): string|Expression
    {
        $attribute = Attribute::find($this->model, $code);

        return $attribute->isColumn() ? $this->model->qualifyColumn($code) : $this->expression($this->valueOf($attribute));
    }

    private function valueOf(Attribute $attribute): QueryBuilder
    {
        $link = $this->model->getEavLinkColumn();
        $query = $this->getConnection()->table($attribute->table.' as eav_value')->select('eav_value.value')
            ->whereColumn('eav_value.'.$link, $this->model->qualifyColumn($link))
            ->whereIntegerInRaw('eav_value.attribute_id', [$attribute->id]);
        if ($this->model->hasEavStores()) {
            $query->whereIntegerInRaw('eav_value.store_id', array_unique([0, $this->eavStore]))
                ->orderByDesc('eav_value.store_id');
        }

        return $query->limit(1);
    }

    /** All the values in these queries are numbers of ours written into the SQL, so there are no bindings to carry */
    private function expression(QueryBuilder $query): Expression
    {
        return new Expression('('.$query->toSql().')');
    }
}
