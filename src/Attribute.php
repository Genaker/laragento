<?php

namespace Laragento;

class_alias(Models\EavAttribute::class, 'Laragento\Attribute');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of EavAttribute */
    class Attribute extends Models\EavAttribute
    {
    }
}
