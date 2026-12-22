<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// Public SumUp webhook. The 'plugins/*/webhook' pattern in app/Config/Filters.php
// exempts this from both the isLoggedIn and csrf filters, so no extra exemption
// is needed here.
$routes->post('plugins/sumup/webhook', '\App\Plugins\SumUpPlugin\Controllers\WebhookController::handle');