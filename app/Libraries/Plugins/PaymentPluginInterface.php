<?php

declare(strict_types=1);

namespace App\Libraries\Plugins;

/**
 * Contract for payment gateway plugins.
 *
 * Extends the core PluginInterface so payment providers are first-class plugins:
 * they are discovered, installed, enabled and configured through PluginManager
 * exactly like any other plugin. The extra methods below describe the payment
 * lifecycle (initiate, callback, status, refund, cancel) plus the payment types
 * a provider contributes to the register's payment-type dropdown.
 */
interface PaymentPluginInterface extends PluginInterface
{
    /**
     * Payment types this provider contributes to the register dropdown,
     * as [type_key => human_label]. Merged across all enabled providers.
     *
     * @return array<string, string>
     */
    public function getPaymentTypes(): array;

    /**
     * Whether this provider can currently accept payments (enabled and fully
     * configured). Used to decide whether its payment types are offered.
     */
    public function isAvailable(): bool;

    /**
     * Start a payment for the given amount.
     *
     * @return array{success: bool, ...} result payload
     */
    public function initiatePayment(float $amount, string $currency, array $options = []): array;

    /**
     * Handle an asynchronous callback (webhook) from the gateway.
     *
     * @return array{success: bool, ...} result payload
     */
    public function processCallback(array $data): array;

    /**
     * Look up the current status of a transaction.
     *
     * @return array{success: bool, ...} result payload
     */
    public function getPaymentStatus(string $transactionId): array;

    /**
     * Refund a completed transaction, in whole or in part.
     *
     * @return array{success: bool, ...} result payload
     */
    public function refund(string $transactionId, float $amount, string $reason = ''): array;

    /**
     * Cancel a pending transaction.
     *
     * @return array{success: bool, ...} result payload
     */
    public function cancel(string $transactionId): array;
}