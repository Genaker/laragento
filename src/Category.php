<?php

namespace Laragento;

class_alias(Models\CatalogCategoryEntity::class, 'Laragento\Category');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CatalogCategoryEntity */
    class Category extends Models\CatalogCategoryEntity
    {
    }
}
