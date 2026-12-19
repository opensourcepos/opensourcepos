<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Models\Appconfig;
use App\Models\PluginConfig;
use App\Plugins\MailchimpPlugin\MailchimpPlugin;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Services;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

final class MailchimpPluginTest extends PluginTestCase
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
        Database::connect()->table('app_config')->whereIn('key', ['mailchimp_api_key', 'mailchimp_list_id'])->delete();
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
        $this->assertNull($this->stored('sync_on_save'));
    }

    public function testInstall_ImportsLegacyAppConfigKeyAndList(): void
    {
        $encrypter = Services::encrypter();
        $appConfig = model(Appconfig::class);
        $appConfig->save(['mailchimp_api_key' => $encrypter->encrypt('legacykey-us3')]);
        $appConfig->save(['mailchimp_list_id' => $encrypter->encrypt('legacylist')]);

        $this->assertTrue($this->plugin->install());

        $this->assertSame('legacykey-us3', $this->decrypted('api_key'));
        $this->assertSame('legacylist', $this->stored('list_id'));
    }

    public function testInstall_SkipsLegacyImportWhenKeyUndecryptable(): void
    {
        model(Appconfig::class)->save(['mailchimp_api_key' => 'not-a-ciphertext']);

        $this->assertTrue($this->plugin->install());

        $this->assertSame('', $this->stored('api_key'));
    }

    public function testInstall_KeepsExistingPluginKeyOverLegacyValue(): void
    {
        $this->plugin->saveSettings(['api_key' => 'current-us1', 'list_id' => 'currentlist']);
        model(Appconfig::class)->save(['mailchimp_api_key' => Services::encrypter()->encrypt('legacykey-us3')]);

        $this->plugin->install();

        $this->assertSame('current-us1', $this->decrypted('api_key'));
        $this->assertSame('currentlist', $this->stored('list_id'));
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

    public function testSaveSettings_KeepsStoredKeyWhenApiKeyBlank(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1', 'list_id' => 'list-9']);

        $this->plugin->saveSettings(['api_key' => '', 'list_id' => 'list-10']);

        $this->assertSame('abc123-us1', $this->decrypted('api_key'));
        $this->assertSame('list-10', $this->stored('list_id'));
    }

    public function testSaveSettings_KeepsStoredKeyWhenChangedFlagIsZero(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1']);

        $this->plugin->saveSettings(['api_key' => '', 'api_key_changed' => '0']);

        $this->assertSame('abc123-us1', $this->decrypted('api_key'));
    }

    public function testSaveSettings_ClearsStoredKeyWhenBlankAndChangedFlagSet(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1', 'list_id' => 'list-9']);

        $this->assertTrue($this->plugin->saveSettings(['api_key' => '', 'api_key_changed' => '1', 'list_id' => 'list-9']));

        $this->assertSame('', $this->stored('api_key'));
        $this->assertFalse($this->plugin->getSettings()['api_key_set']);
        $this->assertSame([], $this->plugin->getSettings()['lists']);
    }

    public function testSaveSettings_StoresNewKeyWhenChangedFlagSet(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1']);

        $this->plugin->saveSettings(['api_key' => 'new456-us2', 'api_key_changed' => '1']);

        $this->assertSame('new456-us2', $this->decrypted('api_key'));
    }

    public function testSaveSettings_DoesNotPersistChangedFlag(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123-us1', 'api_key_changed' => '1']);

        $this->assertNull($this->stored('api_key_changed'));
    }

    public function testSaveSettings_LeavesUnsubmittedKeysUntouched(): void
    {
        $this->plugin->saveSettings(['list_id' => 'list-9']);

        $this->plugin->saveSettings([]);

        $this->assertSame('list-9', $this->stored('list_id'));
        $this->assertNull($this->stored('api_key'));
    }

    public function testGetSettings_ReturnsDefaultsWithoutApiKey(): void
    {
        $settings = $this->plugin->getSettings();
        $this->assertArrayHasKey('api_key', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));

        $this->assertSame('', $settings['api_key']);
        $this->assertFalse($settings['api_key_set']);
        $this->assertArrayHasKey('list_id', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));
        $this->assertSame('', $settings['list_id']);
        $this->assertArrayHasKey('lists', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));
        $this->assertSame([], $settings['lists']);
        $this->assertArrayNotHasKey('sync_on_save', $settings);
        $this->assertArrayHasKey('enabled', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));
        $this->assertSame('0', $settings['enabled']);
    }

    public function testGetSettings_NeverExposesStoredApiKey(): void
    {
        $this->plugin->saveSettings(['api_key' => 'abc123']);

        $settings = $this->plugin->getSettings();
        $this->assertArrayHasKey('api_key', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));

        $this->assertSame('', $settings['api_key']);
        $this->assertTrue($settings['api_key_set']);
    }

    public function testGetSettings_TreatsUndecryptableStoredKeyAsUnset(): void
    {
        $this->config->setValue('mailchimp', 'api_key', 'garbage-not-encrypted');

        $settings = $this->plugin->getSettings();
        $this->assertArrayHasKey('api_key', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));

        $this->assertSame('', $settings['api_key']);
        $this->assertFalse($settings['api_key_set']);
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
