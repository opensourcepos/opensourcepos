<?php

declare(strict_types=1);

namespace App\Plugins\SumUpPlugin\Tests;

use App\Models\PaymentTransaction;
use App\Plugins\SumUpPlugin\SumUpPlugin;
use CodeIgniter\Test\DatabaseTestTrait;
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

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpPaymentPlugins(['sumup']);
        $this->plugin = new SumUpPlugin();
    }

    protected function tearDown(): void
    {
        $this->tearDownPaymentPlugins(['sumup']);

        parent::tearDown();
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

    public function testInitiatePayment_RecordsPendingTransaction(): void
    {
        $result = $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'chk_1', 'sale_id' => 3]);

        $this->assertTrue($result['success']);
        $this->assertSame('chk_1', $result['transaction_id']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $result['status']);

        $row = $this->transactionRow('sumup', 'chk_1');
        $this->assertNotNull($row);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $row['status']);
        $this->assertSame(3, (int) $row['sale_id']);
    }

    public function testProcessCallback_CompletesOnSuccessEvent(): void
    {
        $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'chk_2']);

        $result = $this->plugin->processCallback([
            'event_type' => 'payment.success',
            'checkout_id' => 'chk_2',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $result['status']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $this->transactionRow('sumup', 'chk_2')['status']);
    }

    public function testProcessCallback_FailsOnFailureEvent(): void
    {
        $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'chk_3']);

        $result = $this->plugin->processCallback([
            'event_type'    => 'payment.failed',
            'checkout_id'   => 'chk_3',
            'error_message' => 'Card declined',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('Card declined', $result['error']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $this->transactionRow('sumup', 'chk_3')['status']);
    }

    public function testProcessCallback_ResolvesClientTransactionIdFromPayload(): void
    {
        $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'chk_5']);

        $result = $this->plugin->processCallback([
            'event_type' => 'payment.success',
            'payload'    => ['client_transaction_id' => 'chk_5'],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $this->transactionRow('sumup', 'chk_5')['status']);
    }

    public function testProcessCallback_DuplicateSuccessDeliveryIsAcknowledged(): void
    {
        $this->plugin->initiatePayment(18.75, 'EUR', ['checkout_reference' => 'chk_6']);

        $event = ['event_type' => 'payment.success', 'checkout_id' => 'chk_6'];

        $this->plugin->processCallback($event);
        $result = $this->plugin->processCallback($event);

        $this->assertTrue($result['success']);
        $this->assertSame(PaymentTransaction::STATUS_COMPLETED, $this->transactionRow('sumup', 'chk_6')['status']);
    }

    public function testProcessCallback_DuplicateFailureDeliveryIsAcknowledged(): void
    {
        $this->seedTransaction('sumup', 'chk_7', PaymentTransaction::STATUS_FAILED, 10.0);

        $result = $this->plugin->processCallback([
            'event_type'    => 'payment.failed',
            'checkout_id'   => 'chk_7',
            'error_message' => 'Card declined',
        ]);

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