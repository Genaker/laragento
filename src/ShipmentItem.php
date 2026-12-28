<?php

namespace Laragento;

class_alias(Models\SalesShipmentItem::class, 'Laragento\ShipmentItem');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesShipmentItem */
    class ShipmentItem extends Models\SalesShipmentItem
    {
    }
}
