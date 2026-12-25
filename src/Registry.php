<?php

declare(strict_types=1);

namespace Transit;

/**
 * UI registry
 * ===========
 * Maps database tables to something human: labels, icons, navigation groups,
 * the columns worth showing in a list, searchable fields and permissions.
 *
 * Column types, enums, foreign keys and validation are *not* duplicated here —
 * they are read from the live schema by Db::meta().
 */
final class Registry
{
    /** Navigation groups, in display order. */
    public const GROUPS = [
        'network'     => ['label' => 'Network', 'icon' => 'map'],
        'scheduling'  => ['label' => 'Scheduling', 'icon' => 'calendar'],
        'fleet'       => ['label' => 'Fleet', 'icon' => 'bus'],
        'staff'       => ['label' => 'Staff', 'icon' => 'users'],
        'customers'   => ['label' => 'Customers', 'icon' => 'user'],
        'fares'       => ['label' => 'Fares & cards', 'icon' => 'wallet'],
        'ticketing'   => ['label' => 'Ticketing', 'icon' => 'ticket'],
        'payments'    => ['label' => 'Payments', 'icon' => 'card'],
        'operations'  => ['label' => 'Operations', 'icon' => 'radio'],
        'system'      => ['label' => 'System', 'icon' => 'shield'],
    ];

