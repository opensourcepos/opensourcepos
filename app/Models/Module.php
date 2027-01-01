<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;

/**
 * Module class
 */
class Module extends Model
{
    protected $table = 'modules';
    protected $primaryKey = 'module_id';
    protected $useAutoIncrement = false;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'name_lang_key',
        'desc_lang_key',
        'sort',
    ];

    public function get_module_name(string $module_id): string
    {
        $builder = $this->db->table('modules');
        $query = $builder->getWhere(['module_id' => $module_id], 1);

        if ($query->getNumRows() === 1) {
            $row = $query->getRow();

            return lang('Module.' . $row->module_id);
        }

        return lang('Error.unknown');
    }

    public function get_module_desc(string $module_id): string
    {
        $builder = $this->db->table('modules');
        $query = $builder->getWhere(['module_id' => $module_id], 1);

        if ($query->getNumRows() === 1) {
            $row = $query->getRow();

            return lang('Module.' . $row->module_id . '_desc');
        }

        return lang('Error.unknown');
    }

    public function get_all_permissions(): ResultInterface
    {
        $builder = $this->db->table('permissions');

        return $builder->get();
    }

    public function get_all_subpermissions(): ResultInterface
    {
        $builder = $this->db->table('permissions');
        $builder->join('modules AS modules', 'modules.module_id = permissions.module_id');

        // Can't quote the parameters correctly when using different operators
        $builder->where('modules.module_id != ', 'permission_id', false);

        return $builder->get();
    }

    public function get_all_modules(): ResultInterface
    {
        $builder = $this->db->table('modules');
        $builder->orderBy('sort', 'asc');

        return $builder->get();
    }

    public function get_allowed_home_modules(int $person_id): ResultInterface
    {
        $menus = ['home', 'both'];
        $builder = $this->db->table('modules');
        $builder->join('permissions', 'permissions.permission_id = modules.module_id');
        $builder->join('grants', 'permissions.permission_id = grants.permission_id');
        $builder->where('person_id', $person_id);
        $builder->whereIn('menu_group', $menus);
        $builder->where('sort !=', 0);
        $builder->orderBy('sort', 'asc');

        return $builder->get();
    }

    public function get_allowed_office_modules(int $person_id): ResultInterface
    {
        $menus = ['office', 'both'];
        $builder = $this->db->table('modules');
        $builder->join('permissions', 'permissions.permission_id = modules.module_id');
        $builder->join('grants', 'permissions.permission_id = grants.permission_id');
        $builder->where('person_id', $person_id);
        $builder->whereIn('menu_group', $menus);
        $builder->where('sort !=', 0);
        $builder->orderBy('sort', 'asc');

        return $builder->get();
    }

    /**
     * Gets the allowed navigation modules for the selected menu group.
     */
    public function getNavigationModules(int $personId, ?string $menuGroup, bool $hasOfficeGrant): array
    {
        $allowedModules = $menuGroup === 'home'
            ? $this->get_allowed_home_modules($personId)->getResult()
            : $this->get_allowed_office_modules($personId)->getResult();

        if ($menuGroup !== 'home' || $allowedModules !== []) {
            return $allowedModules;
        }

        $officeModules = $this->get_allowed_office_modules($personId)->getResult();

        if ($officeModules === []) {
            return $allowedModules;
        }

        // Office-only employees need a way into their modules, unless the Office group is hidden.
        $builder = $this->db->table('modules');
        $builder->where('module_id', 'office');
        $builder->where('sort !=', 0);
        $officeModule = $builder->get()->getRow();

        if ($officeModule === null) {
            return $allowedModules;
        }

        if ($hasOfficeGrant) {
            return [$officeModule];
        }

        // Without the Office grant its page is out of reach, so link to the modules themselves.
        // Home can be in the Office group too, but it is the page these links are shown on.
        // A module that would refuse the employee, such as Reports without any report permission, is left out.
        $employee = model(Employee::class);

        return array_values(array_filter(
            $officeModules,
            static fn (object $module): bool => $module->module_id !== 'home' && $employee->has_module_grant($module->module_id, $personId)
        ));
    }

    /**
     * This method is used to set the show the office navigation icon on the home page
     * which happens when the sort value is greater than zero
     */
    public function set_show_office_group(bool $show_office_group): void
    {
        if ($show_office_group) {
            $sort = 999;
        } else {
            $sort = 0;
        }

        $modules_data = ['sort' => $sort];

        $builder = $this->db->table('modules');
        $builder->where('module_id', 'office');
        $builder->update($modules_data);
    }

    /**
     * This method is used to show the office navigation icon on the home page
     * which happens when the sort value is greater than zero
     */
    public function get_show_office_group(): int
    {
        $builder = $this->db->table('modules');
        $builder->select('sort');
        $builder->where('module_id', 'office');

        return $builder->get()->getRow()->sort;
    }

    public function registerModule(string $moduleId, int $sort): bool
    {
        return (bool)$this->db->table('modules')->ignore(true)->insert([
            'module_id'     => $moduleId,
            'name_lang_key' => 'module_' . $moduleId,
            'desc_lang_key' => 'module_' . $moduleId . '_desc',
            'sort'          => $sort,
        ]);
    }

    public function unregisterModule(string $moduleId): bool
    {
        return (bool)$this->db->table('modules')->where('module_id', $moduleId)->delete();
    }

    public function unregisterForPlugin(string $pluginId): bool
    {
        return (bool)$this->db->table('modules')
            ->groupStart()
                ->where('module_id', $pluginId)
                ->orWhere('LEFT(module_id, ' . strlen($pluginId . '_') . ') =', $pluginId . '_')
            ->groupEnd()
            ->delete();
    }
}
