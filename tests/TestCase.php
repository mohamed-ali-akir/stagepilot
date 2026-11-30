<?php

namespace Tests;

use App\Services\Web\PageFetcher;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Tests\Support\FakeDnsPageFetcher;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // web pages are faked with Http::fake(), the DNS with this: no test depends on the network
        $this->app->scoped(PageFetcher::class, FakeDnsPageFetcher::class);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
