<?php

// Laravel fills in every setting that is not listed here.
return [
    'name' => 'Feedline',
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://127.0.0.1:8304'),
];
