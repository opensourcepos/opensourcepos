<?php

namespace Tests\Jobs;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Jobs as JobsConfig;
use Tests\Support\Jobs\BatchProgressTestJob;
use Tests\Support\OsposConfigFixtureTrait;

class BaseOsposJobTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    public function testGetRetryAfter_UsesConfiguredSetting(): void
    {
        $this->injectOsposSettings(['jobs_retry_delay' => '120']);

        $this->assertSame(120, (new BatchProgressTestJob([]))->getRetryAfter());
    }

    public function testGetRetryAfter_AcceptsZeroDelay(): void
    {
        $this->injectOsposSettings(['jobs_retry_delay' => '0']);

        $this->assertSame(0, (new BatchProgressTestJob([]))->getRetryAfter());
    }

    public function testGetRetryAfter_FallsBackToConfigDefault(): void
    {
        $this->injectOsposSettings([]);

        $this->assertSame(config(JobsConfig::class)->retryDelaySeconds, (new BatchProgressTestJob([]))->getRetryAfter());
    }
}
