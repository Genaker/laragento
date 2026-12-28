<?php

namespace Laragento;

class_alias(Models\SalesOrderStatusHistory::class, 'Laragento\OrderStatusHistory');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesOrderStatusHistory */
    class OrderStatusHistory extends Models\SalesOrderStatusHistory
    {
    }
}
