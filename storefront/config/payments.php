<?php

use Laragento\Payments\AuthorizeNet;
use Laragento\Payments\BankAccount;
use Laragento\Payments\Braintree;
use Laragento\Payments\Flitt;
use Laragento\Payments\PayPal;
use Laragento\Payments\Square;
use Laragento\Payments\Stripe;
use Laragento\Payments\WayForPay;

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
        'square' => ['class' => Square::class, 'title' => 'Card, Apple Pay, Google Pay', 'token' => env('SQUARE_TOKEN'), 'location' => env('SQUARE_LOCATION'),
            'webhook_secret' => env('SQUARE_WEBHOOK_SECRET'), 'test' => env('SQUARE_TEST', true), 'currencies' => [env('SQUARE_CURRENCY', 'USD')]],
        'flitt' => ['class' => Flitt::class, 'title' => 'Card', 'merchant' => env('FLITT_MERCHANT'), 'secret' => env('FLITT_SECRET')],
        // 'domain' only when the store is registered there with another one
        'wayforpay' => ['class' => WayForPay::class, 'title' => 'Card', 'merchant' => env('WAYFORPAY_MERCHANT'), 'secret' => env('WAYFORPAY_SECRET'), 'domain' => env('WAYFORPAY_DOMAIN')],
        // the currency of your main account at Braintree, or 'accounts' => ['USD' => '...', 'EUR' => '...']
        'braintree' => ['class' => Braintree::class, 'title' => 'Card', 'merchant' => env('BRAINTREE_MERCHANT'), 'public_key' => env('BRAINTREE_PUBLIC_KEY'),
            'private_key' => env('BRAINTREE_PRIVATE_KEY'), 'test' => env('BRAINTREE_TEST', true), 'currencies' => [env('BRAINTREE_CURRENCY', 'USD')]],
        'authorizenet' => ['class' => AuthorizeNet::class, 'title' => 'Card', 'login' => env('AUTHORIZENET_LOGIN'), 'key' => env('AUTHORIZENET_KEY'),
            'test' => env('AUTHORIZENET_TEST', true), 'currencies' => [env('AUTHORIZENET_CURRENCY', 'USD')]],
        // the customer gives the routing and the account number, the order is pending, and your own process takes the money
        'bankaccount' => ['class' => BankAccount::class, 'title' => 'Bank account'],
    ],
];
