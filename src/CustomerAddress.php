<?php

namespace Laragento;

class_alias(Models\CustomerAddressEntity::class, 'Laragento\CustomerAddress');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CustomerAddressEntity */
    class CustomerAddress extends Models\CustomerAddressEntity
    {
    }
}
