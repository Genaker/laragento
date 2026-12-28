<?php

namespace Laragento;

class_alias(Models\SalesShipmentTrack::class, 'Laragento\ShipmentTrack');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesShipmentTrack */
    class ShipmentTrack extends Models\SalesShipmentTrack
    {
    }
}
