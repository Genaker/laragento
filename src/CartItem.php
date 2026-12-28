<?php

namespace Laragento;

class_alias(Models\QuoteItem::class, 'Laragento\CartItem');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of QuoteItem */
    class CartItem extends Models\QuoteItem
    {
    }
}
