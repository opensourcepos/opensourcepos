<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Models\PluginConfig;
use App\Models\PluginMigrationModel;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use App\Plugins\WhatsAppPlugin\WhatsAppPlugin;
use CodeIgniter\Config\Factories;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Encryption;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

final class WhatsAppPluginTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private WhatsAppPlugin $plugin;
    private PluginConfig $config;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpWhatsApp();
        $this->plugin = new WhatsAppPlugin();
        $this->config = new PluginConfig();
    }

    protected function tearDown(): void
    {
        $this->tearDownWhatsApp();

        parent::tearDown();
    }

    private function stored(string $key): ?string
    {
        return $this->config->getValue('whatsapp', $key);
    }

    public function testGetPluginId_ReturnsWhatsapp(): void
    {
        $this->assertSame('whatsapp', $this->plugin->getPluginId());
    }

    public function testGetPluginName_ReturnsWhatsApp(): void
    {
        $this->assertSame('WhatsApp', $this->plugin->getPluginName());
    }

    public function testGetVersion_ReturnsSemanticVersion(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->plugin->getVersion());
    }

    public function testGetPluginDescription_ReturnsTranslatedText(): void
    {
        $this->assertSame(lang('WhatsAppPlugin.description'), $this->plugin->getPluginDescription());
        $this->assertNotSame('', $this->plugin->getPluginDescription());
    }

    public function testGetConfigView_PointsAtExistingView(): void
    {
        $this->assertFileExists($this->plugin->getConfigView() . '.php');
    }

    public function testGetConfigViewData_ExposesWebhookCallbackUrl(): void
    {
        $url = $this->plugin->getConfigViewData()['webhook_url'];

        $this->assertStringEndsWith('plugins/whatsapp/webhook', $url);
    }

    public function testDocumentTypes_ListsTheFourSaleDocuments(): void
    {
        $this->assertSame(['invoice', 'quote', 'work_order', 'receipt'], WhatsAppPlugin::DOCUMENT_TYPES);
    }

    public function testRegisterEvents_HooksAllSaleDocumentsAndModuleIcon(): void
    {
        $this->plugin->registerEvents();

        foreach (['sales_receipt_buttons', 'sales_invoice_buttons', 'sales_quote_buttons', 'sales_work_order_buttons', 'module_icon_whatsapp'] as $hook) {
            $this->assertNotEmpty(Events::listeners('view:' . $hook), $hook);
        }
    }

    public function testRegisterEvents_RendersNothingWhenSaleIdMissing(): void
    {
        $this->plugin->registerEvents();

        ob_start();
        Events::trigger('view:sales_receipt_buttons', ['saleId' => 0]);

        $this->assertSame('', ob_get_clean());
    }

    public function testRegisterEvents_RendersNothingWithoutWhatsappGrant(): void
    {
        session()->remove('person_id');
        $this->plugin->registerEvents();

        ob_start();
        Events::trigger('view:sales_receipt_buttons', ['saleId' => 5]);

        $this->assertSame('', ob_get_clean());
    }

    public function testInjectModuleIcon_OutputsIconImage(): void
    {
        ob_start();
        $this->plugin->injectModuleIcon();
        $html = ob_get_clean();

        $this->assertStringContainsString('<img', (string) $html);
        $this->assertStringContainsString('plugins/whatsapp/icon', (string) $html);
    }

    public function testInstall_StoresDefaultSettings(): void
    {
        $this->assertTrue($this->plugin->install());

        $this->assertSame('https://graph.facebook.com', $this->stored('api_url'));
        $this->assertSame('v21.0', $this->stored('api_version'));
        $this->assertSame('', $this->stored('token'));
        $this->assertSame('', $this->stored('phone_id'));
    }

    public function testInstall_RegistersModulePermissionAndAdminGrant(): void
    {
        $this->plugin->install();
        $db = Database::connect();

        $this->assertSame(1, $db->table('modules')->where('module_id', 'whatsapp')->countAllResults());
        $this->assertSame(1, $db->table('permissions')->where('permission_id', 'whatsapp')->countAllResults());
        $this->assertSame(1, $db->table('grants')->where('permission_id', 'whatsapp')->where('person_id', 1)->countAllResults());
    }

    public function testInstall_IsIdempotent(): void
    {
        $this->plugin->install();
        $this->plugin->install();

        $this->assertSame(1, Database::connect()->table('modules')->where('module_id', 'whatsapp')->countAllResults());
    }

    public function testUninstall_DropsMessagesTable(): void
    {
        $this->plugin->install();

        $this->assertTrue($this->plugin->uninstall());

        $this->assertFalse(Database::connect()->tableExists('whatsapp_messages'));
    }

    public function testUninstall_RemovesModuleAndPermission(): void
    {
        $this->plugin->install();

        $this->plugin->uninstall();
        $db = Database::connect();

        $this->assertSame(0, $db->table('modules')->where('module_id', 'whatsapp')->countAllResults());
        $this->assertSame(0, $db->table('permissions')->where('permission_id', 'whatsapp')->countAllResults());
    }

    public function testUninstall_ResetsMigrationVersionSoReinstallRecreatesTable(): void
    {
        $migrations = new PluginMigrationModel();
        $migrations->setVersion('whatsapp', 20261027120000);

        $this->plugin->uninstall();

        $this->assertSame(0, $migrations->getVersion('whatsapp'));
    }

    public function testUninstall_SucceedsWhenTableAlreadyMissing(): void
    {
        Database::forge()->dropTable('whatsapp_messages', true);

        $this->assertTrue($this->plugin->uninstall());
    }

    public function testSaveSettings_EncryptsTokenAtRest(): void
    {
        $this->assertTrue($this->plugin->saveSettings(['token' => 'EAAB-secret']));

        $this->assertNotSame('EAAB-secret', $this->stored('token'));
        $this->assertNotSame('', $this->stored('token'));
        $this->assertSame('EAAB-secret', $this->plugin->secret('token'));
    }

    public function testSaveSettings_EncryptsAppSecretAtRest(): void
    {
        $this->plugin->saveSettings(['app_secret' => 'shh']);

        $this->assertNotSame('shh', $this->stored('app_secret'));
        $this->assertSame('shh', $this->plugin->secret('app_secret'));
    }

    public function testSaveSettings_KeepsStoredSecretWhenFieldLeftBlank(): void
    {
        $this->plugin->saveSettings(['token' => 'keep-me']);

        $this->plugin->saveSettings(['token' => '', 'phone_id' => '999']);

        $this->assertSame('keep-me', $this->plugin->secret('token'));
        $this->assertSame('999', $this->stored('phone_id'));
    }

    public function testSaveSettings_ReplacesSecretWhenNewValueTyped(): void
    {
        $this->plugin->saveSettings(['token' => 'old']);

        $this->plugin->saveSettings(['token' => 'new']);

        $this->assertSame('new', $this->plugin->secret('token'));
    }

    public function testSaveSettings_ClearsSecretWhenClearBoxTicked(): void
    {
        $this->plugin->saveSettings(['token' => 'gone-soon']);

        $this->plugin->saveSettings(['token' => '', 'clear_token' => '1']);

        $this->assertSame('', $this->plugin->secret('token'));
        $this->assertSame('', $this->stored('token'));
    }

    public function testSaveSettings_IgnoresKeysTheFormDoesNotOwn(): void
    {
        $this->plugin->saveSettings(['bogus' => 'x', 'enabled' => '1', 'phone_id' => '1']);

        $this->assertNull($this->stored('bogus'));
        $this->assertNull($this->stored('enabled'));
        $this->assertSame('1', $this->stored('phone_id'));
    }

    public function testSaveSettings_RefusesToStorePlaintextWhenEncryptionFails(): void
    {
        $encryption      = new Encryption();
        $encryption->key = '';
        Factories::injectMock('config', Encryption::class, $encryption);

        $saved = $this->plugin->saveSettings(['token' => 'plain', 'phone_id' => '1']);

        $this->assertFalse($saved);
        $this->assertNull($this->stored('token'));
        $this->assertNull($this->stored('phone_id'));
    }

    public function testSaveSettings_AcceptsGraphApiUrlAndTrimsTrailingSlash(): void
    {
        $this->assertTrue($this->plugin->saveSettings(['api_url' => ' https://graph.facebook.com/ ']));

        $this->assertSame('https://graph.facebook.com', $this->stored('api_url'));
    }

    public function testSaveSettings_AcceptsUppercaseHost(): void
    {
        $this->assertTrue($this->plugin->saveSettings(['api_url' => 'https://GRAPH.facebook.com']));
    }

    public function testSaveSettings_FallsBackToDefaultApiUrlWhenBlank(): void
    {
        $this->assertTrue($this->plugin->saveSettings(['api_url' => '']));

        $this->assertSame('https://graph.facebook.com', $this->stored('api_url'));
    }

    public function testSaveSettings_RejectsForeignApiHost(): void
    {
        $this->assertFalse($this->plugin->saveSettings(['api_url' => 'https://evil.example.com']));
        $this->assertNull($this->stored('api_url'));
    }

    public function testSaveSettings_RejectsPlainHttpApiUrl(): void
    {
        $this->assertFalse($this->plugin->saveSettings(['api_url' => 'http://graph.facebook.com']));
    }

    public function testSaveSettings_RejectsUserinfoHostSpoof(): void
    {
        $this->assertFalse($this->plugin->saveSettings(['api_url' => 'https://graph.facebook.com@evil.example.com']));
    }

    public function testSaveSettings_RejectsLookalikeSubdomain(): void
    {
        $this->assertFalse($this->plugin->saveSettings(['api_url' => 'https://graph.facebook.com.evil.example.com']));
    }

    public function testSaveSettings_ReportsReasonForRejectedApiUrl(): void
    {
        $this->plugin->saveSettings(['api_url' => 'https://evil.example.com']);

        $this->assertSame(lang('WhatsAppPlugin.api_url_invalid'), $this->plugin->getSaveError());
    }

    public function testSaveSettings_AcceptsWellFormedApiVersion(): void
    {
        $this->assertTrue($this->plugin->saveSettings(['api_version' => 'v22.1']));
        $this->assertNull($this->plugin->getSaveError());
        $this->assertSame('v22.1', $this->stored('api_version'));
    }

    public function testSaveSettings_RejectsMalformedApiVersion(): void
    {
        $this->assertFalse($this->plugin->saveSettings(['api_version' => '../v21.0']));
        $this->assertSame(lang('WhatsAppPlugin.api_version_invalid'), $this->plugin->getSaveError());
        $this->assertNull($this->stored('api_version'));
    }

    public function testSaveSettings_RejectsNonNumericPhoneId(): void
    {
        $this->assertFalse($this->plugin->saveSettings(['phone_id' => '123/messages']));
        $this->assertSame(lang('WhatsAppPlugin.phone_id_invalid'), $this->plugin->getSaveError());
        $this->assertNull($this->stored('phone_id'));
    }

    public function testGetSettings_NeverReturnsSecretsOnlyConfiguredFlags(): void
    {
        $this->plugin->saveSettings(['token' => 'tok', 'phone_id' => '55']);

        $settings = $this->plugin->getSettings();
        $this->assertArrayHasKey('token', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));

        $this->assertSame('', $settings['token']);
        $this->assertArrayHasKey('app_secret', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));
        $this->assertSame('', $settings['app_secret']);
        $this->assertTrue($settings['token_configured']);
        $this->assertFalse($settings['app_secret_configured']);
        $this->assertArrayHasKey('phone_id', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));
        $this->assertSame('55', $settings['phone_id']);
    }

    public function testGetSettings_ReportsDefaultsBeforeAnythingIsSaved(): void
    {
        $settings = $this->plugin->getSettings();
        $this->assertArrayHasKey('api_url', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));

        $this->assertSame('https://graph.facebook.com', $settings['api_url']);
        $this->assertArrayHasKey('api_version', $settings, 'Existing keys are: ' . implode(', ', array_keys($settings)));
        $this->assertSame('v21.0', $settings['api_version']);
        $this->assertFalse($settings['token_configured']);
    }

    public function testSecret_ReturnsLegacyPlaintextUnchanged(): void
    {
        $this->config->setValue('whatsapp', 'app_secret', 'plain-text-not-base64!');

        $this->assertSame('plain-text-not-base64!', $this->plugin->secret('app_secret'));
    }

    public function testSecret_ReturnsValueThatLooksLikeBase64ButCannotBeDecrypted(): void
    {
        $this->config->setValue('whatsapp', 'app_secret', 'bGVnYWN5');

        $this->assertSame('bGVnYWN5', $this->plugin->secret('app_secret'));
    }

    public function testSecret_ReturnsEmptyStringWhenUnset(): void
    {
        $this->assertSame('', $this->plugin->secret('token'));
    }

    public function testSavedMessage_ReturnsStoredText(): void
    {
        $this->plugin->saveSettings(['saved_message' => 'Thanks for your order']);

        $this->assertSame('Thanks for your order', $this->plugin->savedMessage());
    }

    public function testSavedMessage_ReturnsEmptyStringByDefault(): void
    {
        $this->assertSame('', $this->plugin->savedMessage());
    }

    public function testConnector_IsNotConfiguredUntilPluginEnabledWithCredentials(): void
    {
        $this->plugin->saveSettings(['phone_id' => '55', 'token' => 'tok']);

        $this->assertFalse($this->plugin->connector()->isConfigured());

        $this->enableWhatsApp();

        $this->assertTrue($this->plugin->connector()->isConfigured());
    }

    public function testConnector_AppliesDefaultCountryCode(): void
    {
        $this->plugin->saveSettings(['default_country_code' => '44']);

        $this->assertSame('442071234567', $this->plugin->connector()->normalizePhone('020 7123 4567'));
    }

    public function testRenderPluginView_RendersViewFromPluginDirectory(): void
    {
        $html = $this->plugin->renderPluginView('module_icon');

        $this->assertStringContainsString('plugins/whatsapp/icon', $html);
    }
}
