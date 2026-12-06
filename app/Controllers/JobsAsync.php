<?php

namespace App\Controllers;

use App\Jobs\AsyncJobTrigger;
use App\Jobs\JobLock;
use App\Jobs\WebJobProcessor;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

/**
 * Target of the web-mode self-request (see AsyncJobTrigger). Deliberately
 * not a Secure_Controller: it is reached without a session and is
 * authenticated by the HMAC token instead of login/CSRF.
 */
class JobsAsync extends BaseController
{
    public function postProcess(): ResponseInterface
    {
        $trigger = service('asyncJobTrigger');

        if (!$trigger->isValidToken($this->request->getHeaderLine(AsyncJobTrigger::TOKEN_HEADER))) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false]);
        }

        if ((config(OSPOS::class)->settings['jobs_mode'] ?? 'web') !== 'web') {
            return $this->response->setStatusCode(409)->setJSON(['success' => false]);
        }

        ignore_user_abort(true);

        $lock = JobLock::acquire('job_runner_async_run');

        if ($lock === null) {
            return $this->response->setStatusCode(202)->setJSON(['success' => true, 'status' => 'busy']);
        }

        try {
            WebJobProcessor::fromSettings()->run();
        } finally {
            JobLock::release($lock);
        }

        return $this->response->setJSON(['success' => true, 'status' => 'processed']);
    }
}
