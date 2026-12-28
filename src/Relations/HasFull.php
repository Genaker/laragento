<?php

namespace Laragento\Relations;

use Illuminate\Database\Eloquent\Builder;

/** Order::full()->find(1) is Order::with() of everything that belongs to it; the model has the list in $full */
trait HasFull
{
    public function scopeFull(Builder $query): Builder
    {
        return $query->with($this->full);
    }
}
