<?php

namespace Laragento;

class_alias(Models\SalesInvoice::class, 'Laragento\Invoice');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesInvoice */
    class Invoice extends Models\SalesInvoice
    {
    }
}
