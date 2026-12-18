<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function tearDown(): void
    {
        // A live-stream test lifts PHP's time cap to the stream's short window,
        // which would otherwise cut off whichever test runs after it.
        @set_time_limit(0);
        parent::tearDown();
    }
}
