<?php

declare(strict_types=1);

namespace App\Plugins\PayPalPlugin;

use App\Libraries\Plugins\PaymentPluginBase;
use App\Models\PaymentTransaction;
use Config\Services;
use Exception;

/**
 * PayPal payment gateway plugin.
 *
 * Implemented as a first-class plugin so it is discovered, installed, enabled
 * and configured through PluginManager like every other plugin. Contributes its
 * payment types to the register dropdown and records each transaction through
 * the shared PaymentPluginBase bookkeeping.
 */
class PayPalPlugin extends PaymentPluginBase
{
    public function getPluginId(): string
    {
        return 'paypal';
    }

    public function getPluginName(): string
    {
        return 'PayPal';
    }

    public function getPluginDescription(): string
    {
        return 'Accept payments using PayPal (Zettle) card reader terminals and QR code payments.';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getPaymentTypes(): array
    {
        return [
            'paypal_card' => 'Card (PayPal/Zettle)',
            'paypal_qr'   => 'PayPal QR',
        ];
    }

    /**
     * PayPal is driven by the register and inbound webhooks; it does not need to
     * react to any OSPOS events itself.
     */
    public function registerEvents(): void
    {
    }

    public function install(): bool
    {
        $this->log('info', 'Installing PayPal plugin');

        return parent::install();
    }

    public function uninstall(): bool
    {
        $this->log('info', 'Uninstalling PayPal plugin');

        return parent::uninstall();
    }

    public function getConfigView(): ?string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR . 'config';
    }

    /**
     * Never expose the stored secret: the config form only needs to know
     * whether one is set.
     */
    public function getSettings(): array
    {
        $settings             = parent::getSettings();
        $settings['client_secret']     = '';
        $settings['client_secret_set'] = $this->getClientSecret() !== '';

        return $settings;
    }

    /**
     * Encrypt the client secret before it reaches PluginConfig, so the stored
     * configuration never retains the plaintext secret. An unchanged blank
     * field keeps the stored secret; sending a value replaces it, and an
     * explicit client_secret_changed flag clears it.
     */
    public function saveSettings(array $settings): bool
    {
        $normalized = [];

        foreach ($settings as $key => $value) {
            if ($key === 'client_secret_changed') {
                continue;
            }

            if ($key === 'client_secret') {
                $rawSecret = (string) $value;

                if ($rawSecret !== '') {
                    $normalized['client_secret'] = base64_encode(Services::encrypter()->encrypt($rawSecret));
                } elseif ((string) ($settings['client_secret_changed'] ?? '') === '1') {
                    $normalized['client_secret'] = '';
                }

                continue;
            }

            $normalized[$key] = is_array($value) || is_object($value) ? json_encode($value) : (string) $value;
        }

        return $normalized === [] || parent::saveSettings($normalized);
    }

    /**
     * Decrypt the stored client secret for provider use. Returns '' when no
     * secret is stored or the stored value cannot be decrypted.
     */
    public function getClientSecret(): string
    {
        $stored = (string) $this->getSetting('client_secret', '');

        if ($stored === '') {
            return '';
        }

        try {
            $decoded = base64_decode($stored, true);

            if ($decoded !== false) {
                return Services::encrypter()->decrypt($decoded);
            }
        } catch (Exception) {
        }

        $this->log('error', 'Stored PayPal client secret could not be decrypted');

        return '';
    }

    public function initiatePayment(float $amount, string $currency, array $options = []): array
    {
        $orderId     = $options['order_id'] ?? uniqid('paypal_', true);
        $paymentType = $options['payment_type'] ?? 'paypal_card';

        if (!$this->logTransaction(
            $orderId,
            PaymentTransaction::STATUS_PENDING,
            $amount,
            $currency,
            $options['sale_id'] ?? null,
            ['payment_type' => $paymentType]
        )) {
            return ['success' => false, 'error' => 'Failed to record payment transaction'];
        }

        $this->fire('initiated', [
            'transaction_id' => $orderId,
            'sale_id'        => $options['sale_id'] ?? null,
            'amount'         => $amount,
            'payment_type'   => $paymentType,
        ]);

        return [
            'success'        => true,
            'transaction_id' => $orderId,
            'status'         => PaymentTransaction::STATUS_PENDING,
            'order_id'       => $orderId,
            'amount'         => $amount,
            'currency'       => $currency,
            'payment_type'   => $paymentType,
            'message'        => $paymentType === 'paypal_qr'
                ? 'Payment initiated. Customer can scan QR code to complete payment.'
                : 'Payment initiated. Use PayPal Zettle terminal to complete.',
        ];
    }

