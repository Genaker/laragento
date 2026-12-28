<?php

namespace Laragento;

class_alias(Models\Quote::class, 'Laragento\Cart');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of Quote */
    class Cart extends Models\Quote
    {
    }
}
