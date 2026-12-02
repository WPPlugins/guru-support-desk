<?php

if (!defined('ABSPATH')) {
    exit;
}

/*
 * This class is the plugin's data-access layer for its custom support tables.
 * Ticket state is intentionally read directly so writes are immediately visible.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
final class Guru_Support_Desk_DB {
    const SCHEMA_VERSION = 9;

    public static function maybe_upgrade() {
        $version = (int) get_option('guru_support_desk_schema', 0);
        if ($version < self::SCHEMA_VERSION) {
            self::install();
            return;
        }

        if (get_transient('guru_support_schema_health')) {
            return;
        }

        $issues = self::schema_issues();
        if ($issues) {
            Guru_Support_Desk_Log::warning(
                'schema_repair_started',
                __('Guru Support Desk detected an incomplete database schema and started an automatic repair.', 'guru-support-desk'),
                array('issues' => $issues, 'stored_version' => $version)
            );
            self::install();
            $issues = self::schema_issues();
        }

        set_transient('guru_support_schema_health', $issues ? 'retry' : 'healthy', $issues ? 5 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS);

        if ($issues) {
            Guru_Support_Desk_Log::error(
                'schema_repair_failed',
                __('Guru Support Desk database schema repair did not complete.', 'guru-support-desk'),
                array('issues' => $issues)
            );
        }
    }

    public static function tickets_table() {
        global $wpdb;
        return $wpdb->prefix . 'guru_support_tickets';
    }

    public static function messages_table() {
        global $wpdb;
        return $wpdb->prefix . 'guru_support_messages';
    }

    public static function attachments_table() {
        global $wpdb;
        return $wpdb->prefix . 'guru_support_attachments';
    }

    public static function ticket_numbers_table() {
        global $wpdb;
        return $wpdb->prefix . 'guru_support_ticket_numbers';
    }

    public static function ticket_ccs_table() {
        global $wpdb;
        return $wpdb->prefix . 'guru_support_ticket_ccs';
    }

    public static function activity_table() {
        global $wpdb;
        return $wpdb->prefix . 'guru_support_activity';
    }

    private static function table_exists($table) {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === (string) $table;
    }

    private static function column_exists($table, $column) {
        global $wpdb;
        if (!self::table_exists($table)) {
            return false;
        }
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $column));
    }

    private static function schema_issues() {
        $issues = array();
        $tables = array(
            'tickets' => self::tickets_table(),
            'messages' => self::messages_table(),
            'attachments' => self::attachments_table(),
            'ticket_numbers' => self::ticket_numbers_table(),
            'ticket_ccs' => self::ticket_ccs_table(),
            'activity' => self::activity_table(),
        );

        foreach ($tables as $label => $table) {
            if (!self::table_exists($table)) {
                $issues[] = 'missing_table:' . $label;
            }
        }

        $required_message_columns = array('cc_recipients', 'imap_uid', 'imap_uidvalidity', 'imap_folder');
        foreach ($required_message_columns as $column) {
            if (!self::column_exists(self::messages_table(), $column)) {
                $issues[] = 'missing_messages_column:' . $column;
            }
        }

        foreach (array('priority', 'imap_cleanup_pending', 'auto_reply_sent_at', 'merged_into_ticket_id', 'merged_at', 'merged_by') as $column) {
            if (!self::column_exists(self::tickets_table(), $column)) {
                $issues[] = 'missing_tickets_column:' . $column;
            }
        }

        return array_values(array_unique($issues));
    }

    public static function schema_health() {
        $issues = self::schema_issues();
        return array(
            'healthy' => !$issues,
            'version' => (int) get_option('guru_support_desk_schema', 0),
            'target_version' => self::SCHEMA_VERSION,
            'issues' => $issues,
        );
    }

    public static function install() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $previous_schema_version = (int) get_option('guru_support_desk_schema', 0);
        $tickets = self::tickets_table();
        $messages = self::messages_table();
        $attachments = self::attachments_table();
        $numbers = self::ticket_numbers_table();
        $ccs = self::ticket_ccs_table();
        $activity = self::activity_table();

        dbDelta("CREATE TABLE {$tickets} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_number varchar(32) DEFAULT NULL,
            subject text NOT NULL,
            customer_name varchar(190) NOT NULL DEFAULT '',
            customer_email varchar(190) NOT NULL DEFAULT '',
            customer_user_id bigint(20) unsigned DEFAULT NULL,
            agent_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'new',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            staff_created tinyint(1) NOT NULL DEFAULT 0,
            waiting_since datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            last_message_at datetime NOT NULL,
            closed_at datetime DEFAULT NULL,
            trashed_at datetime DEFAULT NULL,
            trashed_by bigint(20) unsigned DEFAULT NULL,
            imap_cleanup_pending tinyint(1) NOT NULL DEFAULT 0,
            auto_reply_sent_at datetime DEFAULT NULL,
            merged_into_ticket_id bigint(20) unsigned DEFAULT NULL,
            merged_at datetime DEFAULT NULL,
            merged_by bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_number (ticket_number),
            KEY status_trash (status, trashed_at),
            KEY working_priority_activity (status, priority, last_message_at),
            KEY agent_status (agent_user_id, status),
            KEY customer_user (customer_user_id),
            KEY customer_email (customer_email),
            KEY waiting_since (waiting_since),
            KEY last_message_at (last_message_at),
            KEY merged_into (merged_into_ticket_id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$messages} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            direction varchar(12) NOT NULL,
            author_type varchar(12) NOT NULL,
            agent_user_id bigint(20) unsigned DEFAULT NULL,
            sender_name varchar(190) NOT NULL DEFAULT '',
            sender_email varchar(190) NOT NULL DEFAULT '',
            message_id varchar(255) DEFAULT NULL,
            in_reply_to varchar(255) DEFAULT NULL,
            references_header text NULL,
            cc_recipients longtext NULL,
            body_html longtext NULL,
            body_text longtext NULL,
            imap_uid bigint(20) unsigned DEFAULT NULL,
            imap_uidvalidity bigint(20) unsigned DEFAULT NULL,
            imap_folder varchar(190) DEFAULT NULL,
            send_status varchar(20) NOT NULL DEFAULT 'sent',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY message_id (message_id(191)),
            KEY ticket_created (ticket_id, created_at),
            KEY imap_ref (imap_uidvalidity, imap_uid, imap_folder(80)),
            KEY send_status (send_status)
        ) {$charset};");

        dbDelta("CREATE TABLE {$attachments} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            message_row_id bigint(20) unsigned NOT NULL,
            original_name varchar(255) NOT NULL,
            stored_path text NOT NULL,
            mime_type varchar(190) NOT NULL DEFAULT '',
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            cid varchar(255) DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY message_row_id (message_row_id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$numbers} (
            number_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_number varchar(32) DEFAULT NULL,
            active_ticket_id bigint(20) unsigned DEFAULT NULL,
            customer_email_hash char(64) NOT NULL DEFAULT '',
            issued_at datetime NOT NULL,
            retired_at datetime DEFAULT NULL,
            PRIMARY KEY  (number_id),
            UNIQUE KEY ticket_number (ticket_number),
            UNIQUE KEY active_ticket_id (active_ticket_id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$ccs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            name varchar(190) NOT NULL DEFAULT '',
            email varchar(190) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_email (ticket_id, email(180)),
            KEY email_ticket (email(180), ticket_id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$activity} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_type varchar(60) NOT NULL,
            actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            ticket_id bigint(20) unsigned NOT NULL DEFAULT 0,
            ticket_number varchar(32) NOT NULL DEFAULT '',
            customer_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            customer_name varchar(190) NOT NULL DEFAULT '',
            customer_email varchar(190) NOT NULL DEFAULT '',
            old_value text NULL,
            new_value text NULL,
            message text NOT NULL,
            metadata longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY event_type (event_type),
            KEY actor_created (actor_user_id, created_at),
            KEY ticket_created (ticket_id, created_at),
            KEY created_at (created_at)
        ) {$charset};");

        self::migrate_ticket_numbers();

        if ($previous_schema_version < 7 && self::column_exists($tickets, 'priority')) {
            $wpdb->query($wpdb->prepare('UPDATE %i SET priority = %s', $tickets, 'normal'));
        }

        $issues = self::schema_issues();
        if ($issues) {
            delete_transient('guru_support_schema_health');
            Guru_Support_Desk_Log::error(
                'schema_install_incomplete',
                __('Guru Support Desk could not finish the database schema update.', 'guru-support-desk'),
                array(
                    'issues' => $issues,
                    'database_error' => sanitize_text_field((string) $wpdb->last_error),
                )
            );
            return;
        }

        update_option('guru_support_desk_schema', self::SCHEMA_VERSION, false);
        set_transient('guru_support_schema_health', 'healthy', 12 * HOUR_IN_SECONDS);
        Guru_Support_Desk_Log::info(
            'schema_ready',
            __('Guru Support Desk database schema is healthy.', 'guru-support-desk'),
            array('schema_version' => self::SCHEMA_VERSION)
        );
    }

    public static function now() {
        return current_time('mysql', true);
    }

    private static function customer_email_hash($email) {
        $email = strtolower(trim((string) sanitize_email($email)));
        return $email ? hash('sha256', $email) : '';
    }

    private static function ticket_number_sequence($number) {
        return preg_match('/^GS-(\d+)$/i', (string) $number, $match)
            ? max(0, (int) $match[1] - 1000)
            : 0;
    }

    private static function migrate_ticket_numbers() {
        global $wpdb;

        $tickets = self::tickets_table();
        $numbers = self::ticket_numbers_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, ticket_number, customer_email, created_at FROM %i WHERE ticket_number IS NOT NULL AND ticket_number <> '' ORDER BY id ASC",
            $tickets
        ));

        $highest_sequence = 0;
        foreach ($rows as $ticket) {
            $sequence = self::ticket_number_sequence($ticket->ticket_number);
            if (!$sequence) {
                continue;
            }
            $highest_sequence = max($highest_sequence, $sequence);
            $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (number_id, ticket_number, active_ticket_id, customer_email_hash, issued_at, retired_at)
                 VALUES (%d, %s, %d, %s, %s, NULL)
                 ON DUPLICATE KEY UPDATE
                    active_ticket_id = VALUES(active_ticket_id),
                    customer_email_hash = IF(customer_email_hash = '', VALUES(customer_email_hash), customer_email_hash),
                    retired_at = NULL",
                $numbers,
                $sequence,
                strtoupper((string) $ticket->ticket_number),
                (int) $ticket->id,
                self::customer_email_hash($ticket->customer_email),
                $ticket->created_at ?: self::now()
            ));
        }

        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($tickets)));
        $legacy_next = $status && !empty($status->Auto_increment) ? (int) $status->Auto_increment : 1;
        $next_sequence = max(1, $legacy_next, $highest_sequence + 1);
        $wpdb->query($wpdb->prepare(
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time schema migration for the plugin's custom ticket-number table.
            'ALTER TABLE %i AUTO_INCREMENT = %d',
            $numbers,
            $next_sequence
        ));
    }

    private static function reserve_ticket_number($customer_email) {
        global $wpdb;

        $inserted = $wpdb->insert(self::ticket_numbers_table(), array(
            'ticket_number' => null,
            'active_ticket_id' => null,
            'customer_email_hash' => self::customer_email_hash($customer_email),
            'issued_at' => self::now(),
            'retired_at' => null,
        ));

        if (!$inserted) {
            return new WP_Error('db_ticket_number', __('Could not reserve a support ticket number.', 'guru-support-desk'));
        }

        $sequence = (int) $wpdb->insert_id;
        $number = 'GS-' . (1000 + $sequence);
        if (false === $wpdb->update(
            self::ticket_numbers_table(),
            array('ticket_number' => $number),
            array('number_id' => $sequence)
        )) {
            return new WP_Error('db_ticket_number', __('Could not finalize the support ticket number.', 'guru-support-desk'));
        }

        return array($sequence, $number);
    }

    public static function create_ticket($data) {
        global $wpdb;

        $now = self::now();
        $defaults = array(
            'subject' => '',
            'customer_name' => '',
            'customer_email' => '',
            'customer_user_id' => null,
            'agent_user_id' => 0,
            'status' => 'new',
            'priority' => 'normal',
            'staff_created' => 0,
            'waiting_since' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            'last_message_at' => $now,
            'closed_at' => null,
            'trashed_at' => null,
            'trashed_by' => null,
            'imap_cleanup_pending' => 0,
            'auto_reply_sent_at' => null,
        );
        $data = wp_parse_args($data, $defaults);

        $reserved = self::reserve_ticket_number($data['customer_email']);
        if (is_wp_error($reserved)) {
            return $reserved;
        }
        list($sequence, $number) = $reserved;
        $data['ticket_number'] = $number;

        $wpdb->insert(self::tickets_table(), $data);
        $id = (int) $wpdb->insert_id;
        if (!$id) {
            $database_error = sanitize_text_field((string) $wpdb->last_error);
            $wpdb->update(self::ticket_numbers_table(), array('retired_at' => self::now()), array('number_id' => $sequence));
            Guru_Support_Desk_Log::error(
                'db_ticket_insert_failed',
                __('Could not create the support ticket.', 'guru-support-desk'),
                array('ticket_number' => $number, 'database_error' => $database_error)
            );
            return new WP_Error('db_ticket', __('Could not create the support ticket.', 'guru-support-desk'));
        }

        $wpdb->update(
            self::ticket_numbers_table(),
            array('active_ticket_id' => $id),
            array('number_id' => $sequence)
        );

        return self::get_ticket($id);
    }

    public static function create_ticket_from_retired_number($number, $data, $customer_email) {
        global $wpdb;

        $number = strtoupper(sanitize_text_field($number));
        $ledger = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_number = %s',
            self::ticket_numbers_table(),
            $number
        ));

        if (
            !$ledger ||
            !empty($ledger->active_ticket_id) ||
            !$ledger->customer_email_hash ||
            !hash_equals((string) $ledger->customer_email_hash, self::customer_email_hash($customer_email))
        ) {
            return new WP_Error('ticket_number_unavailable', __('The historical ticket number cannot be reopened for this sender.', 'guru-support-desk'));
        }

        $now = self::now();
        $defaults = array(
            'subject' => '',
            'customer_name' => '',
            'customer_email' => '',
            'customer_user_id' => null,
            'agent_user_id' => 0,
            'status' => 'open',
            'priority' => 'normal',
            'staff_created' => 0,
            'waiting_since' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            'last_message_at' => $now,
            'closed_at' => null,
            'trashed_at' => null,
            'trashed_by' => null,
            'imap_cleanup_pending' => 0,
            'auto_reply_sent_at' => null,
            'ticket_number' => $number,
        );
        $data = wp_parse_args($data, $defaults);
        $data['ticket_number'] = $number;
        $data['customer_email'] = sanitize_email($customer_email);
        $data['status'] = 'open';
        $data['staff_created'] = 0;

        $wpdb->insert(self::tickets_table(), $data);
        $id = (int) $wpdb->insert_id;
        if (!$id) {
            Guru_Support_Desk_Log::error(
                'db_ticket_recreate_failed',
                __('Could not recreate the support ticket.', 'guru-support-desk'),
                array('ticket_number' => $number, 'database_error' => sanitize_text_field((string) $wpdb->last_error))
            );
            return new WP_Error('db_ticket', __('Could not recreate the support ticket.', 'guru-support-desk'));
        }

        $updated = $wpdb->update(
            self::ticket_numbers_table(),
            array(
                'active_ticket_id' => $id,
                'retired_at' => null,
            ),
            array(
                'number_id' => (int) $ledger->number_id,
                'active_ticket_id' => null,
            )
        );

        if (false === $updated || 0 === $updated) {
            $wpdb->delete(self::tickets_table(), array('id' => $id));
            return new WP_Error('ticket_number_claim', __('The historical ticket number could not be claimed.', 'guru-support-desk'));
        }

        return self::get_ticket($id);
    }

    public static function get_ticket($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            self::tickets_table(),
            $id
        ));
    }

    public static function get_ticket_by_number($number) {
        global $wpdb;
        $ticket = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_number = %s',
            self::tickets_table(),
            sanitize_text_field($number)
        ));

        if ($ticket && !empty($ticket->merged_into_ticket_id)) {
            $destination = self::get_ticket((int) $ticket->merged_into_ticket_id);
            if ($destination) {
                return $destination;
            }
        }

        return $ticket;
    }

    public static function find_empty_inbound_ticket($customer_email, $subject) {
        global $wpdb;

        $customer_email = strtolower((string) sanitize_email($customer_email));
        $subject = sanitize_text_field((string) $subject);
        if (!$customer_email || !$subject) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare(
            "SELECT t.*
             FROM %i t
             LEFT JOIN %i m ON m.ticket_id = t.id
             WHERE LOWER(t.customer_email) = %s
               AND t.subject = %s
               AND t.staff_created = 0
               AND t.trashed_at IS NULL
               AND t.merged_into_ticket_id IS NULL
             GROUP BY t.id
             HAVING COUNT(m.id) = 0
             ORDER BY t.id DESC
             LIMIT 1",
            self::tickets_table(),
            self::messages_table(),
            $customer_email,
            $subject
        ));
    }

    public static function get_ticket_ccs($ticket_id) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_id = %d ORDER BY name ASC, email ASC',
            self::ticket_ccs_table(),
            (int) $ticket_id
        ));
        return $rows ?: array();
    }

    public static function get_ticket_cc($ticket_id, $email) {
        global $wpdb;
        $email = strtolower((string) sanitize_email($email));
        if (!$email) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_id = %d AND email = %s LIMIT 1',
            self::ticket_ccs_table(),
            (int) $ticket_id,
            $email
        ));
    }

    public static function add_ticket_cc($ticket_id, $name, $email) {
        global $wpdb;

        $ticket_id = (int) $ticket_id;
        $email = strtolower((string) sanitize_email($email));
        $name = sanitize_text_field((string) $name);
        $ticket = self::get_ticket($ticket_id);

        if (!$ticket || !$email || strtolower((string) $ticket->customer_email) === $email) {
            return false;
        }

        $now = self::now();
        $existing = self::get_ticket_cc($ticket_id, $email);
        if ($existing) {
            if ($name && $name !== $existing->name) {
                $wpdb->update(
                    self::ticket_ccs_table(),
                    array('name' => $name, 'updated_at' => $now),
                    array('id' => (int) $existing->id)
                );
            }
            return self::get_ticket_cc($ticket_id, $email);
        }

        $inserted = $wpdb->insert(self::ticket_ccs_table(), array(
            'ticket_id' => $ticket_id,
            'name' => $name,
            'email' => $email,
            'created_at' => $now,
            'updated_at' => $now,
        ));

        if ($inserted) {
            return self::get_ticket_cc($ticket_id, $email);
        }

        $existing = self::get_ticket_cc($ticket_id, $email);
        if ($existing) {
            return $existing;
        }

        Guru_Support_Desk_Log::error(
            'db_cc_insert_failed',
            __('Could not save a ticket CC participant.', 'guru-support-desk'),
            array('ticket_id' => $ticket_id, 'database_error' => sanitize_text_field((string) $wpdb->last_error))
        );
        return false;
    }

    public static function add_ticket_ccs($ticket_id, $participants) {
        $added = array();

        foreach ((array) $participants as $participant) {
            $name = is_array($participant) ? ($participant['name'] ?? '') : '';
            $email = is_array($participant) ? ($participant['email'] ?? '') : $participant;
            $cc = self::add_ticket_cc($ticket_id, $name, $email);
            if ($cc) {
                $added[] = $cc;
            }
        }

        return $added;
    }

    public static function update_ticket($id, $data) {
        global $wpdb;
        $data['updated_at'] = self::now();
        return false !== $wpdb->update(self::tickets_table(), $data, array('id' => (int) $id));
    }

    public static function add_message($data) {
        global $wpdb;
        $defaults = array(
            'ticket_id' => 0,
            'direction' => 'inbound',
            'author_type' => 'customer',
            'agent_user_id' => null,
            'sender_name' => '',
            'sender_email' => '',
            'message_id' => null,
            'in_reply_to' => null,
            'references_header' => null,
            'cc_recipients' => null,
            'body_html' => '',
            'body_text' => '',
            'imap_uid' => null,
            'imap_uidvalidity' => null,
            'imap_folder' => null,
            'send_status' => 'sent',
            'created_at' => self::now(),
        );
        $data = wp_parse_args($data, $defaults);
        $wpdb->insert(self::messages_table(), $data);
        $id = (int) $wpdb->insert_id;
        if ($id) {
            return $id;
        }

        Guru_Support_Desk_Log::error(
            'db_message_insert_failed',
            __('Could not save the support message.', 'guru-support-desk'),
            array(
                'ticket_id' => (int) $data['ticket_id'],
                'direction' => sanitize_key((string) $data['direction']),
                'author_type' => sanitize_key((string) $data['author_type']),
                'imap_uid' => (int) $data['imap_uid'],
                'imap_uidvalidity' => (int) $data['imap_uidvalidity'],
                'imap_folder' => sanitize_text_field((string) $data['imap_folder']),
                'database_error' => sanitize_text_field((string) $wpdb->last_error),
            )
        );
        return new WP_Error('db_message', __('Could not save the support message.', 'guru-support-desk'));
    }

    public static function update_message($id, $data) {
        global $wpdb;
        return false !== $wpdb->update(self::messages_table(), $data, array('id' => (int) $id));
    }

    public static function get_message($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            self::messages_table(),
            $id
        ));
    }

    public static function get_messages($ticket_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_id = %d ORDER BY created_at ASC, id ASC',
            self::messages_table(),
            $ticket_id
        ));
    }

    /**
     * Read a fresh batch of messages for ZIP recovery. Null indicates a query failure.
     */
    public static function get_zip_recovery_batch($cursor) {
        global $wpdb;

        $messages = $wpdb->get_results($wpdb->prepare(
            "SELECT m.id, m.ticket_id, m.message_id, m.imap_uid, m.imap_uidvalidity, m.imap_folder
             FROM %i m INNER JOIN %i t ON t.id = m.ticket_id
             WHERE m.id > %d AND m.direction = 'inbound'
               AND t.status IN ('new','open','pending','awaiting_reply')
               AND t.trashed_at IS NULL AND t.merged_into_ticket_id IS NULL
               AND m.message_id IS NOT NULL AND m.message_id <> ''
             ORDER BY m.id ASC LIMIT 10",
            self::messages_table(),
            self::tickets_table(),
            $cursor
        ));

        return $wpdb->last_error ? null : $messages;
    }

    public static function get_customer_messages($ticket_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE ticket_id = %d AND author_type <> 'note' ORDER BY created_at ASC, id ASC",
            self::messages_table(),
            $ticket_id
        ));
    }

    public static function message_by_message_id($message_id) {
        global $wpdb;
        if (!$message_id) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE message_id = %s LIMIT 1',
            self::messages_table(),
            $message_id
        ));
    }

    public static function message_exists($message_id) {
        $message = self::message_by_message_id($message_id);
        return (bool) ($message && self::get_ticket((int) $message->ticket_id));
    }

    public static function imap_message_record($uid, $uidvalidity, $folder) {
        global $wpdb;

        $uid = (int) $uid;
        $uidvalidity = (int) $uidvalidity;
        $folder = trim((string) $folder);
        if (!$uid || !$folder) {
            return null;
        }

        if ($uidvalidity) {
            return $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE imap_uid = %d AND imap_uidvalidity = %d AND imap_folder = %s LIMIT 1',
                self::messages_table(),
                $uid,
                $uidvalidity,
                $folder
            ));
        }

        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE imap_uid = %d AND (imap_uidvalidity IS NULL OR imap_uidvalidity = 0) AND imap_folder = %s LIMIT 1',
            self::messages_table(),
            $uid,
            $folder
        ));
    }

    public static function imap_message_exists($uid, $uidvalidity, $folder) {
        $message = self::imap_message_record($uid, $uidvalidity, $folder);
        return (bool) ($message && self::get_ticket((int) $message->ticket_id));
    }

    public static function find_ticket_by_thread_headers($in_reply_to, $references) {
        global $wpdb;
        $ids = array_filter(array_map('trim', preg_split('/\s+/', trim((string) $references))));
        if ($in_reply_to) {
            array_unshift($ids, trim($in_reply_to));
        }
        $ids = array_values(array_unique(array_filter($ids)));

        foreach ($ids as $message_id) {
            $ticket_id = $wpdb->get_var($wpdb->prepare(
                'SELECT ticket_id FROM %i WHERE message_id = %s LIMIT 1',
                self::messages_table(),
                $message_id
            ));
            if ($ticket_id) {
                return self::get_ticket((int) $ticket_id);
            }
        }
        return null;
    }

    public static function add_attachment($data) {
        global $wpdb;
        $defaults = array(
            'ticket_id' => 0,
            'message_row_id' => 0,
            'original_name' => '',
            'stored_path' => '',
            'mime_type' => '',
            'file_size' => 0,
            'cid' => null,
            'created_at' => self::now(),
        );
        $wpdb->insert(self::attachments_table(), wp_parse_args($data, $defaults));
        $id = (int) $wpdb->insert_id;
        return $id ?: new WP_Error('db_attachment', __('Could not save the attachment.', 'guru-support-desk'));
    }

    public static function update_attachment_path($attachment_id, $stored_path, $file_size = 0) {
        global $wpdb;

        return false !== $wpdb->update(
            self::attachments_table(),
            array(
                'stored_path' => (string) $stored_path,
                'file_size' => (int) $file_size,
            ),
            array('id' => (int) $attachment_id)
        );
    }

    public static function delete_attachment($attachment_id) {
        global $wpdb;
        return false !== $wpdb->delete(self::attachments_table(), array('id' => (int) $attachment_id));
    }

    public static function delete_message($message_id) {
        global $wpdb;
        $message_id = (int) $message_id;

        foreach (self::get_attachments($message_id) as $attachment) {
            Guru_Support_Desk_Core::delete_attachment_file($attachment);
        }

        $wpdb->delete(self::attachments_table(), array('message_row_id' => $message_id));
        return false !== $wpdb->delete(self::messages_table(), array('id' => $message_id));
    }

    public static function get_attachment($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            self::attachments_table(),
            $id
        ));
    }

    public static function get_attachments($message_row_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE message_row_id = %d ORDER BY id ASC',
            self::attachments_table(),
            $message_row_id
        ));
    }

    public static function get_ticket_attachments($ticket_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_id = %d ORDER BY id ASC',
            self::attachments_table(),
            $ticket_id
        ));
    }

    public static function new_count($agent_user_id = 0) {
        global $wpdb;
        $agent_user_id = (int) $agent_user_id;

        if ($agent_user_id) {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE status = 'new' AND trashed_at IS NULL AND merged_into_ticket_id IS NULL AND agent_user_id = %d",
                self::tickets_table(),
                $agent_user_id
            ));
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE status = 'new' AND trashed_at IS NULL AND merged_into_ticket_id IS NULL",
            self::tickets_table()
        ));
    }

    public static function status_counts($agent_user_id = 0) {
        global $wpdb;
        $table = self::tickets_table();
        $agent_user_id = (int) $agent_user_id;

        if ($agent_user_id) {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT status, COUNT(*) total FROM %i WHERE trashed_at IS NULL AND merged_into_ticket_id IS NULL AND agent_user_id = %d GROUP BY status',
                $table,
                $agent_user_id
            ), OBJECT_K);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT status, COUNT(*) total FROM %i WHERE trashed_at IS NULL AND merged_into_ticket_id IS NULL GROUP BY status',
                $table
            ), OBJECT_K);
        }

        $out = array('new' => 0, 'open' => 0, 'pending' => 0, 'awaiting_reply' => 0, 'closed' => 0);
        foreach ($out as $key => $value) {
            if (isset($rows[$key])) {
                $out[$key] = (int) $rows[$key]->total;
            }
        }

        $out['working'] = $out['new'] + $out['open'] + $out['pending'] + $out['awaiting_reply'];
        $needs_reply_hours = max(1, (int) get_option('guru_support_needs_reply_hours', 24));

        if ($agent_user_id) {
            $out['needs_reply'] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i
                 WHERE trashed_at IS NULL
                 AND merged_into_ticket_id IS NULL
                 AND agent_user_id = %d
                 AND status IN ('new','open')
                 AND waiting_since IS NOT NULL
                 AND waiting_since <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)",
                $table,
                $agent_user_id,
                $needs_reply_hours
            ));
            $out['trash'] = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE trashed_at IS NOT NULL AND merged_into_ticket_id IS NULL AND agent_user_id = %d',
                $table,
                $agent_user_id
            ));
        } else {
            $out['needs_reply'] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i
                 WHERE trashed_at IS NULL
                 AND merged_into_ticket_id IS NULL
                 AND status IN ('new','open')
                 AND waiting_since IS NOT NULL
                 AND waiting_since <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)",
                $table,
                $needs_reply_hours
            ));
            $out['trash'] = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE trashed_at IS NOT NULL AND merged_into_ticket_id IS NULL',
                $table
            ));
        }

        return $out;
    }


    public static function add_activity($event_type, $message, $data = array()) {
        global $wpdb;
        $data = wp_parse_args($data, array(
            'actor_user_id' => get_current_user_id(),
            'ticket_id' => 0,
            'ticket_number' => '',
            'customer_user_id' => 0,
            'customer_name' => '',
            'customer_email' => '',
            'old_value' => '',
            'new_value' => '',
            'metadata' => array(),
        ));
        $metadata = is_array($data['metadata']) ? $data['metadata'] : array('value' => $data['metadata']);

        return (bool) $wpdb->insert(
            self::activity_table(),
            array(
                'event_type' => sanitize_key($event_type),
                'actor_user_id' => absint($data['actor_user_id']),
                'ticket_id' => absint($data['ticket_id']),
                'ticket_number' => sanitize_text_field($data['ticket_number']),
                'customer_user_id' => absint($data['customer_user_id']),
                'customer_name' => sanitize_text_field($data['customer_name']),
                'customer_email' => sanitize_email($data['customer_email']),
                'old_value' => sanitize_text_field((string) $data['old_value']),
                'new_value' => sanitize_text_field((string) $data['new_value']),
                'message' => sanitize_text_field($message),
                'metadata' => $metadata ? wp_json_encode($metadata) : null,
                'created_at' => self::now(),
            ),
            array('%s','%d','%d','%s','%d','%s','%s','%s','%s','%s','%s','%s')
        );
    }

    public static function query_activity($criteria = array(), $page = 1, $per_page = 30) {
        global $wpdb;
        $criteria = wp_parse_args($criteria, array(
            'actor_user_id' => 0,
            'event_type' => '',
            'search' => '',
            'date_from' => '',
            'date_to' => '',
        ));
        $where = array('1=1');
        $args = array();
        if ($criteria['actor_user_id']) {
            $where[] = 'actor_user_id = %d';
            $args[] = absint($criteria['actor_user_id']);
        }
        if ($criteria['event_type']) {
            $where[] = 'event_type = %s';
            $args[] = sanitize_key($criteria['event_type']);
        }
        if ($criteria['search'] !== '') {
            $like = '%' . $wpdb->esc_like($criteria['search']) . '%';
            $where[] = '(ticket_number LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s OR message LIKE %s)';
            array_push($args, $like, $like, $like, $like);
        }
        if ($criteria['date_from']) {
            $where[] = 'created_at >= %s';
            $args[] = get_gmt_from_date($criteria['date_from'] . ' 00:00:00');
        }
        if ($criteria['date_to']) {
            $where[] = 'created_at <= %s';
            $args[] = get_gmt_from_date($criteria['date_to'] . ' 23:59:59');
        }

        $table = self::activity_table();
        $actor_user_id = absint($criteria['actor_user_id']);
        $event_type = sanitize_key($criteria['event_type']);
        $search = sanitize_text_field($criteria['search']);
        $search_like = $search !== '' ? '%' . $wpdb->esc_like($search) . '%' : '';
        $date_from = $criteria['date_from'] ? get_gmt_from_date($criteria['date_from'] . ' 00:00:00') : '';
        $date_to = $criteria['date_to'] ? get_gmt_from_date($criteria['date_to'] . ' 23:59:59') : '';

        $total = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
             WHERE (%d = 0 OR actor_user_id = %d)
               AND (%s = %s OR event_type = %s)
               AND (%s = %s OR ticket_number LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s OR message LIKE %s)
               AND (%s = %s OR created_at >= %s)
               AND (%s = %s OR created_at <= %s)',
            $table,
            $actor_user_id,
            $actor_user_id,
            $event_type,
            '',
            $event_type,
            $search,
            '',
            $search_like,
            $search_like,
            $search_like,
            $search_like,
            $date_from,
            '',
            $date_from,
            $date_to,
            '',
            $date_to
        ));

        $per_page = max(1, min(100, (int) $per_page));
        $pages = max(1, (int) ceil($total / $per_page));
        $page = max(1, min($pages, (int) $page));
        $offset = ($page - 1) * $per_page;

        $items = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i
             WHERE (%d = 0 OR actor_user_id = %d)
               AND (%s = %s OR event_type = %s)
               AND (%s = %s OR ticket_number LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s OR message LIKE %s)
               AND (%s = %s OR created_at >= %s)
               AND (%s = %s OR created_at <= %s)
             ORDER BY created_at DESC, id DESC
             LIMIT %d OFFSET %d',
            $table,
            $actor_user_id,
            $actor_user_id,
            $event_type,
            '',
            $event_type,
            $search,
            '',
            $search_like,
            $search_like,
            $search_like,
            $search_like,
            $date_from,
            '',
            $date_from,
            $date_to,
            '',
            $date_to,
            $per_page,
            $offset
        ));

        return array('items'=>$items,'total'=>$total,'pages'=>$pages,'page'=>$page);
    }

    public static function activity_event_types() {
        global $wpdb;
        return array_values(array_filter(array_map('sanitize_key', (array) $wpdb->get_col(
            $wpdb->prepare('SELECT DISTINCT event_type FROM %i ORDER BY event_type ASC', self::activity_table())
        ))));
    }

    public static function query_tickets($filter = 'working', $search = '', $page = 1, $per_page = 20, $agent_user_id = 0, $criteria = array()) {
        global $wpdb;
        $table = self::tickets_table();
        $where = array('merged_into_ticket_id IS NULL');
        $where_args = array();
        $agent_user_id = (int) $agent_user_id;
        $criteria = wp_parse_args($criteria, array(
            'status' => '',
            'priority' => '',
            'date_from' => '',
            'date_to' => '',
            'customer_user' => 0,
            'customer_email' => '',
        ));

        if ($agent_user_id) {
            $where[] = 'agent_user_id = %d';
            $where_args[] = $agent_user_id;
        }

        if ('customer' === $filter) {
            $customer_user = absint($criteria['customer_user']);
            $customer_email = sanitize_email($criteria['customer_email']);

            if ($customer_user && $customer_email) {
                $where[] = '(customer_user_id = %d OR customer_email = %s)';
                $where_args[] = $customer_user;
                $where_args[] = $customer_email;
            } elseif ($customer_user) {
                $where[] = 'customer_user_id = %d';
                $where_args[] = $customer_user;
            } elseif ($customer_email) {
                $where[] = 'customer_email = %s';
                $where_args[] = $customer_email;
            } else {
                $where[] = '1 = 0';
            }

            if ('trash' === $criteria['status']) {
                $where[] = 'trashed_at IS NOT NULL';
            } elseif (in_array($criteria['status'], array('new', 'open', 'pending', 'awaiting_reply', 'closed'), true)) {
                $where[] = 'trashed_at IS NULL';
                $where[] = 'status = %s';
                $where_args[] = $criteria['status'];
            }

            if (in_array($criteria['priority'], array('urgent', 'high', 'normal', 'low'), true)) {
                $where[] = 'priority = %s';
                $where_args[] = $criteria['priority'];
            }

            if ($criteria['date_from']) {
                $where[] = 'last_message_at >= %s';
                $where_args[] = get_gmt_from_date($criteria['date_from'] . ' 00:00:00');
                if ($criteria['date_to']) {
                    $where[] = 'last_message_at <= %s';
                    $where_args[] = get_gmt_from_date($criteria['date_to'] . ' 23:59:59');
                } else {
                    $where[] = 'last_message_at <= %s';
                    $where_args[] = current_time('mysql', true);
                }
            }
        } elseif ('trash' === $filter) {
            $where[] = 'trashed_at IS NOT NULL';
        } else {
            $where[] = 'trashed_at IS NULL';
            if ('working' === $filter) {
                $where[] = "status IN ('new','open','pending','awaiting_reply')";

                if (in_array($criteria['status'], array('new', 'open', 'pending', 'awaiting_reply'), true)) {
                    $where[] = 'status = %s';
                    $where_args[] = $criteria['status'];
                }
                if (in_array($criteria['priority'], array('urgent', 'high', 'normal', 'low'), true)) {
                    $where[] = 'priority = %s';
                    $where_args[] = $criteria['priority'];
                }
                if ($criteria['date_from']) {
                    $where[] = 'last_message_at >= %s';
                    $where_args[] = get_gmt_from_date($criteria['date_from'] . ' 00:00:00');
                    if ($criteria['date_to']) {
                        $where[] = 'last_message_at <= %s';
                        $where_args[] = get_gmt_from_date($criteria['date_to'] . ' 23:59:59');
                    } else {
                        $where[] = 'last_message_at <= %s';
                        $where_args[] = current_time('mysql', true);
                    }
                }
            } elseif (in_array($filter, array('new', 'open', 'pending', 'awaiting_reply', 'closed'), true)) {
                $where[] = 'status = %s';
                $where_args[] = $filter;
            } elseif ('needs_reply' === $filter) {
                $needs_reply_hours = max(1, (int) get_option('guru_support_needs_reply_hours', 24));
                $where[] = "status IN ('new','open')";
                $where[] = 'waiting_since IS NOT NULL';
                $where[] = 'waiting_since <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)';
                $where_args[] = $needs_reply_hours;
            }
        }

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $customer_ids = Guru_Support_Desk_Core::customer_user_ids_for_search($search);
            if ($customer_ids) {
                $id_placeholders = implode(',', array_fill(0, count($customer_ids), '%d'));
                $where[] = '(ticket_number LIKE %s OR subject LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s OR customer_user_id IN (' . $id_placeholders . '))';
                array_push($where_args, $like, $like, $like, $like);
                $where_args = array_merge($where_args, array_map('intval', $customer_ids));
            } else {
                $where[] = '(ticket_number LIKE %s OR subject LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s)';
                array_push($where_args, $like, $like, $like, $like);
            }
        }

        $where_sql = implode(' AND ', $where);
        $count_sql = 'SELECT COUNT(*) FROM %i WHERE ' . $where_sql;
        $count_args = array_merge(array($table), $where_args);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query contains only plugin-controlled clauses and placeholders.
        $count = (int) $wpdb->get_var($wpdb->prepare($count_sql, $count_args));
        $pages = max(1, (int) ceil($count / max(1, (int) $per_page)));
        $page = max(1, min((int) $page, $pages));
        $offset = ($page - 1) * (int) $per_page;

        if ('working' === $filter) {
            $order_sql = "CASE status
                WHEN 'new' THEN 1
                WHEN 'open' THEN 2
                WHEN 'pending' THEN 3
                WHEN 'awaiting_reply' THEN 4
                ELSE 5
            END ASC,
            CASE priority
                WHEN 'urgent' THEN 1
                WHEN 'high' THEN 2
                WHEN 'normal' THEN 3
                WHEN 'low' THEN 4
                ELSE 5
            END ASC,
            last_message_at DESC,
            id DESC";
        } elseif ('needs_reply' === $filter) {
            $order_sql = 'waiting_since ASC';
        } else {
            $order_sql = 'last_message_at DESC';
        }

        $query_sql = 'SELECT * FROM %i WHERE ' . $where_sql . ' ORDER BY ' . $order_sql . ' LIMIT %d OFFSET %d';
        $query_args = array_merge(array($table), $where_args, array((int) $per_page, $offset));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query contains only plugin-controlled clauses and placeholders.
        $rows = $wpdb->get_results($wpdb->prepare($query_sql, $query_args));

        return array(
            'items' => $rows,
            'total' => $count,
            'pages' => $pages,
            'page' => $page,
        );
    }

    public static function associate_customer($user_id, $email = '', $name = '') {
        global $wpdb;
        $table = self::tickets_table();
        $user_id = (int) $user_id;
        $email = sanitize_email($email);
        $name = sanitize_text_field((string) $name);

        if (!$user_id) {
            return;
        }

        $data = array('customer_user_id' => $user_id);
        if ($name) {
            $data['customer_name'] = $name;
        }

        $wpdb->update($table, $data, array('customer_user_id' => $user_id));

        if (!$email) {
            return;
        }

        if ($name) {
            $wpdb->query($wpdb->prepare(
                'UPDATE %i SET customer_user_id = %d, customer_name = %s WHERE customer_user_id IS NULL AND customer_email = %s',
                $table,
                $user_id,
                $name,
                $email
            ));
            return;
        }

        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET customer_user_id = %d WHERE customer_user_id IS NULL AND customer_email = %s',
            $table,
            $user_id,
            $email
        ));
    }

    public static function customer_has_ticket_history($email) {
        global $wpdb;

        $email = sanitize_email($email);
        if (!$email) {
            return false;
        }

        if ($wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE customer_email = %s LIMIT 1',
            self::tickets_table(),
            $email
        ))) {
            return true;
        }

        $hash = self::customer_email_hash($email);
        if (!$hash) {
            return false;
        }

        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT number_id FROM %i WHERE customer_email_hash = %s LIMIT 1',
            self::ticket_numbers_table(),
            $hash
        ));
    }

    public static function tickets_for_customer($user_id, $email = '') {
        global $wpdb;
        $table = self::tickets_table();

        if ($email) {
            $user = get_user_by('id', (int) $user_id);
            self::associate_customer(
                $user_id,
                $email,
                $user ? Guru_Support_Desk_Core::customer_display_name($user) : ''
            );
        }

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i
             WHERE customer_user_id = %d
               AND trashed_at IS NULL
               AND merged_into_ticket_id IS NULL
             ORDER BY last_message_at DESC",
            $table,
            $user_id
        ));
    }

    public static function query_customer_tickets($user_id, $page = 1, $per_page = 20) {
        global $wpdb;

        $table = self::tickets_table();
        $user_id = (int) $user_id;
        $per_page = max(1, (int) $per_page);

        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE customer_user_id = %d AND trashed_at IS NULL AND merged_into_ticket_id IS NULL",
            $table,
            $user_id
        ));

        $pages = max(1, (int) ceil($count / $per_page));
        $page = min(max(1, (int) $page), $pages);
        $offset = ($page - 1) * $per_page;

        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i
             WHERE customer_user_id = %d AND trashed_at IS NULL AND merged_into_ticket_id IS NULL
             ORDER BY last_message_at DESC, id DESC
             LIMIT %d OFFSET %d",
            $table,
            $user_id,
            $per_page,
            $offset
        ));

        return array(
            'items' => $items ?: array(),
            'total' => $count,
            'pages' => $pages,
            'page' => $page,
        );
    }

    public static function customer_ticket($ticket_number, $user_id, $email = '') {
        if ($email) {
            self::tickets_for_customer($user_id, $email);
        }
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE ticket_number = %s AND customer_user_id = %d AND trashed_at IS NULL AND merged_into_ticket_id IS NULL',
            self::tickets_table(),
            $ticket_number,
            $user_id
        ));
    }


    public static function merge_candidates($source_ticket_id, $search = '') {
        global $wpdb;

        $source = self::get_ticket((int) $source_ticket_id);
        if (!$source || $source->trashed_at || !empty($source->merged_into_ticket_id)) {
            return array();
        }

        $where = array('id <> %d', "status IN ('new','open','pending','awaiting_reply')", 'trashed_at IS NULL', 'merged_into_ticket_id IS NULL');
        $args = array((int) $source->id);

        if ((int) $source->customer_user_id && $source->customer_email) {
            $where[] = '(customer_user_id = %d OR LOWER(customer_email) = LOWER(%s))';
            $args[] = (int) $source->customer_user_id;
            $args[] = sanitize_email($source->customer_email);
        } elseif ((int) $source->customer_user_id) {
            $where[] = 'customer_user_id = %d';
            $args[] = (int) $source->customer_user_id;
        } else {
            $where[] = 'LOWER(customer_email) = LOWER(%s)';
            $args[] = sanitize_email($source->customer_email);
        }

        $search = sanitize_text_field($search);
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(ticket_number LIKE %s OR subject LIKE %s)';
            $args[] = $like;
            $args[] = $like;
        }

        $sql = 'SELECT id, ticket_number, subject, status, priority, last_message_at, agent_user_id
                FROM %i WHERE ' . implode(' AND ', $where) . '
                ORDER BY last_message_at DESC, id DESC';
        $query_args = array_merge(array(self::tickets_table()), $args);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed plugin clauses with prepared values.
        $results = $wpdb->get_results($wpdb->prepare($sql, $query_args));
        if (null === $results && $wpdb->last_error) {
            Guru_Support_Desk_Log::error('merge_candidates_database_error', 'Merge candidate query failed.', array(
                'ticket_id' => (int) $source_ticket_id,
                'database_error' => $wpdb->last_error,
            ));
            return new WP_Error('merge_candidates_database_error', 'Unable to load merge candidates.');
        }
        return $results ?: array();
    }

    public static function same_merge_customer($source, $destination) {
        if (!$source || !$destination) {
            return false;
        }

        $source_user = (int) $source->customer_user_id;
        $destination_user = (int) $destination->customer_user_id;
        if ($source_user && $destination_user && $source_user === $destination_user) {
            return true;
        }

        $source_email = strtolower((string) sanitize_email($source->customer_email));
        $destination_email = strtolower((string) sanitize_email($destination->customer_email));
        return $source_email && $destination_email && $source_email === $destination_email;
    }

    public static function merge_tickets($source_ticket_id, $destination_ticket_id, $actor_user_id) {
        global $wpdb;

        $source_ticket_id = (int) $source_ticket_id;
        $destination_ticket_id = (int) $destination_ticket_id;
        $actor_user_id = (int) $actor_user_id;

        if (!$source_ticket_id || !$destination_ticket_id || $source_ticket_id === $destination_ticket_id) {
            return new WP_Error('invalid_merge', __('Choose a different ticket to merge into.', 'guru-support-desk'));
        }

        $source = self::get_ticket($source_ticket_id);
        $destination = self::get_ticket($destination_ticket_id);
        if (!$source || !$destination) {
            return new WP_Error('missing_ticket', __('One of the selected tickets could not be found.', 'guru-support-desk'));
        }
        if ($source->trashed_at || $destination->trashed_at) {
            return new WP_Error('trashed_ticket', __('Tickets in Trash cannot be merged.', 'guru-support-desk'));
        }
        if (!empty($source->merged_into_ticket_id) || !empty($destination->merged_into_ticket_id)) {
            return new WP_Error('already_merged', __('An already merged ticket cannot be used for this merge.', 'guru-support-desk'));
        }
        if (!in_array($source->status, array('new', 'open', 'pending', 'awaiting_reply'), true)
            || !in_array($destination->status, array('new', 'open', 'pending', 'awaiting_reply'), true)) {
            return new WP_Error('merge_requires_active', __('Both tickets must be active (not Closed) before merging.', 'guru-support-desk'));
        }
        if (!self::same_merge_customer($source, $destination)) {
            return new WP_Error('different_customer', __('Free ticket merging is limited to tickets from the same customer or email address.', 'guru-support-desk'));
        }

        $source_ccs = self::get_ticket_ccs($source_ticket_id);
        $agent = $actor_user_id ? get_user_by('id', $actor_user_id) : false;
        $destination_number = preg_replace('/^GS-/i', '', (string) $destination->ticket_number);
        $divider_text = sprintf(
            /* translators: 1: Source ticket number, 2: Source ticket subject, 3: Destination ticket number without the GS- prefix. */
            __('Ticket %1$s "%2$s" was merged into this ticket [%3$s].', 'guru-support-desk'),
            $source->ticket_number,
            $source->subject,
            $destination_number
        );

        $wpdb->query('START TRANSACTION');

        $divider = self::add_message(array(
            'ticket_id' => $destination_ticket_id,
            'direction' => 'internal',
            'author_type' => 'note',
            'agent_user_id' => $actor_user_id ?: null,
            'sender_name' => $agent instanceof WP_User ? $agent->display_name : __('Guru Support Desk', 'guru-support-desk'),
            'sender_email' => $agent instanceof WP_User ? $agent->user_email : '',
            'body_html' => '<p><strong>' . esc_html($divider_text) . '</strong></p>',
            'body_text' => $divider_text,
            'send_status' => 'internal',
            'created_at' => $source->created_at ?: self::now(),
        ));
        if (is_wp_error($divider)) {
            $wpdb->query('ROLLBACK');
            return $divider;
        }

        if (false === $wpdb->update(self::messages_table(), array('ticket_id' => $destination_ticket_id), array('ticket_id' => $source_ticket_id))) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('merge_messages', __('Could not merge the ticket conversation.', 'guru-support-desk'));
        }

        if (false === $wpdb->update(self::attachments_table(), array('ticket_id' => $destination_ticket_id), array('ticket_id' => $source_ticket_id))) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('merge_attachments', __('Could not merge the ticket attachments.', 'guru-support-desk'));
        }

        foreach ($source_ccs as $cc) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO %i (ticket_id, name, email, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, %s)",
                self::ticket_ccs_table(),
                $destination_ticket_id,
                (string) $cc->name,
                (string) $cc->email,
                (string) $cc->created_at,
                self::now()
            ));
        }
        $wpdb->delete(self::ticket_ccs_table(), array('ticket_id' => $source_ticket_id));

        $now = self::now();
        if (false === $wpdb->update(
            self::tickets_table(),
            array(
                'merged_into_ticket_id' => $destination_ticket_id,
                'merged_at' => $now,
                'merged_by' => $actor_user_id,
                'updated_at' => $now,
                'waiting_since' => null,
            ),
            array('id' => $source_ticket_id)
        )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('merge_source', __('Could not finalize the source ticket merge.', 'guru-support-desk'));
        }

        if (false === $wpdb->update(
            self::tickets_table(),
            array('updated_at' => $now, 'last_message_at' => $now),
            array('id' => $destination_ticket_id)
        )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('merge_destination', __('Could not update the destination ticket.', 'guru-support-desk'));
        }

        $wpdb->query('COMMIT');

        return array(
            'source' => self::get_ticket($source_ticket_id),
            'destination' => self::get_ticket($destination_ticket_id),
        );
    }

    public static function merged_chain_ids($ticket_id) {
        global $wpdb;

        $ticket_id = (int) $ticket_id;
        if (!$ticket_id) {
            return array();
        }

        $ticket = self::get_ticket($ticket_id);
        if (!$ticket) {
            return array();
        }

        $root_id = (int) $ticket->id;
        $seen = array();

        while (!empty($ticket->merged_into_ticket_id) && !isset($seen[$root_id])) {
            $seen[$root_id] = true;
            $parent = self::get_ticket((int) $ticket->merged_into_ticket_id);
            if (!$parent) {
                break;
            }
            $ticket = $parent;
            $root_id = (int) $ticket->id;
        }

        $ids = array($root_id);
        $queue = array($root_id);
        $seen = array($root_id => true);

        while ($queue) {
            $parent_id = array_shift($queue);
            $children = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                'SELECT id FROM %i WHERE merged_into_ticket_id = %d ORDER BY id ASC',
                self::tickets_table(),
                $parent_id
            )));

            foreach ($children as $child_id) {
                if (!$child_id || isset($seen[$child_id])) {
                    continue;
                }
                $seen[$child_id] = true;
                $ids[] = $child_id;
                $queue[] = $child_id;
            }
        }

        return $ids;
    }

    public static function trash_ticket($ticket_id, $user_id) {
        global $wpdb;

        $ids = self::merged_chain_ids($ticket_id);
        if (!$ids) {
            return false;
        }

        $now = self::now();
        foreach ($ids as $id) {
            if (false === $wpdb->update(
                self::tickets_table(),
                array(
                    'trashed_at' => $now,
                    'trashed_by' => (int) $user_id,
                    'updated_at' => $now,
                ),
                array('id' => (int) $id)
            )) {
                return false;
            }
        }

        return true;
    }

    public static function restore_ticket($ticket_id) {
        global $wpdb;

        $ids = self::merged_chain_ids($ticket_id);
        if (!$ids) {
            return false;
        }

        $now = self::now();
        foreach ($ids as $id) {
            if (false === $wpdb->update(
                self::tickets_table(),
                array(
                    'trashed_at' => null,
                    'trashed_by' => null,
                    'imap_cleanup_pending' => 0,
                    'updated_at' => $now,
                ),
                array('id' => (int) $id)
            )) {
                return false;
            }
        }

        return true;
    }

    private static function retire_ticket_number($ticket) {
        global $wpdb;

        if (!$ticket || empty($ticket->ticket_number)) {
            return;
        }

        $sequence = self::ticket_number_sequence($ticket->ticket_number);
        if (!$sequence) {
            return;
        }

        $numbers = self::ticket_numbers_table();
        $exists = $wpdb->get_var($wpdb->prepare(
            'SELECT number_id FROM %i WHERE ticket_number = %s',
            $numbers,
            strtoupper((string) $ticket->ticket_number)
        ));

        if (!$exists) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO %i (number_id, ticket_number, active_ticket_id, customer_email_hash, issued_at, retired_at)
                 VALUES (%d, %s, NULL, %s, %s, %s)",
                $numbers,
                $sequence,
                strtoupper((string) $ticket->ticket_number),
                self::customer_email_hash($ticket->customer_email),
                $ticket->created_at ?: self::now(),
                self::now()
            ));
            return;
        }

        $wpdb->update(
            $numbers,
            array(
                'active_ticket_id' => null,
                'customer_email_hash' => self::customer_email_hash($ticket->customer_email),
                'retired_at' => self::now(),
            ),
            array('ticket_number' => strtoupper((string) $ticket->ticket_number))
        );
    }

    public static function delete_ticket_permanently($ticket_id) {
        global $wpdb;

        $ids = self::merged_chain_ids($ticket_id);
        if (!$ids) {
            return false;
        }

        $tickets = array();
        foreach ($ids as $id) {
            $ticket = self::get_ticket((int) $id);
            if ($ticket) {
                $tickets[(int) $id] = $ticket;
            }
        }

        foreach ($ids as $id) {
            foreach (self::get_ticket_attachments((int) $id) as $attachment) {
                Guru_Support_Desk_Core::delete_attachment_file($attachment);
            }
            $wpdb->delete(self::attachments_table(), array('ticket_id' => (int) $id));
            $wpdb->delete(self::messages_table(), array('ticket_id' => (int) $id));
            $wpdb->delete(self::ticket_ccs_table(), array('ticket_id' => (int) $id));
        }

        foreach (array_reverse($ids) as $id) {
            $deleted = $wpdb->delete(self::tickets_table(), array('id' => (int) $id));
            if (false === $deleted) {
                return false;
            }
            if (isset($tickets[(int) $id])) {
                self::retire_ticket_number($tickets[(int) $id]);
            }
        }

        return true;
    }

    public static function trashed_ticket_ids($agent_user_id = 0) {
        global $wpdb;
        $agent_user_id = (int) $agent_user_id;

        if ($agent_user_id) {
            return array_map('intval', $wpdb->get_col($wpdb->prepare(
                'SELECT id FROM %i WHERE trashed_at IS NOT NULL AND merged_into_ticket_id IS NULL AND agent_user_id = %d ORDER BY id ASC',
                self::tickets_table(),
                $agent_user_id
            )));
        }

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE trashed_at IS NOT NULL AND merged_into_ticket_id IS NULL ORDER BY id ASC',
            self::tickets_table()
        )));
    }

    public static function customer_rows($search = '', $customer_user_ids = null, $agent_user_id = 0) {
        global $wpdb;

        $tickets = self::tickets_table();
        $where = 'WHERE t.merged_into_ticket_id IS NULL';
        $args = array();

        $agent_user_id = absint($agent_user_id);
        if ($agent_user_id) {
            $where .= ' AND t.agent_user_id = %d';
            $args[] = $agent_user_id;
        }

        if (is_array($customer_user_ids)) {
            $customer_user_ids = array_values(array_filter(array_map('absint', $customer_user_ids)));
            if (!$customer_user_ids) {
                return array();
            }
            $placeholders = implode(',', array_fill(0, count($customer_user_ids), '%d'));
            $where .= ' AND t.customer_user_id IN (' . $placeholders . ')';
            $args = array_merge($args, $customer_user_ids);
        }

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where .= ' AND (t.customer_name LIKE %s OR t.customer_email LIKE %s)';
            $args[] = $like;
            $args[] = $like;
        }

        $sql = "SELECT t.customer_email,
                       MAX(t.customer_name) AS customer_name,
                       MAX(t.customer_user_id) AS customer_user_id,
                       COUNT(*) AS ticket_count,
                       SUM(CASE WHEN t.trashed_at IS NULL AND t.status IN ('new','open','pending','awaiting_reply') THEN 1 ELSE 0 END) AS active_ticket_count,
                       MAX(t.last_message_at) AS last_activity
                FROM %i t " . $where . "
                GROUP BY t.customer_email
                ORDER BY last_activity DESC
                LIMIT 200";
        $query_args = array_merge(array($tickets), $args);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query contains only plugin-controlled clauses and placeholders.
        $rows = $wpdb->get_results($wpdb->prepare($sql, $query_args));
        if (null === $rows) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Database error is sanitized for diagnostic exception text, not rendered directly.
            throw new RuntimeException('Customer summary query failed: ' . sanitize_text_field($wpdb->last_error ?: 'Unknown database error.'));
        }

        if (!$rows) {
            return array();
        }

        $hashes = array();
        foreach ($rows as $row) {
            $hash = self::customer_email_hash($row->customer_email);
            if ($hash) {
                $hashes[] = $hash;
            }
            $row->last_ticket_id = 0;
            $row->last_ticket_number = '';
            $row->last_ticket_at = '';
        }

        $hashes = array_values(array_unique($hashes));
        if (!$hashes) {
            return $rows;
        }

        $numbers = self::ticket_numbers_table();
        $placeholders = implode(',', array_fill(0, count($hashes), '%s'));
        $latest_sql = "SELECT n.number_id,
                              n.ticket_number,
                              n.active_ticket_id,
                              n.customer_email_hash,
                              n.issued_at,
                              t.id AS available_ticket_id,
                              t.last_message_at AS available_last_message_at
                       FROM %i n
                       LEFT JOIN %i t ON t.id = n.active_ticket_id
                       WHERE n.customer_email_hash IN (" . $placeholders . ")
                       ORDER BY n.number_id DESC";
        $latest_args = array_merge(array($numbers, $tickets), $hashes);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier and value placeholders are generated from trusted plugin data.
        $latest = $wpdb->get_results($wpdb->prepare($latest_sql, $latest_args));
        if (null === $latest) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Database error is sanitized for diagnostic exception text, not rendered directly.
            throw new RuntimeException('Customer latest-ticket query failed: ' . sanitize_text_field($wpdb->last_error ?: 'Unknown database error.'));
        }

        $latest_by_hash = array();
        foreach ($latest as $ticket) {
            $key = (string) $ticket->customer_email_hash;
            if (!isset($latest_by_hash[$key])) {
                $latest_by_hash[$key] = $ticket;
            }
        }

        foreach ($rows as $row) {
            $key = self::customer_email_hash($row->customer_email);
            if (!isset($latest_by_hash[$key])) {
                continue;
            }

            $ticket = $latest_by_hash[$key];
            $row->last_ticket_id = !empty($ticket->available_ticket_id) ? (int) $ticket->available_ticket_id : 0;
            $row->last_ticket_number = (string) $ticket->ticket_number;
            $row->last_ticket_at = !empty($ticket->available_last_message_at)
                ? (string) $ticket->available_last_message_at
                : (string) $ticket->issued_at;
        }

        return $rows;
    }


    public static function customer_ticket_history($email, $user_id = 0) {
        global $wpdb;

        $email = sanitize_email($email);
        $user_id = (int) $user_id;
        $emails = $email ? array($email) : array();
        $tickets = self::tickets_table();

        if ($user_id) {
            $ticket_emails = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT customer_email
                 FROM %i
                 WHERE customer_user_id = %d
                   AND customer_email <> ''",
                $tickets,
                $user_id
            ));
            foreach ((array) $ticket_emails as $ticket_email) {
                $ticket_email = sanitize_email($ticket_email);
                if ($ticket_email) {
                    $emails[] = $ticket_email;
                }
            }
        }

        $hashes = array();
        foreach (array_unique($emails) as $customer_email) {
            $hash = self::customer_email_hash($customer_email);
            if ($hash) {
                $hashes[] = $hash;
            }
        }
        $hashes = array_values(array_unique($hashes));
        if (!$hashes) {
            return array();
        }

        $numbers = self::ticket_numbers_table();
        $placeholders = implode(',', array_fill(0, count($hashes), '%s'));

        $sql = "SELECT n.number_id,
                       n.ticket_number,
                       n.issued_at,
                       n.retired_at,
                       t.id AS ticket_id,
                       t.subject,
                       t.status,
                       t.trashed_at
                FROM %i n
                LEFT JOIN %i t ON t.id = n.active_ticket_id
                WHERE n.customer_email_hash IN (" . $placeholders . ")
                ORDER BY n.number_id DESC";
        $query_args = array_merge(array($numbers, $tickets), $hashes);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier and value placeholders are generated from trusted plugin data.
        return $wpdb->get_results($wpdb->prepare($sql, $query_args));
    }

    public static function latest_thread_message($ticket_id) {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            'SELECT message_id, references_header FROM %i WHERE ticket_id = %d AND message_id IS NOT NULL ORDER BY created_at DESC, id DESC LIMIT 1',
            self::messages_table(),
            (int) $ticket_id
        ));
    }

    public static function latest_public_message($ticket_id) {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT direction, author_type, created_at
             FROM %i
             WHERE ticket_id = %d AND author_type <> 'note'
             ORDER BY created_at DESC, id DESC
             LIMIT 1",
            self::messages_table(),
            (int) $ticket_id
        ));
    }

    public static function tickets_missing_auto_reply($limit = 10) {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE status = 'new' AND staff_created = 0 AND trashed_at IS NULL AND merged_into_ticket_id IS NULL AND auto_reply_sent_at IS NULL ORDER BY id ASC LIMIT %d",
            self::tickets_table(),
            max(1, (int) $limit)
        ));
    }

    public static function imap_messages_for_ticket($ticket_id) {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            'SELECT imap_uid, imap_uidvalidity, imap_folder, message_id FROM %i WHERE ticket_id = %d AND (imap_uid IS NOT NULL OR message_id IS NOT NULL)',
            self::messages_table(),
            (int) $ticket_id
        ));
    }

    public static function pending_cleanup_ticket_ids($limit = 10) {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i
             WHERE imap_cleanup_pending = 1
             AND (status = 'closed' OR trashed_at IS NOT NULL)
             ORDER BY id ASC
             LIMIT %d",
            self::tickets_table(),
            max(1, (int) $limit)
        )));
    }

    public static function count_agent_tickets($agent_id) {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE agent_user_id = %d AND merged_into_ticket_id IS NULL',
            self::tickets_table(),
            (int) $agent_id
        ));
    }

    public static function reassign_agent_tickets($from_agent_id, $to_agent_id) {
        global $wpdb;

        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET agent_user_id = %d, updated_at = %s WHERE agent_user_id = %d AND merged_into_ticket_id IS NULL',
            self::tickets_table(),
            (int) $to_agent_id,
            self::now(),
            (int) $from_agent_id
        ));
    }

    public static function customer_tickets_admin($user_id = 0, $email = '') {
        global $wpdb;

        $user_id = (int) $user_id;
        $email = sanitize_email($email);
        if (!$user_id && !$email) {
            return array();
        }

        $tickets = self::tickets_table();
        $where = array('trashed_at IS NULL', 'merged_into_ticket_id IS NULL');
        $args = array();

        if ($user_id && $email) {
            $where[] = '(customer_user_id = %d OR customer_email = %s)';
            $args[] = $user_id;
            $args[] = $email;
        } elseif ($user_id) {
            $where[] = 'customer_user_id = %d';
            $args[] = $user_id;
        } else {
            $where[] = 'customer_email = %s';
            $args[] = $email;
        }

        $sql = 'SELECT * FROM %i WHERE ' . implode(' AND ', $where) . ' ORDER BY last_message_at DESC, id DESC';
        $query_args = array_merge(array($tickets), $args);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- WHERE clauses are selected only from fixed plugin-defined fragments.
        return $wpdb->get_results($wpdb->prepare($sql, $query_args));
    }
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
