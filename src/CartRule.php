<?php

namespace Laragento;

class_alias(Models\Salesrule::class, 'Laragento\CartRule');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of Salesrule */
    class CartRule extends Models\Salesrule
    {
    }
}
