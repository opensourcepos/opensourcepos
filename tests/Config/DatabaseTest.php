<?php

declare(strict_types=1);

namespace Tests\Config;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class DatabaseTest extends CIUnitTestCase
{
    public function testGroups_UseUnicode520Collation(): void
    {
        $config = new Database();

        foreach (['default', 'tests', 'development'] as $group) {
            $this->assertSame('utf8mb4', $config->{$group}['charset'], $group);
            $this->assertSame('utf8mb4_unicode_520_ci', $config->{$group}['DBCollat'], $group);
        }
    }
}
