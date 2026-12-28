<?php

namespace Laragento;

class_alias(Models\Store::class, 'Laragento\Store');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of Store */
    class Store extends Models\Store
    {
    }
}
