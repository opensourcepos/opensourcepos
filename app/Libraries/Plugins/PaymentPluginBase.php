<?php

declare(strict_types=1);

namespace App\Libraries\Plugins;

use App\Models\PaymentTransaction;

/**
 * Shared base for payment gateway plugins.
 *
 * Extends BasePlugin so providers inherit the plugin system's settings storage
 * (PluginConfig), install/uninstall lifecycle, enable/disable state and logging.
 * On top of that it centralises the payment-transaction bookkeeping that every
 * gateway needs (record, look up, update status, refund, cancel) so individual
 * providers only implement the parts that are genuinely gateway-specific
 * (initiatePayment, processCallback, getPaymentTypes).
 */
abstract class PaymentPluginBase extends BasePlugin implements PaymentPluginInterface
{
    /**
     * A provider is available when it is enabled. Subclasses may narrow this
     * further (e.g. require API credentials) by overriding.
     */
    public function isAvailable(): bool
    {
        return $this->isEnabled();
    }

    /**
     * Record a new transaction. Returns false when the insert fails so callers
     * can surface the error instead of silently continuing.
     */
    protected function logTransaction(
        string $transactionId,
        string $status,
        float $amount,
        string $currency = 'USD',
        ?int $saleId = null,
        array $metadata = []
    ): bool {
        $transactionModel = model(PaymentTransaction::class);

        $data = [
            'provider_id'    => $this->getPluginId(),
            'transaction_id' => $transactionId,
            'status'         => $status,
            'amount'         => $amount,
            'currency'       => $currency,
            'sale_id'        => $saleId,
            'metadata'       => json_encode($metadata),
        ];

        $result = $transactionModel->insert($data);

        if ($result === false) {
            $this->log('error', 'Failed to record payment transaction ' . $transactionId);
            return false;
        }

        return true;
    }

    /**
     * Look up a transaction, always scoped to this provider so a transaction id
     * from one gateway can never resolve to another gateway's row.
     */
    protected function getTransaction(string $transactionId): ?array
    {
        $transactionModel = model(PaymentTransaction::class);

        return $transactionModel
            ->where('transaction_id', $transactionId)
            ->where('provider_id', $this->getPluginId())
            ->first();
    }

    /**
     * Update a transaction's status, optionally merging additional metadata.
     *
     * The existing metadata is decoded defensively: a malformed or empty JSON
     * value degrades to an empty array rather than breaking the merge.
     */
    protected function updateTransactionStatus(string $transactionId, string $status, array $metadata = []): bool
    {
        $transactionModel = model(PaymentTransaction::class);

        $transaction = $transactionModel
            ->where('transaction_id', $transactionId)
            ->where('provider_id', $this->getPluginId())
            ->first();

        if (!$transaction) {
            return false;
        }

        $updateData = ['status' => $status];

        if (!empty($metadata)) {
            $existing = json_decode((string) ($transaction['metadata'] ?? '{}'), true);
            if (!is_array($existing)) {
                $existing = [];
            }
            $updateData['metadata'] = json_encode(array_merge($existing, $metadata));
        }

        return (bool) $transactionModel->update($transaction['id'], $updateData);
    }

    public function getPaymentStatus(string $transactionId): array
    {
        $transaction = $this->getTransaction($transactionId);

        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        return [
            'success'        => true,
            'transaction_id' => $transactionId,
            'status'         => $transaction['status'],
            'amount'         => (float) $transaction['amount'],
            'currency'       => $transaction['currency'],
        ];
    }

    /**
     * Refund a completed transaction.
     *
     * Validates the requested amount against the original transaction amount so
     * a refund can never exceed what was captured, and rejects non-positive
     * amounts.
     */
    public function refund(string $transactionId, float $amount, string $reason = ''): array
    {
        $transaction = $this->getTransaction($transactionId);

        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        if ($transaction['status'] !== PaymentTransaction::STATUS_COMPLETED) {
            return ['success' => false, 'error' => 'Transaction cannot be refunded'];
        }

        if ($amount <= 0.0) {
            return ['success' => false, 'error' => 'Refund amount must be greater than zero'];
        }

        $originalAmount = (float) $transaction['amount'];
        if ($amount > $originalAmount) {
            return [
                'success' => false,
                'error'   => sprintf(
                    'Refund amount %s exceeds original transaction amount %s',
                    number_format($amount, 2, '.', ''),
                    number_format($originalAmount, 2, '.', '')
                ),
            ];
        }

        $this->updateTransactionStatus($transactionId, PaymentTransaction::STATUS_REFUNDED, [
            'refund_amount' => $amount,
            'refund_reason' => $reason,
        ]);

        $this->log('debug', sprintf(
            'Refunded transaction %s amount %s',
            $transactionId,
            number_format($amount, 2, '.', '')
        ));

        return [
            'success'       => true,
            'transaction_id' => $transactionId,
            'status'        => PaymentTransaction::STATUS_REFUNDED,
            'refund_amount' => $amount,
        ];
    }

    public function cancel(string $transactionId): array
    {
        $transaction = $this->getTransaction($transactionId);

        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        if ($transaction['status'] !== PaymentTransaction::STATUS_PENDING) {
            return ['success' => false, 'error' => 'Transaction cannot be cancelled'];
        }

        $this->updateTransactionStatus($transactionId, PaymentTransaction::STATUS_CANCELLED);

        return [
            'success'        => true,
            'transaction_id' => $transactionId,
            'status'         => PaymentTransaction::STATUS_CANCELLED,
        ];
    }

    /**
     * Broadcast a payment lifecycle event through the plugin event system so
     * other plugins can react. Payloads are kept small; callers must not pass
     * full payment bodies here (see CodeRabbit review on log volume).
     */
    protected function fire(string $event, array $data = []): void
    {
        $data['provider'] = $this->getPluginId();
        triggerPluginEvent('payment_' . $event, $data);
    }
}