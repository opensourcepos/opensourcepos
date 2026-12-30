<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

class AlignDatabaseCollation extends Migration
{
    private const CHARSET      = 'utf8mb4';
    private const COLLATION    = 'utf8mb4_unicode_520_ci';
    private const STRING_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    /**
     * Core tables only. Tables owned by plugins are deliberately not listed: plugin authors are
     * responsible for the collation of their own tables.
     */
    private const CORE_TABLES = [
        'app_config',
        'attribute_definitions',
        'attribute_links',
        'attribute_values',
        'cash_up',
        'customers',
        'customers_packages',
        'customers_points',
        'dinner_tables',
        'employees',
        'expense_categories',
        'expenses',
        'giftcards',
        'grants',
        'inventory',
        'item_kit_items',
        'item_kits',
        'item_quantities',
        'items',
        'items_taxes',
        'migrations',
        'modules',
        'people',
        'permissions',
        'receivings',
        'receivings_items',
        'sales',
        'sales_items',
        'sales_items_taxes',
        'sales_payments',
        'sales_reward_points',
        'sales_taxes',
        'sessions',
        'stock_locations',
        'suppliers',
        'tax_categories',
        'tax_codes',
        'tax_jurisdictions',
        'tax_rates',
    ];

    public function up(): void
    {
        helper('migration');

        $tables = $this->findMisalignedCoreTables();

        $this->assertNoCollationCollisions($tables);
        $this->alignDatabaseDefault();
        $this->convertTables($tables);
    }

    // Intentionally irreversible: converting back to a legacy collation would reintroduce the mismatch.
    public function down(): void
    {
    }

    private function alignDatabaseDefault(): void
    {
        try {
            $result = $this->db->query(
                'ALTER DATABASE ' . $this->db->escapeIdentifiers($this->db->getDatabase())
                . ' CHARACTER SET ' . self::CHARSET . ' COLLATE ' . self::COLLATION,
            );

            if ($result === false) {
                throw new RuntimeException((string) ($this->db->error()['message'] ?? 'unknown error'));
            }
        } catch (Throwable $exception) {
            log_message('warning', 'Could not set the database default collation to ' . self::COLLATION
                . '; skipping ALTER DATABASE: ' . $exception->getMessage());
        }
    }

    /**
     * @param list<string> $tables Prefixed table names.
     */
    private function convertTables(array $tables): void
    {
        if (empty($tables)) {
            return;
        }

        $this->db->query('SET FOREIGN_KEY_CHECKS = 0');

        // Checks are deliberately not restored on failure: a partial run leaves related string keys
        // with different collations, and re-enabling would make the session reject them. The setting
        // is session-scoped, and a retry only converts the tables still misaligned.
        foreach ($tables as $table) {
            $result = $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($table)
                . ' CONVERT TO CHARACTER SET ' . self::CHARSET . ' COLLATE ' . self::COLLATION,
            );

            if ($result === false) {
                throw new RuntimeException('Failed to convert ' . $table . ' to ' . self::COLLATION);
            }
        }

        $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return list<string> Prefixed names of core tables whose collation differs from the target.
     */
    private function findMisalignedCoreTables(): array
    {
        $prefixedTables = array_map(fn (string $table): string => $this->db->prefixTable($table), self::CORE_TABLES);

        $originalPrefix = overridePrefix('', $this->db);

        try {
            $result = $this->db->table('information_schema.TABLES')
                ->select('TABLE_NAME')
                ->where('TABLE_SCHEMA', $this->db->getDatabase())
                ->whereIn('TABLE_NAME', $prefixedTables)
                ->groupStart()
                ->where('TABLE_COLLATION IS NULL', null, false)
                ->orWhere('TABLE_COLLATION !=', self::COLLATION)
                ->groupEnd()
                ->get();
        } finally {
            overridePrefix($originalPrefix, $this->db);
        }

        if ($result === false) {
            throw new RuntimeException('Failed to look up table collations');
        }

        return array_column($result->getResultArray(), 'TABLE_NAME');
    }

