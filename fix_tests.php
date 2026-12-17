<?php
$content = file_get_contents('tests/Controllers/SalesControllerTest.php');

// Update testGetDeletePaymentIsBlocked
$content = str_replace(
    '        $response = $this->get(\'/sales/deletePayment/\' . $paymentId);
        
        // Should return 405 Method Not Allowed or 404 Not Found
        $this->assertTrue(
            $response->getStatusCode() >= 400,
            \'GET request should be blocked\'
        );',
    '        try {
            $response = $this->get(\'/sales/deletePayment/\' . $paymentId);
            $this->fail(\'GET request should be blocked but succeeded\');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertTrue(true);
        }',
    $content
);

// Update testGetDeleteItemIsBlocked
$content = str_replace(
    '        $response = $this->get(\'/sales/deleteItem/1\');
        
        // Should return 405 Method Not Allowed or 404 Not Found
        $this->assertTrue(
            $response->getStatusCode() >= 400,
            \'GET request should be blocked\'
        );',
    '        try {
            $response = $this->get(\'/sales/deleteItem/1\');
            $this->fail(\'GET request should be blocked but succeeded\');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertTrue(true);
        }',
    $content
);

// Update testGetRemoveCustomerIsBlocked
$content = str_replace(
    '        $response = $this->get(\'/sales/removeCustomer\');
        
        // Should return 405 Method Not Allowed or 404 Not Found
        $this->assertTrue(
            $response->getStatusCode() >= 400,
            \'GET request should be blocked\'
        );',
    '        try {
            $response = $this->get(\'/sales/removeCustomer\');
            $this->fail(\'GET request should be blocked but succeeded\');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertTrue(true);
        }',
    $content
);

// Update testGetDiscardSuspendedSaleIsBlocked
$content = str_replace(
    '        $response = $this->get(\'/sales/discardSuspendedSale\');
        
        // Should return 405 Method Not Allowed or 404 Not Found
        $this->assertTrue(
            $response->getStatusCode() >= 400,
            \'GET request should be blocked\'
        );',
    '        try {
            $response = $this->get(\'/sales/discardSuspendedSale\');
            $this->fail(\'GET request should be blocked but succeeded\');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertTrue(true);
        }',
    $content
);

file_put_contents('tests/Controllers/SalesControllerTest.php', $content);
echo "Tests updated\n";
