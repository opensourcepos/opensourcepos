<?php

declare(strict_types=1);

namespace App\Plugins\SumUpPlugin;

use App\Libraries\Plugins\PaymentPluginBase;
use App\Models\PaymentTransaction;
use Config\Services;
use Exception;

/**
 * SumUp payment gateway plugin.
 *
 * Implemented as a first-class plugin so it is discovered, installed, enabled
 * and configured through PluginManager like every other plugin. Contributes its
 * payment types to the register dropdown and records each transaction through
 * the shared PaymentPluginBase bookkeeping.
 *
 * This plugin doubles as the reference example for gateway integrations: it
 * shows the full lifecycle against a real provider API — creating a hosted
 * checkout, verifying webhook deliveries by re-querying the provider, and
 * mapping provider statuses onto the shared transaction state machine.
 */
class SumUpPlugin extends PaymentPluginBase
{
    private const API_BASE = 'https://api.sumup.com/v0.1';

    /**
     * Checkout fetched during verifyWebhook(), reused by processCallback() so
     * a verified delivery is not queried twice. PluginManager caches plugin
     * instances per request, so both calls share this instance.
     */
    private ?array $verifiedCheckout = null;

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
        return 'Accept online payments through SumUp hosted checkout pages.';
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

    /**
     * Never expose the stored API key: the config form only needs to know
     * whether one is set.
     */
    public function getSettings(): array
    {
        $settings          = parent::getSettings();
        $settings['api_key']     = '';
        $settings['api_key_set'] = $this->getApiKey() !== '';

        return $settings;
    }

    /**
     * Encrypt the API key before it reaches PluginConfig, so the stored
     * configuration never retains the plaintext key. An unchanged blank field
     * keeps the stored key; sending a value replaces it, and an explicit
     * api_key_changed flag clears it.
     */
    public function saveSettings(array $settings): bool
    {
        $normalized = [];

        foreach ($settings as $key => $value) {
            if ($key === 'api_key_changed') {
                continue;
            }

            if ($key === 'api_key') {
                $rawKey = (string) $value;

                if ($rawKey !== '') {
                    $normalized['api_key'] = base64_encode(Services::encrypter()->encrypt($rawKey));
                } elseif ((string) ($settings['api_key_changed'] ?? '') === '1') {
                    $normalized['api_key'] = '';
                }

                continue;
            }

            $normalized[$key] = is_array($value) || is_object($value) ? json_encode($value) : (string) $value;
        }

        return $normalized === [] || parent::saveSettings($normalized);
    }

    /**
     * Decrypt the stored API key for provider use. Returns '' when no key is
     * stored or the stored value cannot be decrypted.
     */
    public function getApiKey(): string
    {
        $stored = (string) $this->getSetting('api_key', '');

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

        $this->log('error', 'Stored SumUp API key could not be decrypted');

        return '';
    }

    public function initiatePayment(float $amount, string $currency, array $options = []): array
    {
        $apiKey = $this->getApiKey();

        if ($apiKey === '') {
            return ['success' => false, 'error' => 'SumUp API key is not configured'];
        }

        $checkoutReference = $options['checkout_reference'] ?? uniqid('sumup_', true);

        $body = [
            'amount'             => $amount,
            'currency'           => $currency,
            'checkout_reference' => $checkoutReference,
            'description'        => $options['description'] ?? 'OSPOS payment',
            // SumUp notifies this URL when the checkout status changes; the
            // delivery is only a hint, the status is always re-verified via
            // the API (see verifyWebhook()).
            'return_url'         => site_url('plugins/sumup/webhook'),
            'hosted_checkout'    => ['enabled' => true],
        ];

        $merchantCode = (string) $this->getSetting('merchant_code', '');

        if ($merchantCode !== '') {
            $body['merchant_code'] = $merchantCode;
        }

        $checkout = $this->apiRequest('post', '/checkouts', $body);

        if ($checkout === null || !isset($checkout['id'])) {
            return ['success' => false, 'error' => 'SumUp checkout could not be created'];
        }

        // The transaction is keyed by SumUp's checkout id — that is the value
        // webhook deliveries carry, so lookups resolve without extra mapping.
        if (!$this->logTransaction(
            (string) $checkout['id'],
            PaymentTransaction::STATUS_PENDING,
            $amount,
            $currency,
            $options['sale_id'] ?? null,
            [
                'checkout_reference'  => $checkoutReference,
                'hosted_checkout_url' => $checkout['hosted_checkout_url'] ?? null,
            ]
        )) {
            return ['success' => false, 'error' => 'Failed to record payment transaction'];
        }

        $this->fire('initiated', [
            'transaction_id' => $checkout['id'],
            'sale_id'        => $options['sale_id'] ?? null,
            'amount'         => $amount,
        ]);

        return [
            'success'             => true,
            'transaction_id'      => $checkout['id'],
            'status'              => PaymentTransaction::STATUS_PENDING,
            'checkout_id'         => $checkout['id'],
            'hosted_checkout_url' => $checkout['hosted_checkout_url'] ?? null,
            'amount'              => $amount,
            'currency'            => $currency,
            'message'             => 'Payment initiated. Redirect the customer to the SumUp hosted checkout page.',
        ];
    }

