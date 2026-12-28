<?php

namespace Laragento;

class_alias(Models\SalesCreditmemoItem::class, 'Laragento\CreditmemoItem');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesCreditmemoItem */
    class CreditmemoItem extends Models\SalesCreditmemoItem
    {
    }
}
