<?php

namespace Laragento\Concerns;

/**
 * For tables whose primary key has several columns. Eloquent knows only one, so without this
 * save() and delete() of a loaded row look for the column "id" that Magento does not have.
 *
 * The model has $compositeKey with the names of the columns. find() is not possible, use where().
 */
trait HasCompositeKey
{
    protected function setKeysForSaveQuery($query)
    {
        foreach ($this->compositeKey as $column) {
            // the value the row has in the database, also when it is changed in the model
            $query->where($column, '=', $this->original[$column] ?? $this->getAttribute($column));
        }

        return $query;
    }

    protected function setKeysForSelectQuery($query)
    {
        return $this->setKeysForSaveQuery($query);
    }
}
