<?php

/*
 * Cross-origin requests (CORS): which other websites may read the answers of the API from a visitor's browser.
 *
 * None by default. The Vue module is served by the same site (same origin, CORS does not apply), and a script
 * using a personal token (curl, Python...) is not a browser and ignores CORS. Laravel's default, « * », let any
 * website read the API with a token it would have got hold of.
 *
 * CORS_ALLOWED_ORIGINS: comma-separated origins (https://front.example) for a front end hosted elsewhere.
 * Cookies are never sent to them (supports_credentials stays false): they would need a personal token.
 */
return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'PATCH', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'X-XSRF-TOKEN'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
