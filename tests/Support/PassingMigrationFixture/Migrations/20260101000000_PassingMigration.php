<?php

namespace App\Plugins\PassingMigrationFixture\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;

class PassingMigration
{
    public function __construct(
        private BaseConnection $db,
        private Forge $forge,
    ) {
    }

    public function up(): void
    {
    }
}
