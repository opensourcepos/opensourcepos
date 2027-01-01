<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * Rewards class
 */
class Rewards extends Model
{
    protected $table = 'sales_reward_points';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'sale_id',
        'earned',
        'used',
    ];

    /**
     * Inserts a reward
     * @param array<string, mixed> $rewardsData
     */
    public function save_value(array &$rewardsData): bool
    {
        $builder = $this->db->table('sales_reward_points');

        if ($builder->insert($rewardsData)) {
            $rewardsData['id'] = $this->db->insertID();

            return true;
        }

        return false;
    }
}
