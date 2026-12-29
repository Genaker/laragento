<?php

use Laragento\Payments\BankAccount;
use Laragento\Payments\Flitt;
use Laragento\Payments\PayPal;
use Laragento\Payments\Stripe;

/*
 * Ways to pay with their keys. Nothing of it is in Magento: it only gets the orders, the invoices and the transactions.
 * One without its keys is not shown. For a new one write a class like these, see README.md.
 */
return [
    // which are on, and in which order
    'on' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMENTS', ''))))),
    // how long an order waits for the money, in minutes; at least 30
    'minutes' => (int) env('PAYMENTS_MINUTES', 60),

    'methods' => [
        'stripe' => ['class' => Stripe::class, 'title' => 'Card, Apple Pay, Google Pay', 'secret' => env('STRIPE_SECRET'), 'webhook_secret' => env('STRIPE_WEBHOOK_SECRET')],
        'paypal' => ['class' => PayPal::class, 'title' => 'PayPal', 'client_id' => env('PAYPAL_CLIENT_ID'), 'secret' => env('PAYPAL_SECRET'), 'test' => env('PAYPAL_TEST', true)],
        'flitt' => ['class' => Flitt::class, 'title' => 'Card', 'merchant' => env('FLITT_MERCHANT'), 'secret' => env('FLITT_SECRET')],
        // the customer gives the routing and the account number, the order is pending, and your own process takes the money
        'bankaccount' => ['class' => BankAccount::class, 'title' => 'Bank account'],
    ],
];