    /**
     * SumUp webhook deliveries are unsigned, so authenticity is established
     * the way SumUp documents it: re-query the checkout. A delivery whose id
     * does not resolve to a checkout under the configured merchant account
     * (404) or cannot be verified (transport error) is rejected.
     */
    public function verifyWebhook(array $data): bool
    {
        $checkoutId = $data['id'] ?? null;

        if (!is_string($checkoutId) || $checkoutId === '') {
            return false;
        }

        $checkout = $this->apiRequest('get', '/checkouts/' . rawurlencode($checkoutId));

        if ($checkout === null || !isset($checkout['id'])) {
            return false;
        }

        $this->verifiedCheckout = $checkout;

        return true;
    }

    public function processCallback(array $data): array
    {
        $eventType = $data['event_type'] ?? 'CHECKOUT_STATUS_CHANGED';

        // SumUp may introduce new event types at any time; the documented
        // recommendation is to silently ignore unknown ones.
        if ($eventType !== 'CHECKOUT_STATUS_CHANGED') {
            return ['success' => true, 'ignored' => true];
        }

        $checkoutId = $data['id'] ?? null;

        if (!is_string($checkoutId) || $checkoutId === '') {
            return ['success' => false, 'error' => 'Missing checkout ID'];
        }

        // Reuse the checkout fetched during verification when it is the same
        // delivery; otherwise query SumUp again.
        $checkout = ($this->verifiedCheckout !== null && ($this->verifiedCheckout['id'] ?? null) === $checkoutId)
            ? $this->verifiedCheckout
            : $this->apiRequest('get', '/checkouts/' . rawurlencode($checkoutId));

        if ($checkout === null) {
            return ['success' => false, 'error' => 'Checkout could not be verified with SumUp'];
        }

        $transaction = $this->getTransaction($checkoutId);

        if (!$transaction) {
            return ['success' => false, 'error' => 'Transaction not found'];
        }

        $status = strtoupper((string) ($checkout['status'] ?? ''));

        return match ($status) {
            'PAID'    => $this->applyCheckoutStatus($checkoutId, $transaction, $checkout, PaymentTransaction::STATUS_COMPLETED, 'completed'),
            'FAILED'  => $this->applyCheckoutStatus($checkoutId, $transaction, $checkout, PaymentTransaction::STATUS_FAILED, 'failed'),
            'EXPIRED' => $this->applyCheckoutStatus($checkoutId, $transaction, $checkout, PaymentTransaction::STATUS_CANCELLED, 'cancelled'),
            // Nothing has happened yet; acknowledge so SumUp stops retrying.
            'PENDING' => ['success' => true, 'status' => PaymentTransaction::STATUS_PENDING],
            default   => ['success' => true, 'ignored' => true],
        };
    }

    /**
     * Apply a provider checkout status to the local transaction. Terminal
     * outcomes are acknowledged (success) so SumUp stops retrying; only a
     * rejected or lost status write surfaces an error.
     */
    private function applyCheckoutStatus(string $checkoutId, array $transaction, array $checkout, string $status, string $event): array
    {
        $result = $this->updateTransactionStatus($checkoutId, $status, [
            'sumup_status'     => $checkout['status'] ?? null,
            'transaction_code' => $checkout['transaction_code'] ?? null,
            'transaction_id'   => $checkout['transaction_id'] ?? null,
        ]);

        if ($result === false) {
            return ['success' => false, 'error' => 'Failed to update transaction status'];
        }

        if ($result === 'updated') {
            $this->fire($event, [
                'transaction_id' => $checkoutId,
                'sale_id'        => $transaction['sale_id'],
                'amount'         => $transaction['amount'],
            ]);
        }

        return ['success' => true, 'status' => $status];
    }

    /**
     * Perform an authenticated SumUp API request. Returns the decoded JSON
     * body for 2xx responses, or null on transport errors and non-2xx status
     * codes (which are logged). Kept as a single seam so tests can inject a
     * mocked CURLRequest through Services::injectMock('curlrequest', ...).
     *
     * @return array|null
     */
    protected function apiRequest(string $method, string $path, array $body = []): ?array
    {
        $apiKey = $this->getApiKey();

        if ($apiKey === '') {
            $this->log('error', 'SumUp API request skipped: no API key configured');

            return null;
        }

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type'  => 'application/json',
            ],
        ];

        if ($body !== []) {
            $options['body'] = json_encode($body);
        }

        try {
            $response = Services::curlrequest([
                'timeout'     => 15,
                'http_errors' => false,
            ])->request($method, self::API_BASE . $path, $options);

            $statusCode = $response->getStatusCode();
            $decoded    = json_decode((string) $response->getBody(), true);

            if ($statusCode >= 200 && $statusCode < 300) {
                return is_array($decoded) ? $decoded : [];
            }

            $this->log('error', sprintf(
                'SumUp API %s %s failed: HTTP %d %s',
                strtoupper($method),
                $path,
                $statusCode,
                is_array($decoded) ? (string) ($decoded['message'] ?? $decoded['detail'] ?? '') : ''
            ));
        } catch (Exception $e) {
            $this->log('error', 'SumUp API exception: ' . $e->getMessage());
        }

        return null;
    }
}