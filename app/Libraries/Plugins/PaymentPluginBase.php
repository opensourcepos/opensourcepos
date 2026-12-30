<?php

declare(strict_types=1);

namespace App\Libraries\Plugins;

use App\Models\PaymentTransaction;
use Config\Database;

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
     * Allowed status transitions. Terminal states (failed, refunded,
     * cancelled) are immutable: a redelivered or replayed webhook must not
     * resurrect them or replace them with an earlier payment outcome.
     */
    protected const ALLOWED_TRANSITIONS = [
        PaymentTransaction::STATUS_PENDING    => [
            PaymentTransaction::STATUS_AUTHORIZED,
            PaymentTransaction::STATUS_COMPLETED,
            PaymentTransaction::STATUS_FAILED,
            PaymentTransaction::STATUS_CANCELLED,
        ],
        PaymentTransaction::STATUS_AUTHORIZED => [
            PaymentTransaction::STATUS_COMPLETED,
            PaymentTransaction::STATUS_FAILED,
            PaymentTransaction::STATUS_CANCELLED,
        ],
        PaymentTransaction::STATUS_COMPLETED  => [
            PaymentTransaction::STATUS_REFUNDED,
        ],
        PaymentTransaction::STATUS_FAILED     => [],
        PaymentTransaction::STATUS_REFUNDED   => [],
        PaymentTransaction::STATUS_CANCELLED  => [],
    ];

    /**
     * A provider is available when it is enabled. Subclasses may narrow this
     * further (e.g. require API credentials) by overriding.
     */
    public function isAvailable(): bool
    {
        return $this->isEnabled();
    }

    /**
     * Accept every delivery by default. Providers whose gateway supports
     * signature verification override this (see PaymentPluginInterface).
     */
    public function verifyWebhook(array $data): bool
    {
        return true;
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
     *
     * Transitions are enforced against ALLOWED_TRANSITIONS and applied with a
     * conditional write (WHERE status = the status that was read), so
     * concurrent deliveries cannot both apply the same transition.
     *
     * @return string|false 'updated' when the transition was applied,
     *                      'duplicate' when the transaction is already in the
     *                      requested state (acknowledge without re-firing
     *                      lifecycle events), or false when the write was
     *                      rejected or lost a race.
     */
    protected function updateTransactionStatus(string $transactionId, string $status, array $metadata = []): string|false
    {
        $transactionModel = model(PaymentTransaction::class);

        $transaction = $transactionModel
            ->where('transaction_id', $transactionId)
            ->where('provider_id', $this->getPluginId())
            ->first();

        if (!$transaction) {
            return false;
        }

        $currentStatus = $transaction['status'];

        if ($currentStatus === $status) {
            return 'duplicate';
        }

        $allowed = static::ALLOWED_TRANSITIONS[$currentStatus] ?? [];

        if (!in_array($status, $allowed, true)) {
            $this->log('warning', sprintf(
                'Rejected status transition %s -> %s for transaction %s',
                $currentStatus,
                $status,
                $transactionId
            ));

            return false;
        }

        $db = Database::connect();

        $updateData = [
            'status'     => $status,
            'updated_at' => date($db->dateFormat['datetime']),
        ];

        if (!empty($metadata)) {
            $existing = json_decode((string) ($transaction['metadata'] ?? '{}'), true);
            if (!is_array($existing)) {
                $existing = [];
            }
            $updateData['metadata'] = json_encode(array_merge($existing, $metadata));
        }

        // Conditional write: only applies while the status is still the one we
        // read, so a concurrent delivery that already moved the transaction on
        // cannot be overwritten by a stale transition.
        $updated = $transactionModel->builder()
            ->where('id', $transaction['id'])
            ->where('status', $currentStatus)
            ->update($updateData);

        if ($updated === false) {
            return false;
        }

        if ($db->affectedRows() === 0) {
            return 'duplicate';
        }

        return 'updated';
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
     *
     * Only one refund is allowed per transaction: any refund, full or partial,
     * marks the transaction as refunded and further refunds are rejected.
     * Cumulative partial refunds are not supported.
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

        $result = $this->updateTransactionStatus($transactionId, PaymentTransaction::STATUS_REFUNDED, [
            'refund_amount' => $amount,
            'refund_reason' => $reason,
        ]);

        if ($result === false) {
            return ['success' => false, 'error' => 'Failed to update transaction status'];
        }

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

        $result = $this->updateTransactionStatus($transactionId, PaymentTransaction::STATUS_CANCELLED);

        if ($result === false) {
            return ['success' => false, 'error' => 'Failed to update transaction status'];
        }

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