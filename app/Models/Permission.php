<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class Permission extends Model
{
    protected $table = 'permissions';
    protected $primaryKey = 'permission_id';
    protected $useAutoIncrement = false;
    protected $useSoftDeletes = false;
    protected $allowedFields = ['permission_id', 'module_id'];

    public function register(string $permissionId, string $moduleId): bool
    {
        return (bool)$this->db->table('permissions')->ignore(true)->insert([
            'permission_id' => $permissionId,
            'module_id'     => $moduleId,
        ]);
    }

    public function unregister(string $permissionId): bool
    {
        return (bool)$this->db->table('permissions')->where('permission_id', $permissionId)->delete();
    }

    public function unregisterByModule(string $moduleId): bool
    {
        return (bool)$this->db->table('permissions')->where('module_id', $moduleId)->delete();
    }

    public function unregisterForPlugin(string $pluginId): bool
    {
        return (bool)$this->db->table('permissions')
            ->groupStart()
                ->where('permission_id', $pluginId)
                ->orWhere('LEFT(permission_id, ' . strlen($pluginId . '_') . ') =', $pluginId . '_')
                ->orWhere('module_id', $pluginId)
                ->orWhere('LEFT(module_id, ' . strlen($pluginId . '_') . ') =', $pluginId . '_')
            ->groupEnd()
            ->delete();
    }
}
