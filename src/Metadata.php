<?php

declare(strict_types=1);

namespace Transit;

/**
 * Turns raw schema introspection into everything the UI needs to render a
 * form or a table: labels, widgets, enum options, relation endpoints,
 * validation hints.
 */
final class Metadata
{
    private const MONEY_HINTS = ['price', 'amount', 'total', 'cost', 'balance', 'subtotal', 'discount', 'fare'];

    public static function table(string $table, string $role): array
    {
        $meta = Db::table($table);
        $definition = Registry::describe($table);
        $pk = $meta['pk'];

        $fields = [];
        foreach ($meta['columns'] as $column) {
            $fields[$column['name']] = self::field($table, $column, $meta, $pk);
        }

        $listColumns = $definition['list'] ?: array_slice(array_keys($fields), 0, 7);
        $listColumns = array_values(array_filter($listColumns, static fn($c) => isset($fields[$c])));
        if (!$listColumns) {
            $listColumns = array_slice(array_keys($fields), 0, 7);
        }

        return [
            'table' => $table,
            'label' => $definition['label'],
            'plural' => $definition['plural'],
            'icon' => $definition['icon'] ?? 'table',
            'group' => $definition['group'] ?? 'system',
            'pk' => $pk,
            'canWrite' => Registry::can($role, $table, 'write') && empty($definition['readOnly']),
            'list' => $listColumns,
            'search' => $definition['search'] ?? [],
            'filters' => $definition['filter'] ?? [],
            'order' => $definition['order'] ?? [$pk[0] ?? '', 'asc'],
            'geo' => $definition['geo'] ?? null,
            'fields' => array_values($fields),
            'fks' => $meta['fks'],
        ];
    }

    private static function field(string $table, array $column, array $meta, array $pk): array
    {
        $name = $column['name'];
        $max = $column['max'];

        $field = [
            'name' => $name,
            'label' => Str::humanize($name),
            'type' => $column['type'],
            'widget' => self::widget($column),
            'required' => !$column['null'] && $column['default'] === null && !$column['auto'],
            'nullable' => (bool) $column['null'],
            'default' => self::publicDefault($column['default']),
            'max' => $max,
            'readOnly' => $column['auto'] || in_array($name, $pk, true),
            'unique' => (bool) $column['unique'],
            'inList' => true,
        ];

        if (!empty($column['enum'])) {
            $field['options'] = array_map(static fn($value) => [
                'value' => $value,
                'label' => Str::sentence($value),
            ], $column['enum']);
            // a closed set of values should be picked, never typed
            $field['widget'] = 'select';
        }

        if (isset($column['ref'])) {
            $field['ref'] = [
                'table' => $column['ref']['table'],
                'column' => $column['ref']['column'],
                'label' => Registry::describe($column['ref']['table'])['label'],
            ];
            $field['widget'] = 'ref';
        }

        // hide secrets from the UI entirely
        if ($name === 'password_hash') {
            $field['widget'] = 'password';
            $field['label'] = 'Password';
            $field['inList'] = false;
            $field['required'] = false;
            $field['nullable'] = true;
        }

        if (in_array($name, ['qr_code'], true)) {
            $field['widget'] = 'code';
        }
        if (self::isMoney($name)) {
            $field['widget'] = 'money';
        }
        // TINYINT(1) flags arrive as plain integers from SQLite — read them as booleans
        if ($field['widget'] === 'number' && preg_match('/^(is|has|can|allows)_|_(accessible|enabled|flag)$/', $name)) {
            $field['widget'] = 'toggle';
        }
        if (str_contains($name, 'email')) {
            $field['widget'] = 'email';
        }
        if (str_contains($name, 'phone') || $name === 'mobile') {
            $field['widget'] = 'tel';
        }
        if (str_ends_with($name, '_url') || in_array($name, ['url', 'website'], true)) {
            $field['widget'] = 'url';
        }
        if ($name === 'color' || $name === 'text_color') {
            $field['widget'] = 'color';
        }
        if ($column['type'] === 'json') {
            $field['widget'] = 'json';
        }
        if ($column['type'] === 'text' && $field['widget'] !== 'select') {
            // only prose gets a textarea; codes, names and statuses stay one-liners
            $field['widget'] = self::isLongText($name, $max) ? 'textarea' : 'text';
        }

        // timestamps are managed by the database, not by the operator
        if (in_array($name, ['created_at', 'updated_at', 'last_login'], true)) {
            $field['readOnly'] = true;
        }

        return $field;
    }

    private static function widget(array $column): string
    {
        if ($column['auto']) {
            return 'readonly';
        }
        return match ($column['type']) {
            'bool' => 'toggle',
            'int' => 'number',
            'decimal', 'float' => 'number',
            'date' => 'date',
            'datetime' => 'datetime',
            'time' => 'time',
            'text' => 'textarea',
            'json' => 'json',
            default => 'text',
        };
    }

    private const LONG_TEXT = [
        'description', 'notes', 'note', 'message', 'body', 'details', 'terms', 'content',
        'memo', 'comment', 'comments', 'summary', 'address', 'instructions', 'reason', 'cause',
    ];

    private static function isLongText(string $name, ?int $max): bool
    {
        if ($max !== null && $max > 200) {
            return true;
        }
        $name = strtolower($name);
        foreach (self::LONG_TEXT as $hint) {
            if ($name === $hint || str_ends_with($name, '_' . $hint)) {
                return true;
            }
        }
        return false;
    }

    private static function isMoney(string $name): bool
    {
        foreach (self::MONEY_HINTS as $hint) {
            if (str_contains($name, $hint)) {
                return true;
            }
        }
        return false;
    }

    private static function publicDefault(mixed $value): mixed
    {
        if (is_string($value)) {
            $trimmed = trim($value, "'\" ");
            if (strcasecmp($trimmed, 'CURRENT_TIMESTAMP') === 0) {
                return null;
            }
            return $trimmed;
        }
        return $value;
    }

    /** Compact table list for the shell (navigation + command palette). */
    public static function navigation(string $role): array
    {
        $tables = [];
        foreach (Registry::visible($role) as $definition) {
            $tables[] = [
                'table' => $definition['table'],
                'label' => $definition['label'],
                'plural' => $definition['plural'],
                'icon' => $definition['icon'],
                'group' => $definition['group'],
                'hidden' => (bool) ($definition['hidden'] ?? false),
                'canWrite' => $definition['canWrite'],
                'readOnly' => $definition['readOnly'],
            ];
        }
        return $tables;
    }
}
