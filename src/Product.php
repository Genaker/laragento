<?php

namespace Laragento;

class_alias(Models\CatalogProductEntity::class, 'Laragento\Product');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CatalogProductEntity */
    class Product extends Models\CatalogProductEntity
    {
    }
}
