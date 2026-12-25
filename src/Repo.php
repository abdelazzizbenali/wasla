<?php

declare(strict_types=1);

namespace Transit;

use PDOException;

/**
 * Generic, schema-driven repository.
 *
 * Every table of transit_db gets list / read / create / update / delete with
 * filtering, search, sorting, pagination, foreign-key lookup and validation —
 * generated from the live schema instead of hand-written per table.
 */
final class Repo
{
    /** Columns concatenated to build the human label of a referenced row. */
    private const OPTION_LABELS = [
        'employees' => ['first_name', 'last_name'],
        'customers' => ['first_name', 'last_name'],
        'routes' => ['short_name', 'long_name'],
        'stops' => ['code', 'name'],
        'vehicles' => ['fleet_number'],
        'vehicle_types' => ['name'],
        'smart_cards' => ['card_number'],
        'tickets' => ['qr_code'],
        'orders' => ['order_number'],
        'support_tickets' => ['subject'],
        'fare_products' => ['name'],
        'transport_modes' => ['name'],
        'service_calendars' => ['name'],
        'promotions' => ['code'],
        'zones' => ['name'],
        'roles' => ['name'],
        'customer_categories' => ['name'],
        'trips' => ['headsign'],
        'payment_methods' => ['provider'],
        'lost_items' => ['description'],
    ];

    // -----------------------------------------------------------------
    // reading
    // -----------------------------------------------------------------

    public static function paginate(string $table, Request $request): array
    {
        $meta = Db::table($table);
        $definition = Registry::describe($table);
        $columns = self::columnMap($meta);

        $page = max(1, (int) ($request->query['page'] ?? 1));
        $perPage = (int) ($request->query['per'] ?? (Db::config()['app']['page_size'] ?? 25));
        $perPage = max(1, min(200, $perPage));

        [$orderBy, $direction] = self::resolveOrder($definition, $columns, $request);

        $where = [];
        $params = [];

        // free text search
        $search = trim((string) ($request->query['q'] ?? ''));
        $searchColumns = $definition['search'] ?: array_keys(array_filter(
            $columns,
            static fn(array $c): bool => in_array($c['type'], ['string', 'text'], true)
        ));
        if ($search !== '') {
            $parts = [];
            foreach ($searchColumns as $index => $column) {
                if (!isset($columns[$column])) {
                    continue;
                }
                $parts[] = Db::qi($column) . ' LIKE :q' . $index;
                $params['q' . $index] = '%' . $search . '%';
            }
            if ($parts) {
                $where[] = '(' . implode(' OR ', $parts) . ')';
            }
        }

        // faceted filters: f[column]=value  |  f[column][gte]=value ...
        $filters = $request->query['f'] ?? [];
        if (is_array($filters)) {
            foreach ($filters as $column => $value) {
                if (!isset($columns[$column])) {
                    continue;
                }
                $name = 'f_' . preg_replace('/\W/', '_', $column);
                if (is_array($value)) {
                    foreach ($value as $operator => $operand) {
                        $sqlOp = match ($operator) {
                            'gte' => '>=', 'lte' => '<=', 'gt' => '>', 'lt' => '<',
                            'ne' => '!=', default => '=',
                        };
                        $where[] = Db::qi($column) . ' ' . $sqlOp . ' :' . $name . '_' . $operator;
                        $params[$name . '_' . $operator] = self::castValue($columns[$column], $operand);
                    }
                    continue;
                }
                if ($value === 'null') {
                    $where[] = Db::qi($column) . ' IS NULL';
                    continue;
                }
                if ($value === '' || $value === null) {
                    continue;
                }
                if ($columns[$column]['type'] === 'bool' && !in_array($value, ['0', '1'], true)) {
                    $value = in_array(strtolower((string) $value), ['true', 'yes', 'on'], true) ? 1 : 0;
                }
                $where[] = Db::qi($column) . ' = :' . $name;
                $params[$name] = self::castValue($columns[$column], $value);
            }
        }

        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $total = (int) Db::scalar('SELECT COUNT(*) FROM ' . Db::qi($table) . $whereSql, $params, 0);
        $offset = ($page - 1) * $perPage;

        $rows = Db::all(
            'SELECT * FROM ' . Db::qi($table) . $whereSql
            . ' ORDER BY ' . Db::qi($orderBy) . ' ' . strtoupper($direction)
            . ' LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params
        );

        $rows = array_map(static fn(array $row): array => self::serializeRow($meta, $row), $rows);

        // aggregate peek: total of the money column for the current filter
        $summary = [];
        foreach ($meta['columns'] as $column) {
            if ($column['type'] === 'decimal' && in_array($column['name'], ['total', 'amount', 'price', 'price_paid', 'cost', 'balance', 'base_price'], true)) {
                $summary[$column['name']] = (float) Db::scalar(
                    'SELECT COALESCE(SUM(' . Db::qi($column['name']) . '), 0) FROM ' . Db::qi($table) . $whereSql,
                    $params,
                    0
                );
            }
        }

        return [
            'data' => $rows,
            'meta' => [
                'table' => $table,
                'total' => $total,
                'page' => $page,
                'per' => $perPage,
                'pages' => (int) ceil($total / $perPage),
                'sort' => $orderBy,
                'direction' => $direction,
                'summary' => $summary,
                'columns' => array_values($columns),
            ],
        ];
    }

