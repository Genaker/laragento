<?php

namespace Laragento;

class_alias(Models\CustomerGroup::class, 'Laragento\CustomerGroup');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CustomerGroup */
    class CustomerGroup extends Models\CustomerGroup
    {
    }
}
