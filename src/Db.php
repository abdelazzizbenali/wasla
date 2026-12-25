<?php

declare(strict_types=1);

namespace Transit;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Database layer.
 *
 * A thin, dialect-aware wrapper over PDO that can describe itself: the admin
 * engine, the validators and the UI are all generated from the live schema, so
 * nothing has to be duplicated per table.
 */
final class Db
{
    private static ?PDO $pdo = null;
    private static ?array $meta = null;
    private static array $config = [];
    public static array $log = [];

    public static function boot(array $config): void
    {
        self::$config = $config;
    }

    public static function driver(): string
    {
        return (string) (self::$config['driver'] ?? 'sqlite');
    }

    public static function config(): array
    {
        return self::$config;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        if (self::driver() === 'mysql') {
            $c = self::$config['mysql'];
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['database'], $c['charset']);
            try {
                $pdo = new PDO($dsn, $c['user'], $c['password'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ]);
            } catch (PDOException $e) {
                throw new RuntimeException('MySQL connection failed: ' . $e->getMessage(), 0, $e);
            }
            $pdo->exec("SET time_zone = '+01:00'");
            return self::$pdo = $pdo;
        }

        $path = self::$config['sqlite']['path'];
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $fresh = !is_file($path) || filesize($path) === 0;
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        if ($fresh) {
            self::$pdo = $pdo;
            self::provisionSqlite($pdo);
        }

