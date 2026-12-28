<?php

namespace Laragento;

class_alias(Models\SalesOrderAddress::class, 'Laragento\OrderAddress');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesOrderAddress */
    class OrderAddress extends Models\SalesOrderAddress
    {
    }
}
