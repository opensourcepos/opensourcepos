<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// Download is read-only, so a GET is acceptable; emailing changes state and is
// therefore POST-only (and stays behind the CSRF filter).
$routes->get('ubl/download/(:num)', '\App\Plugins\UblPlugin\Controllers\UblController::getUbl/$1');
$routes->post('ubl/email/(:num)', '\App\Plugins\UblPlugin\Controllers\UblController::postEmail/$1');