    public static function find(string $table, string $key): array
    {
        [$where, $params] = self::keyWhere($table, $key);
        $row = Db::one('SELECT * FROM ' . Db::qi($table) . ' WHERE ' . $where, $params);
        if ($row === null) {
            throw ApiException::notFound(Registry::describe($table)['label']);
        }
        return self::serializeRow(Db::table($table), $row);
    }

    public static function options(string $table, string $query = '', int $limit = 25): array
    {
        $meta = Db::table($table);
        $columns = self::columnMap($meta);
        $labelColumns = self::OPTION_LABELS[$table] ?? [];
        $labelColumns = array_values(array_filter($labelColumns, static fn($c) => isset($columns[$c])));
        if (!$labelColumns) {
            $definition = Registry::describe($table);
            $candidate = $definition['title'] ?? $meta['pk'][0] ?? 'name';
            $labelColumns = isset($columns[$candidate]) ? [$candidate] : [$meta['pk'][0]];
        }

        $pk = $meta['pk'][0] ?? 'rowid';
        $labelSql = count($labelColumns) === 1
            ? Db::qi($labelColumns[0])
            : Db::concat($labelColumns);

        $sql = 'SELECT ' . Db::qi($pk) . ' AS value, ' . $labelSql . ' AS label FROM ' . Db::qi($table);
        $params = [];

        $searchColumns = Registry::describe($table)['search'] ?: $labelColumns;
        $searchColumns = array_values(array_filter($searchColumns, static fn($c) => isset($columns[$c])));
        if ($query !== '' && $searchColumns) {
            $parts = [];
            foreach ($searchColumns as $index => $column) {
                $parts[] = Db::qi($column) . ' LIKE :q' . $index;
                $params['q' . $index] = '%' . $query . '%';
            }
            $sql .= ' WHERE ' . implode(' OR ', $parts);
        }

        $order = isset($columns[$labelColumns[0]]) ? $labelColumns[0] : $pk;
        $sql .= ' ORDER BY ' . Db::qi($order) . ' LIMIT ' . max(1, min(200, $limit));

        $rows = Db::all($sql, $params);
        return array_map(static fn(array $row): array => [
            'value' => $row['value'] === null ? null : (string) $row['value'],
            'label' => (string) ($row['label'] ?? ''),
        ], $rows);
    }

    // -----------------------------------------------------------------
    // writing
    // -----------------------------------------------------------------

