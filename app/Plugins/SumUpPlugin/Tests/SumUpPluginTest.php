<?php

declare(strict_types=1);

namespace App\Plugins\SumUpPlugin\Tests;

use App\Models\PaymentTransaction;
use App\Models\PluginConfig;
use App\Plugins\SumUpPlugin\SumUpPlugin;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Exception;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PaymentPluginFixtureTrait;
use Tests\Support\PluginTestCase;

final class SumUpPluginTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use PaymentPluginFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private SumUpPlugin $plugin;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\CodeIgniter\HTTP\CURLRequest
     */
    private \PHPUnit\Framework\MockObject\MockObject $curlMock;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpPaymentPlugins(['sumup']);

        // The SumUp API is reached through Services::curlrequest(); inject a
        // mock so no test performs a real network call.
        $this->curlMock = $this->createMock(CURLRequest::class);
        Services::injectMock('curlrequest', $this->curlMock);

        $this->plugin = new SumUpPlugin();
    }

    protected function tearDown(): void
    {
        $this->tearDownPaymentPlugins(['sumup']);

        Services::resetSingle('curlrequest');

        parent::tearDown();
    }

    private function configureApiKey(string $key = 'sup_sk_test_123'): void
    {
        $this->plugin->saveSettings(['api_key' => $key]);
    }

    private function apiResponse(int $statusCode, mixed $body): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($statusCode);
        $response->method('getBody')->willReturn(is_string($body) ? $body : json_encode($body));

        return $response;
    }

    private function mockApiRequest(callable $handler): void
    {
        $this->curlMock->method('request')->willReturnCallback($handler);
    }

    public function testGetPluginId_ReturnsSumup(): void
    {
        $this->assertSame('sumup', $this->plugin->getPluginId());
    }

    public function testGetPluginName_ReturnsSumUp(): void
    {
        $this->assertSame('SumUp', $this->plugin->getPluginName());
    }

    public function testGetVersion_ReturnsSemanticVersion(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->plugin->getVersion());
    }

    public function testGetPaymentTypes_ContributesCard(): void
    {
        $this->assertSame(['sumup_card' => 'Card (SumUp)'], $this->plugin->getPaymentTypes());
    }

    public function testGetConfigView_PointsAtExistingView(): void
    {
        $this->assertFileExists($this->plugin->getConfigView() . '.php');
    }

    public function testIsAvailable_IsFalseUntilEnabled(): void
    {
        $this->assertFalse($this->plugin->isAvailable());

        $this->enablePaymentPlugin('sumup');

        $this->assertTrue($this->plugin->isAvailable());
    }

    public function testSaveSettings_EncryptsApiKey(): void
    {
        $this->configureApiKey('sup_sk_test_secret');

        $stored = (new PluginConfig())->getValue('sumup', 'api_key');

        $this->assertNotSame('sup_sk_test_secret', $stored);
        $this->assertSame('sup_sk_test_secret', $this->plugin->getApiKey());

        $settings = $this->plugin->getSettings();
        $this->assertSame('', $settings['api_key']);
        $this->assertTrue($settings['api_key_set']);
    }

    public function testSaveSettings_BlankUnchangedKeepsStoredKey(): void
    {
        $this->configureApiKey('sup_sk_test_secret');
        $this->plugin->saveSettings(['api_key' => '', 'api_key_changed' => '0']);

        $this->assertSame('sup_sk_test_secret', $this->plugin->getApiKey());
    }

    public function testSaveSettings_ChangedFlagClearsKey(): void
    {
        $this->configureApiKey('sup_sk_test_secret');
        $this->plugin->saveSettings(['api_key' => '', 'api_key_changed' => '1']);

        $this->assertSame('', $this->plugin->getApiKey());
        $this->assertFalse($this->plugin->getSettings()['api_key_set']);
    }

    public function testInitiatePayment_CreatesHostedCheckout(): void
    {
        $this->configureApiKey();
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, [
            'id'                  => 'chk_1',
            'hosted_checkout_url' => 'https://checkout.sumup.com/pay/abc',
            'status'              => 'PENDING',
        ]));

        $result = $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'ref_1', 'sale_id' => 3]);

        $this->assertTrue($result['success']);
        $this->assertSame('chk_1', $result['transaction_id']);
        $this->assertSame('https://checkout.sumup.com/pay/abc', $result['hosted_checkout_url']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $result['status']);

        $row = $this->transactionRow('sumup', 'chk_1');
        $this->assertNotNull($row);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $row['status']);
        $this->assertSame(3, (int) $row['sale_id']);
    }

    public function testInitiatePayment_SendsBearerAuthAndCheckoutPayload(): void
    {
        $captured = null;

        $this->curlMock->method('request')->willReturnCallback(function ($method, string $url, array $options) use (&$captured): \CodeIgniter\HTTP\ResponseInterface {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return $this->apiResponse(200, ['id' => 'chk_auth', 'hosted_checkout_url' => 'https://checkout.sumup.com/pay/x']);
        });

        $this->configureApiKey('sup_sk_test_abc');
        $this->plugin->initiatePayment(10.0, 'EUR', ['checkout_reference' => 'ref_auth']);

        $this->assertSame('post', $captured['method']);
        $this->assertSame('https://api.sumup.com/v0.1/checkouts', $captured['url']);
        $this->assertSame('Bearer sup_sk_test_abc', $captured['options']['headers']['Authorization']);

        $body = json_decode((string) $captured['options']['body'], true);
        // json_encode() renders 10.0 as "10", so the decoded value is an int;
        // cast back to float to assert on the amount that was sent.
        $this->assertSame(10.0, (float) $body['amount']);
        $this->assertSame('EUR', $body['currency']);
        $this->assertSame('ref_auth', $body['checkout_reference']);
        $this->assertTrue($body['hosted_checkout']['enabled']);
        $this->assertStringContainsString('plugins/sumup/webhook', (string) $body['return_url']);
    }

    public function testInitiatePayment_FailsWithoutApiKey(): void
    {
        // Establish the precondition explicitly rather than relying on the
        // previous test's cleanup, so the test is deterministic on its own.
        (new PluginConfig())->setValue('sumup', 'api_key', '');

        $this->assertSame('', $this->plugin->getApiKey());

        $this->curlMock->expects($this->never())->method('request');

        $result = $this->plugin->initiatePayment(18.75, 'EUR');

        $this->assertFalse($result['success']);
        $this->assertSame('SumUp API key is not configured', $result['error']);
        $this->assertSame([], (new PaymentTransaction())->findAll());
    }

    public function testInitiatePayment_FailsWhenCheckoutCreationFails(): void
    {
        $this->configureApiKey();
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(404, ['error_code' => 'NOT_FOUND', 'message' => 'Resource not found']));

        $result = $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'ref_x']);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('could not be created', (string) $result['error']);
        $this->assertSame([], (new PaymentTransaction())->findAll());
    }

    public function testVerifyWebhook_RejectsMissingId(): void
    {
        $this->curlMock->expects($this->never())->method('request');

        $this->assertFalse($this->plugin->verifyWebhook(['event_type' => 'CHECKOUT_STATUS_CHANGED']));
    }

    public function testVerifyWebhook_RejectsUnknownCheckout(): void
    {
        $this->configureApiKey();
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(404, ['error_code' => 'NOT_FOUND']));

        $this->assertFalse($this->plugin->verifyWebhook(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'nope']));
    }

    public function testVerifyWebhook_AcceptsKnownCheckout(): void
    {
        $this->configureApiKey();
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_2', 'status' => 'PAID']));

        $this->assertTrue($this->plugin->verifyWebhook(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_2']));
    }

    public function testProcessCallback_CompletesOnPaidCheckout(): void
    {
        $this->seedTransaction('sumup', 'chk_2', PaymentTransaction::STATUS_PENDING, 18.75);
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, [
            'id'               => 'chk_2',
            'status'           => 'PAID',
            'transaction_code' => 'TEENSK4W2K',
        ]));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_2']);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $this->transactionRow('sumup', 'chk_2')['status']);

        $metadata = json_decode((string) $this->transactionRow('sumup', 'chk_2')['metadata'], true);
        $this->assertSame('TEENSK4W2K', $metadata['transaction_code']);
    }

    public function testProcessCallback_FailsOnFailedCheckout(): void
    {
        $this->seedTransaction('sumup', 'chk_3', PaymentTransaction::STATUS_PENDING, 18.75);
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_3', 'status' => 'FAILED']));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_3']);

        // The failure is recorded, so the delivery is acknowledged instead of
        // triggering SumUp's retry schedule.
        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $this->transactionRow('sumup', 'chk_3')['status']);
    }

    public function testProcessCallback_CancelsOnExpiredCheckout(): void
    {
        $this->seedTransaction('sumup', 'chk_8', PaymentTransaction::STATUS_PENDING, 18.75);
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_8', 'status' => 'EXPIRED']));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_8']);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_CANCELLED, $this->transactionRow('sumup', 'chk_8')['status']);
    }

    public function testProcessCallback_AcknowledgesPendingCheckout(): void
    {
        $this->seedTransaction('sumup', 'chk_9', PaymentTransaction::STATUS_PENDING, 18.75);
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_9', 'status' => 'PENDING']));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_9']);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $this->transactionRow('sumup', 'chk_9')['status']);
    }

    public function testProcessCallback_IgnoresUnknownEventType(): void
    {
        $this->seedTransaction('sumup', 'chk_10', PaymentTransaction::STATUS_PENDING, 18.75);
        $this->curlMock->expects($this->never())->method('request');

        $result = $this->plugin->processCallback(['event_type' => 'SOMETHING.ELSE', 'id' => 'chk_10']);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $this->transactionRow('sumup', 'chk_10')['status']);
    }

    public function testProcessCallback_ReturnsErrorOnTransportFailure(): void
    {
        $this->seedTransaction('sumup', 'chk_11', PaymentTransaction::STATUS_PENDING, 18.75);
        $this->curlMock->method('request')->willThrowException(new Exception('cURL error 28: Operation timed out'));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_11']);

        $this->assertFalse($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $this->transactionRow('sumup', 'chk_11')['status']);
    }

    public function testProcessCallback_RejectsUnknownTransaction(): void
    {
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_99', 'status' => 'PAID']));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_99']);

        $this->assertFalse($result['success']);
    }

    public function testProcessCallback_DuplicateSuccessDeliveryIsAcknowledged(): void
    {
        $this->seedTransaction('sumup', 'chk_6', PaymentTransaction::STATUS_COMPLETED, 18.75);
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_6', 'status' => 'PAID']));

        $event = ['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_6'];

        $this->assertTrue($this->plugin->processCallback($event)['success']);
        $this->assertTrue($this->plugin->processCallback($event)['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $this->transactionRow('sumup', 'chk_6')['status']);
    }

    public function testProcessCallback_DuplicateFailureDeliveryIsAcknowledged(): void
    {
        $this->seedTransaction('sumup', 'chk_7', PaymentTransaction::STATUS_FAILED, 10.0);
        $this->mockApiRequest(fn (): \CodeIgniter\HTTP\ResponseInterface => $this->apiResponse(200, ['id' => 'chk_7', 'status' => 'FAILED']));

        $result = $this->plugin->processCallback(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_7']);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $this->transactionRow('sumup', 'chk_7')['status']);
    }

    public function testRefund_UsesSharedBaseValidation(): void
    {
        $this->seedTransaction('sumup', 'chk_4', PaymentTransaction::STATUS_COMPLETED, 20.0);

        // Over-refund is rejected by the shared PaymentPluginBase logic.
        $this->assertFalse($this->plugin->refund('chk_4', 25.0)['success']);
        $this->assertTrue($this->plugin->refund('chk_4', 20.0)['success']);
    }
}