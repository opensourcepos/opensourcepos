<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class Grant extends Model
{
    protected $table = 'grants';
    protected $useSoftDeletes = false;
    protected $allowedFields = ['permission_id', 'person_id', 'menu_group'];

    public function grantToPerson(string $permissionId, int $personId, string $menuGroup): bool
    {
        return (bool)$this->db->table('grants')->ignore(true)->insert([
            'permission_id' => $permissionId,
            'person_id'     => $personId,
            'menu_group'    => $menuGroup,
        ]);
    }
}
