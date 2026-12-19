<?php

declare(strict_types=1);

namespace Tests\Database\Seeds;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;

final class TestDatabaseBootstrapSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $seedOnce    = false;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    public function testReset_CreatesDatabaseWithConfiguredCharsetAndCollation(): void
    {
        $row = $this->db->query(
            'SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation '
            . 'FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
        )->getRowArray();
        $this->assertArrayHasKey('charset', $row, 'Existing keys are: ' . implode(', ', array_keys($row)));

        $this->assertSame('utf8mb4', $row['charset']);
        $this->assertArrayHasKey('collation', $row, 'Existing keys are: ' . implode(', ', array_keys($row)));
        $this->assertSame('utf8mb4_unicode_520_ci', $row['collation']);
    }
}
