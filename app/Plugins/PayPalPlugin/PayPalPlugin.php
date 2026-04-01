<?php

declare(strict_types=1);

namespace App\Plugins\PayPalPlugin;

use App\Libraries\Plugins\PaymentPluginBase;
use App\Models\PaymentTransaction;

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

    public function initiatePayment(float $amount, string $currency, array $options = []): array
    {
        $orderId     = $options['order_id'] ?? uniqid('paypal_', true);
        $paymentType = $options['payment_type'] ?? 'paypal_card';

        $this->logTransaction(
            $orderId,
            PaymentTransaction::STATUS_PENDING,
            $amount,
            $currency,
            $options['sale_id'] ?? null,
            ['payment_type' => $paymentType]
        );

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
        $orderId   = $data['resource']['id'] ?? $data['order_id'] ?? null;

        if (!$orderId) {
            return ['success' => false, 'error' => 'Missing order ID'];
        }

        $transaction = $this->getTransaction($orderId);
        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        switch ($eventType) {
            case 'CHECKOUT.ORDER.APPROVED':
            case 'PAYMENT.CAPTURE.COMPLETED':
                $this->updateTransactionStatus($orderId, PaymentTransaction::STATUS_COMPLETED, $data);
                $this->fire('completed', [
                    'transaction_id' => $orderId,
                    'sale_id'        => $transaction['sale_id'],
                    'amount'         => $transaction['amount'],
                ]);
                return ['success' => true, 'status' => PaymentTransaction::STATUS_COMPLETED];

            case 'PAYMENT.CAPTURE.DENIED':
            case 'PAYMENT.CAPTURE.DECLINED':
                $this->updateTransactionStatus($orderId, PaymentTransaction::STATUS_FAILED, $data);
                $this->fire('failed', [
                    'transaction_id' => $orderId,
                    'error'          => $data['resource']['status_details'] ?? 'Payment declined',
                ]);
                return ['success' => false, 'status' => PaymentTransaction::STATUS_FAILED, 'error' => 'Payment declined'];

            default:
                return ['success' => false, 'error' => "Unknown event type: {$eventType}"];
        }
    }
}