<?php

namespace Laragento;

class_alias(Models\CataloginventoryStockItem::class, 'Laragento\StockItem');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CataloginventoryStockItem */
    class StockItem extends Models\CataloginventoryStockItem
    {
    }
}
