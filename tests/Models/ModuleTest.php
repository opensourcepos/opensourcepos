<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Module;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;

final class ModuleTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace  = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    public function testGetNavigationModules_AddsOfficeForOfficeOnlyEmployee(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'office', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', true);

        $this->assertSame(['office'], array_column($modules, 'module_id'));
    }

    public function testGetNavigationModules_ReturnsOfficeModulesInOrderWithoutOfficeGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
                ['permission_id' => 'employees', 'menu_group' => 'office'],
                ['permission_id' => 'taxes', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', false);

        $this->assertSame(['employees', 'taxes', 'config'], array_column($modules, 'module_id'));
    }

    public function testGetNavigationModules_ReturnsEmptyArrayWithOnlyHomeInOfficeGroup(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', false);

        $this->assertSame([], $modules);
    }

    public function testGetNavigationModules_OmitsOfficeModulesTheEmployeeCannotOpen(): void
    {
        // Reports needs at least one report permission besides its own grant
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
                ['permission_id' => 'reports', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', false);

        $this->assertSame(['config'], array_column($modules, 'module_id'));
    }

    public function testGetNavigationModules_ReturnsOnlyHomeModulesWhenBothGroupsAreUsed(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', false);

        $this->assertSame(['sales'], array_column($modules, 'module_id'));
    }

    public function testGetNavigationModules_OmitsOfficeModulesWithoutOfficeGrantWhenOfficeGroupHidden(): void
    {
        $module = model(Module::class);
        $originalSort = $module->get_show_office_group();

        try {
            $module->set_show_office_group(false);

            $personId = $this->createEmployee(
                grants: [
                    ['permission_id' => 'home', 'menu_group' => 'office'],
                    ['permission_id' => 'config', 'menu_group' => 'office'],
                ]
            );

            $modules = $module->getNavigationModules($personId, 'home', false);

            $this->assertSame([], $modules);
        } finally {
            $module->set_show_office_group($originalSort > 0);
        }
    }

    public function testGetNavigationModules_OmitsOfficeWhenOfficeGroupHidden(): void
    {
        $module = model(Module::class);
        $originalSort = $module->get_show_office_group();

        try {
            $module->set_show_office_group(false);

            $personId = $this->createEmployee(
                grants: [
                    ['permission_id' => 'home', 'menu_group' => 'office'],
                    ['permission_id' => 'office', 'menu_group' => 'office'],
                    ['permission_id' => 'config', 'menu_group' => 'office'],
                ]
            );

            $modules = $module->getNavigationModules($personId, 'home', true);

            $this->assertSame([], $modules);
        } finally {
            $module->set_show_office_group($originalSort > 0);
        }
    }

    public function testGetNavigationModules_ReturnsHomeModulesWithoutOfficeFallback(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', true);

        $moduleIds = array_column($modules, 'module_id');

        $this->assertContains('sales', $moduleIds);
        $this->assertNotContains('office', $moduleIds);
    }

    public function testGetNavigationModules_ReturnsEmptyArrayForEmptyOfficeMenu(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'office', true);

        $this->assertSame([], $modules);
    }

    public function testRegisterModule_IsIdempotent(): void
    {
        $module = model(Module::class);

        $this->assertTrue($module->registerModule('zzplug', 500));
        $this->assertTrue($module->registerModule('zzplug', 500));

        $this->assertSame(1, $this->db->table('modules')->where('module_id', 'zzplug')->countAllResults());

        $module->unregisterModule('zzplug');
    }

    public function testUnregisterForPlugin_RemovesOnlyPluginPrefixedModules(): void
    {
        $module = model(Module::class);
        $module->registerModule('zzplug', 500);
        $module->registerModule('zzplug_extra', 500);
        $module->registerModule('zzplugin', 500);

        $this->assertTrue($module->unregisterForPlugin('zzplug'));

        $this->assertSame(0, $this->db->table('modules')->where('module_id', 'zzplug')->countAllResults());
        $this->assertSame(0, $this->db->table('modules')->where('module_id', 'zzplug_extra')->countAllResults());
        $this->assertSame(1, $this->db->table('modules')->where('module_id', 'zzplugin')->countAllResults());

        $module->unregisterModule('zzplugin');
    }
}
