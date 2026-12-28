<?php

namespace Laragento;

class_alias(Models\SalesOrderItem::class, 'Laragento\OrderItem');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesOrderItem */
    class OrderItem extends Models\SalesOrderItem
    {
    }
}
