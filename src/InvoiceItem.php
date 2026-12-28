<?php

namespace Laragento;

class_alias(Models\SalesInvoiceItem::class, 'Laragento\InvoiceItem');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesInvoiceItem */
    class InvoiceItem extends Models\SalesInvoiceItem
    {
    }
}