    public static function create(string $table, array $input, ?array $user): array
    {
        $meta = Db::table($table);
        $attributes = self::prepare($table, $input, null);

        try {
            $id = Db::insert($table, $attributes);
        } catch (PDOException $e) {
            throw self::translateError($e, $table);
        }

        $key = $id > 0 && count($meta['pk']) === 1
            ? (string) $id
            : implode('~', array_map(static fn($pk) => (string) ($attributes[$pk] ?? ''), $meta['pk']));

        Auth::audit($user, 'create', $table, $key, ['values' => $attributes]);
        return self::find($table, $key);
    }

    public static function update(string $table, string $key, array $input, ?array $user): array
    {
        $meta = Db::table($table);
        $attributes = self::prepare($table, $input, $key);
        if (!$attributes) {
            return self::find($table, $key);
        }

        [$where, $params] = self::keyWhere($table, $key);
        $pkValues = array_combine($meta['pk'], array_values($params));
        unset($attributes['__pk']);

        try {
            Db::update($table, $attributes, $pkValues);
        } catch (PDOException $e) {
            throw self::translateError($e, $table);
        }

        Auth::audit($user, 'update', $table, $key, ['values' => $attributes]);
        return self::find($table, $key);
    }

    public static function delete(string $table, string $key, ?array $user): void
    {
        [$where, $params] = self::keyWhere($table, $key);
        try {
            $deleted = Db::run('DELETE FROM ' . Db::qi($table) . ' WHERE ' . $where, $params)->rowCount();
        } catch (PDOException $e) {
            throw self::translateError($e, $table);
        }
        if ($deleted === 0) {
            throw ApiException::notFound(Registry::describe($table)['label']);
        }
        Auth::audit($user, 'delete', $table, $key);
    }

    /**
     * Validate + coerce an input payload for a table.
     * @param string|null $key null on create
     */
    public static function prepare(string $table, array $input, ?string $key): array
    {
        $meta = Db::table($table);
        $definition = Registry::describe($table);
        $columns = self::columnMap($meta);
        $pk = $meta['pk'];
        $creating = $key === null;

        if (!empty($definition['readOnly']) && ($definition['readOnly'] ?? false)) {
            throw ApiException::forbidden('This table is read-only');
        }

        $errors = [];
        $attributes = [];

        foreach ($input as $rawColumn => $value) {
            $column = is_string($rawColumn) ? preg_replace('/[^a-zA-Z0-9_]/', '', $rawColumn) : '';
            if ($column === '' || !isset($columns[$column])) {
                continue;   // ignore unknown keys
            }
            $spec = $columns[$column];

            // primary keys are immutable once created
            if (in_array($column, $pk, true)) {
                if ($creating && !$spec['auto']) {
                    $attributes[$column] = self::castValue($spec, $value);
                }
                continue;
            }

            if ($value === '') {
                if ($spec['null']) {
                    $value = null;
                } else {
                    $errors[$column] = Str::humanize($column) . ' is required';
                    continue;
                }
            }

            if ($value === null) {
                if (!$spec['null'] && $creating) {
                    $errors[$column] = Str::humanize($column) . ' is required';
                    continue;
                }
                $attributes[$column] = null;
                continue;
            }

            if ($spec['type'] === 'bool') {
                $attributes[$column] = in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true) ? 1 : 0;
                continue;
            }

            if ($spec['type'] === 'json' && is_array($value)) {
                $attributes[$column] = Json::encode($value);
                continue;
            }

            $cast = self::castValue($spec, $value);
            if ($cast === null && !is_string($value)) {
                $errors[$column] = 'Invalid value for ' . Str::humanize($column);
                continue;
            }

            if ($spec['type'] === 'int' && !preg_match('/^-?\d+$/', (string) $value)) {
                $errors[$column] = Str::humanize($column) . ' must be a whole number';
                continue;
            }
            if (in_array($spec['type'], ['decimal', 'float'], true) && !is_numeric($value)) {
                $errors[$column] = Str::humanize($column) . ' must be a number';
                continue;
            }

            if (!empty($spec['enum']) && !in_array((string) $value, $spec['enum'], true)) {
                $errors[$column] = Str::humanize($column) . ' must be one of: ' . implode(', ', $spec['enum']);
                continue;
            }

            if (in_array($spec['type'], ['string', 'text'], true) && $spec['max'] && mb_strlen((string) $value) > $spec['max']) {
                $errors[$column] = Str::humanize($column) . ' is longer than ' . $spec['max'] . ' characters';
                continue;
            }

            if ($spec['type'] === 'date' && !self::looksLikeDate((string) $value)) {
                $errors[$column] = Str::humanize($column) . ' must be a date (YYYY-MM-DD)';
                continue;
            }
            if ($spec['type'] === 'datetime' && !self::looksLikeDateTime((string) $value)) {
                $errors[$column] = Str::humanize($column) . ' must be a date & time';
                continue;
            }
            if ($spec['type'] === 'time' && !preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', (string) $value)) {
                $errors[$column] = Str::humanize($column) . ' must be a time (HH:MM)';
                continue;
            }

            $attributes[$column] = $cast;
        }

