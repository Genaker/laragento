<?php

namespace Laragento;

class_alias(Models\EavAttributeOption::class, 'Laragento\AttributeOption');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of EavAttributeOption */
    class AttributeOption extends Models\EavAttributeOption
    {
    }
}
