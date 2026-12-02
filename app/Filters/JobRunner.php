<?php

namespace App\Filters;

use App\Jobs\JobLock;
use App\Jobs\WebJobProcessor;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Throwable;

/**
 * Drives the CI4 Tasks scheduler on web requests when Jobs mode is set to
 * 'web', so due tasks (e.g. jobs_heartbeat) run without relying on an
 * external cron / Task Scheduler process hitting `php spark tasks:run`.
 *
 * Task execution is deferred to a shutdown function so it runs after the
 * response has been sent (CodeIgniter::sendResponse() happens after all
 * after-filters, so it can't be sent early from here). Under PHP-FPM,
 * fastcgi_finish_request() closes the client connection first so task
 * processing happens without the client waiting on it.
 *
 * Where fastcgi_finish_request() does not exist (e.g. Apache mod_php), the
 * client would wait for the run, so a fire-and-forget self-request to
 * jobs_async/process does the work instead, at most once per minute.
 */
class JobRunner implements FilterInterface
{
    private const ASYNC_DISPATCH_CACHE_KEY = 'jobs_async_dispatched';
    private const ASYNC_DISPATCH_TTL_SECONDS = 60;

    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $config = config(OSPOS::class)->settings;

        if (($config['jobs_mode'] ?? 'web') !== 'web') {
            return null;
        }

        $throttleKey = 'job_runner_web_' . date('YmdHi');
        $lockHandle = JobLock::acquire($throttleKey);

        if ($lockHandle === null) {
            return null;
        }

        if (!$this->canFinishRequest()) {
            $this->dispatchAsync($lockHandle);

            return null;
        }

        $processor = WebJobProcessor::fromSettings();

        register_shutdown_function(static function () use ($processor, $lockHandle): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                $processor->run();
            } finally {
                JobLock::release($lockHandle);
            }
        });

        return null;
    }

    protected function canFinishRequest(): bool
    {
        return function_exists('fastcgi_finish_request');
    }

    /**
     * @param resource $lockHandle
     */
    private function dispatchAsync($lockHandle): void
    {
        try {
            $cache = cache();

            if ($cache->get(self::ASYNC_DISPATCH_CACHE_KEY) !== null) {
                return;
            }

            $cache->save(self::ASYNC_DISPATCH_CACHE_KEY, 1, self::ASYNC_DISPATCH_TTL_SECONDS);
            service('asyncJobTrigger')->dispatch();
        } catch (Throwable $e) {
            log_message('error', 'JobRunner async dispatch failed: ' . $e->getMessage());
        } finally {
            JobLock::release($lockHandle);
        }
    }
}
