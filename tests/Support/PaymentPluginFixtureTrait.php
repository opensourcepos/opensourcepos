<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Libraries\Plugins\PluginLogger;
use App\Models\PaymentTransaction;
use App\Models\PluginConfig;
use Config\Database;
use Config\Services;

/**
 * Shared per-test database hygiene for payment gateway plugin tests.
 *
 * Payment plugins record transactions through the core payment_transactions
 * table and read their enable/state from plugin_config, so every test needs a
 * clean slate for both plus a silenced plugin logger (the base class logs on
 * install/uninstall/refund).
 */
trait PaymentPluginFixtureTrait
{
    protected function setUpPaymentPlugins(array $pluginIds): void
    {
        Services::injectMock('pluginLogger', $this->createStub(PluginLogger::class));

        $this->cleanPaymentState($pluginIds);
    }

    protected function tearDownPaymentPlugins(array $pluginIds): void
    {
        $this->cleanPaymentState($pluginIds);

        Services::resetSingle('pluginLogger');
        Services::resetSingle('pluginManager');
    }

    /**
     * @param list<string> $pluginIds
     */
    protected function cleanPaymentState(array $pluginIds): void
    {
        $db = Database::connect();

        if ($db->tableExists('payment_transactions')) {
            $db->table('payment_transactions')->emptyTable();
        }

        if ($db->tableExists('plugin_config') && $pluginIds !== []) {
            $db->table('plugin_config')->whereIn('plugin_id', $pluginIds)->delete();
        }
    }

    protected function enablePaymentPlugin(string $pluginId): void
    {
        (new PluginConfig())->setValue($pluginId, 'enabled', '1', true);
    }

    /**
     * Insert a transaction row directly so a test can start from a known state
     * (e.g. a completed transaction before exercising refund).
     */
    protected function seedTransaction(
        string $providerId,
        string $transactionId,
        string $status,
        float $amount,
        string $currency = 'USD',
        ?int $saleId = null,
        array $metadata = []
    ): void {
        (new PaymentTransaction())->insert([
            'provider_id'    => $providerId,
            'transaction_id' => $transactionId,
            'status'         => $status,
            'amount'         => $amount,
            'currency'       => $currency,
            'sale_id'        => $saleId,
            'metadata'       => json_encode($metadata),
        ]);
    }

    protected function transactionRow(string $providerId, string $transactionId): ?array
    {
        return (new PaymentTransaction())->getTransaction($transactionId, $providerId);
    }
}