<?php

/*
 * Reverse proxies in front of the site, read by Laravel's TrustProxies middleware.
 * Only a request coming from one of these addresses may set X-Forwarded-For / -Proto / -Host:
 * otherwise anybody could send a fake X-Forwarded-For and get around the limits per IP address
 * (login attempts, demo button, API).
 *
 * TRUSTED_PROXIES: comma-separated IPs or ranges (e.g. 10.0.0.0/8), or * only if every request really
 * goes through a proxy that overwrites these headers. Empty (default): no proxy is trusted, and the
 * IP address of a request is the one that really connected.
 */
return [
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
