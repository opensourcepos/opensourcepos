<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->post('plugins/mailchimp/checkMailchimpApiKey', '\App\Plugins\MailchimpPlugin\Controllers\MailchimpController::postCheckMailchimpApiKey');