        // required columns that are absent on create (no default, not auto, not nullable)
        if ($creating) {
            foreach ($columns as $name => $spec) {
                if (array_key_exists($name, $attributes) || $spec['auto'] || $spec['null']) {
                    continue;
                }
                if ($spec['default'] !== null && $spec['default'] !== "''") {
                    continue;
                }
                if (($definition['readOnly'] ?? false)) {
                    continue;
                }
                $errors[$name] ??= Str::humanize($name) . ' is required';
            }
        }

        // password fields: hash if a plain value was provided
        foreach (['password_hash'] as $passwordColumn) {
            if (isset($attributes[$passwordColumn]) && $attributes[$passwordColumn] !== null) {
                $value = (string) $attributes[$passwordColumn];
                if (!str_starts_with($value, '$2y$') && !str_starts_with($value, '$argon')) {
                    $attributes[$passwordColumn] = password_hash($value, PASSWORD_BCRYPT);
                }
            }
        }

        // foreign keys must exist
        foreach ($meta['fks'] as $fk) {
            $column = $fk['column'];
            if (!isset($attributes[$column]) || $attributes[$column] === null) {
                continue;
            }
            $exists = Db::scalar(
                'SELECT 1 FROM ' . Db::qi($fk['table']) . ' WHERE ' . Db::qi($fk['ref_column']) . ' = ? LIMIT 1',
                [$attributes[$column]]
            );
            if ($exists === null) {
                $errors[$column] = Str::humanize($column) . ' refers to a missing ' . Str::humanize($fk['table']) . ' record';
            }
        }

        // simple unique columns (skip PKs)
        foreach ($columns as $name => $spec) {
            if (empty($spec['unique']) || in_array($name, $pk, true) || !isset($attributes[$name])) {
                continue;
            }
            $sql = 'SELECT 1 FROM ' . Db::qi($table) . ' WHERE ' . Db::qi($name) . ' = ?';
            $params = [$attributes[$name]];
            if (!$creating) {
                [$where, $pkParams] = self::keyWhere($table, (string) $key);
                $sql .= ' AND NOT (' . $where . ')';
                $params = array_merge($params, array_values($pkParams));
            }
            if (Db::scalar($sql . ' LIMIT 1', $params) !== null) {
                $errors[$name] = Str::humanize($name) . ' must be unique — this value is already used';
            }
        }

        if ($errors) {
            throw ApiException::validation($errors);
        }

        return $attributes;
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    /** @return array<string,array> */
    public static function columnMap(array $meta): array
    {
        $map = [];
        foreach ($meta['columns'] as $column) {
            $map[$column['name']] = $column;
        }
        return $map;
    }

