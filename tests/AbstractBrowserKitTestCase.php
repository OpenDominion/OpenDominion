<?php

namespace OpenDominion\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\BrowserKitTesting\TestCase;
use Mockery;
use Notification;
use OpenDominion\Tests\Traits\CreatesApplication;
use OpenDominion\Tests\Traits\CreatesData;

abstract class AbstractBrowserKitTestCase extends TestCase
{
    use CreatesApplication;
    use CreatesData;

    /**
     * Roll back everything each test writes, matching AbstractTestCase, so
     * subclasses can't leave rounds, users and dominions behind by forgetting
     * to add the trait themselves.
     */
    use DatabaseTransactions;

    /**
     * The base URL of the application.
     *
     * @var string
     */
    protected $baseUrl = 'http://localhost';

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('honeypot.enabled', false);
        config()->set('turnstile.enabled', false);

//        Bus::fake();
//        Event::fake();
//        Mail::fake();
        Notification::fake();
//        Queue::fake();
    }

    /**
     * Clean up after each test to prevent memory leaks
     */
    protected function tearDown(): void
    {
        // Close all Mockery mocks to free memory
        Mockery::close();

        parent::tearDown();

        // Force garbage collection to reclaim memory
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }
}
