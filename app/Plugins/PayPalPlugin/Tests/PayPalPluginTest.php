<?php

declare(strict_types=1);

namespace App\Plugins\PayPalPlugin\Tests;

use App\Models\PaymentTransaction;
use App\Plugins\PayPalPlugin\PayPalPlugin;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PaymentPluginFixtureTrait;
use Tests\Support\PluginTestCase;

final class PayPalPluginTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use PaymentPluginFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private PayPalPlugin $plugin;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpPaymentPlugins(['paypal']);
        $this->plugin = new PayPalPlugin();
    }

    protected function tearDown(): void
    {
        $this->tearDownPaymentPlugins(['paypal']);

        parent::tearDown();
    }

    public function testGetPluginId_ReturnsPaypal(): void
    {
        $this->assertSame('paypal', $this->plugin->getPluginId());
    }

    public function testGetPluginName_ReturnsPayPal(): void
    {
        $this->assertSame('PayPal', $this->plugin->getPluginName());
    }

    public function testGetVersion_ReturnsSemanticVersion(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->plugin->getVersion());
    }

    public function testGetPaymentTypes_ContributesCardAndQr(): void
    {
        $this->assertSame(
            ['paypal_card' => 'Card (PayPal/Zettle)', 'paypal_qr' => 'PayPal QR'],
            $this->plugin->getPaymentTypes()
        );
    }

    public function testGetConfigView_PointsAtExistingView(): void
    {
        $this->assertFileExists($this->plugin->getConfigView() . '.php');
    }

    public function testIsAvailable_IsFalseUntilEnabled(): void
    {
        $this->assertFalse($this->plugin->isAvailable());

        $this->enablePaymentPlugin('paypal');

        $this->assertTrue($this->plugin->isAvailable());
    }

    public function testInitiatePayment_RecordsPendingTransaction(): void
    {
        $result = $this->plugin->initiatePayment(25.50, 'USD', ['order_id' => 'ord_1', 'sale_id' => 7]);

        $this->assertTrue($result['success']);
        $this->assertSame('ord_1', $result['transaction_id']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $result['status']);

        $row = $this->transactionRow('paypal', 'ord_1');
        $this->assertNotNull($row);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $row['status']);
        $this->assertSame(7, (int) $row['sale_id']);
    }

    public function testGetPaymentStatus_ReturnsStoredStatus(): void
    {
        $this->seedTransaction('paypal', 'ord_2', PaymentTransaction::STATUS_COMPLETED, 10.0);

        $result = $this->plugin->getPaymentStatus('ord_2');

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $result['status']);
        $this->assertSame(10.0, $result['amount']);
    }

    public function testGetPaymentStatus_ReturnsErrorForUnknownTransaction(): void
    {
        $result = $this->plugin->getPaymentStatus('nope');

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('error', $result);
    }

    public function testGetTransaction_IsScopedToProvider(): void
    {
        $this->seedTransaction('paypal', 'shared_id', PaymentTransaction::STATUS_PENDING, 5.0);

        // A different provider must not resolve the same transaction id.
        $this->assertNull($this->transactionRow('sumup', 'shared_id'));
        $this->assertNotNull($this->transactionRow('paypal', 'shared_id'));
    }

    public function testRefund_RejectsTransactionThatIsNotCompleted(): void
    {
        $this->seedTransaction('paypal', 'ord_3', PaymentTransaction::STATUS_PENDING, 10.0);

        $result = $this->plugin->refund('ord_3', 5.0);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('cannot be refunded', (string) $result['error']);
    }

    public function testRefund_RejectsNonPositiveAmount(): void
    {
        $this->seedTransaction('paypal', 'ord_4', PaymentTransaction::STATUS_COMPLETED, 10.0);

        $this->assertFalse($this->plugin->refund('ord_4', 0.0)['success']);
        $this->assertFalse($this->plugin->refund('ord_4', -5.0)['success']);
    }

    public function testRefund_RejectsAmountAboveOriginal(): void
    {
        $this->seedTransaction('paypal', 'ord_5', PaymentTransaction::STATUS_COMPLETED, 10.0);

        $result = $this->plugin->refund('ord_5', 10.01);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('exceeds original', (string) $result['error']);
    }

    public function testRefund_SucceedsAndMarksRefunded(): void
    {
        $this->seedTransaction('paypal', 'ord_6', PaymentTransaction::STATUS_COMPLETED, 10.0);

        $result = $this->plugin->refund('ord_6', 4.0, 'customer request');

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_REFUNDED, $result['status']);
        $this->assertSame(4.0, $result['refund_amount']);

        $row = $this->transactionRow('paypal', 'ord_6');
        $this->assertSame(PaymentTransaction::STATUS_REFUNDED, $row['status']);
        $this->assertSame('customer request', json_decode((string) $row['metadata'], true)['refund_reason']);
    }

    public function testCancel_RejectsTransactionThatIsNotPending(): void
    {
        $this->seedTransaction('paypal', 'ord_7', PaymentTransaction::STATUS_COMPLETED, 10.0);

        $result = $this->plugin->cancel('ord_7');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('cannot be cancelled', (string) $result['error']);
    }

    public function testCancel_SucceedsAndMarksCancelled(): void
    {
        $this->seedTransaction('paypal', 'ord_8', PaymentTransaction::STATUS_PENDING, 10.0);

        $result = $this->plugin->cancel('ord_8');

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_CANCELLED, $result['status']);
        $this->assertSame(PaymentTransaction::STATUS_CANCELLED, $this->transactionRow('paypal', 'ord_8')['status']);
    }

    public function testProcessCallback_ApprovedEventAuthorizesWithoutCompleting(): void
    {
        $this->plugin->initiatePayment(12.0, 'USD', ['order_id' => 'ord_9']);

        $result = $this->plugin->processCallback([
            'event_type' => 'CHECKOUT.ORDER.APPROVED',
            'resource'   => ['id' => 'ord_9'],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $result['status']);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $this->transactionRow('paypal', 'ord_9')['status']);
    }

    public function testProcessCallback_CaptureCompletedEventCompletesTransaction(): void
    {
        $this->plugin->initiatePayment(12.0, 'USD', ['order_id' => 'ord_12']);

        $result = $this->plugin->processCallback([
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource'   => [
                'id'                  => 'cap_1',
                'supplementary_data' => ['related_ids' => ['order_id' => 'ord_12']],
            ],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $result['status']);

        $row = $this->transactionRow('paypal', 'ord_12');
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $row['status']);
        $this->assertSame('cap_1', json_decode((string) $row['metadata'], true)['capture_id']);
    }

    public function testProcessCallback_DuplicateCaptureDeliveryIsAcknowledged(): void
    {
        $this->plugin->initiatePayment(12.0, 'USD', ['order_id' => 'ord_13']);

        $event = [
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource'   => [
                'id'                  => 'cap_2',
                'supplementary_data' => ['related_ids' => ['order_id' => 'ord_13']],
            ],
        ];

        $this->plugin->processCallback($event);
        $result = $this->plugin->processCallback($event);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $this->transactionRow('paypal', 'ord_13')['status']);
    }

    public function testProcessCallback_CaptureEventDoesNotOverwriteRefundedTransaction(): void
    {
        $this->seedTransaction('paypal', 'ord_14', PaymentTransaction::STATUS_REFUNDED, 10.0);

        $result = $this->plugin->processCallback([
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource'   => [
                'id'                  => 'cap_3',
                'supplementary_data' => ['related_ids' => ['order_id' => 'ord_14']],
            ],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_REFUNDED, $this->transactionRow('paypal', 'ord_14')['status']);
    }

    public function testProcessCallback_DuplicateDeclinedDeliveryIsAcknowledged(): void
    {
        $this->seedTransaction('paypal', 'ord_15', PaymentTransaction::STATUS_FAILED, 10.0);

        $result = $this->plugin->processCallback([
            'event_type' => 'PAYMENT.CAPTURE.DECLINED',
            'resource'   => ['id' => 'ord_15'],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $this->transactionRow('paypal', 'ord_15')['status']);
    }

    public function testProcessCallback_FailsOnDeniedEvent(): void
    {
        $this->plugin->initiatePayment(12.0, 'USD', ['order_id' => 'ord_10']);

        $result = $this->plugin->processCallback([
            'event_type' => 'PAYMENT.CAPTURE.DECLINED',
            'resource'   => ['id' => 'ord_10'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $this->transactionRow('paypal', 'ord_10')['status']);
    }

    public function testProcessCallback_RejectsUnknownEventAndMissingOrder(): void
    {
        $this->plugin->initiatePayment(12.0, 'USD', ['order_id' => 'ord_11']);

        $this->assertFalse($this->plugin->processCallback(['event_type' => 'SOMETHING.ELSE'])['success']);
        $this->assertFalse($this->plugin->processCallback(['event_type' => 'CHECKOUT.ORDER.APPROVED'])['success']);
    }
}