<?php

declare(strict_types=1);

namespace App\Plugins\PassingMigrationFixture\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;

class PassingMigration
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Forge $forge,
    ) {
    }

    public function up(): void
    {
    }
}
