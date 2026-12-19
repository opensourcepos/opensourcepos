<?php

declare(strict_types=1);

namespace Tests\Database\Migrations;

use App\Database\Migrations\AlignDatabaseCollation;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\TestLogger;
use RuntimeException;
use Tests\Support\DatabaseBootstrapTrait;

final class AlignDatabaseCollationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    private const TARGET = 'utf8mb4_unicode_520_ci';
    private const LEGACY = 'utf8mb4_general_ci';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->db->table('app_config')->like('key', 'collision_fixture', 'after')->delete();
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('plugin_collation_fixture'));

        parent::tearDown();
    }

    private function tableCollation(string $table): ?string
    {
        $row = $this->db->query(
            'SELECT TABLE_COLLATION AS collation FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->db->prefixTable($table)]
        )->getRowArray();

        return $row['collation'] ?? null;
    }

    private function databaseCollation(): string
    {
        return $this->db->query(
            'SELECT DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
        )->getRowArray()['collation'];
    }

    public function testUp_ConvertsMisalignedCoreTable(): void
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('dinner_tables')
            . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . self::LEGACY);
        $this->assertSame(self::LEGACY, $this->tableCollation('dinner_tables'));

        (new AlignDatabaseCollation())->up();

        $this->assertSame(self::TARGET, $this->tableCollation('dinner_tables'));
    }

    public function testUp_RestoresForeignKeysAfterConversion(): void
    {
        $foreignKeysBefore = $this->countForeignKeys();
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('dinner_tables')
            . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . self::LEGACY);

        (new AlignDatabaseCollation())->up();

        $this->assertSame($foreignKeysBefore, $this->countForeignKeys());
    }

    public function testUp_LeavesNonCoreTablesUntouched(): void
    {
        $this->db->query('CREATE TABLE ' . $this->db->prefixTable('plugin_collation_fixture')
            . ' (id INT NOT NULL PRIMARY KEY, label VARCHAR(50)) DEFAULT CHARSET=utf8mb4 COLLATE=' . self::LEGACY);

        (new AlignDatabaseCollation())->up();

        $this->assertSame(self::LEGACY, $this->tableCollation('plugin_collation_fixture'));
    }

    public function testUp_SetsDatabaseDefaultCollation(): void
    {
        $this->db->query('ALTER DATABASE ' . $this->db->escapeIdentifiers($this->db->getDatabase())
            . ' CHARACTER SET utf8mb4 COLLATE ' . self::LEGACY);
        $this->assertSame(self::LEGACY, $this->databaseCollation());

        (new AlignDatabaseCollation())->up();

        $this->assertSame(self::TARGET, $this->databaseCollation());
    }

    public function testUp_RejectsCollidingUniqueValuesAndLogsAffectedRows(): void
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('app_config')
            . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . self::LEGACY);
        $this->db->table('app_config')->insertBatch([
            ['key' => 'collision_fixture', 'value' => 'a'],
            ['key' => "collision_fixture\u{200E}", 'value' => 'b'],
        ]);

        try {
            (new AlignDatabaseCollation())->up();
            $this->fail('Expected a RuntimeException for colliding unique values');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($this->db->prefixTable('app_config'), $exception->getMessage());
        }

        $this->assertTrue(TestLogger::didLog('error', 'collision_fixture', false));
        $this->assertTrue(TestLogger::didLog('error', 'is shared by 2 rows', false));
        $this->assertSame(self::LEGACY, $this->tableCollation('app_config'));
    }

    private function countForeignKeys(): int
    {
        return (int) $this->db->query(
            'SELECT COUNT(*) AS total FROM information_schema.TABLE_CONSTRAINTS '
            . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        )->getRowArray()['total'];
    }
}
