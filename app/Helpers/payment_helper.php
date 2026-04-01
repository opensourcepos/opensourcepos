<?php

use App\Libraries\Plugins\PaymentPluginInterface;
use CodeIgniter\Events\Events;

if (!function_exists('get_payment_providers')) {
    /**
     * All discovered payment provider plugins, keyed by plugin id.
     *
     * @return array<string, PaymentPluginInterface>
     */
    function get_payment_providers(): array
    {
        $providers = [];

        foreach (service('pluginManager')->getAllPlugins() as $plugin) {
            if ($plugin instanceof PaymentPluginInterface) {
                $providers[$plugin->getPluginId()] = $plugin;
            }
        }

        return $providers;
    }
}

if (!function_exists('get_enabled_payment_providers')) {
    /**
     * Enabled payment provider plugins that are currently available, keyed by plugin id.
     *
     * @return array<string, PaymentPluginInterface>
     */
    function get_enabled_payment_providers(): array
    {
        $providers = [];

        foreach (service('pluginManager')->getEnabledPlugins() as $plugin) {
            if ($plugin instanceof PaymentPluginInterface && $plugin->isAvailable()) {
                $providers[$plugin->getPluginId()] = $plugin;
            }
        }

        return $providers;
    }
}

if (!function_exists('get_enabled_payment_types')) {
    /**
     * Payment types contributed by enabled providers, as [type_key => label].
     *
     * @return array<string, string>
     */
    function get_enabled_payment_types(): array
    {
        $types = [];

        foreach (get_enabled_payment_providers() as $provider) {
            foreach ($provider->getPaymentTypes() as $typeKey => $label) {
                $types[$typeKey] = $label;
            }
        }

        return $types;
    }
}

if (!function_exists('get_payment_provider')) {
    /**
     * @return PaymentPluginInterface|null
     */
    function get_payment_provider(string $providerId): ?PaymentPluginInterface
    {
        $plugin = service('pluginManager')->getPlugin($providerId);

        return $plugin instanceof PaymentPluginInterface ? $plugin : null;
    }
}

if (!function_exists('get_payment_provider_for_type')) {
    /**
     * Resolve the provider that owns the given payment type key.
     *
     * @return PaymentPluginInterface|null
     */
    function get_payment_provider_for_type(string $paymentTypeKey): ?PaymentPluginInterface
    {
        foreach (get_enabled_payment_providers() as $provider) {
            if (isset($provider->getPaymentTypes()[$paymentTypeKey])) {
                return $provider;
            }
        }

        return null;
    }
}

if (!function_exists('payment_provider_content')) {
    /**
     * Render the output of any "payment_view:{$section}" listeners.
     *
     * Mirrors pluginContent(): listeners echo their markup, we capture it.
     */
    function payment_provider_content(string $section, array $data = []): string
    {
        ob_start();

        try {
            Events::trigger("payment_view:{$section}", $data);

            return ob_get_contents() ?: '';
        } finally {
            ob_end_clean();
        }
    }
}