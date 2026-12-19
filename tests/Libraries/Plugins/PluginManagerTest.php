<?php

declare(strict_types=1);

namespace Tests\Libraries\Plugins;

use App\Libraries\Plugins\PluginManager;
use App\Models\PluginConfig;
use App\Models\PluginMigrationModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use ReflectionProperty;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\FailingMigrationFixture\FailingPlugin;
use Tests\Support\PassingMigrationFixture\PassingPlugin;
use Tests\Support\TestThrowingPlugin;

final class PluginManagerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private TestThrowingPlugin $plugin;
    private PluginConfig $configModel;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->db->resetDataCache();

        $this->plugin      = new TestThrowingPlugin();
        $this->configModel = new PluginConfig();
        $this->db->table('plugin_config')->where('plugin_id', 'testthrowing')->delete();
        $this->db->table('plugin_migrations')->where('plugin_id', 'testthrowing')->delete();
    }

    protected function tearDown(): void
    {
        $this->db->table('plugin_config')->where('plugin_id', 'testthrowing')->delete();
        $this->db->table('plugin_migrations')->where('plugin_id', 'testthrowing')->delete();

        parent::tearDown();
    }

    private function managerWithPlugin(): PluginManager
    {
        $manager  = new PluginManager();
        $property = new ReflectionProperty(PluginManager::class, 'plugins');
        $property->setValue($manager, ['testthrowing' => $this->plugin]);

        return $manager;
    }

    private function managerWithFixturePlugin(TestThrowingPlugin $plugin): PluginManager
    {
        $manager = new class () extends PluginManager {
            protected function getMigrationsPath(string $pluginDirName): string
            {
                return ROOTPATH . "tests/Support/{$pluginDirName}/Migrations/";
            }
        };
        $property = new ReflectionProperty(PluginManager::class, 'plugins');
        $property->setValue($manager, ['testthrowing' => $plugin]);

        return $manager;
    }

    public function testEnablePlugin_LeavesFlagsUnsetWhenInstallThrows(): void
    {
        $this->plugin->installThrows = true;
        $manager = $this->managerWithPlugin();

        $this->assertFalse($manager->enablePlugin('testthrowing'));

        $this->assertFalse($manager->isPluginEnabled('testthrowing'));
        $this->assertFalse($manager->isPluginInstalled('testthrowing'));
        $this->assertNull($this->configModel->getValue('testthrowing', 'enabled'));
        $this->assertNull($this->configModel->getValue('testthrowing', 'installed'));
    }

    public function testEnablePlugin_LeavesFlagsUnsetWhenInstallReturnsFalse(): void
    {
        $this->plugin->installResult = false;
        $manager = $this->managerWithPlugin();

        $this->assertFalse($manager->enablePlugin('testthrowing'));

        $this->assertNull($this->configModel->getValue('testthrowing', 'enabled'));
        $this->assertNull($this->configModel->getValue('testthrowing', 'installed'));
    }

    public function testEnablePlugin_SetsFlagsOnSuccess(): void
    {
        $manager = $this->managerWithPlugin();

        $this->assertTrue($manager->enablePlugin('testthrowing'));

        $this->assertTrue($manager->isPluginEnabled('testthrowing'));
        $this->assertTrue($manager->isPluginInstalled('testthrowing'));
    }

    public function testIsPluginEnabled_ReflectsDisableAfterCachedRead(): void
    {
        $manager = $this->managerWithPlugin();
        $manager->enablePlugin('testthrowing');
        $this->assertTrue($manager->isPluginEnabled('testthrowing'));

        $manager->disablePlugin('testthrowing');

        $this->assertFalse($manager->isPluginEnabled('testthrowing'));
    }

    public function testIsPluginInstalled_ReflectsUninstallAfterCachedRead(): void
    {
        $manager = $this->managerWithPlugin();
        $manager->enablePlugin('testthrowing');
        $this->assertTrue($manager->isPluginInstalled('testthrowing'));

        $this->assertTrue($manager->uninstallPlugin('testthrowing'));

        $this->assertFalse($manager->isPluginInstalled('testthrowing'));
        $this->assertFalse($manager->isPluginEnabled('testthrowing'));
    }

    public function testSetSetting_InvalidatesCachedConfig(): void
    {
        $manager = $this->managerWithPlugin();
        $this->assertFalse($manager->isPluginEnabled('testthrowing'));

        $manager->setSetting('testthrowing', 'enabled', '1');

        $this->assertTrue($manager->isPluginEnabled('testthrowing'));
    }

    public function testEnablePlugin_LeavesFlagsUnsetWhenMigrationThrows(): void
    {
        $manager = $this->managerWithFixturePlugin(new FailingPlugin());

        $this->assertFalse($manager->enablePlugin('testthrowing'));

        $this->assertFalse($manager->isPluginEnabled('testthrowing'));
        $this->assertFalse($manager->isPluginInstalled('testthrowing'));
        $this->assertNull($this->configModel->getValue('testthrowing', 'enabled'));
        $this->assertNull($this->configModel->getValue('testthrowing', 'installed'));
        $this->assertSame(0, (new PluginMigrationModel())->getVersion('testthrowing'));
    }

    public function testEnablePlugin_RunsPendingMigrationAndRecordsVersion(): void
    {
        $manager = $this->managerWithFixturePlugin(new PassingPlugin());

        $this->assertTrue($manager->enablePlugin('testthrowing'));

        $this->assertTrue($manager->isPluginEnabled('testthrowing'));
        $this->assertTrue($manager->isPluginInstalled('testthrowing'));
        $this->assertSame(20260101000000, (new PluginMigrationModel())->getVersion('testthrowing'));
    }
}
