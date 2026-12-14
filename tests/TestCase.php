<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * No test talks to the outside world: an HTTP call nobody faked fails the test at once. The storefront's
     * revalidate call reached a running web app on :3000 and passed, then broke the whole suite the day none was
     * running (14 Dec 2026, docs/lessons.md). Payments and SMS fake their gateways (Http::fake) as before.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }
}
