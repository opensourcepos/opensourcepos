<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Jobs extends BaseConfig
{
    public string $mode = 'web';   // auto | web | manual
    public int $webMaxSeconds = 5;
    public int $taskMaxSeconds = 30;
    public int $manualMaxSeconds = 30;
    public int $failedRetentionDays = 30;
    public int $retentionDays = 7;
    public bool $autoPurge = true;
    public int $retryLimit = 3;
    public int $retryDelaySeconds = 60;

    /** Base URL for the web-mode async self-request; empty uses the app base URL. Set when the app is not reachable at its public URL from inside the server (e.g. Docker port mapping). */
    public string $asyncBaseUrl = '';

    /** Core queue names processed by BoundedQueueWorker. */
    public array $coreQueues = ['default', 'imports', 'api'];
}
