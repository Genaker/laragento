<?php

namespace Laragento;

class_alias(Models\CatalogProductIndexPrice::class, 'Laragento\ProductPrice');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CatalogProductIndexPrice */
    class ProductPrice extends Models\CatalogProductIndexPrice
    {
    }
}
