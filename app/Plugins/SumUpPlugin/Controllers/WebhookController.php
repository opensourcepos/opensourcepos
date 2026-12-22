<?php

declare(strict_types=1);

namespace App\Plugins\SumUpPlugin\Controllers;

use App\Controllers\Plugins\PaymentWebhookController;

/**
 * Public SumUp webhook endpoint.
 *
 * SumUp POSTs payment lifecycle events here. The route is CSRF-exempt via the
 * plugin webhook pattern in app/Config/Filters.php; payload validation and
 * plugin resolution are handled by the shared base.
 */
class WebhookController extends PaymentWebhookController
{
    protected function pluginId(): string
    {
        return 'sumup';
    }
}