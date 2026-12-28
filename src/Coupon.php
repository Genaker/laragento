<?php

namespace Laragento;

class_alias(Models\SalesruleCoupon::class, 'Laragento\Coupon');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesruleCoupon */
    class Coupon extends Models\SalesruleCoupon
    {
    }
}
