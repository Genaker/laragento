<?php

namespace Laragento;

class_alias(Models\CatalogCategoryProduct::class, 'Laragento\CategoryProduct');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CatalogCategoryProduct */
    class CategoryProduct extends Models\CatalogCategoryProduct
    {
    }
}
