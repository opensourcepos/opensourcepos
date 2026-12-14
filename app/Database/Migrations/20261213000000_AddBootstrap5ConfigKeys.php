<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_AddBootstrap5ConfigKeys extends Migration
{
    /**
     * Perform a migration step.
     */
    public function up(): void
    {
        $image_values = [
            ['key' => 'rtl_language',               'value' => '0'],
            ['key' => 'color_mode',                 'value' => 'light'],
            ['key' => 'config_menu_position',       'value' => 'start'],
            ['key' => 'responsive_design',          'value' => '1'],
            ['key' => 'notify_horizontal_position', 'value' => 'center'],
            ['key' => 'notify_vertical_position',   'value' => 'bottom'],
        ];

        $this->db->table('app_config')->ignore(true)->insertBatch($image_values);
    }

    /**
     * Revert a migration step.
     */
    public function down(): void
    {
        // No need to remove necessary config values.
    }
}
