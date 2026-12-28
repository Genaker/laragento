<?php

namespace Laragento;

class_alias(Models\CustomerEntity::class, 'Laragento\Customer');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CustomerEntity */
    class Customer extends Models\CustomerEntity
    {
    }
}
