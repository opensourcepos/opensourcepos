<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// Public PayPal webhook. The 'plugins/*/webhook' pattern in app/Config/Filters.php
// exempts this from both the isLoggedIn and csrf filters, so no extra exemption
// is needed here.
$routes->post('plugins/paypal/webhook', '\App\Plugins\PayPalPlugin\Controllers\WebhookController::handle');