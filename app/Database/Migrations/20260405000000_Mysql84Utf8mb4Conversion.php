<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

class Migration_Mysql84Utf8mb4Conversion extends Migration
{
    public function up(): void
    {
        helper('migration');

        $this->assertNoCollationCollisions();

        $foreignKeys = dropAllForeignKeyConstraints();
        $droppedIndexes = [];

        try {
            $this->dropPeopleNameIndex($droppedIndexes);

            $script = APPPATH . 'Database/Migrations/sqlscripts/3.4.3_mysql84_utf8mb4_conversion.sql';
            $errors = [];
            if (!executeScript($script, false, $this->db, $errors)) {
                throw new RuntimeException('Failed to execute utf8mb4 conversion migration: ' . $script . ($errors ? ': ' . implode('; ', $errors) : ''));
            }

            $this->readdPeopleNameIndexes($droppedIndexes);
        } catch (Throwable $exception) {
            log_message('error', 'utf8mb4 conversion failed; recovering dropped foreign keys: '
                . json_encode($foreignKeys));

            try {
                recreateForeignKeyConstraints($foreignKeys);
            } catch (Throwable $restoreError) {
                log_message('error', 'Foreign key recovery failed: ' . $restoreError->getMessage());
            }

            try {
                $this->readdPeopleNameIndexes($droppedIndexes);
            } catch (Throwable $restoreError) {
                log_message('error', 'Index recovery failed: ' . $restoreError->getMessage());
            }

            throw $exception;
        }

        recreateForeignKeyConstraints($foreignKeys);
    }

    // Intentionally irreversible: converting back to utf8 could cause data loss for utf8mb4 characters.
    public function down(): void
    {
    }

    /**
     * Drops any index on the people table that covers exactly the four name-search columns
     * (first_name, last_name, email, phone_number), regardless of its name or column order.
     * Under utf8mb4 a full-width composite index over these varchar(255) columns exceeds
     * InnoDB's 3072-byte key limit, which aborts the conversion. Appends the column order of
     * each dropped index to $dropped so readdPeopleNameIndexes() can restore it with (191) prefixes.
     * @param mixed[][] $dropped
     */
    private function dropPeopleNameIndex(array &$dropped): void
    {
        $table = $this->db->prefixTable('people');
        $targetColumns = ['email', 'first_name', 'last_name', 'phone_number'];

        $indexes = $this->db->query("
            SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns, COUNT(*) AS parts, MAX(NON_UNIQUE) AS non_unique
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = '{$table}'
                AND INDEX_TYPE = 'BTREE'
            GROUP BY INDEX_NAME
        ")->getResultArray();

        foreach ($indexes as $index) {
            $columns = array_map(trim(...), explode(',', $index['columns']));
            $sorted = $columns;
            sort($sorted);

            if ($sorted === $targetColumns && (int) $index['parts'] === count($targetColumns) && (int) $index['non_unique'] === 1) {
                $escapedName = str_replace('`', '``', $index['INDEX_NAME']);
                $this->db->query('ALTER TABLE `' . $table . '` DROP INDEX `' . $escapedName . '`');
                $dropped[] = $columns;
            }
        }
    }

    /**
     * Re-adds each dropped index with its original column order, using (191) prefixes so the
     * key fits within InnoDB's 3072-byte limit under utf8mb4. The standard first-name-first
     * index is ensured unless an equivalent index already exists, matching the migration's
     * previous behavior.
     */
    private function readdPeopleNameIndexes(array $dropped): void
    {
        $table = $this->db->prefixTable('people');
        $standard = ['first_name', 'last_name', 'email', 'phone_number'];
        $orders = [];
        foreach ($dropped as $columns) {
            $orders[implode(',', $columns)] = $columns;
        }
        $orders[implode(',', $standard)] = $standard;

        $existing = $this->db->query("
            SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = '{$table}'
                AND INDEX_TYPE = 'BTREE'
                AND NON_UNIQUE = 1
            GROUP BY INDEX_NAME
            HAVING COUNT(COLUMN_NAME) = COUNT(*)
        ")->getResultArray();
        $existingOrders = array_flip(array_column($existing, 'cols'));

        foreach ($orders as $columns) {
            if (isset($existingOrders[implode(',', $columns)])) {
                continue;
            }
            $parts = array_map(static fn (string $column): string => '`' . str_replace('`', '``', $column) . '`(191)', $columns);
            if (!$this->db->query('ALTER TABLE ' . $table . ' ADD INDEX(' . implode(', ', $parts) . ')')) {
                throw new RuntimeException('Failed to add composite index on people table');
            }
        }
    }

    /**
     * utf8mb4_unicode_520_ci treats invisible/ignorable Unicode characters (e.g. the LTR
     * mark U+200E) as equal weight to nothing, unlike utf8_general_ci. Values that were
     * previously distinct under a UNIQUE constraint can collide once converted, which aborts
     * the ALTER TABLE mid-script. Detect those collisions up front and fail with an actionable
     * message rather than the raw "Duplicate entry" error partway through the conversion.
     */
    private function assertNoCollationCollisions(): void
    {
        $uniqueColumns = $this->db->query("
            SELECT DISTINCT s.TABLE_NAME, s.COLUMN_NAME
            FROM information_schema.STATISTICS s
            JOIN information_schema.COLUMNS c
                ON c.TABLE_SCHEMA = s.TABLE_SCHEMA
                AND c.TABLE_NAME = s.TABLE_NAME
                AND c.COLUMN_NAME = s.COLUMN_NAME
            WHERE s.TABLE_SCHEMA = DATABASE()
                AND s.NON_UNIQUE = 0
                AND s.TABLE_NAME LIKE '" . $this->db->getPrefix() . "%'
                AND c.DATA_TYPE IN ('char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext')
                AND (
                    SELECT COUNT(*) FROM information_schema.STATISTICS s2
                    WHERE s2.TABLE_SCHEMA = s.TABLE_SCHEMA
                        AND s2.TABLE_NAME = s.TABLE_NAME
                        AND s2.INDEX_NAME = s.INDEX_NAME
                ) = 1
        ")->getResultArray();

        $problems = [];
        foreach ($uniqueColumns as $uniqueColumn) {
            $table = $uniqueColumn['TABLE_NAME'];
            $column = $uniqueColumn['COLUMN_NAME'];

            $collisions = $this->db->query("
                SELECT CONVERT(`{$column}` USING utf8mb4) COLLATE utf8mb4_unicode_520_ci AS value,
                       COUNT(*) AS count
                FROM `{$table}`
                WHERE `{$column}` IS NOT NULL
                GROUP BY CONVERT(`{$column}` USING utf8mb4) COLLATE utf8mb4_unicode_520_ci
                HAVING count > 1
            ")->getResultArray();

            if ($collisions) {
                $problems[] = "{$table}.{$column} (" . count($collisions) . ' colliding value(s))';
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'Cannot convert to utf8mb4: the following unique column(s) contain values that '
                . 'collide under utf8mb4_unicode_520_ci (often due to invisible Unicode characters '
                . "that this collation treats as equivalent):\n  - " . implode("\n  - ", $problems)
                . "\nClean up or merge the colliding rows before retrying this migration."
            );
        }
    }
}
