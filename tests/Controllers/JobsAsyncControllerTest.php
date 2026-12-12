<?php

namespace Tests\Controllers;

use App\Jobs\AsyncJobTrigger;
use App\Jobs\JobLock;
use CodeIgniter\Config\Factories;
use CodeIgniter\Queue\Entities\QueueJob;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Queue as QueueConfig;
use Config\Services;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\Jobs\SucceedingTestJob;
use Tests\Support\OsposConfigFixtureTrait;

class JobsAsyncControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use OsposConfigFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private string $originalKey;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->originalKey = config('Encryption')->key;
        config('Encryption')->key = bin2hex(random_bytes(32));

        Services::reset();

        $queueConfig = new QueueConfig();
        $queueConfig->jobHandlers = ['success' => SucceedingTestJob::class];
        Factories::injectMock('config', 'Queue', $queueConfig);

        $this->db->table('queue_jobs')->truncate();
    }

    protected function tearDown(): void
    {
        config('Encryption')->key = $this->originalKey;
        Factories::reset('config');
        Services::reset();

        parent::tearDown();
    }

    private function validToken(): string
    {
        return (new AsyncJobTrigger())->token();
    }

    public function testPostProcess_RejectsRequestWithoutToken(): void
    {
        $response = $this->post('/jobs_async/process');

        $response->assertStatus(403);
    }

    public function testPostProcess_RejectsInvalidToken(): void
    {
        $response = $this->withHeaders([AsyncJobTrigger::TOKEN_HEADER => 'not-a-valid-token'])->post('/jobs_async/process');

        $response->assertStatus(403);
    }

    public function testPostProcess_RejectsWhenModeIsNotWeb(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'manual']);

        $response = $this->withHeaders([AsyncJobTrigger::TOKEN_HEADER => $this->validToken()])->post('/jobs_async/process');

        $response->assertStatus(409);
    }

    public function testPostProcess_DrainsQueuedJobsWithValidToken(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'web', 'jobs_web_max_seconds' => '5', 'jobs_task_max_seconds' => '30']);
        service('queue')->push('default', 'success', []);

        $response = $this->withHeaders([AsyncJobTrigger::TOKEN_HEADER => $this->validToken()])->post('/jobs_async/process');

        $response->assertStatus(200);
        $this->assertSame('processed', json_decode($response->getJSON(), true)['status']);
        $this->assertSame(0, $this->db->table('queue_jobs')->countAllResults());
    }

    public function testPostProcess_ReportsBusyAndLeavesJobsWhenAnotherRunHoldsTheLock(): void
    {
        $this->injectOsposSettings(['jobs_mode' => 'web']);
        service('queue')->push('default', 'success', []);

        $lock = JobLock::acquire('job_runner_async_run');
        $this->assertNotNull($lock);

        try {
            $response = $this->withHeaders([AsyncJobTrigger::TOKEN_HEADER => $this->validToken()])->post('/jobs_async/process');
        } finally {
            JobLock::release($lock);
        }

        $response->assertStatus(202);
        $this->assertSame('busy', json_decode($response->getJSON(), true)['status']);
        $this->assertSame(1, $this->db->table('queue_jobs')->countAllResults());
    }
}
