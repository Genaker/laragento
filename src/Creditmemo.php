<?php

namespace Laragento;

class_alias(Models\SalesCreditmemo::class, 'Laragento\Creditmemo');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesCreditmemo */
    class Creditmemo extends Models\SalesCreditmemo
    {
    }
}