    /**
     * table => [
     *   label, plural, icon, group,
     *   list  => columns shown in the grid,
     *   search=> columns matched by the search box,
     *   order => default sort [column, direction],
     *   title => column used when this row is referenced from another table,
     *   subtitle => secondary text,
     *   geo   => [latColumn, lngColumn],
     *   readOnly, hidden, filter => columns offered as quick filters,
     * ]
     */
    public static function tables(): array
    {
        return [
            // ---------------------------------------------------------- network
            'transport_modes' => [
                'label' => 'Mode', 'plural' => 'Transport modes', 'icon' => 'layers', 'group' => 'network',
                'list' => ['code', 'name', 'is_active'], 'search' => ['code', 'name'],
                'order' => ['mode_id', 'asc'], 'title' => 'name', 'subtitle' => 'code',
                'filter' => ['is_active'],
            ],
            'zones' => [
                'label' => 'Zone', 'plural' => 'Zones', 'icon' => 'circle', 'group' => 'network',
                'list' => ['name', 'description'], 'search' => ['name', 'description'],
                'order' => ['zone_id', 'asc'], 'title' => 'name',
            ],
            'stops' => [
                'label' => 'Stop', 'plural' => 'Stops', 'icon' => 'pin', 'group' => 'network',
                'list' => ['code', 'name', 'stop_type', 'zone_id', 'wheelchair_accessible', 'is_active'],
                'search' => ['name', 'code', 'address'], 'order' => ['name', 'asc'],
                'title' => 'name', 'subtitle' => 'code',
                'geo' => ['latitude', 'longitude'], 'filter' => ['stop_type', 'zone_id', 'is_active'],
            ],
            'routes' => [
                'label' => 'Route', 'plural' => 'Routes', 'icon' => 'route', 'group' => 'network',
                'list' => ['color', 'short_name', 'long_name', 'mode_id', 'is_active'],
                'search' => ['short_name', 'long_name', 'description'], 'order' => ['short_name', 'asc'],
                'title' => 'long_name', 'subtitle' => 'short_name', 'filter' => ['mode_id', 'is_active'],
            ],
            'route_stops' => [
                'label' => 'Route stop', 'plural' => 'Route stops', 'icon' => 'list', 'group' => 'network',
                'list' => ['route_id', 'direction_id', 'stop_sequence', 'stop_id', 'distance_from_start_km'],
                'search' => [], 'order' => ['stop_sequence', 'asc'], 'title' => 'stop_sequence',
                'filter' => ['route_id', 'direction_id'], 'hidden' => true,
            ],

            // ------------------------------------------------------- scheduling
            'service_calendars' => [
                'label' => 'Service calendar', 'plural' => 'Service calendars', 'icon' => 'calendar', 'group' => 'scheduling',
                'list' => ['name', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'start_date', 'end_date'],
                'search' => ['name'], 'order' => ['service_id', 'asc'], 'title' => 'name',
            ],
            'service_exceptions' => [
                'label' => 'Service exception', 'plural' => 'Service exceptions', 'icon' => 'calendar-off', 'group' => 'scheduling',
                'list' => ['service_id', 'exception_date', 'exception_type'], 'search' => [],
                'order' => ['exception_date', 'desc'], 'title' => 'exception_date', 'hidden' => true,
            ],
            'trips' => [
                'label' => 'Trip', 'plural' => 'Trips', 'icon' => 'clock', 'group' => 'scheduling',
                'list' => ['route_id', 'direction_id', 'headsign', 'service_id', 'vehicle_id', 'driver_id'],
                'search' => ['headsign'], 'order' => ['trip_id', 'desc'], 'title' => 'headsign',
                'filter' => ['route_id', 'service_id', 'direction_id'],
            ],
            'stop_times' => [
                'label' => 'Stop time', 'plural' => 'Stop times', 'icon' => 'timer', 'group' => 'scheduling',
                'list' => ['trip_id', 'stop_sequence', 'stop_id', 'arrival_time', 'departure_time', 'platform'],
                'search' => [], 'order' => ['stop_sequence', 'asc'], 'title' => 'stop_sequence',
                'filter' => ['trip_id'], 'hidden' => true,
            ],

            // ------------------------------------------------------------ fleet
            'vehicle_types' => [
                'label' => 'Vehicle type', 'plural' => 'Vehicle types', 'icon' => 'tram', 'group' => 'fleet',
                'list' => ['name', 'mode_id', 'manufacturer', 'model', 'seats', 'standing_places', 'energy'],
                'search' => ['name', 'manufacturer', 'model'], 'order' => ['name', 'asc'], 'title' => 'name',
            ],
            'vehicles' => [
                'label' => 'Vehicle', 'plural' => 'Vehicles', 'icon' => 'bus', 'group' => 'fleet',
                'list' => ['fleet_number', 'type_id', 'plate_number', 'status', 'odometer_km', 'has_wifi'],
                'search' => ['fleet_number', 'plate_number'], 'order' => ['fleet_number', 'asc'],
                'title' => 'fleet_number', 'subtitle' => 'plate_number', 'filter' => ['status', 'type_id'],
            ],
            'maintenance_records' => [
                'label' => 'Maintenance', 'plural' => 'Maintenance records', 'icon' => 'wrench', 'group' => 'fleet',
                'list' => ['vehicle_id', 'maintenance_type', 'started_at', 'finished_at', 'cost', 'next_due_date'],
                'search' => ['description'], 'order' => ['started_at', 'desc'], 'title' => 'maintenance_type',
                'filter' => ['maintenance_type', 'vehicle_id'],
            ],
            'vehicle_positions' => [
                'label' => 'Position', 'plural' => 'Vehicle positions', 'icon' => 'navigation', 'group' => 'fleet',
                'list' => ['vehicle_id', 'trip_id', 'latitude', 'longitude', 'speed_kmh', 'occupancy', 'delay_seconds', 'recorded_at'],
                'search' => [], 'order' => ['recorded_at', 'desc'], 'title' => 'vehicle_id',
                'geo' => ['latitude', 'longitude'], 'hidden' => true,
            ],

            // ------------------------------------------------------------ staff
            'roles' => [
                'label' => 'Role', 'plural' => 'Roles', 'icon' => 'id-card', 'group' => 'staff',
                'list' => ['name', 'description'], 'search' => ['name', 'description'],
                'order' => ['role_id', 'asc'], 'title' => 'name',
            ],
            'employees' => [
                'label' => 'Employee', 'plural' => 'Employees', 'icon' => 'users', 'group' => 'staff',
                'list' => ['employee_number', 'first_name', 'last_name', 'role_id', 'email', 'phone', 'status'],
                'search' => ['first_name', 'last_name', 'email', 'employee_number'],
                'order' => ['last_name', 'asc'], 'title' => 'last_name', 'filter' => ['role_id', 'status'],
            ],

            // -------------------------------------------------------- customers
            'customer_categories' => [
                'label' => 'Customer category', 'plural' => 'Customer categories', 'icon' => 'tag', 'group' => 'customers',
                'list' => ['name', 'discount_percent', 'requires_proof'], 'search' => ['name'],
                'order' => ['category_id', 'asc'], 'title' => 'name',
            ],
            'customers' => [
                'label' => 'Customer', 'plural' => 'Customers', 'icon' => 'user', 'group' => 'customers',
                'list' => ['first_name', 'last_name', 'email', 'phone', 'category_id', 'status', 'created_at'],
                'search' => ['first_name', 'last_name', 'email', 'phone'],
                'order' => ['created_at', 'desc'], 'title' => 'email', 'filter' => ['status', 'category_id'],
            ],
            'customer_addresses' => [
                'label' => 'Address', 'plural' => 'Addresses', 'icon' => 'home', 'group' => 'customers',
                'list' => ['customer_id', 'label', 'street', 'city', 'country', 'is_default'],
                'search' => ['street', 'city', 'postal_code'], 'order' => ['address_id', 'desc'],
                'title' => 'street', 'filter' => ['customer_id'], 'hidden' => true,
            ],
            'payment_methods' => [
                'label' => 'Payment method', 'plural' => 'Payment methods', 'icon' => 'card', 'group' => 'customers',
                'list' => ['customer_id', 'method_type', 'provider', 'last4', 'expiry_month', 'expiry_year', 'is_default'],
                'search' => ['provider'], 'order' => ['method_id', 'desc'], 'title' => 'provider',
                'filter' => ['method_type'], 'hidden' => true,
            ],
            'favorites' => [
                'label' => 'Favorite', 'plural' => 'Favorites', 'icon' => 'star', 'group' => 'customers',
                'list' => ['customer_id', 'route_id', 'stop_id', 'created_at'], 'search' => [],
                'order' => ['favorite_id', 'desc'], 'title' => 'favorite_id', 'hidden' => true,
            ],
            'notifications' => [
                'label' => 'Notification', 'plural' => 'Notifications', 'icon' => 'bell', 'group' => 'customers',
                'list' => ['customer_id', 'type', 'title', 'is_read', 'created_at'],
                'search' => ['title', 'message'], 'order' => ['created_at', 'desc'], 'title' => 'title',
                'filter' => ['type', 'is_read'], 'hidden' => true,
            ],

            // ------------------------------------------------------------ fares
            'fare_products' => [
                'label' => 'Fare product', 'plural' => 'Fare products', 'icon' => 'ticket', 'group' => 'fares',
                'list' => ['code', 'name', 'product_type', 'base_price', 'validity_minutes', 'validity_days', 'is_active'],
                'search' => ['code', 'name'], 'order' => ['base_price', 'asc'], 'title' => 'name',
                'filter' => ['product_type', 'is_active'],
            ],
            'zone_fares' => [
                'label' => 'Zone fare', 'plural' => 'Zone fares', 'icon' => 'grid', 'group' => 'fares',
                'list' => ['product_id', 'origin_zone_id', 'destination_zone_id', 'price'],
                'search' => [], 'order' => ['product_id', 'asc'], 'title' => 'product_id', 'hidden' => true,
            ],
            'promotions' => [
                'label' => 'Promotion', 'plural' => 'Promotions', 'icon' => 'percent', 'group' => 'fares',
                'list' => ['code', 'discount_type', 'discount_value', 'valid_from', 'valid_until', 'used_count', 'is_active'],
                'search' => ['code', 'description'], 'order' => ['valid_from', 'desc'], 'title' => 'code',
            ],
            'smart_cards' => [
                'label' => 'Smart card', 'plural' => 'Smart cards', 'icon' => 'wallet', 'group' => 'fares',
                'list' => ['card_number', 'customer_id', 'balance', 'status', 'issued_at', 'expires_at'],
                'search' => ['card_number'], 'order' => ['issued_at', 'desc'], 'title' => 'card_number',
                'filter' => ['status'],
            ],
            'card_transactions' => [
                'label' => 'Card transaction', 'plural' => 'Card transactions', 'icon' => 'swap', 'group' => 'fares',
                'list' => ['card_id', 'tx_type', 'amount', 'balance_after', 'reference', 'created_at'],
                'search' => ['reference'], 'order' => ['created_at', 'desc'], 'title' => 'transaction_id',
                'filter' => ['tx_type'], 'hidden' => true,
            ],

            // -------------------------------------------------------- ticketing
            'orders' => [
                'label' => 'Order', 'plural' => 'Orders', 'icon' => 'receipt', 'group' => 'ticketing',
                'list' => ['order_number', 'customer_id', 'total', 'status', 'channel', 'created_at'],
                'search' => ['order_number', 'guest_email'], 'order' => ['created_at', 'desc'],
                'title' => 'order_number', 'filter' => ['status', 'channel'],
            ],
            'tickets' => [
                'label' => 'Ticket', 'plural' => 'Tickets', 'icon' => 'qr', 'group' => 'ticketing',
                'list' => ['qr_code', 'product_id', 'customer_id', 'status', 'valid_from', 'valid_until', 'price_paid'],
                'search' => ['qr_code', 'seat_number'], 'order' => ['created_at', 'desc'],
                'title' => 'qr_code', 'filter' => ['status', 'product_id'],
            ],
            'validations' => [
                'label' => 'Validation', 'plural' => 'Validations', 'icon' => 'scan', 'group' => 'ticketing',
                'list' => ['validation_id', 'ticket_id', 'validation_type', 'result', 'stop_id', 'vehicle_id', 'validated_at'],
                'search' => [], 'order' => ['validated_at', 'desc'], 'title' => 'validation_id',
                'filter' => ['result', 'validation_type'],
            ],
            'subscriptions' => [
                'label' => 'Subscription', 'plural' => 'Subscriptions', 'icon' => 'refresh', 'group' => 'ticketing',
                'list' => ['customer_id', 'product_id', 'start_date', 'next_renewal_date', 'status'],
                'search' => [], 'order' => ['start_date', 'desc'], 'title' => 'subscription_id',
                'filter' => ['status'],
            ],

            // --------------------------------------------------------- payments
            'payments' => [
                'label' => 'Payment', 'plural' => 'Payments', 'icon' => 'card', 'group' => 'payments',
                'list' => ['payment_id', 'order_id', 'payment_type', 'amount', 'status', 'paid_at'],
                'search' => ['gateway_reference'], 'order' => ['created_at', 'desc'], 'title' => 'payment_id',
                'filter' => ['status', 'payment_type'],
            ],
            'refunds' => [
                'label' => 'Refund', 'plural' => 'Refunds', 'icon' => 'undo', 'group' => 'payments',
                'list' => ['refund_id', 'payment_id', 'amount', 'status', 'reason', 'created_at'],
                'search' => ['reason'], 'order' => ['created_at', 'desc'], 'title' => 'refund_id',
                'filter' => ['status'],
            ],

            // ------------------------------------------------------- operations
            'service_alerts' => [
                'label' => 'Service alert', 'plural' => 'Service alerts', 'icon' => 'alert', 'group' => 'operations',
                'list' => ['severity', 'title', 'route_id', 'mode_id', 'starts_at', 'ends_at'],
                'search' => ['title', 'description'], 'order' => ['starts_at', 'desc'], 'title' => 'title',
                'filter' => ['severity', 'cause'],
            ],
            'support_tickets' => [
                'label' => 'Support ticket', 'plural' => 'Support', 'icon' => 'headset', 'group' => 'operations',
                'list' => ['support_id', 'subject', 'category', 'priority', 'status', 'customer_id', 'created_at'],
                'search' => ['subject', 'contact_email'], 'order' => ['created_at', 'desc'], 'title' => 'subject',
                'filter' => ['status', 'priority', 'category'],
            ],
            'support_messages' => [
                'label' => 'Message', 'plural' => 'Support messages', 'icon' => 'message', 'group' => 'operations',
                'list' => ['support_id', 'sender_type', 'employee_id', 'created_at'],
                'search' => ['body'], 'order' => ['created_at', 'asc'], 'title' => 'message_id', 'hidden' => true,
            ],
            'lost_items' => [
                'label' => 'Lost item', 'plural' => 'Lost & found', 'icon' => 'box', 'group' => 'operations',
                'list' => ['item_id', 'description', 'found_stop_id', 'found_vehicle_id', 'found_at', 'status'],
                'search' => ['description', 'stored_location'], 'order' => ['found_at', 'desc'], 'title' => 'description',
                'filter' => ['status'],
            ],
            'audit_log' => [
                'label' => 'Audit entry', 'plural' => 'Audit log', 'icon' => 'shield', 'group' => 'system',
                'list' => ['log_id', 'actor_type', 'action', 'entity', 'entity_id', 'ip_address', 'created_at'],
                'search' => ['action', 'entity'], 'order' => ['created_at', 'desc'], 'title' => 'action',
                'filter' => ['actor_type', 'action'], 'readOnly' => true,
            ],
        ];
    }

