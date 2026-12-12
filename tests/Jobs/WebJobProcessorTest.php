<?php

namespace Tests\Jobs;

use App\Jobs\WebJobProcessor;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Queue as QueueConfig;
use Config\Services;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\Jobs\SucceedingTestJob;
use Tests\Support\OsposConfigFixtureTrait;

class WebJobProcessorTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use OsposConfigFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        Services::reset();

        $queueConfig = new QueueConfig();
        $queueConfig->jobHandlers = ['success' => SucceedingTestJob::class];
        Factories::injectMock('config', 'Queue', $queueConfig);

        $this->db->table('queue_jobs')->truncate();
        $this->db->table('job_throttles')->truncate();
    }

    protected function tearDown(): void
    {
        Factories::reset('config');
        Services::reset();

        parent::tearDown();
    }

    public function testRun_DrainsPendingCoreQueueJobs(): void
    {
        service('queue')->push('default', 'success', []);
        service('queue')->push('imports', 'success', []);

        (new WebJobProcessor(5, 30))->run();

        $this->assertSame(0, $this->db->table('queue_jobs')->countAllResults());
    }

    public function testRun_StartsNoJobsWhenTimeBudgetIsZero(): void
    {
        service('queue')->push('default', 'success', []);

        (new WebJobProcessor(0, 30))->run();

        $this->assertSame(1, $this->db->table('queue_jobs')->countAllResults());
    }

    public function testFromSettings_UsesConfiguredTimeBudget(): void
    {
        $this->injectOsposSettings(['jobs_web_max_seconds' => '0', 'jobs_task_max_seconds' => '30']);
        service('queue')->push('default', 'success', []);

        WebJobProcessor::fromSettings()->run();

        $this->assertSame(1, $this->db->table('queue_jobs')->countAllResults());
    }

    public function testFromSettings_FallsBackToConfigDefaults(): void
    {
        $this->injectOsposSettings([]);
        service('queue')->push('default', 'success', []);

        WebJobProcessor::fromSettings()->run();

        $this->assertSame(0, $this->db->table('queue_jobs')->countAllResults());
    }
}
