<?php

namespace Laragento;

class_alias(Models\Catalogrule::class, 'Laragento\PriceRule');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of Catalogrule */
    class PriceRule extends Models\Catalogrule
    {
    }
}
