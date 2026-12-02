<?php

namespace Tests\Filters;

use App\Filters\JobRunner;
use App\Jobs\AsyncJobTrigger;
use App\Jobs\JobLock;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use Tests\Support\OsposConfigFixtureTrait;

class JobRunnerTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    private const CACHE_KEY = 'jobs_async_dispatched';

    private object $trigger;

    protected function setUp(): void
    {
        parent::setUp();

        cache()->delete(self::CACHE_KEY);

        $this->trigger = new class () extends AsyncJobTrigger {
            public int $dispatched = 0;

            public function dispatch(): bool
            {
                $this->dispatched++;

                return true;
            }
        };
        Services::injectMock('asyncJobTrigger', $this->trigger);
    }

    protected function tearDown(): void
    {
        cache()->delete(self::CACHE_KEY);
        Services::reset();

        parent::tearDown();
    }

    private function runFilter(): void
    {
        $filter = new class () extends JobRunner {
            protected function canFinishRequest(): bool
            {
                return false;
            }
        };

        $filter->after($this->createMock(IncomingRequest::class), new Response(config('App')));
    }

    public function testAfter_DispatchesAsyncRequestWhenRequestCannotBeFinishedEarly(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'web']);

        $this->runFilter();

        $this->assertSame(1, $this->trigger->dispatched);
    }

    public function testAfter_DispatchesAtMostOncePerMinute(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'web']);

        $this->runFilter();
        $this->runFilter();
        $this->runFilter();

        $this->assertSame(1, $this->trigger->dispatched);
    }

    public function testAfter_DoesNotDispatchOutsideWebMode(): void
    {
        foreach (['auto', 'manual'] as $mode) {
            $this->injectOsposSettings(['jobs_mode' => $mode]);

            $this->runFilter();
        }

        $this->assertSame(0, $this->trigger->dispatched);
    }

    public function testAfter_DoesNotDispatchWhileMinuteLockIsHeld(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'web']);

        $lock = JobLock::acquire('job_runner_web_' . date('YmdHi'));
        $this->assertNotNull($lock);

        try {
            $this->runFilter();
        } finally {
            JobLock::release($lock);
        }

        $this->assertSame(0, $this->trigger->dispatched);
    }

    public function testAfter_ReleasesMinuteLockAfterDispatching(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'web']);

        $this->runFilter();

        $lock = JobLock::acquire('job_runner_web_' . date('YmdHi'));

        $this->assertNotNull($lock);
        JobLock::release($lock);
    }
}
