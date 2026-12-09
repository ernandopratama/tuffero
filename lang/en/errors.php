<?php

// Storefront error page copy (17 codes, see errors/partials/stage). The admin area has its own Indonesian text in Vue.
return [
    'home' => 'Back to home',
    'products' => 'Browse products',
    'cart' => 'View cart',
    'reload' => 'Try again',
    'back' => 'Go back',
    'login' => 'Sign in',
    'lookup' => 'Track order',
    'code' => 'Error code :code',
    'retry_in' => 'Try again in :seconds seconds.',

    '404' => [
        'title' => 'Page not found',
        'text' => 'The address you opened does not exist or has moved. Head back to the shop and keep browsing.',
    ],
    '403' => [
        'title' => 'Access denied',
        'text' => 'You do not have permission to open this page.',
    ],
    '419' => [
        'title' => 'Your session has expired',
        'text' => 'This page stayed open for too long and its security token expired. Open the page again, then retry.',
    ],
    '429' => [
        'title' => 'Too many requests',
        'text' => 'Please wait a moment before trying again.',
    ],
    '500' => [
        'title' => 'Something went wrong',
        'text' => 'Sorry, something broke on our side. Please try again in a moment.',
    ],
    '503' => [
        'title' => 'Getting a fresh coat of icing',
        'text' => 'Tuffero is down for a short maintenance break. We will be right back.',
    ],
    '400' => [
        'title' => 'We could not read that request',
        'text' => 'The address or form you sent is incomplete. Reload the page, then try again.',
    ],
    '401' => [
        'title' => 'Please sign in first',
        'text' => 'This page is only for signed-in accounts. Sign in to your account, then open it again.',
    ],
    '402' => [
        'title' => 'Payment is not finished',
        'text' => 'This page opens once your payment is complete. Check your order status.',
    ],
    '405' => [
        'title' => 'This page cannot be opened that way',
        'text' => 'This page cannot be opened straight from its address. Go back and use the buttons on the page.',
    ],
    '408' => [
        'title' => 'The request timed out',
        'text' => 'The page waited too long for an answer. Check your internet connection, then try again.',
    ],
    '409' => [
        'title' => 'This data just changed',
        'text' => 'Someone changed this data while you had it open. Reload to see the latest version.',
    ],
    '410' => [
        'title' => 'This page is gone',
        'text' => 'This page was removed for good. Browse other products in the shop.',
    ],
    '413' => [
        'title' => 'That file is too large',
        'text' => 'The file or data you sent is over the size limit. Make the file smaller, then send it again.',
    ],
    '422' => [
        'title' => 'Some fields need another look',
        'text' => 'We could not process what you sent. Go back, check the fields, then send it again.',
    ],
    '502' => [
        'title' => 'Our server lost its connection',
        'text' => 'Our server is not reachable right now. Try again in a moment.',
    ],
    '504' => [
        'title' => 'Our server is taking too long',
        'text' => 'Our server needs more time than usual. Try again in a moment.',
    ],
];