    private static function resolveOrder(array $definition, array $columns, Request $request): array
    {
        $sort = (string) ($request->query['sort'] ?? '');
        $direction = strtolower((string) ($request->query['direction'] ?? ''));

        if ($sort !== '' && isset($columns[$sort])) {
            return [$sort, $direction === 'desc' ? 'desc' : 'asc'];
        }
        $default = $definition['order'] ?? [array_key_first($columns), 'asc'];
        $column = isset($columns[$default[0]]) ? $default[0] : array_key_first($columns);
        $dir = strtolower((string) ($default[1] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        return [$column, $dir];
    }

    /** @return array{0:string,1:array} */
    public static function keyWhere(string $table, string $key): array
    {
        $pk = Db::pk($table);
        $values = explode('~', $key);
        if (count($pk) === 1 && count($values) === 1) {
            return [Db::qi($pk[0]) . ' = ?', [$values[0]]];
        }
        if (count($pk) !== count($values)) {
            throw ApiException::notFound();
        }
        $parts = [];
        foreach ($pk as $index => $column) {
            $parts[] = Db::qi($column) . ' = ?';
        }
        return [implode(' AND ', $parts), $values];
    }

    public static function castValue(array $spec, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        return match ($spec['type']) {
            'int' => (int) $value,
            'decimal', 'float' => is_numeric($value) ? (float) $value : $value,
            'bool' => in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true) ? 1 : 0,
            'json' => is_array($value) ? Json::encode($value) : (string) $value,
            default => is_scalar($value) ? (string) $value : $value,
        };
    }

    /** Normalise a DB row for JSON: correct PHP types, keep ISO dates. */
    public static function serializeRow(array $meta, array $row): array
    {
        $columns = self::columnMap($meta);
        $out = [];
        foreach ($row as $key => $value) {
            $spec = $columns[$key] ?? null;
            if ($spec === null) {
                $out[$key] = $value;
                continue;
            }
            if ($value === null) {
                $out[$key] = null;
                continue;
            }
            $out[$key] = match ($spec['type']) {
                'int' => (int) $value,
                'decimal', 'float' => (float) $value,
                'bool' => (int) $value === 1,
                'json' => Json::decode((string) $value) ?? $value,
                'datetime' => str_replace('T', ' ', (string) $value),
                default => (string) $value,
            };
        }
        return $out;
    }

    public static function translateError(PDOException $e, string $table): ApiException
    {
        $message = $e->getMessage();
        $label = Registry::describe($table)['label'];

        if (stripos($message, 'FOREIGN KEY constraint failed') !== false || stripos($message, 'foreign key constraint fails') !== false) {
            return new ApiException(
                'This ' . mb_strtolower($label) . ' is still referenced by other records, or points to a missing record',
                409,
                'constraint_failed'
            );
        }
        if (stripos($message, 'UNIQUE constraint failed') !== false || stripos($message, 'Duplicate entry') !== false) {
            preg_match('/(?:UNIQUE constraint failed|for key)\s*:?\s*[\'"]?([\w.]+)/i', $message, $m);
            $field = isset($m[1]) ? Str::humanize(str_replace('.', ' · ', $m[1])) : 'value';
            return new ApiException($field . ' already exists — values must be unique', 409, 'duplicate');
        }
        if (stripos($message, 'CHECK constraint failed') !== false) {
            return new ApiException('A database rule rejected this value: ' . $message, 422, 'check_failed');
        }
        if (stripos($message, 'NOT NULL constraint failed') !== false) {
            return new ApiException('A required field is missing: ' . $message, 422, 'not_null');
        }
        return new ApiException('Database error: ' . $message, 500, 'db_error');
    }

    private static function looksLikeDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || (bool) strtotime($value);
    }

    private static function looksLikeDateTime(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?/', $value);
    }
}
