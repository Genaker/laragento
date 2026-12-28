<?php

namespace Laragento;

class_alias(Models\SalesOrder::class, 'Laragento\Order');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesOrder */
    class Order extends Models\SalesOrder
    {
    }
}
