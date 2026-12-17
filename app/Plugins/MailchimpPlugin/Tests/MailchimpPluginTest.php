<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Models\PluginConfig;
use App\Plugins\MailchimpPlugin\MailchimpPlugin;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Services;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

class MailchimpPluginTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private PluginConfig $config;
    private MailchimpPlugin $plugin;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        Events::removeAllListeners();
        $this->cleanMailchimpState();

        $this->config = new PluginConfig();
        $this->plugin = new MailchimpPlugin();
    }

    protected function tearDown(): void
    {
        $this->cleanMailchimpState();
        Events::removeAllListeners();

        parent::tearDown();
    }

    private function cleanMailchimpState(): void
    {
        Database::connect()->table('plugin_config')->where('plugin_id', 'mailchimp')->delete();
    }

    private function stored(string $key): ?string
    {
        return $this->config->getValue('mailchimp', $key);
    }

    private function decrypted(string $key): string
    {
        return Services::encrypter()->decrypt(base64_decode((string) $this->stored($key), true));
    }

    public function testGetPluginId_ReturnsMailchimp(): void
    {
        $this->assertSame('mailchimp', $this->plugin->getPluginId());
    }

    public function testGetPluginName_ReturnsMailchimp(): void
    {
        $this->assertSame('Mailchimp', $this->plugin->getPluginName());
    }

    public function testGetVersion_ReturnsSemanticVersion(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->plugin->getVersion());
    }

    public function testGetPluginDescription_ReturnsTranslatedText(): void
    {
        $this->assertSame(lang('MailchimpPlugin.description'), $this->plugin->getPluginDescription());
        $this->assertNotSame('', $this->plugin->getPluginDescription());
    }

    public function testGetConfigView_PointsAtExistingView(): void
    {
        $this->assertFileExists($this->plugin->getConfigView() . '.php');
    }

    public function testRegisterEvents_ListensToCustomerLifecycleAndViewHooks(): void
    {
        $this->plugin->registerEvents();

        foreach (['customer_saved', 'customer_deleted', 'view:customer_tab_nav', 'view:customer_tab_panels'] as $event) {
            $this->assertNotEmpty(Events::listeners($event), $event);
        }
    }

    public function testInstall_StoresDefaultSettings(): void
    {
        $this->assertTrue($this->plugin->install());

        $this->assertSame('', $this->stored('api_key'));
        $this->assertSame('', $this->stored('list_id'));
        $this->assertSame('1', $this->stored('sync_on_save'));
    }

    public function testUninstall_ReturnsTrue(): void
    {
        $this->assertTrue($this->plugin->uninstall());
    }

    public function testIsEnabled_ReflectsStoredEnabledFlag(): void
    {
        $this->assertFalse($this->plugin->isEnabled());

        $this->config->setValue('mailchimp', 'enabled', '1', true);

        $this->assertTrue($this->plugin->isEnabled());
    }

    public function testSaveSettings_EncryptsApiKeyAtRest(): void
    {
        $this->assertTrue($this->plugin->saveSettings(['api_key' => 'abc123-us1']));

        $this->assertNotSame('abc123-us1', $this->stored('api_key'));
        $this->assertSame('abc123-us1', $this->decrypted('api_key'));
    }

    public function testSaveSettings_StoresListId(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1', 'list_id' => 'list-9']);

        $this->assertSame('list-9', $this->stored('list_id'));
    }

    public function testSaveSettings_ClearsListIdWhenApiKeyEmptied(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1', 'list_id' => 'list-9']);

        $this->plugin->saveSettings(['api_key' => '', 'list_id' => 'list-9']);

        $this->assertSame('', $this->stored('api_key'));
        $this->assertSame('', $this->stored('list_id'));
    }

    public function testSaveSettings_NormalizesSyncOnSaveToOneOrZero(): void
    {
        $this->plugin->saveSettings(['sync_on_save' => 'on']);
        $this->assertSame('1', $this->stored('sync_on_save'));

        $this->plugin->saveSettings(['sync_on_save' => '']);
        $this->assertSame('0', $this->stored('sync_on_save'));

        $this->plugin->saveSettings(['sync_on_save' => '0']);
        $this->assertSame('0', $this->stored('sync_on_save'));
    }

    public function testSaveSettings_LeavesUnsubmittedKeysUntouched(): void
    {
        $this->plugin->saveSettings(['list_id' => 'list-9']);

        $this->plugin->saveSettings(['sync_on_save' => '1']);

        $this->assertSame('list-9', $this->stored('list_id'));
        $this->assertNull($this->stored('api_key'));
    }

    public function testGetSettings_ReturnsDefaultsWithoutApiKey(): void
    {
        $settings = $this->plugin->getSettings();

        $this->assertSame('', $settings['api_key']);
        $this->assertSame('', $settings['list_id']);
        $this->assertSame([], $settings['lists']);
        $this->assertSame('1', $settings['sync_on_save']);
        $this->assertSame('0', $settings['enabled']);
    }

    public function testGetSettings_ReportsEnabledFlag(): void
    {
        $this->config->setValue('mailchimp', 'enabled', '1', true);

        $this->assertSame('1', $this->plugin->getSettings()['enabled']);
    }

    public function testInjectMailchimpTabNav_RendersTabMarkup(): void
    {
        ob_start();
        $this->plugin->injectMailchimpTabNav([]);

        $this->assertNotSame('', ob_get_clean());
    }
}
