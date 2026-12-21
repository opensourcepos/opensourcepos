<?php

declare(strict_types=1);

namespace App\Plugins\SumUpPlugin;

use App\Libraries\Plugins\PaymentPluginBase;
use App\Models\PaymentTransaction;

/**
 * SumUp payment gateway plugin.
 *
 * Implemented as a first-class plugin so it is discovered, installed, enabled
 * and configured through PluginManager like every other plugin. Contributes its
 * payment types to the register dropdown and records each transaction through
 * the shared PaymentPluginBase bookkeeping.
 */
class SumUpPlugin extends PaymentPluginBase
{
    public function getPluginId(): string
    {
        return 'sumup';
    }

    public function getPluginName(): string
    {
        return 'SumUp';
    }

    public function getPluginDescription(): string
    {
        return 'Accept card payments using SumUp card reader terminals.';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getPaymentTypes(): array
    {
        return [
            'sumup_card' => 'Card (SumUp)',
        ];
    }

    /**
     * SumUp is driven by the register and inbound webhooks; it does not need to
     * react to any OSPOS events itself.
     */
    public function registerEvents(): void
    {
    }

    public function install(): bool
    {
        $this->log('info', 'Installing SumUp plugin');

        return parent::install();
    }

    public function uninstall(): bool
    {
        $this->log('info', 'Uninstalling SumUp plugin');

        return parent::uninstall();
    }

    public function getConfigView(): ?string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR . 'config';
    }

    public function initiatePayment(float $amount, string $currency, array $options = []): array
    {
        $checkoutReference = $options['checkout_reference'] ?? uniqid('sumup_', true);

        if (!$this->logTransaction(
            $checkoutReference,
            PaymentTransaction::STATUS_PENDING,
            $amount,
            $currency,
            $options['sale_id'] ?? null,
            []
        )) {
            return ['success' => false, 'error' => 'Failed to record payment transaction'];
        }

        $this->fire('initiated', [
            'transaction_id' => $checkoutReference,
            'sale_id'        => $options['sale_id'] ?? null,
            'amount'         => $amount,
        ]);

        return [
            'success'            => true,
            'transaction_id'     => $checkoutReference,
            'status'             => PaymentTransaction::STATUS_PENDING,
            'checkout_reference' => $checkoutReference,
            'amount'             => $amount,
            'currency'           => $currency,
            'message'            => 'Payment initiated. Use SumUp terminal to complete.',
        ];
    }

    public function processCallback(array $data): array
    {
        $eventType  = $data['event_type'] ?? '';
        $checkoutId = $this->resolveCheckoutId($data);

        if (!$checkoutId) {
            return ['success' => false, 'error' => 'Missing checkout ID'];
        }

        $transaction = $this->getTransaction($checkoutId);
        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        switch ($eventType) {
            case 'payment.success':
                $result = $this->updateTransactionStatus($checkoutId, PaymentTransaction::STATUS_COMPLETED, $data);

                if ($result === false) {
                    return ['success' => false, 'error' => 'Failed to update transaction status'];
                }

                if ($result === 'duplicate') {
                    return ['success' => true, 'status' => PaymentTransaction::STATUS_COMPLETED];
                }

                $this->fire('completed', [
                    'transaction_id' => $checkoutId,
                    'sale_id'        => $transaction['sale_id'],
                    'amount'         => $transaction['amount'],
                ]);

                return ['success' => true, 'status' => PaymentTransaction::STATUS_COMPLETED];

            case 'payment.failed':
                $result = $this->updateTransactionStatus($checkoutId, PaymentTransaction::STATUS_FAILED, $data);

                if ($result === false) {
                    return ['success' => false, 'error' => 'Failed to update transaction status'];
                }

                if ($result === 'duplicate') {
                    // The failure is already recorded; acknowledge the redelivery
                    // instead of returning an error that would trigger retries.
                    return ['success' => true, 'status' => PaymentTransaction::STATUS_FAILED];
                }

                $this->fire('failed', [
                    'transaction_id' => $checkoutId,
                    'error'          => $data['error_message'] ?? 'Unknown error',
                ]);

                return ['success' => false, 'status' => PaymentTransaction::STATUS_FAILED, 'error' => $data['error_message'] ?? 'Payment failed'];

            default:
                return ['success' => false, 'error' => "Unknown event type: {$eventType}"];
        }
    }

    /**
     * Resolve the checkout reference a delivery refers to.
     *
     * The stored transaction key is the checkout reference, which SumUp
     * reports as client_transaction_id (top level or nested in the event
     * payload). The event's own id identifies the delivery, not the payment,
     * so it is never used as a transaction key.
     */
    private function resolveCheckoutId(array $data): ?string
    {
        return $data['checkout_id']
            ?? $data['client_transaction_id']
            ?? $data['payload']['client_transaction_id']
            ?? null;
    }
}