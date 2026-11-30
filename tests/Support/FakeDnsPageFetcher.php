<?php

namespace Tests\Support;

use App\Services\Web\PageFetcher;

/**
 * PageFetcher whose DNS is a fake, so that no test depends on the real DNS (network, records that change):
 * a ".test" name (reserved, RFC 2606) resolves to a public IP, any other name does not resolve and is refused.
 */
class FakeDnsPageFetcher extends PageFetcher
{
    protected function publicIps(string $host): array
    {
        return str_ends_with($host, '.test') ? ['93.184.215.14'] : [];
    }
}
