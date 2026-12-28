<?php

namespace Laragento;

class_alias(Models\EavAttributeSet::class, 'Laragento\AttributeSet');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of EavAttributeSet */
    class AttributeSet extends Models\EavAttributeSet
    {
    }
}
