<?php

declare(strict_types=1);

namespace App\Plugins\FailingMigrationFixture\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use RuntimeException;

class FailingMigration
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Forge $forge,
    ) {
    }

    public function up(): void
    {
        throw new RuntimeException('migration failed');
    }
}
