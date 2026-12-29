<?php

return [
    // recaptcha (Google, version 2 with the checkbox) or turnstile (Cloudflare); empty is the first one that has both keys. Without keys there is no check
    'use' => env('CAPTCHA'),
    // login, register, forgot, contact, review, order (an order without an account), checkout
    'forms' => array_values(array_filter(array_map('trim', explode(',', (string) env('CAPTCHA_FORMS', 'login,register,forgot,contact,review,order'))))),
    'services' => [
        'recaptcha' => [
            'key' => env('RECAPTCHA_SITE_KEY'),
            'secret' => env('RECAPTCHA_SECRET'),
            'script' => 'https://www.google.com/recaptcha/api.js',
            'check' => 'https://www.google.com/recaptcha/api/siteverify',
            'field' => 'g-recaptcha-response',
            'object' => 'grecaptcha',
        ],
        'turnstile' => [
            'key' => env('TURNSTILE_SITE_KEY'),
            'secret' => env('TURNSTILE_SECRET'),
            'script' => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
            'check' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            'field' => 'cf-turnstile-response',
            'object' => 'turnstile',
        ],
    ],
];
