<?php

namespace Laragento;

class_alias(Models\CatalogProductWebsite::class, 'Laragento\ProductWebsite');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CatalogProductWebsite */
    class ProductWebsite extends Models\CatalogProductWebsite
    {
    }
}
