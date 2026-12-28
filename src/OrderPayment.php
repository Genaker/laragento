<?php

namespace Laragento;

class_alias(Models\SalesOrderPayment::class, 'Laragento\OrderPayment');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesOrderPayment */
    class OrderPayment extends Models\SalesOrderPayment
    {
    }
}
