<?php

use CodeIgniter\Events\Events;

if (!function_exists('log_plugin_message')) {
    function log_plugin_message(string $level, string $message, string $pluginId, ?string $logName = null): void
    {
        service('pluginLogger')->log($level, $message, $pluginId, $logName);
    }
}

if (!function_exists('pluginContent')) {
    function pluginContent(string $section, array $data = []): string
    {
        ob_start();

        try {
            Events::trigger("view:{$section}", $data);
            return ob_get_contents() ?: '';
        } finally {
            ob_end_clean();
        }
    }
}

if (!function_exists('decodePluginData')) {
    function decodePluginData(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}

if (!function_exists('triggerPluginEvent')) {
    function triggerPluginEvent(string $event, mixed ...$arguments): void
    {
        try {
            Events::trigger($event, ...$arguments);
        } catch (Throwable $e) {
            log_message('error', "Plugin listener for '{$event}' failed: " . $e->getMessage());
        }
    }
}

if (!function_exists('pluginContentExists')) {
    function pluginContentExists(string $section): bool
    {
        return !empty(Events::listeners("view:{$section}"));
    }
}
