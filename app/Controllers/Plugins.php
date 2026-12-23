<?php

namespace App\Controllers;

use App\Libraries\Plugins\PluginInterface;
use App\Libraries\Plugins\PluginManager;
use App\Models\PluginConfig;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Throwable;

class Plugins extends Secure_Controller
{
    private readonly PluginManager $pluginManager;

    public function __construct()
    {
        parent::__construct('plugins');
        $this->pluginManager = service('pluginManager');
    }

    public function getIndex(): string
    {
        $data['table_headers'] = getPluginManageTableHeaders();
        return view('plugins/manage', $data);
    }

    public function getSearch(): ResponseInterface
    {
        $rawSearch = $this->request->getGet('search');
        $rawSort   = $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $rawOrder  = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $search = is_string($rawSearch) ? strtolower($rawSearch) : '';
        $limit  = max(0, (int)($this->request->getGet('limit') ?? 0));
        $offset = max(0, (int)($this->request->getGet('offset') ?? 0));
        $sort   = $this->sanitizeSortColumn(pluginHeaders(), is_string($rawSort) ? $rawSort : null, 'name');
        $order  = is_string($rawOrder) && strtolower($rawOrder) === 'desc' ? 'desc' : 'asc';

        $pluginData = $this->buildPluginDataArray();

        if ($search !== '') {
            $pluginData = array_values(array_filter($pluginData, static fn (array $p): bool => str_contains(strtolower($p['name']), $search)
                || str_contains(strtolower($p['description']), $search)
                || str_contains(strtolower($p['id']), $search)));
        }

        $total = count($pluginData);

        usort($pluginData, static function (array $a, array $b) use ($sort, $order): int {
            $valA = strtolower($a[$sort] ?? $a['name']);
            $valB = strtolower($b[$sort] ?? $b['name']);
            return $order === 'asc' ? strcmp($valA, $valB) : strcmp($valB, $valA);
        });

        $pluginData = $limit > 0 ? array_slice($pluginData, $offset, $limit) : array_slice($pluginData, $offset);

        return $this->response->setJSON(['total' => $total, 'rows' => array_map(getPluginDataRow(...), $pluginData)]);
    }

    public function getRow(string $pluginId): ResponseInterface
    {
        $plugin = $this->pluginManager->getPlugin($pluginId);
        if (!$plugin instanceof PluginInterface) {
            return $this->response->setStatusCode(404)->setJSON([]);
        }

        $enabled = $this->pluginManager->getEnabledPlugins();
        $pluginData = [
            'id'          => $plugin->getPluginId(),
            'name'        => $plugin->getPluginName(),
            'description' => $plugin->getPluginDescription(),
            'version'     => $plugin->getVersion(),
            'enabled'     => isset($enabled[$pluginId]),
            'installed'   => $this->pluginManager->isPluginInstalled($pluginId),
            'has_config'  => $plugin->getConfigView() !== null,
        ];

        return $this->response->setJSON(getPluginDataRow($pluginData));
    }

    private function buildPluginDataArray(): array
    {
        $plugins = $this->pluginManager->getAllPlugins();
        $enabled = $this->pluginManager->getEnabledPlugins();
        $result  = [];

        foreach ($plugins as $pluginId => $plugin) {
            $result[] = [
                'id'          => $plugin->getPluginId(),
                'name'        => $plugin->getPluginName(),
                'description' => $plugin->getPluginDescription(),
                'version'     => $plugin->getVersion(),
                'enabled'     => isset($enabled[$pluginId]),
                'installed'   => $this->pluginManager->isPluginInstalled($pluginId),
                'has_config'  => $plugin->getConfigView() !== null,
            ];
        }

        return $result;
    }

    public function postEnable(string $pluginId): ResponseInterface
    {
        try {
            if ($this->pluginManager->enablePlugin($pluginId)) {
                return $this->response->setJSON(['success' => true, 'message' => lang('Plugins.enabled')]);
            }
        } catch (Throwable $e) {
            log_message('error', "Failed to enable plugin {$pluginId}: " . $e->getMessage());
        }

        return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.enable_failed')]);
    }

    public function postDisable(string $pluginId): ResponseInterface
    {
        if ($this->pluginManager->disablePlugin($pluginId)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Plugins.disabled')]);
        }
        return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.disable_failed')]);
    }

    public function postUninstall(string $pluginId): ResponseInterface
    {
        if ($this->pluginManager->uninstallPlugin($pluginId)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Plugins.uninstalled')]);
        }
        return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.uninstall_failed')]);
    }

    public function getConfig(string $pluginId): ResponseInterface
    {
        $plugin = $this->pluginManager->getPlugin($pluginId);

        if (!$plugin instanceof PluginInterface) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.not_found')]);
        }

        $configView = $plugin->getConfigView();
        if (!$configView) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.no_config')]);
        }

        $settings = $plugin->getSettings();
        $data     = array_merge(['settings' => $settings, 'plugin' => $plugin], $plugin->getConfigViewData());

        // Plugin views may live outside app/Views/ (absolute path from plugin's __DIR__)
        if (is_file($configView . '.php')) {
            $renderer = Services::renderer(dirname($configView) . DIRECTORY_SEPARATOR, null, false);
            echo $renderer->setData($data)->render(basename($configView));
        } else {
            echo view($configView, $data);
        }

        return $this->response;
    }

    public function postSaveConfig(string $pluginId): ResponseInterface
    {
        $plugin = $this->pluginManager->getPlugin($pluginId);

        if (!$plugin instanceof PluginInterface) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.not_found')]);
        }

        $settings = $this->request->getPost();
        unset($settings['_method'], $settings[csrf_token()]);

        foreach (PluginConfig::RESERVED_KEYS as $reservedKey) {
            unset($settings[$reservedKey]);
        }

        if ($plugin->saveSettings($settings)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Plugins.settings_saved')]);
        }
        return $this->response->setJSON(['success' => false, 'message' => lang('Plugins.settings_save_failed')]);
    }
}