    public function processCallback(array $data): array
    {
        $eventType = $data['event_type'] ?? '';
        $orderId   = $this->resolveOrderId($eventType, $data);

        if (!$orderId) {
            return ['success' => false, 'error' => 'Missing order ID'];
        }

        $transaction = $this->getTransaction($orderId);
        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        switch ($eventType) {
            case 'CHECKOUT.ORDER.APPROVED':
                // Approval authorizes the order; funds are captured by a
                // subsequent PAYMENT.CAPTURE.* event. Marking the transaction
                // completed here would report money as captured before it is.
                $result = $this->updateTransactionStatus($orderId, PaymentTransaction::STATUS_AUTHORIZED, $data);

                if ($result === false) {
                    return ['success' => false, 'error' => 'Failed to update transaction status'];
                }

                return ['success' => true, 'status' => PaymentTransaction::STATUS_AUTHORIZED];

            case 'PAYMENT.CAPTURE.COMPLETED':
                $metadata = $data;

                // Capture resources carry the capture ID in resource.id; keep it
                // separately so the order ID stays the transaction key.
                $captureId = $data['resource']['id'] ?? null;
                if ($captureId !== null) {
                    $metadata['capture_id'] = $captureId;
                }

                $result = $this->updateTransactionStatus($orderId, PaymentTransaction::STATUS_COMPLETED, $metadata);

                if ($result === false) {
                    return ['success' => false, 'error' => 'Failed to update transaction status'];
                }

                if ($result === 'duplicate') {
                    return ['success' => true, 'status' => PaymentTransaction::STATUS_COMPLETED];
                }

                $this->fire('completed', [
                    'transaction_id' => $orderId,
                    'sale_id'        => $transaction['sale_id'],
                    'amount'         => $transaction['amount'],
                ]);

                return ['success' => true, 'status' => PaymentTransaction::STATUS_COMPLETED];

            case 'PAYMENT.CAPTURE.DENIED':
            case 'PAYMENT.CAPTURE.DECLINED':
                $result = $this->updateTransactionStatus($orderId, PaymentTransaction::STATUS_FAILED, $data);

                if ($result === false) {
                    return ['success' => false, 'error' => 'Failed to update transaction status'];
                }

                if ($result === 'duplicate') {
                    // The failure is already recorded; acknowledge the redelivery
                    // instead of returning an error that would trigger retries.
                    return ['success' => true, 'status' => PaymentTransaction::STATUS_FAILED];
                }

                $this->fire('failed', [
                    'transaction_id' => $orderId,
                    'error'          => $data['resource']['status_details'] ?? 'Payment declined',
                ]);

                return ['success' => false, 'status' => PaymentTransaction::STATUS_FAILED, 'error' => 'Payment declined'];

            default:
                return ['success' => false, 'error' => "Unknown event type: {$eventType}"];
        }
    }

    /**
     * Resolve the order ID a delivery refers to.
     *
     * The stored transaction key is the order ID. Capture events carry the
     * capture ID in resource.id, with the order they belong to in
     * supplementary_data.related_ids.order_id, so those events must resolve
     * the related order ID instead. Other event types keep using resource.id.
     */
    private function resolveOrderId(string $eventType, array $data): ?string
    {
        if (str_starts_with($eventType, 'PAYMENT.CAPTURE.')) {
            return $data['resource']['supplementary_data']['related_ids']['order_id']
                ?? $data['order_id']
                ?? $data['resource']['id']
                ?? null;
        }

        return $data['resource']['id'] ?? $data['order_id'] ?? null;
    }
}