<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\PluginConfig;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;

final class PluginConfigTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private PluginConfig $config;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->config = new PluginConfig();
        $this->db->table('plugin_config')->where('plugin_id', 'cfgtest')->delete();
    }

    protected function tearDown(): void
    {
        $this->db->table('plugin_config')->where('plugin_id', 'cfgtest')->delete();

        parent::tearDown();
    }

    public function testBatchSave_PersistsAllKeys(): void
    {
        $this->assertTrue($this->config->batchSave('cfgtest', ['api_key' => 'abc', 'list_id' => '42']));

        $this->assertSame('abc', $this->config->getValue('cfgtest', 'api_key'));
        $this->assertSame('42', $this->config->getValue('cfgtest', 'list_id'));
    }

    public function testBatchSave_DropsReservedControlKeys(): void
    {
        $this->config->setValue('cfgtest', 'enabled', '0', true);

        $this->assertTrue($this->config->batchSave('cfgtest', ['enabled' => '1', 'installed' => '1', 'api_key' => 'abc']));

        $this->assertSame('0', $this->config->getValue('cfgtest', 'enabled'));
        $this->assertNull($this->config->getValue('cfgtest', 'installed'));
        $this->assertSame('abc', $this->config->getValue('cfgtest', 'api_key'));
    }

    public function testBatchSave_DropsKeysStoredAsControl(): void
    {
        $this->config->setValue('cfgtest', 'custom_flag', 'keep', true);

        $this->assertTrue($this->config->batchSave('cfgtest', ['custom_flag' => 'overwritten']));

        $this->assertSame('keep', $this->config->getValue('cfgtest', 'custom_flag'));
    }

    public function testIsControlKey_RecognizesReservedAndStoredControlKeys(): void
    {
        $this->config->setValue('cfgtest', 'custom_flag', '1', true);
        $this->config->setValue('cfgtest', 'plain', '1');

        $this->assertTrue($this->config->isControlKey('cfgtest', 'enabled'));
        $this->assertTrue($this->config->isControlKey('cfgtest', 'installed'));
        $this->assertTrue($this->config->isControlKey('cfgtest', 'custom_flag'));
        $this->assertFalse($this->config->isControlKey('cfgtest', 'plain'));
        $this->assertFalse($this->config->isControlKey('cfgtest', 'missing'));
    }

    public function testBatchSave_RollsBackAndReturnsFalseWhenSetValueFails(): void
    {
        $config = new class () extends PluginConfig {
            public function setValue(string $pluginId, string $key, string $value, bool $isControl = false): bool
            {
                if ($key === 'list_id') {
                    return false;
                }

                return parent::setValue($pluginId, $key, $value, $isControl);
            }
        };

        $this->assertFalse($config->batchSave('cfgtest', ['api_key' => 'abc', 'list_id' => '42']));

        $this->assertNull($this->config->getValue('cfgtest', 'api_key'));
        $this->assertSame(0, $this->db->transDepth);
    }
}