        return self::$pdo = $pdo;
    }

    /** Create the SQLite schema (and demo seed) from the generated DDL file. */
    private static function provisionSqlite(PDO $pdo): void
    {
        $schema = dirname(__DIR__) . '/db/schema.sqlite.sql';
        if (!is_file($schema)) {
            throw new RuntimeException('Missing db/schema.sqlite.sql — run: node bin/php.mjs db/translate.php');
        }
        $pdo->exec('PRAGMA foreign_keys = OFF');
        foreach (Sql::splitStatements((string) file_get_contents($schema)) as $statement) {
            $pdo->exec($statement);
        }
        $pdo->exec('PRAGMA foreign_keys = ON');

        if ((self::$config['app']['auto_provision'] ?? true) === true) {
            require_once __DIR__ . '/Seed.php';
            Seed::run($pdo, (string) self::$config['app']['currency']);
        }
        self::$meta = null;
    }

    // -----------------------------------------------------------------
    // query helpers
    // -----------------------------------------------------------------

    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $start = microtime(true);
        $statement = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with((string) $key, ':') ? (string) $key : ':' . $key);
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($name, $value, $type);
        }
        $statement->execute();
        self::$log[] = ['sql' => $sql, 'ms' => round((microtime(true) - $start) * 1000, 2)];
        return $statement;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function scalar(string $sql, array $params = [], mixed $default = null): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? $default : $value;
    }

    public static function insert(string $table, array $row): int
    {
        $columns = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::qi($table),
            implode(', ', array_map([self::class, 'qi'], $columns)),
            implode(', ', array_map(static fn($c) => ':' . $c, $columns))
        );
        self::run($sql, $row);
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $row, array $where, array $params = []): int
    {
        $sets = implode(', ', array_map(static fn($c) => self::qi($c) . ' = :set_' . $c, array_keys($row)));
        $conds = implode(' AND ', array_map(static fn($c) => self::qi($c) . ' = :where_' . $c, array_keys($where)));
        $bind = [];
        foreach ($row as $key => $value) {
            $bind['set_' . $key] = $value;
        }
        foreach ($where as $key => $value) {
            $bind['where_' . $key] = $value;
        }
        return self::run(sprintf('UPDATE %s SET %s WHERE %s', self::qi($table), $sets, $conds), $bind + $params)->rowCount();
    }

    public static function delete(string $table, array $where): int
    {
        $conds = implode(' AND ', array_map(static fn($c) => self::qi($c) . ' = :where_' . $c, array_keys($where)));
        $bind = [];
        foreach ($where as $key => $value) {
            $bind['where_' . $key] = $value;
        }
        return self::run(sprintf('DELETE FROM %s WHERE %s', self::qi($table), $conds), $bind)->rowCount();
    }

    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $callback();
        }
        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function qi(string $identifier): string
    {
        if (self::driver() === 'mysql') {
            return '`' . str_replace('`', '``', $identifier) . '`';
        }
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /** Dialect-aware "now" expression. */
    public static function nowExpr(): string
    {
        return 'CURRENT_TIMESTAMP';
    }

    public static function dateExpr(string $column): string
    {
        return 'DATE(' . $column . ')';
    }

    /** Day bucket expression, e.g. 2024-05-01 */
    public static function dayExpr(string $column): string
    {
        return self::driver() === 'mysql'
            ? 'DATE(' . $column . ')'
            : "strftime('%Y-%m-%d', " . $column . ')';
    }

    /** Hour-of-day bucket expression, e.g. 07 */
    public static function hourExpr(string $column): string
    {
        return self::driver() === 'mysql'
            ? 'HOUR(' . $column . ')'
            : "CAST(strftime('%H', " . $column . ') AS INTEGER)';
    }

    public static function monthExpr(string $column): string
    {
        return self::driver() === 'mysql'
            ? "DATE_FORMAT(" . $column . ", '%Y-%m')"
            : "strftime('%Y-%m', " . $column . ')';
    }

    public static function concat(array $columns, string $separator = ' '): string
    {
        // columns may be qualified (`c.first_name`) → quote every part so the
        // database reads an identifier, not a string literal
        $quoted = array_map(static function (string $column): string {
            return implode('.', array_map([self::class, 'qi'], explode('.', $column)));
        }, $columns);
        if (self::driver() === 'mysql') {
            return 'CONCAT_WS(' . self::pdo()->quote($separator) . ', ' . implode(', ', $quoted) . ')';
        }
        $glue = "'" . str_replace("'", "''", $separator) . "'";
        return '(' . implode(' || ' . $glue . ' || ', $quoted) . ')';
    }

    /** Relative date helper used by reports (days back from today). */
    public static function daysAgo(int $days): string
    {
        return date('Y-m-d', strtotime('-' . $days . ' days'));
    }

    // -----------------------------------------------------------------
    // introspection
    // -----------------------------------------------------------------

    /** @return array<string,array> table => metadata */
    public static function meta(): array
    {
        if (self::$meta !== null) {
            return self::$meta;
        }

        $cacheFile = dirname(__DIR__) . '/var/cache/meta-' . self::driver() . '.json';
        $signature = self::schemaSignature();
        if (is_file($cacheFile)) {
            $cached = Json::decode((string) file_get_contents($cacheFile));
            if (is_array($cached) && ($cached['signature'] ?? null) === $signature) {
                return self::$meta = $cached['tables'];
            }
        }

        $tables = self::driver() === 'mysql' ? self::introspectMysql() : self::introspectSqlite();

        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cacheFile, Json::encode(['signature' => $signature, 'tables' => $tables]));

        return self::$meta = $tables;
    }

    private static function schemaSignature(): string
    {
        if (self::driver() === 'mysql') {
            return 'mysql:' . self::$config['mysql']['database'];
        }
        $path = self::$config['sqlite']['path'];
        return 'sqlite:' . (is_file($path) ? filemtime($path) . '-' . filesize($path) : 'none');
    }

    private static function introspectSqlite(): array
    {
        $pdo = self::pdo();
        $tables = [];
        $names = array_column(
            self::all("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"),
            'sql',
            'name'
        );

        foreach ($names as $table => $createSql) {
            $columns = [];
            $pk = [];
            foreach (self::all('PRAGMA table_info(' . self::qi($table) . ')') as $info) {
                $name = $info['name'];
                $type = strtoupper((string) $info['type']);
                $columns[$name] = [
                    'name' => $name,
                    'type' => self::normalizeType($type),
                    'sql_type' => $type,
                    'null' => (int) $info['notnull'] === 0,
                    'default' => $info['dflt_value'],
                    'pk' => (int) $info['pk'] > 0,
                    'auto' => false,
                    'enum' => null,
                    'ref' => null,
                    'unique' => false,
                    'max' => self::lengthFromType($type),
                ];
                if ((int) $info['pk'] > 0) {
                    $pk[(int) $info['pk']] = $name;
                }
            }
            ksort($pk);
            $pk = array_values($pk);

            // enums + auto increment live in the stored CREATE TABLE text
            if ($createSql) {
                foreach ($columns as $name => &$column) {
                    $pattern = '/"' . preg_quote($name, '/') . '"\s+IN\s*\(([^)]*)\)/i';
                    if (preg_match($pattern, $createSql, $m)) {
                        preg_match_all("/'((?:[^']|'')*)'/", $m[1], $values);
                        $column['enum'] = array_map(static fn($v) => str_replace("''", "'", $v), $values[1]);
                    }
                    if (str_contains($createSql, '"' . $name . '" INTEGER PRIMARY KEY AUTOINCREMENT')
                        || str_contains($createSql, '"' . $name . '" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT')) {
                        $column['auto'] = true;
                    }
                }
                unset($column);
            }

            // unique indexes
            foreach (self::all('PRAGMA index_list(' . self::qi($table) . ')') as $index) {
                $idxCols = array_column(self::all('PRAGMA index_info(' . self::qi((string) $index['name']) . ')'), 'name');
                if ((int) $index['unique'] === 1 && count($idxCols) === 1) {
                    $columns[$idxCols[0]]['unique'] = true;
                }
            }

            // foreign keys
            $fks = [];
            foreach (self::all('PRAGMA foreign_key_list(' . self::qi($table) . ')') as $fk) {
                $fks[] = [
                    'column' => $fk['from'],
                    'table' => $fk['table'],
                    'ref_column' => $fk['to'],
                    'on_delete' => $fk['on_delete'],
                    'on_update' => $fk['on_update'],
                ];
                if (isset($columns[$fk['from']])) {
                    $columns[$fk['from']]['ref'] = ['table' => $fk['table'], 'column' => $fk['to']];
                }
            }

            $tables[$table] = [
                'table' => $table,
                'columns' => array_values($columns),
                'pk' => $pk,
                'fks' => $fks,
                'engine' => 'sqlite',
            ];
        }

        return $tables;
    }

    private static function introspectMysql(): array
    {
        $db = self::$config['mysql']['database'];
        $tables = [];
        $rows = self::all(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME',
            [$db, 'BASE TABLE']
        );

        $fkRows = self::all(
            'SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, CONSTRAINT_NAME
               FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$db]
        );
        $rules = self::all(
            'SELECT TABLE_NAME, CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE
               FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?',
            [$db]
        );
        $ruleMap = [];
        foreach ($rules as $rule) {
            $ruleMap[$rule['TABLE_NAME'] . '.' . $rule['CONSTRAINT_NAME']] = $rule;
        }

        foreach ($rows as $row) {
            $table = $row['TABLE_NAME'];
            $columns = [];
            $pk = [];
            foreach (self::all(
                'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_KEY
                   FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                [$db, $table]
            ) as $col) {
                $enum = null;
                if (str_starts_with(strtolower($col['COLUMN_TYPE']), 'enum(')) {
                    preg_match_all("/'((?:[^']|'')*)'/", $col['COLUMN_TYPE'], $m);
                    $enum = array_map(static fn($v) => str_replace("''", "'", $v), $m[1]);
                }
                $columns[$col['COLUMN_NAME']] = [
                    'name' => $col['COLUMN_NAME'],
                    'type' => self::normalizeType(strtoupper($col['DATA_TYPE'])),
                    'sql_type' => strtoupper($col['COLUMN_TYPE']),
                    'null' => $col['IS_NULLABLE'] === 'YES',
                    'default' => $col['COLUMN_DEFAULT'],
                    'pk' => $col['COLUMN_KEY'] === 'PRI',
                    'auto' => str_contains(strtolower((string) $col['EXTRA']), 'auto_increment'),
                    'enum' => $enum,
                    'ref' => null,
                    'unique' => $col['COLUMN_KEY'] === 'UNI',
                    'max' => self::lengthFromType((string) $col['COLUMN_TYPE']),
                ];
                if ($col['COLUMN_KEY'] === 'PRI') {
                    $pk[] = $col['COLUMN_NAME'];
                }
            }

            $fks = [];
            foreach ($fkRows as $fk) {
                if ($fk['TABLE_NAME'] !== $table) {
                    continue;
                }
                $rule = $ruleMap[$table . '.' . $fk['CONSTRAINT_NAME']] ?? null;
                $fks[] = [
                    'column' => $fk['COLUMN_NAME'],
                    'table' => $fk['REFERENCED_TABLE_NAME'],
                    'ref_column' => $fk['REFERENCED_COLUMN_NAME'],
                    'on_delete' => $rule['DELETE_RULE'] ?? 'RESTRICT',
                    'on_update' => $rule['UPDATE_RULE'] ?? 'RESTRICT',
                ];
                if (isset($columns[$fk['COLUMN_NAME']])) {
                    $columns[$fk['COLUMN_NAME']]['ref'] = [
                        'table' => $fk['REFERENCED_TABLE_NAME'],
                        'column' => $fk['REFERENCED_COLUMN_NAME'],
                    ];
                }
            }

            $tables[$table] = [
                'table' => $table,
                'columns' => array_values($columns),
                'pk' => $pk,
                'fks' => $fks,
                'engine' => 'mysql',
            ];
        }

        return $tables;
    }

    private static function normalizeType(string $sqlType): string
    {
        $base = strtok($sqlType, '(') ?: $sqlType;
        return match ($base) {
            'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INTEGER', 'BIGINT' => 'int',
            'DECIMAL', 'NUMERIC' => 'decimal',
            'FLOAT', 'DOUBLE', 'REAL' => 'float',
            'BOOLEAN', 'BOOL', 'BIT' => 'bool',
            'DATE' => 'date',
            'DATETIME', 'TIMESTAMP' => 'datetime',
            'TIME' => 'time',
            'JSON' => 'json',
            'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'BLOB' => 'text',
            'CHAR', 'VARCHAR' => 'string',
            'ENUM' => 'enum',
            default => 'string',
        };
    }

    private static function lengthFromType(string $sqlType): ?int
    {
        if (preg_match('/\((\d+)(?:,(\d+))?\)/', $sqlType, $m)) {
            return (int) $m[1];
        }
        return null;
    }

    public static function table(string $name): array
    {
        $meta = self::meta();
        if (!isset($meta[$name])) {
            throw new RuntimeException("Unknown table: {$name}");
        }
        return $meta[$name];
    }

    public static function column(string $table, string $column): ?array
    {
        foreach (self::table($table)['columns'] as $col) {
            if ($col['name'] === $column) {
                return $col;
            }
        }
        return null;
    }

    public static function pk(string $table): array
    {
        return self::table($table)['pk'];
    }

    public static function pav(string $table): string
    {
        return self::qi($table) . ' AS ' . self::qi(substr($table, 0, 1));
    }

    /** Count rows in every table — used by the dashboard. */
    public static function rowCounts(): array
    {
        $counts = [];
        foreach (self::meta() as $table => $meta) {
            $counts[$table] = (int) self::scalar('SELECT COUNT(*) FROM ' . self::qi($table), [], 0);
        }
        return $counts;
    }

    public static function reset(): void
    {
        self::$meta = null;
        $cache = dirname(__DIR__) . '/var/cache';
        foreach (glob($cache . '/meta-*.json') ?: [] as $file) {
            @unlink($file);
        }
    }
}

/** Statement splitter for .sql files (honours DELIMITER). */
final class Sql
{
    public static function splitStatements(string $sql): array
    {
        $delimiter = ';';
        $buffer = '';
        $statements = [];
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trim = trim($line);
            if (preg_match('/^DELIMITER\s+(\S+)/i', $trim, $m)) {
                $delimiter = $m[1];
                continue;
            }
            if ($trim === '' || str_starts_with($trim, '--')) {
                continue;
            }
            $buffer .= $line . "\n";

            // CREATE TRIGGER bodies contain semicolons — only END; closes them.
            $isTriggerBody = (bool) preg_match('/^\s*CREATE\s+TRIGGER/i', $buffer);
            $complete = $isTriggerBody
                ? (bool) preg_match('/^END\s*;?$/i', $trim)
                : str_ends_with($trim, $delimiter);

            if ($complete) {
                $statement = trim(rtrim(trim($buffer), $delimiter . ';'));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }
        return $statements;
    }
}
