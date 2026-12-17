<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class PluginConfigTableCreate extends Migration
{
    public function up(): void
    {
        log_message('info', 'Migrating plugin_config table started');

        helper('migration');
        if (!executeScript(APPPATH . 'Database/Migrations/sqlscripts/3.5.0_PluginConfigTableCreate.sql')) {
            throw new RuntimeException('Migrating plugin_config table failed');
        }
    }

    public function down(): void
    {
        $this->db->table('grants')->where('permission_id', 'plugins')->delete();
        $this->db->table('permissions')->where('permission_id', 'plugins')->delete();
        $this->db->table('modules')->where('module_id', 'plugins')->delete();
        $this->forge->dropTable('plugin_migrations', true);
        $this->forge->dropTable('plugin_config', true);
    }
}
