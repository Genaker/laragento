<?php

namespace Laragento;

class_alias(Models\SalesShipment::class, 'Laragento\Shipment');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesShipment */
    class Shipment extends Models\SalesShipment
    {
    }
}
