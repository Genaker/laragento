<?php

namespace Laragento\GraphQl\Data;

use Laragento\Modules\Module;

/** What a review is rated by */
class Ratings extends Module
{
    /** @return array<int, array<int, int>> rating => [ID of the option => stars] */
    public function stars(): array
    {
        $found = [];
        foreach ($this->table('rating_option')->orderBy('position')->orderBy('option_id')->get(['option_id', 'rating_id', 'value']) as $row) {
            $found[(int) $row->rating_id][(int) $row->option_id] = (int) $row->value;
        }

        return $found;
    }
}
