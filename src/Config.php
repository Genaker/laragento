<?php

namespace Laragento;

class_alias(Models\CoreConfigDatum::class, 'Laragento\Config');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CoreConfigDatum */
    class Config extends Models\CoreConfigDatum
    {
    }
}
