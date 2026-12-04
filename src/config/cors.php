<?php

/*
| CORS: بيسمح لواجهات الويب (لوحة المالك / شاشة الكاشير) بالاتصال بالـ API من دومين تاني.
| في الإنتاج ضع دومين الواجهة في .env:  CORS_ALLOWED_ORIGINS=https://app.example.com
| (التوكن في الـ Authorization header فمفيش كوكيز ولا supports_credentials)
*/
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', env(
        'CORS_ALLOWED_ORIGINS',
        'http://localhost:5173,http://localhost:3000,http://127.0.0.1:5173'
    ))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['Content-Disposition'],
    'max_age' => 600,
    'supports_credentials' => false,
];