    /**
     * utf8mb4_unicode_520_ci treats invisible characters (e.g. U+200E) as equal weight to nothing,
     * so values that were distinct under the old collation can collide under a UNIQUE or PRIMARY
     * key once converted. Detect that before any schema change and log exactly which rows collide
     * so they can be cleaned up.
     *
     * @param list<string> $tables Prefixed table names about to be converted.
     */
    private function assertNoCollationCollisions(array $tables): void
    {
        $problemTables = [];

        foreach ($tables as $table) {
            $messages          = [];
            $primaryKeyColumns = $this->getPrimaryKeyColumns($table);

            foreach ($this->getUniqueIndexes($table) as $indexName => $columns) {
                foreach ($this->findCollisions($table, $columns, $primaryKeyColumns) as $collision) {
                    $messages[] = sprintf(
                        'index `%s` (%s): value %s is shared by %d rows, row key(s) [%s]',
                        $indexName,
                        implode(', ', array_column($columns, 'name')),
                        json_encode($collision['values'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                        $collision['count'],
                        $collision['rowKeys'],
                    );
                }
            }

            if ($messages !== []) {
                $problemTables[] = $table;
                log_message('error', sprintf(
                    "Cannot convert %s to %s: rows collide on unique keys.\n  - %s",
                    $table,
                    self::COLLATION,
                    implode("\n  - ", $messages),
                ));
            }
        }

        if ($problemTables !== []) {
            throw new RuntimeException(
                'Cannot convert to ' . self::COLLATION . ': unique values collide in table(s) '
                . implode(', ', $problemTables) . '. Details, including the affected row keys, are in the error log. '
                . 'Clean up or merge the colliding rows before retrying this migration.',
            );
        }
    }

    /**
     * @return array<string, list<array{name: string, isString: bool, subPart: ?int}>> Unique indexes (including
     *                                                                                 the primary key) of the table that contain at least one string column, keyed by index name.
     */
    private function getUniqueIndexes(string $table): array
    {
        $originalPrefix = overridePrefix('', $this->db);

        try {
            $result = $this->db->table('information_schema.STATISTICS s')
                ->select('s.INDEX_NAME, s.COLUMN_NAME, s.SUB_PART, c.DATA_TYPE')
                ->join(
                    'information_schema.COLUMNS c',
                    'c.TABLE_SCHEMA = s.TABLE_SCHEMA AND c.TABLE_NAME = s.TABLE_NAME AND c.COLUMN_NAME = s.COLUMN_NAME',
                )
                ->where('s.TABLE_SCHEMA', $this->db->getDatabase())
                ->where('s.TABLE_NAME', $table)
                ->where('s.NON_UNIQUE', 0)
                ->orderBy('s.INDEX_NAME')
                ->orderBy('s.SEQ_IN_INDEX')
                ->get();
        } finally {
            overridePrefix($originalPrefix, $this->db);
        }

        if ($result === false) {
            throw new RuntimeException('Failed to look up unique indexes of ' . $table);
        }

        $indexes = [];

        foreach ($result->getResultArray() as $row) {
            $indexes[$row['INDEX_NAME']][] = [
                'name'     => $row['COLUMN_NAME'],
                'isString' => in_array(strtolower($row['DATA_TYPE']), self::STRING_TYPES, true),
                'subPart'  => $row['SUB_PART'] === null ? null : (int) $row['SUB_PART'],
            ];
        }

        return array_filter(
            $indexes,
            static fn (array $columns): bool => in_array(true, array_column($columns, 'isString'), true),
        );
    }

    /**
     * @return list<string>
     */
    private function getPrimaryKeyColumns(string $table): array
    {
        $originalPrefix = overridePrefix('', $this->db);

        try {
            $result = $this->db->table('information_schema.STATISTICS')
                ->select('COLUMN_NAME')
                ->where('TABLE_SCHEMA', $this->db->getDatabase())
                ->where('TABLE_NAME', $table)
                ->where('INDEX_NAME', 'PRIMARY')
                ->orderBy('SEQ_IN_INDEX')
                ->get();
        } finally {
            overridePrefix($originalPrefix, $this->db);
        }

        return $result === false ? [] : array_column($result->getResultArray(), 'COLUMN_NAME');
    }

    /**
     * @param list<array{name: string, isString: bool, subPart: ?int}> $columns
     * @param list<string>                                             $primaryKeyColumns
     *
     * @return list<array{values: list<mixed>, count: int, rowKeys: string}>
     */
    private function findCollisions(string $table, array $columns, array $primaryKeyColumns): array
    {
        $selects = [];
        $notNull = [];

        foreach ($columns as $position => $column) {
            $identifier = $this->db->escapeIdentifiers($column['name']);
            $expression = $column['isString']
                ? 'CONVERT(' . $identifier . ' USING ' . self::CHARSET . ') COLLATE ' . self::COLLATION
                : $identifier;

            if ($column['isString'] && $column['subPart'] !== null) {
                $expression = 'LEFT(' . $expression . ', ' . $column['subPart'] . ')';
            }

            $selects[] = $expression . ' AS c' . $position;
            $notNull[] = $identifier . ' IS NOT NULL';
        }

        $groupBy    = implode(', ', array_map(static fn (int $position): string => 'c' . $position, array_keys($columns)));
        $rowKeyCols = $primaryKeyColumns ?: array_column($columns, 'name');
        $rowKey     = "CONCAT_WS('/', " . implode(', ', array_map([$this->db, 'escapeIdentifiers'], $rowKeyCols)) . ')';

        $result = $this->db->query(
            'SELECT ' . implode(', ', $selects) . ', COUNT(*) AS duplicate_count, '
            . 'GROUP_CONCAT(' . $rowKey . " SEPARATOR ', ') AS row_keys "
            . 'FROM ' . $this->db->escapeIdentifiers($table) . ' '
            . 'WHERE ' . implode(' AND ', $notNull) . ' '
            . 'GROUP BY ' . $groupBy . ' HAVING duplicate_count > 1',
        );

        if ($result === false) {
            throw new RuntimeException('Failed to check ' . $table . ' for collation collisions');
        }

        $collisions = [];

        foreach ($result->getResultArray() as $row) {
            $values = [];

            foreach (array_keys($columns) as $position) {
                $values[] = $row['c' . $position];
            }

            $collisions[] = [
                'values'  => $values,
                'count'   => (int) $row['duplicate_count'],
                'rowKeys' => $row['row_keys'],
            ];
        }

        return $collisions;
    }
}
