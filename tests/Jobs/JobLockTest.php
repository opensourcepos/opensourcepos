<?php

namespace Tests\Jobs;

use App\Jobs\JobLock;
use CodeIgniter\Test\CIUnitTestCase;

class JobLockTest extends CIUnitTestCase
{
    private const KEY = 'job_lock_test';

    public function testAcquire_ReturnsNullWhileLockIsHeld(): void
    {
        $first = JobLock::acquire(self::KEY);

        $this->assertNotNull($first);

        try {
            $this->assertNull(JobLock::acquire(self::KEY));
        } finally {
            JobLock::release($first);
        }
    }

    public function testAcquire_SucceedsAgainAfterRelease(): void
    {
        JobLock::release(JobLock::acquire(self::KEY));

        $second = JobLock::acquire(self::KEY);

        $this->assertNotNull($second);
        JobLock::release($second);
    }

    public function testAcquire_LocksAreIndependentPerKey(): void
    {
        $first = JobLock::acquire(self::KEY);
        $second = JobLock::acquire(self::KEY . '_other');

        $this->assertNotNull($second);

        JobLock::release($first);
        JobLock::release($second);
    }

    public function testAcquire_SanitizesKeyForFilename(): void
    {
        $handle = JobLock::acquire('../../escape attempt');

        $this->assertNotNull($handle);
        $this->assertFileExists(WRITEPATH . 'jobs/______escape_attempt.lock');

        JobLock::release($handle);
        @unlink(WRITEPATH . 'jobs/______escape_attempt.lock');
    }

    public function testAcquire_RemovesLockFilesOlderThanOneHour(): void
    {
        $stale = WRITEPATH . 'jobs/job_lock_test_stale.lock';
        touch($stale, time() - 7200);

        JobLock::release(JobLock::acquire(self::KEY));

        $this->assertFileDoesNotExist($stale);
    }
}