    /** Fallback definition for any table that is not described above. */
    public static function describe(string $table): array
    {
        $all = self::tables();
        if (isset($all[$table])) {
            return $all[$table] + ['table' => $table];
        }
        $label = Str::humanize($table);
        return [
            'table' => $table,
            'label' => rtrim($label, 's'),
            'plural' => Str::title(str_replace('_', ' ', $table)),
            'icon' => 'table',
            'group' => 'system',
            'list' => [],
            'search' => [],
            'order' => [Db::pk($table)[0] ?? '', 'asc'],
            'title' => Db::pk($table)[0] ?? '',
        ];
    }

    // -----------------------------------------------------------------
    // permissions
    // -----------------------------------------------------------------

    /** Write access per role; `read` is granted wherever `write` is (plus extras). */
    public const WRITE = [
        'admin' => ['*'],
        'dispatcher' => [
            'service_alerts', 'trips', 'stop_times', 'service_calendars', 'service_exceptions',
            'routes', 'route_stops', 'stops', 'zones', 'vehicle_positions', 'vehicles', 'transport_modes',
        ],
        'support_agent' => [
            'customers', 'customer_addresses', 'notifications', 'support_tickets', 'support_messages',
            'lost_items', 'favorites', 'smart_cards',
        ],
        'mechanic' => ['vehicles', 'vehicle_types', 'maintenance_records'],
        'controller' => ['validations', 'tickets', 'lost_items'],
        'driver' => ['vehicle_positions'],
    ];

