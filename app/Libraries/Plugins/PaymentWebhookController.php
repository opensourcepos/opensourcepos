<?php

declare(strict_types=1);

namespace App\Libraries\Plugins;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Shared base for payment gateway webhook endpoints.
 *
 * The route for a payment webhook lives in the plugin's own Config/Routes.php
 * under 'plugins/{id}/webhook', which app/Config/Filters.php already exempts
 * from both the isLoggedIn and csrf filters — so the endpoint is publicly
 * reachable without each plugin re-declaring the exemption.
 *
 * Subclasses only need to supply the plugin id; everything else (resolve the
 * plugin, reject malformed payloads, dispatch to processCallback) is shared.
 */
abstract class PaymentWebhookController extends BaseController
{
    /**
     * The plugin id this webhook belongs to (e.g. 'paypal', 'sumup').
     */
    abstract protected function pluginId(): string;

    public function handle(): ResponseInterface
    {
        $plugin = service('pluginManager')->getPlugin($this->pluginId());

        // Routes exist for disabled/uninstalled plugins too — refuse to accept
        // deliveries for them rather than processing against a null provider.
        if (! $plugin instanceof PaymentPluginInterface || ! $plugin->isEnabled()) {
            throw PageNotFoundException::forPageNotFound();
        }

        [$data, $error] = $this->parsePayload();

        if ($error !== null) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'error'   => $error,
            ]);
        }

        try {
            $result = $plugin->processCallback($data);

            if ($result['success'] ?? false) {
                return $this->response->setStatusCode(200)->setJSON($result);
            }

            return $this->response->setStatusCode(400)->setJSON($result);
        } catch (\Throwable $e) {
            log_message('error', 'Payment webhook exception for provider ' . $this->pluginId() . ': ' . $e->getMessage());

            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'error'   => 'Internal server error',
            ]);
        }
    }

    /**
     * Parse the request body into an array.
     *
     * Returns [data, null] on success or [null, errorMessage] when the payload
     * is empty or contains malformed JSON, so callers never forward an empty
     * array as if it were a valid callback.
     *
     * @return array{0: array, 1: string|null}
     */
    private function parsePayload(): array
    {
        $rawInput = (string) $this->request->getBody();
        $trimmed  = trim($rawInput);

        if ($trimmed === '') {
            // Fall back to form-encoded body (some gateways post urlencoded).
            $post = $this->request->getPost();

            return is_array($post) && $post !== [] ? [$post, null] : [null, 'Empty payload'];
        }

        $decoded = json_decode($trimmed, true);

        if (! is_array($decoded)) {
            return [null, 'Malformed JSON payload'];
        }

        return [$decoded, null];
    }
}