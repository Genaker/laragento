<?php

namespace Laragento;

class_alias(Models\SalesPaymentTransaction::class, 'Laragento\PaymentTransaction');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of SalesPaymentTransaction */
    class PaymentTransaction extends Models\SalesPaymentTransaction
    {
    }
}
