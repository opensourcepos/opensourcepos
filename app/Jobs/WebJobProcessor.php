<?php

namespace App\Jobs;

use App\Filters\BoundedTaskRunner;
use Config\Jobs;
use Config\OSPOS;
use Config\Tasks;
use Throwable;

/**
 * One deadline-bounded pass of the scheduler followed by the core queues,
 * used by every web-mode trigger (the request-hook shutdown path and the
 * async self-request endpoint).
 */
class WebJobProcessor
{
    public function __construct(
        private readonly int $maxSeconds,
        private readonly int $taskMaxSeconds,
    ) {
    }

    public static function fromSettings(): self
    {
        $settings = config(OSPOS::class)->settings;

        return new self(
            (int)($settings['jobs_web_max_seconds'] ?? config(Jobs::class)->webMaxSeconds),
            (int)($settings['jobs_task_max_seconds'] ?? config(Jobs::class)->taskMaxSeconds),
        );
    }

    public function run(): void
    {
        $start = microtime(true);

        try {
            config(Tasks::class)->init(service('scheduler'));

            $deadline = $start + $this->maxSeconds;

            if (microtime(true) - $start < $this->maxSeconds) {
                (new BoundedTaskRunner($deadline, $this->taskMaxSeconds))->run();
            }

            if (microtime(true) < $deadline) {
                (new BoundedQueueWorker(config(Jobs::class)->coreQueues, $deadline))->run();
            }
        } catch (Throwable $e) {
            log_message('error', 'Web job processing failed: ' . $e->getMessage());
        }
    }
}