    public const READ_ONLY = [
        'admin' => [],
        'dispatcher' => ['fare_products', 'orders', 'payments', 'customers', 'notifications', 'vehicle_types', 'employees', 'roles'],
        'support_agent' => ['orders', 'tickets', 'payments', 'refunds', 'validations', 'subscriptions', 'smart_cards', 'fare_products', 'service_alerts'],
        'mechanic' => ['routes', 'stops', 'trips', 'maintenance_records', 'employees', 'service_alerts', 'vehicle_positions'],
        'controller' => ['routes', 'stops', 'vehicles', 'customers', 'smart_cards', 'service_alerts', 'trips'],
        'driver' => ['routes', 'stops', 'trips', 'stop_times', 'vehicles', 'service_alerts', 'service_calendars'],
    ];

    public static function can(string $role, string $table, string $action = 'read'): bool
    {
        $writes = self::WRITE[$role] ?? [];
        if (in_array('*', $writes, true)) {
            return true;
        }
        if ($action === 'write') {
            return in_array($table, $writes, true);
        }
        if (in_array($table, $writes, true)) {
            return true;
        }
        $reads = self::READ_ONLY[$role] ?? [];
        if (in_array('*', $reads, true)) {
            return true;
        }
        return in_array($table, $reads, true)
            || in_array($table, ['transport_modes', 'roles', 'customer_categories', 'fare_products', 'zones'], true);
    }

    /** Which tables a role sees in the navigation. */
    public static function visible(string $role): array
    {
        $rows = [];
        foreach (Db::meta() as $table => $meta) {
            $definition = self::describe($table);
            $definition['readOnly'] = (bool) ($definition['readOnly'] ?? false) || !self::can($role, $table, 'write');
            $definition['canWrite'] = self::can($role, $table, 'write');
            $rows[] = $definition;
        }

        usort($rows, static function (array $a, array $b): int {
            $order = array_flip(array_keys(self::GROUPS));
            $ga = $order[$a['group']] ?? 99;
            $gb = $order[$b['group']] ?? 99;
            return $ga === $gb ? strcmp($a['plural'], $b['plural']) : $ga <=> $gb;
        });

        return $rows;
    }
}
