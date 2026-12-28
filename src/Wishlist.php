<?php

namespace Laragento;

class_alias(Models\Wishlist::class, 'Laragento\Wishlist');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of Wishlist */
    class Wishlist extends Models\Wishlist
    {
    }
}
