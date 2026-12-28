<?php

namespace Laragento;

class_alias(Models\Review::class, 'Laragento\Review');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of Review */
    class Review extends Models\Review
    {
    }
}
