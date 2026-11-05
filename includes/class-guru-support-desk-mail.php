<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Guru_Support_Desk_Mail {
    const RECOVERY_VERSION = 4;

    private static $context = array();
    private static $last_scanned_folders = array();

    private static function opt($key, $default = '') {
        return get_option('guru_support_' . $key, $default);
    }

    private static function support_mailbox_addresses() {
        $addresses = array();

        foreach (array('smtp_from_email', 'smtp_user', 'imap_user') as $key) {
            $email = strtolower(sanitize_email(trim((string) self::opt($key))));
            if ($email) {
                $addresses[$email] = true;
            }
        }

        return array_keys($addresses);
    }

    private static function is_support_mailbox_address($email) {
        $email = strtolower(sanitize_email(trim((string) $email)));
        return $email && in_array($email, self::support_mailbox_addresses(), true);
    }

    private static function support_reply_email() {
        foreach (array('smtp_from_email', 'imap_user', 'smtp_user') as $key) {
            $email = sanitize_email(trim((string) self::opt($key)));
            if ($email) {
                return $email;
            }
        }

        return '';
    }

    private static function normalize_cc_recipients($recipients, $to = '') {
        $out = array();
        $to = strtolower((string) sanitize_email($to));

        foreach ((array) $recipients as $recipient) {
            $name = '';
            $email = '';

            if (is_object($recipient)) {
                $name = $recipient->name ?? '';
                $email = $recipient->email ?? '';
            } elseif (is_array($recipient)) {
                $name = $recipient['name'] ?? '';
                $email = $recipient['email'] ?? '';
            } else {
                $email = $recipient;
            }

            if (!is_scalar($email)) {
                continue;
            }
            $email = strtolower((string) sanitize_email((string) $email));
            $name = is_scalar($name) ? sanitize_text_field((string) $name) : '';

            if (!$email || $email === $to || self::is_support_mailbox_address($email)) {
                continue;
            }

            $out[$email] = array(
                'name' => $name,
                'email' => $email,
            );
        }

        return array_values($out);
    }

    private static function ticket_cc_selection($ticket, $requested) {
        if (!$ticket) {
            return array();
        }

        $wanted = array();
        foreach ((array) $requested as $recipient) {
            $email = is_array($recipient) ? ($recipient['email'] ?? '') : $recipient;
            if (!is_scalar($email)) {
                continue;
            }
            $email = strtolower((string) sanitize_email((string) $email));
            if ($email) {
                $wanted[$email] = true;
            }
        }

        if (!$wanted) {
            return array();
        }

        $selected = array();
        foreach (Guru_Support_Desk_DB::get_ticket_ccs($ticket->id) as $cc) {
            $email = strtolower((string) sanitize_email($cc->email));
            if (isset($wanted[$email])) {
                $selected[] = array(
                    'name' => sanitize_text_field((string) $cc->name),
                    'email' => $email,
                );
            }
        }

        return self::normalize_cc_recipients($selected, $ticket->customer_email);
    }

    private static function message_cc_json($recipients) {
        $recipients = self::normalize_cc_recipients($recipients);
        return $recipients ? wp_json_encode($recipients) : null;
    }

    private static function message_cc_recipients($message, $to = '') {
        if (!$message || empty($message->cc_recipients)) {
            return array();
        }

        $decoded = json_decode((string) $message->cc_recipients, true);
        return is_array($decoded) ? self::normalize_cc_recipients($decoded, $to) : array();
    }

    private static function imap_recipient_participants($header, $from_email) {
        $participants = array();
        $from_email = strtolower((string) sanitize_email($from_email));

        foreach (array('to', 'cc') as $field) {
            foreach ((array) ($header->{$field} ?? array()) as $address) {
                $email = strtolower((string) sanitize_email(
                    (string) ($address->mailbox ?? '') . '@' . (string) ($address->host ?? '')
                ));

                if (!$email || $email === $from_email || self::is_support_mailbox_address($email)) {
                    continue;
                }

                $participants[$email] = array(
                    'name' => self::decode_header($address->personal ?? ''),
                    'email' => $email,
                );
            }
        }

        return array_values($participants);
    }

    public static function add_ticket_cc_participant($ticket_id, $name, $email) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $email = strtolower((string) sanitize_email($email));
        $name = sanitize_text_field((string) $name);

        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }
        if (!$email) {
            return new WP_Error('cc_email', __('Enter a valid CC email address.', 'guru-support-desk'));
        }
        if (self::is_support_mailbox_address($email)) {
            return new WP_Error('cc_support', __('The Support Desk mailbox cannot be added as a CC participant.', 'guru-support-desk'));
        }
        if (strtolower((string) $ticket->customer_email) === $email) {
            return new WP_Error('cc_customer', __('The primary customer is already the ticket recipient.', 'guru-support-desk'));
        }

        $cc = Guru_Support_Desk_DB::add_ticket_cc($ticket->id, $name, $email);
        return $cc ?: new WP_Error('cc_save', __('The CC participant could not be saved.', 'guru-support-desk'));
    }

    private static function imap_password() {
        if (defined('GURU_SUPPORT_DESK_IMAP_PASSWORD')) {
            return GURU_SUPPORT_DESK_IMAP_PASSWORD;
        }
        return defined('GURU_SUPPORT_IMAP_PASSWORD') ? GURU_SUPPORT_IMAP_PASSWORD : self::opt('imap_pass');
    }

    private static function smtp_password() {
        if (defined('GURU_SUPPORT_DESK_SMTP_PASSWORD')) {
            return GURU_SUPPORT_DESK_SMTP_PASSWORD;
        }
        return defined('GURU_SUPPORT_SMTP_PASSWORD') ? GURU_SUPPORT_SMTP_PASSWORD : self::opt('smtp_pass');
    }

    public static function cron() {
        if (!get_option('guru_support_mail_enabled', 0)) {
            return;
        }
        self::run_mail_check('cron');
    }

    /**
     * Shared worker for scheduled and administrator-initiated mailbox polling.
     * Both entry points use identical locking, maintenance, import and retry steps.
     *
     * @param string $source cron or manual; used for diagnostics only.
     * @return int|WP_Error Number of imported messages, or the actual failure.
     */
    public static function run_mail_check($source = 'cron') {
        $source = ('manual' === $source) ? 'manual' : 'cron';
        if (get_transient('guru_support_mail_lock')) {
            $message = __('A mail check is already running.', 'guru-support-desk');
            Guru_Support_Desk_Log::warning('mail_poll_skipped_locked', $message, array('source' => $source));
            return new WP_Error('mail_poll_locked', $message);
        }

        set_transient('guru_support_mail_lock', 1, 5 * MINUTE_IN_SECONDS);
        $started = Guru_Support_Desk_DB::now();
        $processed = 0;
        $result = 0;
        update_option('guru_support_last_mail_cron_started', $started, false);
        update_option('guru_support_last_mail_check', $started, false);
        update_option('guru_support_last_mail_error', '', false);
        Guru_Support_Desk_Log::info('mail_poll_started', __('Mailbox polling started.', 'guru-support-desk'), array('source' => $source));

        try {
            Guru_Support_Desk_DB::maybe_upgrade();
            Guru_Support_Desk_Core::cleanup_inline_temp();
            $result = self::process_mailbox();
            if (is_wp_error($result)) {
                $data = $result->get_error_data();
                $processed = is_array($data) && isset($data['processed']) ? (int) $data['processed'] : 0;
                update_option('guru_support_last_mail_error', $result->get_error_message(), false);
                Guru_Support_Desk_Log::error('mail_poll_error', $result->get_error_message(), array(
                    'source' => $source,
                    'code' => $result->get_error_code(),
                    'processed' => $processed,
                ));
            } else {
                $processed = (int) $result;
            }
            if (!is_wp_error($result)) {
                self::recover_open_ticket_zip_attachments();
            }
            self::retry_pending_cleanup();
            self::retry_missing_auto_replies();
        } catch (Throwable $e) {
            $result = new WP_Error('mail_poll_exception', $e->getMessage());
            update_option('guru_support_last_mail_error', $e->getMessage(), false);
            Guru_Support_Desk_Log::error('mail_poll_exception', $e->getMessage(), array(
                'source' => $source,
                'exception' => get_class($e),
            ));
        } finally {
            $completed = Guru_Support_Desk_DB::now();
            update_option('guru_support_last_mail_cron_completed', $completed, false);
            delete_transient('guru_support_mail_lock');
            Guru_Support_Desk_Log::info('mail_poll_completed', __('Mailbox polling completed.', 'guru-support-desk'), array(
                'source' => $source,
                'processed' => $processed,
                'success' => !is_wp_error($result),
            ));
        }
        return $result;
    }


    private static function mailbox_reference() {
        $host = trim((string) self::opt('imap_host'));
        $port = max(1, (int) self::opt('imap_port', 993));
        $security = self::opt('imap_security', 'ssl');

        $flags = '/imap';
        if ('ssl' === $security) {
            $flags .= '/ssl';
        } elseif ('tls' === $security) {
            $flags .= '/tls';
        }

        return sprintf('{%s:%d%s}', $host, $port, $flags);
    }

    public static function mailbox_string($folder = null) {
        if (null === $folder) {
            $folder = self::opt('imap_folder', 'INBOX');
        }
        $folder = trim((string) $folder);
        return self::mailbox_reference() . ($folder ?: 'INBOX');
    }

    private static function mailbox_relative_folder($mailbox_name) {
        $mailbox_name = (string) $mailbox_name;
        $reference = self::mailbox_reference();

        if (0 === strpos($mailbox_name, $reference)) {
            return substr($mailbox_name, strlen($reference));
        }

        if (0 === strpos($mailbox_name, '{')) {
            $brace = strpos($mailbox_name, '}');
            if (false !== $brace) {
                return substr($mailbox_name, $brace + 1);
            }
        }

        return $mailbox_name;
    }

    private static function normalize_mailbox_name($value) {
        return strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', ' ', (string) $value)));
    }

    private static $folder_discovery_failed = false;

    private static function mailbox_catalog($stream) {
        self::$folder_discovery_failed = false;
        $mailboxes = @imap_getmailboxes($stream, self::mailbox_reference(), '*');
        if (!is_array($mailboxes)) {
            self::$folder_discovery_failed = true;
            Guru_Support_Desk_Log::warning('imap_folder_discovery_failed', __('IMAP folder discovery failed. Spam/Junk scanning may be incomplete.', 'guru-support-desk'));
            return array();
        }

        $catalog = array();

        foreach ($mailboxes as $mailbox) {
            if (
                empty($mailbox->name) ||
                (defined('LATT_NOSELECT') && ((int) $mailbox->attributes & LATT_NOSELECT))
            ) {
                continue;
            }

            $folder = trim(self::mailbox_relative_folder((string) $mailbox->name));
            if (!$folder) {
                continue;
            }

            $decoded = function_exists('imap_utf7_decode') ? @imap_utf7_decode($folder) : $folder;
            $decoded = is_string($decoded) && '' !== $decoded ? $decoded : $folder;
            $delimiter = !empty($mailbox->delimiter) ? (string) $mailbox->delimiter : '/';
            $parts = $delimiter ? explode($delimiter, $decoded) : array($decoded);
            $leaf = trim((string) end($parts));

            $special_junk = false;
            foreach (array('LATT_JUNK', 'LATT_SPAM') as $constant) {
                if (defined($constant) && ((int) $mailbox->attributes & constant($constant))) {
                    $special_junk = true;
                    break;
                }
            }

            $catalog[] = array(
                'folder' => $folder,
                'decoded' => $decoded,
                'leaf' => $leaf,
                'normalized_leaf' => self::normalize_mailbox_name($leaf),
                'normalized_path' => self::normalize_mailbox_name($decoded),
                'attributes' => (int) $mailbox->attributes,
                'special_junk' => $special_junk,
            );
        }

        return $catalog;
    }

    private static function configured_spam_mailbox_folders() {
        $raw = trim((string) self::opt('imap_spam_folders', ''));
        if (!$raw) {
            return array();
        }

        $folders = preg_split('/[\r\n,]+/', $raw);
        $folders = is_array($folders) ? $folders : array();

        return array_values(array_unique(array_filter(array_map('trim', $folders))));
    }

    private static function spam_mailbox_folders($stream) {
        $catalog = self::mailbox_catalog($stream);
        $primary = trim((string) self::opt('imap_folder', 'INBOX'));
        $configured = self::configured_spam_mailbox_folders();
        $folders = array();

        if ($configured) {
            foreach ($configured as $wanted) {
                $wanted_normalized = self::normalize_mailbox_name($wanted);
                $matched = false;

                foreach ($catalog as $entry) {
                    if (
                        0 === strcasecmp($wanted, $entry['folder']) ||
                        0 === strcasecmp($wanted, $entry['decoded']) ||
                        0 === strcasecmp($wanted, $entry['leaf']) ||
                        ($wanted_normalized && in_array($wanted_normalized, array($entry['normalized_leaf'], $entry['normalized_path']), true))
                    ) {
                        if (0 !== strcasecmp($entry['folder'], $primary)) {
                            $folders[$entry['folder']] = true;
                        }
                        $matched = true;
                        break;
                    }
                }

                if (!$matched && 0 !== strcasecmp($wanted, $primary)) {
                    $folders[$wanted] = true;
                }
            }

            // Explicit folder names supplement automatic discovery instead of disabling it.
        }

        $common = array(
            'spam',
            'spam mail',
            'spam folder',
            'junk',
            'junk mail',
            'junk email',
            'junk e mail',
            'junk folder',
            'bulk mail',
            'bulk',
            'unsolicited',
            'unsolicited mail',
            'quarantine',
        );

        foreach ($catalog as $entry) {
            if (0 === strcasecmp($entry['folder'], $primary)) {
                continue;
            }

            $is_junk = !empty($entry['special_junk'])
                || in_array($entry['normalized_leaf'], $common, true)
                || preg_match('/(^| )(spam|junk)( |$)/', $entry['normalized_leaf'])
                || preg_match('/(^| )(spam|junk)( |$)/', $entry['normalized_path']);

            if ($is_junk) {
                $folders[$entry['folder']] = true;
            }
        }

        return array_keys($folders);
    }

    private static function display_mailbox_folder($folder) {
        $decoded = function_exists('imap_utf7_decode') ? @imap_utf7_decode((string) $folder) : $folder;
        return is_string($decoded) && '' !== $decoded ? $decoded : (string) $folder;
    }

    public static function last_scanned_folders() {
        return array_values(array_unique(self::$last_scanned_folders));
    }

    private static function spam_checkpoint_key($folder) {
        return sha1(strtolower(trim((string) $folder)));
    }

    public static function connect_imap() {
        if (!function_exists('imap_open')) {
            return new WP_Error('imap_missing', __('The PHP IMAP extension is not installed on this server.', 'guru-support-desk'));
        }

        $host = trim((string) self::opt('imap_host'));
        $user = trim((string) self::opt('imap_user'));
        if (!$host || !$user || !self::imap_password()) {
            return new WP_Error('imap_config', __('IMAP is not fully configured.', 'guru-support-desk'));
        }

        $stream = @imap_open(self::mailbox_string(), $user, self::imap_password(), 0, 1);
        if (!$stream) {
            $error = imap_last_error();
            return new WP_Error('imap_connect', $error ? $error : __('Could not connect to IMAP.', 'guru-support-desk'));
        }

        return $stream;
    }

    public static function test_imap() {
        $stream = self::connect_imap();
        if (is_wp_error($stream)) {
            return $stream;
        }

        $count = imap_num_msg($stream);
        $spam_folders = self::spam_mailbox_folders($stream);
        $spam_details = array();
        $discovery_failed = self::$folder_discovery_failed;

        foreach ($spam_folders as $folder) {
            $status = @imap_status($stream, self::mailbox_string($folder), SA_MESSAGES);
            $spam_details[] = $status
                ? sprintf('%s (%d)', self::display_mailbox_folder($folder), (int) $status->messages)
                : sprintf('%s (%s)', self::display_mailbox_folder($folder), __('not accessible', 'guru-support-desk'));
        }

        imap_close($stream);

        /* translators: %d: Number of messages currently in the configured IMAP folder. */
        $message = sprintf(__('IMAP connected. %d messages are currently in the configured folder.', 'guru-support-desk'), (int) $count);
        if ($discovery_failed) {
            $message .= ' ' . __('Warning: IMAP folder discovery failed; Spam/Junk coverage cannot be verified.', 'guru-support-desk');
        } elseif ($spam_details) {
            $message .= ' ' . sprintf(
                /* translators: 1: Plural suffix for "folder". 2: Comma-separated Spam/Junk folder details. */
                __('Spam/Junk folder%1$s: %2$s.', 'guru-support-desk'),
                1 === count($spam_details) ? '' : 's',
                implode(', ', $spam_details)
            );
        } else {
            $message .= ' ' . __('No Spam/Junk folder was automatically detected. Use the Spam/Junk Folder Override if your server uses a custom folder name.', 'guru-support-desk');
        }

        return $message;
    }

    public static function initialize_mailbox_checkpoint() {
        $stream = self::connect_imap();
        if (is_wp_error($stream)) {
            return $stream;
        }

        $status = @imap_status($stream, self::mailbox_string(), SA_UIDVALIDITY);
        $uidvalidity = $status && !empty($status->uidvalidity) ? (int) $status->uidvalidity : 0;

        update_option('guru_support_imap_last_uid', 0, false);
        update_option('guru_support_imap_uidvalidity', $uidvalidity, false);
        update_option('guru_support_imap_recovery_version', self::RECOVERY_VERSION, false);
        delete_option('guru_support_imap_recovery_cursor');
        delete_option('guru_support_imap_recovery_cursor_version');
        delete_option('guru_support_imap_reconcile_cursor');
        delete_option('guru_support_imap_reconcile_completed');
        delete_option('guru_support_imap_failed_uids');

        imap_close($stream);
        return 0;
    }

    public static function process_mailbox() {
        self::$last_scanned_folders = array();

        Guru_Support_Desk_DB::maybe_upgrade();
        $schema = Guru_Support_Desk_DB::schema_health();
        if (!$schema['healthy']) {
            delete_transient('guru_support_schema_health');
            Guru_Support_Desk_DB::maybe_upgrade();
            $schema = Guru_Support_Desk_DB::schema_health();
        }

        if (!$schema['healthy']) {
            $message = __('Guru Support Desk database schema is incomplete, so mailbox processing was stopped before importing mail.', 'guru-support-desk');
            Guru_Support_Desk_Log::error(
                'mail_poll_schema_blocked',
                $message,
                array('issues' => $schema['issues'], 'schema_version' => $schema['version'])
            );
            return new WP_Error('database_schema', $message, array('processed' => 0));
        }

        $processed = 0;
        $errors = array();

        $primary = self::process_primary_mailbox();
        if (is_wp_error($primary)) {
            $errors[] = $primary->get_error_message();
            $data = $primary->get_error_data();
            $processed += is_array($data) && isset($data['processed']) ? (int) $data['processed'] : 0;
        } else {
            $processed += (int) $primary;
        }

        $spam = self::process_spam_mailboxes();
        if (is_wp_error($spam)) {
            $errors[] = $spam->get_error_message();
            $data = $spam->get_error_data();
            $processed += is_array($data) && isset($data['processed']) ? (int) $data['processed'] : 0;
        } else {
            $processed += (int) $spam;
        }

        if ($errors) {
            return new WP_Error(
                'mailbox_processing',
                implode(' ', array_unique(array_filter($errors))),
                array('processed' => $processed)
            );
        }

        return $processed;
    }

    /**
     * Restore ZIP attachments rejected by older releases for active tickets.
     * Version 2 restarts the initial scan because version 1 skipped messages
     * without valid, unchanged IMAP UID references and permanently advanced.
     * Message-ID matches are verified against the real IMAP header before use.
     */
    private static function recover_open_ticket_zip_attachments() {
        global $wpdb;

        $version = (int) get_option('guru_support_zip_recovery_version', 0);
        if ($version >= 2) {
            return;
        }
        if ($version < 2 && !get_option('guru_support_zip_recovery_v2_started', false)) {
            update_option('guru_support_zip_recovery_cursor', 0, false);
            update_option('guru_support_zip_recovery_v2_started', 1, false);
        }

        $cursor = (int) get_option('guru_support_zip_recovery_cursor', 0);
        $messages = $wpdb->get_results($wpdb->prepare(
            "SELECT m.id, m.ticket_id, m.message_id, m.imap_uid, m.imap_uidvalidity, m.imap_folder
             FROM %i m INNER JOIN %i t ON t.id = m.ticket_id
             WHERE m.id > %d AND m.direction = 'inbound'
               AND t.status IN ('new','open','pending','awaiting_reply')
               AND t.trashed_at IS NULL AND t.merged_into_ticket_id IS NULL
               AND m.message_id IS NOT NULL AND m.message_id <> ''
             ORDER BY m.id ASC LIMIT 10",
            Guru_Support_Desk_DB::messages_table(),
            Guru_Support_Desk_DB::tickets_table(),
            $cursor
        ));

        if (!$messages) {
            update_option('guru_support_zip_recovery_version', 2, false);
            delete_option('guru_support_zip_recovery_v2_started');
            Guru_Support_Desk_Log::info('zip_recovery_complete', __('Open-ticket ZIP recovery scan finished.', 'guru-support-desk'));
            return;
        }

        $stream = self::connect_imap();
        if (is_wp_error($stream)) {
            Guru_Support_Desk_Log::warning('zip_recovery_unavailable', $stream->get_error_message());
            return;
        }

        $default_folder = trim((string) self::opt('imap_folder', 'INBOX')) ?: 'INBOX';
        $current_folder = $default_folder;
        $current_validity = 0;
        $recovered = 0;
        $missing = 0;
        try {
            $status = @imap_status($stream, self::mailbox_string($default_folder), SA_UIDVALIDITY);
            $current_validity = $status && isset($status->uidvalidity) ? (int) $status->uidvalidity : 0;

            foreach ($messages as $message) {
                $cursor = (int) $message->id;
                $wanted = self::normalize_message_id($message->message_id);
                if (!$wanted) {
                    continue;
                }

                // First try the original UID only when its UIDVALIDITY still matches.
                $msgno = 0;
                $original_folder = trim((string) $message->imap_folder);
                if ($original_folder && (int) $message->imap_uid > 0 && (int) $message->imap_uidvalidity > 0) {
                    if ($current_folder !== $original_folder) {
                        $current_folder = $original_folder;
                        $current_validity = 0;
                        if (@imap_reopen($stream, self::mailbox_string($original_folder))) {
                            $status = @imap_status($stream, self::mailbox_string($original_folder), SA_UIDVALIDITY);
                            $current_validity = $status && isset($status->uidvalidity) ? (int) $status->uidvalidity : 0;
                        }
                    }
                    if ($current_validity === (int) $message->imap_uidvalidity) {
                        $candidate = (int) @imap_msgno($stream, (int) $message->imap_uid);
                        if ($candidate) {
                            $header = @imap_headerinfo($stream, $candidate);
                            if ($header && $wanted === self::normalize_message_id($header->message_id ?? '')) {
                                $msgno = $candidate;
                            }
                        }
                    }
                }

                // Older tickets often have no UID reference; search the current
                // support inbox by Message-ID and require an exact header match.
                if (!$msgno) {
                    if ($current_folder !== $default_folder) {
                        $current_folder = $default_folder;
                        $current_validity = 0;
                        if (@imap_reopen($stream, self::mailbox_string($default_folder))) {
                            $status = @imap_status($stream, self::mailbox_string($default_folder), SA_UIDVALIDITY);
                            $current_validity = $status && isset($status->uidvalidity) ? (int) $status->uidvalidity : 0;
                        }
                    }
                    $query = 'HEADER Message-ID "' . addcslashes($wanted, '\\"') . '"';
                    $uids = @imap_search($stream, $query, SE_UID);
                    foreach (is_array($uids) ? $uids : array() as $uid) {
                        $candidate = (int) @imap_msgno($stream, (int) $uid);
                        if (!$candidate) {
                            continue;
                        }
                        $header = @imap_headerinfo($stream, $candidate);
                        if ($header && $wanted === self::normalize_message_id($header->message_id ?? '')) {
                            $msgno = $candidate;
                            break;
                        }
                    }
                }
                if (!$msgno) {
                    ++$missing;
                    continue;
                }

                $structure = @imap_fetchstructure($stream, $msgno);
                if (!$structure || !self::mime_structure_has_zip($structure)) {
                    continue;
                }
                $parsed = self::parse_imap_body($stream, $msgno);
                if (is_wp_error($parsed)) {
                    Guru_Support_Desk_Log::warning('zip_recovery_parse_failed', $parsed->get_error_message(), array('message_row_id' => (int) $message->id));
                    continue;
                }

                $stored_attachments = Guru_Support_Desk_DB::get_attachments((int) $message->id);
                foreach ($parsed['attachments'] as $attachment) {
                    $name = sanitize_file_name((string) $attachment['name']);
                    if ('zip' !== strtolower((string) pathinfo($name, PATHINFO_EXTENSION))) {
                        continue;
                    }
                    $contents = (string) $attachment['contents'];
                    $exists = false;
                    foreach ($stored_attachments as $stored) {
                        if (strcasecmp((string) $stored->original_name, $name) !== 0 || (int) $stored->file_size !== strlen($contents)) {
                            continue;
                        }
                        $path = Guru_Support_Desk_Core::attachment_file_path($stored, true);
                        if ($path && is_file($path) && hash_file('sha256', $path) === hash('sha256', $contents)) {
                            $exists = true;
                            break;
                        }
                    }
                    if ($exists) {
                        continue;
                    }
                    $result = Guru_Support_Desk_Core::store_attachment((int) $message->ticket_id, (int) $message->id, $name, $contents);
                    if (is_wp_error($result)) {
                        Guru_Support_Desk_Log::warning('zip_recovery_attachment_failed', $result->get_error_message(), array('ticket_id' => (int) $message->ticket_id, 'message_row_id' => (int) $message->id));
                    } else {
                        ++$recovered;
                    }
                }
            }
            update_option('guru_support_zip_recovery_cursor', $cursor, false);
            Guru_Support_Desk_Log::info('zip_recovery_batch', __('Open-ticket ZIP attachment recovery batch processed.', 'guru-support-desk'), array('last_message_row_id' => $cursor, 'restored' => $recovered, 'original_messages_not_found' => $missing));
        } finally {
            @imap_close($stream);
        }
    }

    private static function mime_structure_has_zip($structure) {
        $params = self::mime_part_parameters($structure);
        $name = (string) ($params['filename'] ?? ($params['name'] ?? ''));
        if ('zip' === strtolower((string) pathinfo($name, PATHINFO_EXTENSION))) {
            return true;
        }
        foreach (($structure->parts ?? array()) as $part) {
            if (self::mime_structure_has_zip($part)) {
                return true;
            }
        }
        return false;
    }

    private static function mail_batch_size() {
        return max(10, min(100, (int) apply_filters('guru_support_mail_batch_size', 40)));
    }

    private static function reconcile_batch_size() {
        return max(5, min(50, (int) apply_filters('guru_support_mail_reconcile_batch_size', 20)));
    }

    private static function schedule_mail_catchup() {
        if (wp_next_scheduled('guru_support_mail_catchup')) {
            return;
        }

        $scheduled = wp_schedule_single_event(time() + 30, 'guru_support_mail_catchup', array(), true);
        if (is_wp_error($scheduled) || !$scheduled) {
            Guru_Support_Desk_Log::error(
                'mail_catchup_schedule_failed',
                is_wp_error($scheduled)
                    ? $scheduled->get_error_message()
                    : __('WordPress could not schedule the mailbox catch-up event.', 'guru-support-desk')
            );
        }
    }

    private static function process_primary_mailbox() {
        $stream = self::connect_imap();
        if (is_wp_error($stream)) {
            return $stream;
        }

        $folder = trim((string) self::opt('imap_folder', 'INBOX')) ?: 'INBOX';
        self::$last_scanned_folders[] = self::display_mailbox_folder($folder);

        $last_uid = (int) self::opt('imap_last_uid', 0);
        $stored_uidvalidity = (int) self::opt('imap_uidvalidity', 0);
        $status = @imap_status($stream, self::mailbox_string(), SA_UIDVALIDITY);
        $uidvalidity = $status && !empty($status->uidvalidity) ? (int) $status->uidvalidity : 0;

        $uids = @imap_search($stream, 'ALL', SE_UID);
        if (false === $uids) {
            $count = (int) @imap_num_msg($stream);
            if ($count > 0) {
                $message = __('Guru Support Desk connected to IMAP but could not list the mailbox messages.', 'guru-support-desk');
                Guru_Support_Desk_Log::error(
                    'imap_search_failed',
                    $message,
                    array('message_count' => $count, 'folder' => self::display_mailbox_folder($folder))
                );
                imap_close($stream);
                return new WP_Error('imap_search', $message);
            }

            if ($uidvalidity) {
                update_option('guru_support_imap_uidvalidity', $uidvalidity, false);
            }
            update_option('guru_support_imap_recovery_version', self::RECOVERY_VERSION, false);
            delete_option('guru_support_imap_recovery_cursor');
            delete_option('guru_support_imap_recovery_cursor_version');
            imap_close($stream);
            return 0;
        }

        $uids = array_values(array_unique(array_map('intval', $uids)));
        sort($uids, SORT_NUMERIC);
        $highest_uid = $uids ? (int) end($uids) : 0;
        $recovery = (int) self::opt('imap_recovery_version', 0) < self::RECOVERY_VERSION;
        $recovery_cursor = (int) self::opt('imap_recovery_cursor', 0);
        $recovery_cursor_version = (int) self::opt('imap_recovery_cursor_version', 0);

        if ($recovery && self::RECOVERY_VERSION !== $recovery_cursor_version) {
            $recovery_cursor = 0;
            delete_option('guru_support_imap_recovery_cursor');
            update_option('guru_support_imap_recovery_cursor_version', self::RECOVERY_VERSION, false);
        }

        $failed = self::opt('imap_failed_uids', array());
        $failed = is_array($failed) ? $failed : array();

        if ($stored_uidvalidity && $uidvalidity && $stored_uidvalidity !== $uidvalidity) {
            $last_uid = 0;
            $failed = array();
            $recovery = true;
            update_option('guru_support_imap_last_uid', 0, false);
            delete_option('guru_support_imap_recovery_cursor');
            delete_option('guru_support_imap_reconcile_cursor');
            delete_option('guru_support_imap_reconcile_completed');
            $recovery_cursor = 0;
            update_option('guru_support_imap_uidvalidity', $uidvalidity, false);
        } elseif ($uidvalidity && !$stored_uidvalidity) {
            update_option('guru_support_imap_uidvalidity', $uidvalidity, false);
        }

        if ($last_uid > $highest_uid) {
            $last_uid = 0;
            $failed = array();
            $recovery = true;
            update_option('guru_support_imap_last_uid', 0, false);
            delete_option('guru_support_imap_recovery_cursor');
            delete_option('guru_support_imap_reconcile_cursor');
            delete_option('guru_support_imap_reconcile_completed');
            $recovery_cursor = 0;
        }

        $available = array_fill_keys($uids, true);
        foreach (array_keys($failed) as $failed_uid) {
            if (!isset($available[(int) $failed_uid])) {
                unset($failed[$failed_uid]);
            }
        }

        $processed = 0;
        $errors = array();
        $attempted = 0;
        $has_more = false;
        $batch_size = self::mail_batch_size();
        $attempted_uids = array();

        if ($recovery) {
            Guru_Support_Desk_Log::info(
                'inbox_recovery_batch',
                __('Inbox recovery scan is processing a batch.', 'guru-support-desk'),
                array('cursor' => $recovery_cursor, 'highest_uid' => $highest_uid, 'batch_size' => $batch_size)
            );
        }

        foreach ($uids as $uid) {
            $uid = (int) $uid;
            if ($recovery) {
                if ($uid <= $recovery_cursor) {
                    continue;
                }
            } elseif ($uid <= $last_uid) {
                continue;
            }

            if ($attempted >= $batch_size) {
                $has_more = true;
                break;
            }

            $attempted++;
            $attempted_uids[$uid] = true;
            $result = self::process_imap_message_safely($stream, $uid, $uidvalidity, $folder);

            if (is_wp_error($result)) {
                $failed[$uid] = sanitize_text_field($result->get_error_message());
                $detail = sprintf(
                    /* translators: 1: IMAP message UID. 2: Import error. */
                    __('IMAP UID %1$d: %2$s', 'guru-support-desk'),
                    $uid,
                    $result->get_error_message()
                );
                $errors[] = $detail;
                Guru_Support_Desk_Log::error(
                    'imap_message_import_failed',
                    $result->get_error_message(),
                    array(
                        'uid' => $uid,
                        'uidvalidity' => $uidvalidity,
                        'folder' => self::display_mailbox_folder($folder),
                        'code' => $result->get_error_code(),
                    )
                );
            } else {
                unset($failed[$uid], $failed[(string) $uid]);
                if ($result) {
                    $processed++;
                }
            }

            if ($recovery && $uid > $recovery_cursor) {
                $recovery_cursor = $uid;
                update_option('guru_support_imap_recovery_cursor', $recovery_cursor, false);
            }

            if ($uid > $last_uid) {
                $last_uid = $uid;
                update_option('guru_support_imap_last_uid', $last_uid, false);
            }
        }

        if (!$has_more && $failed && $attempted < $batch_size) {
            $retry_limit = min(5, $batch_size - $attempted);
            $retried = 0;

            foreach (array_keys($failed) as $failed_uid) {
                $uid = (int) $failed_uid;
                if (!$uid || !isset($available[$uid]) || isset($attempted_uids[$uid])) {
                    continue;
                }
                if ($retried >= $retry_limit) {
                    break;
                }

                $retried++;
                $attempted++;
                $attempted_uids[$uid] = true;
                $result = self::process_imap_message_safely($stream, $uid, $uidvalidity, $folder);

                if (is_wp_error($result)) {
                    $failed[$uid] = sanitize_text_field($result->get_error_message());
                    $errors[] = sprintf(
                        /* translators: 1: IMAP message UID. 2: Import error. */
                        __('IMAP UID %1$d: %2$s', 'guru-support-desk'),
                        $uid,
                        $result->get_error_message()
                    );
                    Guru_Support_Desk_Log::error(
                        'imap_message_retry_failed',
                        $result->get_error_message(),
                        array(
                            'uid' => $uid,
                            'uidvalidity' => $uidvalidity,
                            'folder' => self::display_mailbox_folder($folder),
                            'code' => $result->get_error_code(),
                        )
                    );
                } else {
                    unset($failed[$uid], $failed[(string) $uid]);
                    if ($result) {
                        $processed++;
                    }
                    Guru_Support_Desk_Log::info(
                        'imap_message_retry_succeeded',
                        __('A previously failed IMAP message was imported successfully.', 'guru-support-desk'),
                        array('uid' => $uid, 'folder' => self::display_mailbox_folder($folder))
                    );
                }
            }
        }

        if (!$recovery && !$has_more) {
            $reconcile_cursor = (int) self::opt('imap_reconcile_cursor', 0);
            if ($reconcile_cursor > $highest_uid) {
                $reconcile_cursor = 0;
            }

            $reconcile_limit = min(
                self::reconcile_batch_size(),
                max(0, $batch_size - $attempted)
            );
            $reconciled = 0;
            $repaired = 0;
            $reconcile_reached_end = true;

            if ($reconcile_limit > 0) {
                foreach ($uids as $uid) {
                    $uid = (int) $uid;
                    if ($uid <= $reconcile_cursor) {
                        continue;
                    }

                    if ($reconciled >= $reconcile_limit) {
                        $reconcile_reached_end = false;
                        break;
                    }

                    $reconciled++;
                    $reconcile_cursor = $uid;
                    update_option('guru_support_imap_reconcile_cursor', $reconcile_cursor, false);

                    if (isset($attempted_uids[$uid])) {
                        continue;
                    }

                    $attempted++;
                    $attempted_uids[$uid] = true;
                    $result = self::process_imap_message_safely($stream, $uid, $uidvalidity, $folder);

                    if (is_wp_error($result)) {
                        $failed[$uid] = sanitize_text_field($result->get_error_message());
                        $errors[] = sprintf(
                            /* translators: 1: IMAP message UID. 2: Import error. */
                            __('IMAP UID %1$d: %2$s', 'guru-support-desk'),
                            $uid,
                            $result->get_error_message()
                        );
                        Guru_Support_Desk_Log::error(
                            'imap_reconcile_failed',
                            $result->get_error_message(),
                            array(
                                'uid' => $uid,
                                'uidvalidity' => $uidvalidity,
                                'folder' => self::display_mailbox_folder($folder),
                                'code' => $result->get_error_code(),
                            )
                        );
                    } else {
                        unset($failed[$uid], $failed[(string) $uid]);
                        if ($result) {
                            $processed++;
                            $repaired++;
                        }
                    }
                }

                if ($reconcile_reached_end) {
                    delete_option('guru_support_imap_reconcile_cursor');
                    update_option('guru_support_imap_reconcile_completed', Guru_Support_Desk_DB::now(), false);
                    Guru_Support_Desk_Log::info(
                        'imap_reconcile_completed',
                        __('Mailbox reconciliation completed a full Inbox pass.', 'guru-support-desk'),
                        array(
                            'server_messages' => count($uids),
                            'repaired_this_batch' => $repaired,
                            'pending_retries' => count($failed),
                        )
                    );
                }
            }
        }

        if ($failed) {
            update_option('guru_support_imap_failed_uids', $failed, false);
        } else {
            delete_option('guru_support_imap_failed_uids');
        }

        if ($recovery && !$has_more) {
            update_option('guru_support_imap_recovery_version', self::RECOVERY_VERSION, false);
            delete_option('guru_support_imap_recovery_cursor');
            delete_option('guru_support_imap_recovery_cursor_version');
            delete_option('guru_support_imap_reconcile_cursor');
            update_option('guru_support_imap_reconcile_completed', Guru_Support_Desk_DB::now(), false);
            Guru_Support_Desk_Log::info(
                'inbox_recovery_completed',
                __('Inbox recovery scan completed.', 'guru-support-desk'),
                array('highest_uid' => $highest_uid, 'pending_retries' => count($failed))
            );
        } elseif (!$recovery) {
            update_option('guru_support_imap_recovery_version', self::RECOVERY_VERSION, false);
        }

        if ($has_more) {
            self::schedule_mail_catchup();
        }

        imap_close($stream);

        if ($errors) {
            return new WP_Error(
                'imap_message_processing',
                sprintf(
                    /* translators: %s: One or more IMAP UID error details. */
                    __('Some mailbox messages could not be imported and will be retried automatically. %s', 'guru-support-desk'),
                    implode(' | ', array_slice(array_unique($errors), 0, 5))
                ),
                array('processed' => $processed)
            );
        }

        return $processed;
    }

    private static function process_spam_mailboxes() {
        $stream = self::connect_imap();
        if (is_wp_error($stream)) {
            return $stream;
        }

        $folders = self::spam_mailbox_folders($stream);
        if (self::$folder_discovery_failed) {
            imap_close($stream);
            return new WP_Error('imap_spam_discovery', __('Could not discover IMAP folders; Spam/Junk scan completeness cannot be confirmed.', 'guru-support-desk'));
        }
        if (!$folders) {
            imap_close($stream);
            Guru_Support_Desk_Log::warning('imap_spam_not_detected', __('No Spam/Junk folder was detected; check the folder override in Email Settings.', 'guru-support-desk'));
            return new WP_Error('imap_spam_not_detected', __('No Spam/Junk folder was detected. Set an explicit Spam/Junk folder override in Email Settings.', 'guru-support-desk'));
        }

        $checkpoint_version = (int) self::opt('imap_spam_checkpoint_version', 0);
        $checkpoints = self::opt('imap_spam_checkpoints', array());
        if (!is_array($checkpoints) || $checkpoint_version < 4) {
            $checkpoints = array();
            update_option('guru_support_imap_spam_checkpoint_version', 4, false);
            delete_option('guru_support_imap_spam_checkpoints');
        }

        $processed = 0;
        $opened = 0;
        $failed = array();
        $message_errors = array();

        foreach ($folders as $folder) {
            $mailbox = self::mailbox_string($folder);
            if (!@imap_reopen($stream, $mailbox)) {
                $failed[] = self::display_mailbox_folder($folder);
                Guru_Support_Desk_Log::error('imap_spam_folder_open_failed', __('Could not open Spam/Junk folder.', 'guru-support-desk'), array('folder' => self::display_mailbox_folder($folder)));
                continue;
            }

            $opened++;
            self::$last_scanned_folders[] = self::display_mailbox_folder($folder);

            $status = @imap_status($stream, $mailbox, SA_UIDVALIDITY);
            $uidvalidity = $status && !empty($status->uidvalidity) ? (int) $status->uidvalidity : 0;
            $message_count = (int) imap_num_msg($stream);
            $all_uids = @imap_search($stream, 'ALL', SE_UID);
            if (false === $all_uids && $message_count > 0) {
                $failed[] = self::display_mailbox_folder($folder) . ' (search failed)';
                Guru_Support_Desk_Log::error('imap_spam_search_failed', __('Could not enumerate messages in Spam/Junk folder.', 'guru-support-desk'), array('folder' => self::display_mailbox_folder($folder)));
                continue;
            }
            $all_uids = $all_uids ? array_values(array_unique(array_map('intval', $all_uids))) : array();
            sort($all_uids, SORT_NUMERIC);

            $key = self::spam_checkpoint_key($folder);
            $checkpoint = isset($checkpoints[$key]) && is_array($checkpoints[$key])
                ? $checkpoints[$key]
                : array();

            $stored_validity = (int) ($checkpoint['uidvalidity'] ?? 0);
            $last_uid = (int) ($checkpoint['last_uid'] ?? 0);
            $full_scan = !$checkpoint || ($stored_validity && $uidvalidity && $stored_validity !== $uidvalidity);
            $last_uid = $full_scan ? 0 : $last_uid;
            $retry_uids = $full_scan ? array() : (array) ($checkpoint['failed_uids'] ?? array());
            $available = array_fill_keys($all_uids, true);
            $retry_uids = array_intersect_key($retry_uids, $available);

            foreach ($all_uids as $uid) {
                if ($uid <= $last_uid && !isset($retry_uids[$uid])) {
                    continue;
                }

                $result = self::process_imap_message_safely($stream, $uid, $uidvalidity, $folder);
                if (is_wp_error($result)) {
                    $retry_uids[$uid] = true;
                    $message_errors[] = self::display_mailbox_folder($folder) . ' UID ' . $uid . ': ' . $result->get_error_message();
                } else {
                    unset($retry_uids[$uid]);
                    if ($result) {
                        $processed++;
                    }
                }
                $last_uid = max($last_uid, $uid);
            }

            $checkpoints[$key] = array(
                'folder' => $folder,
                'uidvalidity' => $uidvalidity,
                'last_uid' => $last_uid,
                'failed_uids' => $retry_uids,
            );
            update_option('guru_support_imap_spam_checkpoints', $checkpoints, false);
        }

        imap_close($stream);

        if ($failed || $message_errors) {
            return new WP_Error(
                'imap_spam_folder',
                sprintf(
                    /* translators: 1: Plural suffix for "folder". 2: Comma-separated mailbox folder names. */
                    __('Guru Support Desk could not fully scan Spam/Junk folder%1$s: %2$s', 'guru-support-desk'),
                    1 === count($failed) ? '' : 's',
                    implode(', ', array_merge($failed, $message_errors))
                ),
                array('processed' => $processed)
            );
        }

        return $processed;
    }

    private static function process_imap_message_safely($stream, $uid, $uidvalidity = 0, $folder = '') {
        try {
            return self::process_imap_message($stream, $uid, $uidvalidity, $folder);
        } catch (Throwable $e) {
            Guru_Support_Desk_Log::error(
                'imap_message_exception',
                $e->getMessage(),
                array(
                    'uid' => (int) $uid,
                    'uidvalidity' => (int) $uidvalidity,
                    'folder' => self::display_mailbox_folder($folder),
                    'exception' => get_class($e),
                )
            );

            return new WP_Error(
                'imap_message_exception',
                sprintf(
                    /* translators: 1: IMAP message UID. 2: Error message. */
                    __('IMAP UID %1$d raised an unexpected error: %2$s', 'guru-support-desk'),
                    (int) $uid,
                    $e->getMessage()
                )
            );
        }
    }

    private static function process_imap_message($stream, $uid, $uidvalidity = 0, $folder = '') {
        $folder = trim((string) $folder);
        if (!$folder) {
            $folder = trim((string) self::opt('imap_folder', 'INBOX'));
        }

        if ($uidvalidity) {
            $existing_imap = Guru_Support_Desk_DB::imap_message_record($uid, $uidvalidity, $folder);
            if ($existing_imap) {
                if (Guru_Support_Desk_DB::get_ticket((int) $existing_imap->ticket_id)) {
                    @imap_setflag_full($stream, (string) $uid, '\\Seen', ST_UID);
                    return false;
                }

                Guru_Support_Desk_DB::delete_message((int) $existing_imap->id);
                Guru_Support_Desk_Log::warning(
                    'orphan_imap_message_removed',
                    __('An orphaned support message matched an Inbox UID but had no ticket, so the stale database row was removed before reimport.', 'guru-support-desk'),
                    array('message_row_id' => (int) $existing_imap->id, 'uid' => (int) $uid)
                );
            }
        }

        $msgno = imap_msgno($stream, $uid);
        if (!$msgno) {
            return new WP_Error('imap_message', __('Could not locate an IMAP message by UID.', 'guru-support-desk'));
        }

        $raw_header = (string) imap_fetchheader($stream, $msgno);
        $header = imap_headerinfo($stream, $msgno);
        if (!$header) {
            return new WP_Error('imap_header', __('Could not parse an incoming email header.', 'guru-support-desk'));
        }

        if (self::is_automated_message($raw_header)) {
            @imap_setflag_full($stream, (string) $uid, '\\Seen', ST_UID);
            return false;
        }

        $from_email = '';
        $from_name = '';
        if (!empty($header->from[0])) {
            $from = $header->from[0];
            $from_email = sanitize_email(($from->mailbox ?? '') . '@' . ($from->host ?? ''));
            $from_name = self::decode_header($from->personal ?? '');
        }

        if (
            !$from_email ||
            self::is_support_mailbox_address($from_email) ||
            false !== stripos($from_email, 'mailer-daemon@') ||
            false !== stripos($from_email, 'postmaster@')
        ) {
            @imap_setflag_full($stream, (string) $uid, '\\Seen', ST_UID);
            return false;
        }

        $subject = self::decode_header($header->subject ?? '');
        $message_id = self::normalize_message_id($header->message_id ?? self::header_value($raw_header, 'Message-ID'));
        $in_reply_to = self::normalize_message_id($header->in_reply_to ?? self::header_value($raw_header, 'In-Reply-To'));
        $references = trim((string) self::header_value($raw_header, 'References'));
        $incoming_ccs = self::imap_recipient_participants($header, $from_email);

        if ($message_id) {
            $existing_message = Guru_Support_Desk_DB::message_by_message_id($message_id);
            if ($existing_message) {
                $existing_ticket = Guru_Support_Desk_DB::get_ticket((int) $existing_message->ticket_id);
                if ($existing_ticket) {
                    $needs_binding = (int) $existing_message->imap_uid !== (int) $uid
                        || (int) $existing_message->imap_uidvalidity !== (int) $uidvalidity
                        || (string) $existing_message->imap_folder !== (string) $folder;
                    $bound = Guru_Support_Desk_DB::update_message(
                        (int) $existing_message->id,
                        array(
                            'imap_uid' => (int) $uid,
                            'imap_uidvalidity' => (int) $uidvalidity ?: null,
                            'imap_folder' => $folder,
                        )
                    );

                    if (!$bound) {
                        return new WP_Error(
                            'imap_reconcile_database',
                            __('A matching support message exists, but Guru Support Desk could not bind it to the current Inbox message.', 'guru-support-desk')
                        );
                    }

                    if ($needs_binding) {
                        Guru_Support_Desk_Log::info(
                            'imap_message_reconciled',
                            __('An Inbox message was matched to an existing support ticket and its IMAP reference was repaired.', 'guru-support-desk'),
                            array(
                                'message_row_id' => (int) $existing_message->id,
                                'ticket_id' => (int) $existing_ticket->id,
                                'uid' => (int) $uid,
                            )
                        );
                    }

                    @imap_setflag_full($stream, (string) $uid, '\\Seen', ST_UID);
                    return false;
                }

                Guru_Support_Desk_DB::delete_message((int) $existing_message->id);
                Guru_Support_Desk_Log::warning(
                    'orphan_message_id_removed',
                    __('An orphaned support message matched an Inbox Message-ID but had no ticket, so the stale database row was removed before reimport.', 'guru-support-desk'),
                    array('message_row_id' => (int) $existing_message->id, 'uid' => (int) $uid)
                );
            }
        }

        $subject_ticket_number = '';
        if (preg_match('/\[?(GS-\d+)\]?/i', $subject, $match)) {
            $subject_ticket_number = strtoupper($match[1]);
        }

        $ticket = Guru_Support_Desk_DB::find_ticket_by_thread_headers($in_reply_to, $references);
        if (!$ticket && $subject_ticket_number) {
            $ticket = Guru_Support_Desk_DB::get_ticket_by_number($subject_ticket_number);
        }

        $sender_is_customer = false;
        $sender_cc = null;
        if ($ticket) {
            $sender_is_customer = strtolower((string) $ticket->customer_email) === strtolower($from_email);
            if (!$sender_is_customer) {
                $sender_cc = Guru_Support_Desk_DB::get_ticket_cc($ticket->id, $from_email);
                if (!$sender_cc) {
                    $ticket = null;
                }
            }
        }

        $parsed = self::parse_imap_body($stream, $msgno);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        if ($ticket && $sender_is_customer) {
            $customer_user = Guru_Support_Desk_Core::customer_for_email($from_email);
            if ($customer_user instanceof WP_User) {
                $customer_name = Guru_Support_Desk_Core::customer_display_name($customer_user);
                Guru_Support_Desk_DB::associate_customer((int) $customer_user->ID, $from_email, $customer_name);
                $ticket->customer_user_id = (int) $customer_user->ID;
                $ticket->customer_name = $customer_name;
            }
        }

        $new_ticket = false;
        $created_ticket = false;
        $recovered_empty_ticket = false;
        if (!$ticket) {
            $user = Guru_Support_Desk_Core::customer_for_email($from_email);
            $user_id = $user ? (int) $user->ID : null;
            $name = $user
                ? Guru_Support_Desk_Core::customer_display_name($user)
                : ($from_name ?: $from_email);
            $clean_subject = preg_replace('/^\s*(re|fw|fwd)\s*:\s*/i', '', $subject);
            $clean_subject = trim(preg_replace('/\[GS-\d+\]\s*/i', '', $clean_subject));
            $ticket_data = array(
                'subject' => $clean_subject ?: __('Support Request', 'guru-support-desk'),
                'customer_name' => $name,
                'customer_email' => $from_email,
                'customer_user_id' => $user_id,
                'agent_user_id' => Guru_Support_Desk_Core::resolve_agent((int) $user_id),
                'status' => 'open',
                'waiting_since' => Guru_Support_Desk_DB::now(),
            );

            $ticket = Guru_Support_Desk_DB::find_empty_inbound_ticket($from_email, $ticket_data['subject']);
            if ($ticket) {
                $recovered_empty_ticket = true;
                $new_ticket = true;
                Guru_Support_Desk_DB::update_ticket($ticket->id, array(
                    'customer_name' => $name,
                    'customer_user_id' => $user_id,
                    'agent_user_id' => Guru_Support_Desk_Core::resolve_agent((int) $user_id),
                    'status' => 'new',
                    'waiting_since' => Guru_Support_Desk_DB::now(),
                    'last_message_at' => Guru_Support_Desk_DB::now(),
                ));
                $ticket = Guru_Support_Desk_DB::get_ticket($ticket->id);
                Guru_Support_Desk_Log::info(
                    'orphan_ticket_recovered',
                    __('An empty ticket from a previous failed inbound import was reused.', 'guru-support-desk'),
                    array('ticket_id' => (int) $ticket->id, 'uid' => (int) $uid)
                );
            }

            if (!$ticket && $subject_ticket_number) {
                $ticket = Guru_Support_Desk_DB::create_ticket_from_retired_number(
                    $subject_ticket_number,
                    $ticket_data,
                    $from_email
                );
                if (is_wp_error($ticket) && 'ticket_number_unavailable' !== $ticket->get_error_code()) {
                    return $ticket;
                }
                if ($ticket && !is_wp_error($ticket)) {
                    $created_ticket = true;
                }
            }

            if (!$ticket || is_wp_error($ticket)) {
                $ticket_data['status'] = 'new';
                $ticket = Guru_Support_Desk_DB::create_ticket($ticket_data);
                if (is_wp_error($ticket)) {
                    return $ticket;
                }
                $new_ticket = true;
                $created_ticket = true;
            }
        } else {
            if ($ticket->trashed_at) {
                Guru_Support_Desk_DB::restore_ticket($ticket->id);
            }
            $status = $ticket->status;
            $closed_at = $ticket->closed_at;
            if (in_array($status, array('awaiting_reply', 'closed'), true)) {
                $status = 'open';
                $closed_at = null;
            }
            $agent_id = Guru_Support_Desk_Core::is_agent((int) $ticket->agent_user_id)
                ? (int) $ticket->agent_user_id
                : Guru_Support_Desk_Core::resolve_agent((int) $ticket->customer_user_id);
            Guru_Support_Desk_DB::update_ticket($ticket->id, array(
                'status' => $status,
                'closed_at' => $closed_at,
                'agent_user_id' => $agent_id,
                'waiting_since' => $ticket->waiting_since ?: Guru_Support_Desk_DB::now(),
                'last_message_at' => Guru_Support_Desk_DB::now(),
                'imap_cleanup_pending' => 0,
            ));
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket->id);
        }

        if ($incoming_ccs) {
            Guru_Support_Desk_DB::add_ticket_ccs($ticket->id, $incoming_ccs);
        }

        $sender_is_customer = strtolower((string) $ticket->customer_email) === strtolower($from_email);
        if (!$sender_is_customer) {
            $sender_cc = Guru_Support_Desk_DB::get_ticket_cc($ticket->id, $from_email);
        }

        $message_sender_name = $sender_is_customer
            ? Guru_Support_Desk_Core::customer_display_name(
                (int) $ticket->customer_user_id,
                $from_email,
                $from_name ?: $ticket->customer_name
            )
            : sanitize_text_field((string) (($sender_cc && $sender_cc->name) ? $sender_cc->name : ($from_name ?: $from_email)));

        $message_row_id = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => (int) $ticket->id,
            'direction' => 'inbound',
            'author_type' => $sender_is_customer ? 'customer' : 'cc',
            'sender_name' => $message_sender_name,
            'sender_email' => $from_email,
            'message_id' => $message_id ?: null,
            'in_reply_to' => $in_reply_to ?: null,
            'references_header' => $references ?: null,
            'body_html' => self::sanitize_email_html($parsed['html']),
            'body_text' => $parsed['text'],
            'imap_uid' => $uid,
            'imap_uidvalidity' => (int) $uidvalidity ?: null,
            'imap_folder' => $folder,
            'send_status' => 'received',
        ));

        if (is_wp_error($message_row_id)) {
            if ($created_ticket) {
                Guru_Support_Desk_DB::delete_ticket_permanently($ticket->id);
                Guru_Support_Desk_Log::warning(
                    'inbound_ticket_rolled_back',
                    __('A newly created ticket was rolled back because its inbound message could not be stored.', 'guru-support-desk'),
                    array('ticket_id' => (int) $ticket->id, 'uid' => (int) $uid)
                );
            }
            return $message_row_id;
        }

        foreach ($parsed['attachments'] as $attachment) {
            $stored = Guru_Support_Desk_Core::store_attachment(
                $ticket->id,
                $message_row_id,
                $attachment['name'],
                $attachment['contents'],
                '',
                !empty($attachment['inline']) ? ($attachment['cid'] ?? '') : ''
            );

            if (is_wp_error($stored)) {
                $attachment_error = sanitize_text_field(__('Could not store an inbound attachment: ', 'guru-support-desk') . $stored->get_error_message());
                update_option('guru_support_last_mail_error', $attachment_error, false);
                Guru_Support_Desk_Log::error(
                    'inbound_attachment_failed',
                    $attachment_error,
                    array('ticket_id' => (int) $ticket->id, 'message_id' => (int) $message_row_id, 'uid' => (int) $uid)
                );
            }
        }

        Guru_Support_Desk_DB::update_ticket($ticket->id, array(
            'last_message_at' => Guru_Support_Desk_DB::now(),
        ));

        @imap_setflag_full($stream, (string) $uid, '\\Seen', ST_UID);
        update_option('guru_support_last_mail_received', Guru_Support_Desk_DB::now(), false);

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket->id);
        if ($new_ticket) {
            self::send_auto_reply($ticket);
            self::notify_agent($ticket, 'new');
        } else {
            self::notify_agent($ticket, 'reply');
        }

        return true;
    }

    private static function header_value($raw, $name) {
        if (preg_match('/^' . preg_quote($name, '/') . ':\s*(.+(?:\r?\n[ \t].+)*)/mi', $raw, $m)) {
            return trim(preg_replace('/\r?\n[ \t]+/', ' ', $m[1]));
        }
        return '';
    }

    private static function normalize_message_id($value) {
        $value = trim((string) $value);
        if (!$value) {
            return '';
        }
        if (preg_match('/<[^>]+>/', $value, $m)) {
            return $m[0];
        }
        return '<' . trim($value, '<> ') . '>';
    }

    private static function decode_header($value) {
        $value = (string) $value;
        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (false !== $decoded) {
                return $decoded;
            }
        }
        return $value;
    }

    private static function convert_to_utf8($value, $charset) {
        $value = (string) $value;
        $charset = trim((string) $charset, "\"' ");
        if (!$charset || in_array(strtolower($charset), array('utf-8', 'utf8', 'us-ascii', 'ascii'), true)) {
            return $value;
        }

        $candidates = array($charset);
        if (preg_match('/^(?:windows|cp)[\\s_-]?(125[0-8])$/i', $charset, $match)) {
            $candidates[] = 'CP' . $match[1];
        }
        $candidates = array_values(array_unique($candidates));

        if (function_exists('mb_convert_encoding')) {
            foreach ($candidates as $candidate) {
                try {
                    $converted = @mb_convert_encoding($value, 'UTF-8', $candidate);
                    if (false !== $converted) {
                        return $converted;
                    }
                } catch (Throwable $e) {
                    // Try the next converter/alias. Invalid MIME charsets must never stop mailbox polling.
                }
            }
        }

        if (function_exists('iconv')) {
            foreach ($candidates as $candidate) {
                $converted = @iconv($candidate, 'UTF-8//IGNORE', $value);
                if (false !== $converted) {
                    return $converted;
                }
            }
        }

        Guru_Support_Desk_Log::warning(
            'mail_charset_conversion_skipped',
            __('An incoming email declared a charset that this server could not convert to UTF-8. Polling continued with the original message bytes.', 'guru-support-desk'),
            array('charset' => sanitize_text_field($charset))
        );

        return $value;
    }

    private static function is_automated_message($raw_header) {
        $auto = strtolower(self::header_value($raw_header, 'Auto-Submitted'));
        if ($auto && 'no' !== $auto) {
            return true;
        }

        $precedence = strtolower(self::header_value($raw_header, 'Precedence'));
        if (in_array($precedence, array('bulk', 'list'), true)) {
            return true;
        }

        if (self::header_value($raw_header, 'X-Autoreply') || self::header_value($raw_header, 'X-Autorespond')) {
            return true;
        }

        if (false !== stripos($raw_header, 'X-Guru-Support:')) {
            return true;
        }

        return false;
    }

    private static function parse_imap_body($stream, $msgno) {
        $structure = imap_fetchstructure($stream, $msgno);
        if (!$structure) {
            return new WP_Error('imap_body', __('Could not parse the incoming email body.', 'guru-support-desk'));
        }

        $parts = array();
        self::walk_parts($stream, $msgno, $structure, '', $parts);

        $html = '';
        $text = '';
        $attachments = array();

        foreach ($parts as $part) {
            if ($part['attachment']) {
                $attachments[] = $part;
                continue;
            }
            if ('text/html' === $part['mime'] && !$html) {
                $html = $part['contents'];
            } elseif ('text/plain' === $part['mime'] && !$text) {
                $text = $part['contents'];
            }
        }

        if ($html) {
            $html = self::clean_email_html_source($html);
        }
        if (!$html && $text) {
            $html = wpautop(esc_html($text));
        }
        if (!$text && $html) {
            $text = wp_strip_all_tags($html);
        }

        foreach ($attachments as &$attachment) {
            $cid = trim((string) ($attachment['cid'] ?? ''), '<> ');
            $attachment['inline'] = $cid && false !== stripos($html, 'cid:' . $cid);
        }
        unset($attachment);

        return array(
            'html' => $html ?: '<p></p>',
            'text' => $text,
            'attachments' => $attachments,
        );
    }

    private static function mime_part_parameters($structure) {
        $raw = array();

        foreach (array('parameters', 'dparameters') as $property) {
            if (empty($structure->{$property})) {
                continue;
            }
            foreach ($structure->{$property} as $param) {
                $attribute = strtolower(trim((string) ($param->attribute ?? '')));
                if ($attribute) {
                    $raw[$attribute] = (string) ($param->value ?? '');
                }
            }
        }

        foreach (array('filename', 'name') as $base) {
            if (isset($raw[$base . '*'])) {
                $raw[$base] = self::decode_mime_parameter($raw[$base . '*']);
                continue;
            }

            $segments = array();
            foreach ($raw as $attribute => $value) {
                if (preg_match('/^' . preg_quote($base, '/') . '\*(\d+)\*?$/', $attribute, $match)) {
                    $segments[(int) $match[1]] = $value;
                }
            }
            if ($segments) {
                ksort($segments, SORT_NUMERIC);
                $raw[$base] = self::decode_mime_parameter(implode('', $segments));
            } elseif (isset($raw[$base])) {
                $raw[$base] = self::decode_mime_parameter($raw[$base]);
            }
        }

        if (isset($raw['charset'])) {
            $raw['charset'] = trim((string) $raw['charset'], "\"' ");
        }

        return $raw;
    }

    private static function decode_mime_parameter($value) {
        $value = trim((string) $value, "\"' ");

        if (preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $match)) {
            $charset = trim((string) $match[1]);
            $value = rawurldecode((string) $match[2]);
            if ($charset) {
                $value = self::convert_to_utf8($value, $charset);
            }
        } elseif (false !== strpos($value, '%')) {
            $value = rawurldecode($value);
        }

        return self::decode_header($value);
    }

    private static function attachment_fallback_name($mime, $subtype) {
        $extensions = array(
            'jpeg' => 'jpg',
            'pjpeg' => 'jpg',
            'plain' => 'txt',
            'calendar' => 'ics',
            'pdf' => 'pdf',
            'png' => 'png',
            'gif' => 'gif',
            'webp' => 'webp',
            'msword' => 'doc',
            'vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'vnd.ms-excel' => 'xls',
            'vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        );
        $extension = $extensions[$subtype] ?? preg_replace('/[^a-z0-9]+/i', '', $subtype);
        if (!$extension || strlen($extension) > 12) {
            $extension = 'bin';
        }

        return 'attachment-' . wp_generate_uuid4() . '.' . strtolower($extension);
    }

    private static function walk_parts($stream, $msgno, $structure, $prefix, &$parts) {
        $params = self::mime_part_parameters($structure);
        $primary = array('text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'other');
        $type = $primary[$structure->type ?? 7] ?? 'other';
        $subtype = strtolower((string) ($structure->subtype ?? 'plain'));
        $mime = strtolower($type . '/' . $subtype);
        $name = $params['filename'] ?? ($params['name'] ?? '');
        $disposition = strtolower((string) ($structure->disposition ?? ''));
        $cid = isset($structure->id) ? trim((string) $structure->id, '<>') : '';
        $is_attachment = $name
            || (
                in_array($disposition, array('attachment', 'inline'), true)
                && 'text/plain' !== $mime
                && 'text/html' !== $mime
            );

        if (!empty($structure->parts) && !$is_attachment) {
            foreach ($structure->parts as $i => $part) {
                $section = $prefix ? $prefix . '.' . ($i + 1) : (string) ($i + 1);
                self::walk_parts($stream, $msgno, $part, $section, $parts);
            }
            return;
        }

        $section = $prefix ?: '1';
        $body = imap_fetchbody($stream, $msgno, $section, FT_PEEK);
        if (false === $body && !$prefix) {
            $body = imap_body($stream, FT_PEEK);
        }
        if (false === $body) {
            $body = '';
        }

        $encoding = isset($structure->encoding) ? (int) $structure->encoding : 0;
        if (3 === $encoding) {
            $decoded = base64_decode($body);
            if (false !== $decoded) {
                $body = $decoded;
            }
        } elseif (4 === $encoding) {
            $body = quoted_printable_decode($body);
        }

        if (!$is_attachment) {
            $charset = $params['charset'] ?? '';
            if ($charset) {
                $body = self::convert_to_utf8($body, $charset);
            }
        }

        $parts[] = array(
            'mime' => $mime,
            'contents' => $body,
            'attachment' => (bool) $is_attachment,
            'name' => $name ?: self::attachment_fallback_name($mime, $subtype),
            'cid' => $cid,
        );
    }

    private static function clean_email_html_source($html) {
        $html = (string) $html;
        if (!$html) {
            return $html;
        }

        $html = preg_replace('#<head\b[^>]*>.*?</head>#is', '', $html);
        $html = preg_replace('#<(style|script|xml|iframe|object|embed|form)\b[^>]*>.*?</\1\s*>#is', '', $html);
        $html = preg_replace('#<(meta|link|base)\b[^>]*\/?\s*>#is', '', $html);

        return $html;
    }

    public static function sanitize_email_html($html) {
        $html = self::clean_email_html_source($html);
        $protocols = array_values(array_unique(array_merge(wp_allowed_protocols(), array('cid'))));
        return wp_kses($html, wp_kses_allowed_html('post'), $protocols);
    }

    private static function message_domain() {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        return preg_replace('/[^a-z0-9.-]/i', '', $host ?: 'localhost');
    }

    public static function new_message_id($ticket_id) {
        return '<gs-' . (int) $ticket_id . '-' . wp_generate_uuid4() . '@' . self::message_domain() . '>';
    }

    private static function latest_thread_headers($ticket_id) {
        $message = Guru_Support_Desk_DB::latest_thread_message($ticket_id);

        if (!$message) {
            return array('', '');
        }

        $in_reply_to = $message->message_id ?: '';
        $references = trim((string) $message->references_header . ' ' . (string) $message->message_id);
        return array($in_reply_to, $references);
    }

    public static function send_agent_reply($ticket_id, $body_html, $agent_id, $file_field = 'attachments', $inline_token = '', $status_after_send = 'awaiting_reply', $cc_recipients = array()) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if (self::is_support_mailbox_address($ticket->customer_email)) {
            return new WP_Error('support_mailbox_recipient', __('Replies cannot be sent to the Support Desk mailbox address.', 'guru-support-desk'));
        }

        $agent = get_user_by('id', (int) $agent_id);
        if (!$agent) {
            return new WP_Error('agent', __('Support Agent not found.', 'guru-support-desk'));
        }

        if (!Guru_Support_Desk_Core::message_has_content($body_html)) {
            return new WP_Error('message', __('Enter a reply.', 'guru-support-desk'));
        }

        if (is_bool($status_after_send)) {
            $status_after_send = $status_after_send ? 'closed' : 'awaiting_reply';
        }
        $status_after_send = sanitize_key((string) $status_after_send);
        if (!in_array($status_after_send, array('new', 'open', 'pending', 'awaiting_reply', 'closed'), true)) {
            return new WP_Error('status', __('Invalid ticket status.', 'guru-support-desk'));
        }

        $selected_ccs = self::ticket_cc_selection($ticket, $cc_recipients);
        $close_after_send = 'closed' === $status_after_send;
        $failed_status = 'awaiting_reply' === $status_after_send
            ? 'failed'
            : ('closed' === $status_after_send ? 'failed_close' : 'failed_' . $status_after_send);

        list($in_reply_to, $references) = self::latest_thread_headers($ticket->id);
        $message_id = self::new_message_id($ticket->id);

        $message_row_id = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'outbound',
            'author_type' => 'agent',
            'agent_user_id' => $agent->ID,
            'sender_name' => $agent->display_name,
            'sender_email' => self::opt('smtp_from_email'),
            'message_id' => $message_id,
            'in_reply_to' => $in_reply_to ?: null,
            'references_header' => $references ?: null,
            'cc_recipients' => self::message_cc_json($selected_ccs),
            'body_html' => self::sanitize_email_html($body_html),
            'body_text' => wp_strip_all_tags($body_html),
            'send_status' => 'pending',
        ));
        if (is_wp_error($message_row_id)) {
            return $message_row_id;
        }

        $claimed_body = Guru_Support_Desk_Core::claim_inline_images($body_html, $inline_token, $ticket->id, $message_row_id);
        if (is_wp_error($claimed_body)) {
            Guru_Support_Desk_DB::delete_message($message_row_id);
            return $claimed_body;
        }

        Guru_Support_Desk_DB::update_message($message_row_id, array(
            'body_html' => $claimed_body,
            'body_text' => wp_strip_all_tags($claimed_body),
        ));

        $stored = Guru_Support_Desk_Core::store_uploaded_files($ticket->id, $message_row_id, $file_field);
        foreach ($stored as $item) {
            if (is_wp_error($item)) {
                Guru_Support_Desk_DB::update_message($message_row_id, array(
                    'send_status' => $failed_status,
                ));
                return $item;
            }
        }

        $paths = array();
        $inline = array();
        foreach (Guru_Support_Desk_DB::get_attachments($message_row_id) as $attachment) {
            if (!is_file($attachment->stored_path)) {
                continue;
            }

            if ($attachment->cid) {
                $inline[] = array(
                    'path' => $attachment->stored_path,
                    'cid' => $attachment->cid,
                    'name' => $attachment->original_name,
                    'mime' => $attachment->mime_type,
                );
            } else {
                $paths[] = $attachment->stored_path;
            }
        }

        $subject = '[' . $ticket->ticket_number . '] Re: ' . $ticket->subject;
        $email_body = self::customer_email_wrapper(
            $ticket,
            $claimed_body,
            __('View Support Ticket', 'guru-support-desk'),
            $close_after_send,
            $agent->display_name
        );

        $sent = self::send_html(
            $ticket->customer_email,
            $subject,
            $email_body,
            array(
                'message_id' => $message_id,
                'in_reply_to' => $in_reply_to,
                'references' => $references,
            ),
            $paths,
            $inline,
            $selected_ccs
        );

        if (is_wp_error($sent) || !$sent) {
            Guru_Support_Desk_DB::update_message($message_row_id, array(
                'send_status' => $failed_status,
            ));
            return is_wp_error($sent) ? $sent : new WP_Error('send', __('The reply could not be sent.', 'guru-support-desk'));
        }

        Guru_Support_Desk_DB::update_message($message_row_id, array('send_status' => 'sent'));
        $updated = Guru_Support_Desk_Core::update_ticket_status($ticket->id, $status_after_send, array(
            'touch_last_message' => true,
            'new_without_wait' => 'new' === $status_after_send,
        ));
        if (is_wp_error($updated)) {
            $status_error = sanitize_text_field(__('Reply sent but the ticket status could not be updated: ', 'guru-support-desk') . $updated->get_error_message());
            update_option('guru_support_last_mail_error', $status_error, false);
            Guru_Support_Desk_Log::error('reply_status_update_failed', $status_error, array('ticket_id' => (int) $ticket->id));
        }

        if ($close_after_send) {
            self::delete_ticket_server_mail($ticket->id);
        }

        return Guru_Support_Desk_DB::get_message($message_row_id);
    }

    public static function retry_message($message_row_id, $agent_id) {
        $message = Guru_Support_Desk_DB::get_message($message_row_id);
        $retry_statuses = array(
            'failed' => 'awaiting_reply',
            'failed_open' => 'open',
            'failed_pending' => 'pending',
            'failed_new' => 'new',
            'failed_close' => 'closed',
            'failed_closed' => 'closed',
        );
        if (
            !$message ||
            'outbound' !== $message->direction ||
            !isset($retry_statuses[$message->send_status])
        ) {
            return new WP_Error('message', __('This message cannot be retried.', 'guru-support-desk'));
        }

        $status_after_send = $retry_statuses[$message->send_status];
        $close_after_send = 'closed' === $status_after_send;
        $ticket = Guru_Support_Desk_DB::get_ticket($message->ticket_id);
        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if (self::is_support_mailbox_address($ticket->customer_email)) {
            return new WP_Error('support_mailbox_recipient', __('Replies cannot be sent to the Support Desk mailbox address.', 'guru-support-desk'));
        }

        $paths = array();
        $inline = array();
        foreach (Guru_Support_Desk_DB::get_attachments($message->id) as $attachment) {
            if (!is_file($attachment->stored_path)) {
                continue;
            }

            if ($attachment->cid) {
                $inline[] = array(
                    'path' => $attachment->stored_path,
                    'cid' => $attachment->cid,
                    'name' => $attachment->original_name,
                    'mime' => $attachment->mime_type,
                );
            } else {
                $paths[] = $attachment->stored_path;
            }
        }

        $subject = '[' . $ticket->ticket_number . '] Re: ' . $ticket->subject;
        $body = self::customer_email_wrapper(
            $ticket,
            $message->body_html,
            __('View Support Ticket', 'guru-support-desk'),
            $close_after_send,
            'agent' === $message->author_type ? $message->sender_name : ''
        );
        $sent = self::send_html($ticket->customer_email, $subject, $body, array(
            'message_id' => $message->message_id,
            'in_reply_to' => $message->in_reply_to,
            'references' => $message->references_header,
        ), $paths, $inline, self::message_cc_recipients($message, $ticket->customer_email));

        if (is_wp_error($sent) || !$sent) {
            return is_wp_error($sent) ? $sent : new WP_Error('send', __('The reply could not be sent.', 'guru-support-desk'));
        }

        Guru_Support_Desk_DB::update_message($message->id, array('send_status' => 'sent', 'agent_user_id' => (int) $agent_id));
        $updated = Guru_Support_Desk_Core::update_ticket_status($ticket->id, $status_after_send, array(
            'touch_last_message' => true,
            'new_without_wait' => 'new' === $status_after_send,
        ));
        if (is_wp_error($updated)) {
            $status_error = sanitize_text_field(__('Retried reply sent but the ticket status could not be updated: ', 'guru-support-desk') . $updated->get_error_message());
            update_option('guru_support_last_mail_error', $status_error, false);
            Guru_Support_Desk_Log::error('retry_status_update_failed', $status_error, array('ticket_id' => (int) $ticket->id));
        }
        if ($close_after_send) {
            self::delete_ticket_server_mail($ticket->id);
        }
        return true;
    }

    public static function closure_notice_html() {
        $html = '<div class="guru-support-close-notice">';
        $html .= '<p><strong>' . esc_html__('This support ticket has been closed.', 'guru-support-desk') . '</strong></p>';
        $html .= '<p>' . esc_html__('If you need additional help with this issue, simply reply to this email or visit your Support page and reply to the ticket. Your ticket will automatically reopen.', 'guru-support-desk') . '</p>';
        $html .= '</div>';
        return $html;
    }

    public static function send_close_notification($ticket_id) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if (!$ticket->customer_email) {
            return new WP_Error('email', __('The ticket does not have a customer email address.', 'guru-support-desk'));
        }

        if (self::is_support_mailbox_address($ticket->customer_email)) {
            return true;
        }

        list($in_reply_to, $references) = self::latest_thread_headers($ticket->id);
        $message_id = self::new_message_id($ticket->id);
        $ccs = self::normalize_cc_recipients(Guru_Support_Desk_DB::get_ticket_ccs($ticket->id), $ticket->customer_email);
        $body = self::closure_notice_html();
        $wrapped = self::customer_email_wrapper(
            $ticket,
            $body,
            __('View Support Ticket', 'guru-support-desk')
        );
        $subject = '[' . $ticket->ticket_number . '] ' . __('Support ticket closed:', 'guru-support-desk') . ' ' . $ticket->subject;

        $sent = self::send_html(
            $ticket->customer_email,
            $subject,
            $wrapped,
            array(
                'message_id' => $message_id,
                'in_reply_to' => $in_reply_to,
                'references' => $references,
            ),
            array(),
            array(),
            $ccs
        );

        if (is_wp_error($sent) || !$sent) {
            return is_wp_error($sent) ? $sent : new WP_Error('close_notice', __('The ticket closure email could not be sent.', 'guru-support-desk'));
        }

        $stored = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'outbound',
            'author_type' => 'system',
            'sender_name' => self::opt('smtp_from_name', get_bloginfo('name')),
            'sender_email' => self::opt('smtp_from_email'),
            'message_id' => $message_id,
            'in_reply_to' => $in_reply_to ?: null,
            'references_header' => $references ?: null,
            'cc_recipients' => self::message_cc_json($ccs),
            'body_html' => $body,
            'body_text' => wp_strip_all_tags($body),
            'send_status' => 'sent',
        ));

        if (is_wp_error($stored)) {
            $store_error = sanitize_text_field(__('Closure email sent but the system message could not be stored: ', 'guru-support-desk') . $stored->get_error_message());
            update_option('guru_support_last_mail_error', $store_error, false);
            Guru_Support_Desk_Log::error('closure_message_store_failed', $store_error, array('ticket_id' => (int) $ticket->id));
        }

        return true;
    }

    private static function finalize_ticket_close($ticket_id) {
        Guru_Support_Desk_DB::update_ticket($ticket_id, array(
            'status' => 'closed',
            'closed_at' => Guru_Support_Desk_DB::now(),
            'waiting_since' => null,
            'last_message_at' => Guru_Support_Desk_DB::now(),
        ));

        self::delete_ticket_server_mail($ticket_id);
        return true;
    }

    public static function close_ticket_with_notification($ticket_id) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if ('closed' === $ticket->status) {
            return true;
        }

        $sent = self::send_close_notification($ticket->id);
        if (is_wp_error($sent)) {
            return $sent;
        }

        return self::finalize_ticket_close($ticket->id);
    }

    public static function close_ticket_without_notification($ticket_id) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if ('closed' === $ticket->status) {
            return true;
        }

        return self::finalize_ticket_close($ticket->id);
    }

    public static function send_auto_reply($ticket) {
        if (!$ticket || $ticket->auto_reply_sent_at || !$ticket->customer_email) {
            return true;
        }

        if (self::is_support_mailbox_address($ticket->customer_email)) {
            Guru_Support_Desk_DB::update_ticket($ticket->id, array('auto_reply_sent_at' => Guru_Support_Desk_DB::now()));
            return true;
        }

        list($in_reply_to, $references) = self::latest_thread_headers($ticket->id);
        $message_id = self::new_message_id($ticket->id);
        $ccs = self::normalize_cc_recipients(Guru_Support_Desk_DB::get_ticket_ccs($ticket->id), $ticket->customer_email);
        $name = Guru_Support_Desk_Core::customer_display_name(
            (int) $ticket->customer_user_id,
            $ticket->customer_email,
            $ticket->customer_name
        );
        $name = $name ?: __('there', 'guru-support-desk');

        /* translators: %s: Customer display name. */
        $body = '<p>' . sprintf(esc_html__('Hi %s,', 'guru-support-desk'), esc_html($name)) . '</p>';
        $body .= '<p>' . esc_html__('We received your support request and created a ticket for you.', 'guru-support-desk') . '</p>';
        $body .= '<p><strong>' . esc_html__('Ticket:', 'guru-support-desk') . '</strong> ' . esc_html($ticket->ticket_number) . '<br>';
        $body .= '<strong>' . esc_html__('Subject:', 'guru-support-desk') . '</strong> ' . esc_html($ticket->subject) . '</p>';
        $body .= '<p>' . esc_html__('A member of our support team will review your request and respond as soon as possible.', 'guru-support-desk') . '</p>';

        $wrapped = self::customer_email_wrapper($ticket, $body, __('View Support Ticket', 'guru-support-desk'));
        $subject = '[' . $ticket->ticket_number . '] ' . __('We received your support request', 'guru-support-desk');

        $sent = self::send_html($ticket->customer_email, $subject, $wrapped, array(
            'message_id' => $message_id,
            'in_reply_to' => $in_reply_to,
            'references' => $references,
        ), array(), array(), $ccs);

        if (is_wp_error($sent) || !$sent) {
            return is_wp_error($sent) ? $sent : new WP_Error('auto_reply', __('The ticket acknowledgment could not be sent.', 'guru-support-desk'));
        }

        Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'outbound',
            'author_type' => 'system',
            'sender_name' => self::opt('smtp_from_name', get_bloginfo('name')),
            'sender_email' => self::opt('smtp_from_email'),
            'message_id' => $message_id,
            'in_reply_to' => $in_reply_to ?: null,
            'references_header' => $references ?: null,
            'cc_recipients' => self::message_cc_json($ccs),
            'body_html' => $body,
            'body_text' => wp_strip_all_tags($body),
            'send_status' => 'sent',
        ));

        Guru_Support_Desk_DB::update_ticket($ticket->id, array('auto_reply_sent_at' => Guru_Support_Desk_DB::now()));
        return true;
    }

    public static function retry_missing_auto_replies() {
        $rows = Guru_Support_Desk_DB::tickets_missing_auto_reply(10);
        foreach ($rows as $ticket) {
            self::send_auto_reply($ticket);
        }
    }

    public static function notify_agent($ticket, $type = 'new') {
        $agent = get_user_by('id', (int) $ticket->agent_user_id);
        if (!$agent || !$agent->user_email) {
            return false;
        }

        $url = Guru_Support_Desk_Core::admin_ticket_url($ticket->id);
        /* translators: 1: Ticket number. 2: Ticket subject. */
        $new_subject = sprintf(__('[%1$s] New support ticket: %2$s', 'guru-support-desk'), $ticket->ticket_number, $ticket->subject);
        /* translators: 1: Ticket number. 2: Ticket subject. */
        $reply_subject = sprintf(__('[%1$s] Customer reply: %2$s', 'guru-support-desk'), $ticket->ticket_number, $ticket->subject);
        $subject = 'new' === $type ? $new_subject : $reply_subject;

        $lead = 'new' === $type
            ? __('A new support ticket has been assigned to you.', 'guru-support-desk')
            : __('A customer replied to a support ticket assigned to you.', 'guru-support-desk');

        $body = '<p>' . esc_html($lead) . '</p>';
        $customer_name = Guru_Support_Desk_Core::customer_display_name(
            (int) $ticket->customer_user_id,
            $ticket->customer_email,
            $ticket->customer_name
        );
        $body .= '<p><strong>' . esc_html($customer_name ?: $ticket->customer_email) . '</strong><br>' . esc_html($ticket->customer_email) . '</p>';
        $body .= '<p><strong>' . esc_html($ticket->ticket_number) . '</strong><br>' . esc_html($ticket->subject) . '</p>';
        $body .= '<p><a href="' . esc_url($url) . '">' . esc_html__('Open Ticket', 'guru-support-desk') . '</a></p>';

        return self::send_html($agent->user_email, $subject, $body, array('notification' => true));
    }

    public static function notify_reassignment($ticket, $old_agent_id = 0) {
        $agent = get_user_by('id', (int) $ticket->agent_user_id);
        if (!$agent || !$agent->user_email || (int) $old_agent_id === (int) $ticket->agent_user_id) {
            return;
        }

        /* translators: 1: Ticket number. 2: Ticket subject. */
        $subject = sprintf(__('[%1$s] Ticket assigned to you: %2$s', 'guru-support-desk'), $ticket->ticket_number, $ticket->subject);
        $body = '<p>' . esc_html__('A support ticket has been assigned to you.', 'guru-support-desk') . '</p>';
        $body .= '<p><a href="' . esc_url(Guru_Support_Desk_Core::admin_ticket_url($ticket->id)) . '">' . esc_html__('Open Ticket', 'guru-support-desk') . '</a></p>';
        self::send_html($agent->user_email, $subject, $body, array('notification' => true));
    }

    private static function email_safe_editor_html($html) {
        $html = self::sanitize_email_html($html);

        return preg_replace_callback('/<img\b[^>]*>/i', static function ($match) {
            $tag = $match[0];

            if (!preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/i', $tag, $class_match)) {
                return $tag;
            }

            $classes = preg_split('/\s+/', trim(html_entity_decode($class_match[2], ENT_QUOTES, 'UTF-8')));
            $align = '';

            if (in_array('aligncenter', $classes, true)) {
                $align = 'center';
            } elseif (in_array('alignright', $classes, true)) {
                $align = 'right';
            } elseif (in_array('alignleft', $classes, true)) {
                $align = 'left';
            }

            if (!$align) {
                return $tag;
            }

            if ('center' === $align) {
                $extra = 'display:block;max-width:100%;margin-left:auto;margin-right:auto;';
            } elseif ('right' === $align) {
                $extra = 'display:block;max-width:100%;margin-left:auto;margin-right:0;';
            } else {
                $extra = 'display:block;max-width:100%;margin-left:0;margin-right:auto;';
            }

            $source_style = '';
            if (preg_match('/\bstyle\s*=\s*(["\'])(.*?)\1/i', $tag, $style_match)) {
                $source_style = $style_match[2];
                $style = rtrim(trim($source_style), ';') . ';' . $extra;
                $tag = preg_replace(
                    '/\bstyle\s*=\s*(["\'])(.*?)\1/i',
                    'style="' . esc_attr($style) . '"',
                    $tag,
                    1
                );
            } else {
                $tag = preg_replace('/\s*\/?>$/', ' style="' . esc_attr($extra) . '"$0', $tag, 1);
            }

            if (!preg_match('/\bwidth\s*=\s*(["\']).*?\1/i', $tag)
                && preg_match('/(?:^|;)\s*width\s*:\s*(\d+)px(?:\s*;|$)/i', $source_style, $width_match)
            ) {
                $tag = preg_replace('/\s*\/?>$/', ' width="' . (int) $width_match[1] . '"$0', $tag, 1);
            }

            return $tag;
        }, $html);
    }

    private static function email_color_mix($from, $to, $percent) {
        $from = ltrim($from, '#');
        $to = ltrim($to, '#');
        $percent = max(0, min(100, (int) $percent));
        $mix = $percent / 100;

        $from_rgb = array(
            hexdec(substr($from, 0, 2)),
            hexdec(substr($from, 2, 2)),
            hexdec(substr($from, 4, 2)),
        );
        $to_rgb = array(
            hexdec(substr($to, 0, 2)),
            hexdec(substr($to, 2, 2)),
            hexdec(substr($to, 4, 2)),
        );

        $rgb = array();
        for ($i = 0; $i < 3; $i++) {
            $rgb[$i] = (int) round($from_rgb[$i] + (($to_rgb[$i] - $from_rgb[$i]) * $mix));
        }

        return sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]);
    }

    private static function email_separator_html($direction = 'down') {
        $line = sanitize_hex_color(self::opt('separator_color', '#dcdcde')) ?: '#dcdcde';
        $body = sanitize_hex_color(self::opt('email_body_color', '#ffffff')) ?: '#ffffff';
        $shadow_height = max(0, min(40, (int) self::opt('separator_shadow_height', 12)));
        $above = max(0, min(80, (int) self::opt('separator_space_above', 18)));
        $below = max(0, min(80, (int) self::opt('separator_space_below', 18)));
        $header_bg = '#ffffff';

        $above_bg = 'up' === $direction ? $body : $header_bg;
        $below_bg = 'up' === $direction ? $header_bg : $body;

        $space_above = '<tr><td height="' . $above . '" bgcolor="' . esc_attr($above_bg) . '" style="height:' . $above . 'px;line-height:' . $above . 'px;font-size:0;mso-line-height-rule:exactly;background-color:' . esc_attr($above_bg) . ';">&nbsp;</td></tr>';
        $space_below = '<tr><td height="' . $below . '" bgcolor="' . esc_attr($below_bg) . '" style="height:' . $below . 'px;line-height:' . $below . 'px;font-size:0;mso-line-height-rule:exactly;background-color:' . esc_attr($below_bg) . ';">&nbsp;</td></tr>';
        $line_row = '<tr><td height="1" bgcolor="' . esc_attr($line) . '" style="height:1px;line-height:1px;font-size:1px;mso-line-height-rule:exactly;background-color:' . esc_attr($line) . ';">&nbsp;</td></tr>';

        $shadow_rows = array();
        for ($i = 1; $i <= $shadow_height; $i++) {
            $body_percent = (int) round(($i / max(1, $shadow_height)) * 100);
            $shade = self::email_color_mix($line, $body, $body_percent);
            $shadow_rows[] = '<tr><td height="1" bgcolor="' . esc_attr($shade) . '" style="height:1px;line-height:1px;font-size:1px;mso-line-height-rule:exactly;background-color:' . esc_attr($shade) . ';">&nbsp;</td></tr>';
        }

        if ('up' === $direction) {
            // Footer: body color at the top, darkening toward the line below it.
            $rows = $space_above . implode('', array_reverse($shadow_rows)) . $line_row . $space_below;
        } else {
            // Header: line first, then the shadow fades downward into the body color.
            $rows = $space_above . $line_row . implode('', $shadow_rows) . $space_below;
        }

        return '<table role="presentation" width="100%" border="0" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;mso-table-lspace:0;mso-table-rspace:0;">' . $rows . '</table>';
    }

    public static function customer_email_wrapper($ticket, $body_html, $button_text, $closed_notice = false, $agent_name = '') {
        $header = self::email_safe_editor_html(self::opt('email_header'));
        $footer = self::email_safe_editor_html(self::opt('email_footer'));
        $body_html = self::email_safe_editor_html($body_html);
        if ($closed_notice) {
            $body_html .= self::closure_notice_html();
        }
        $header_separator = self::email_separator_html('down');
        $footer_separator = self::email_separator_html('up');
        $url = Guru_Support_Desk_Core::ticket_url($ticket->ticket_number);

        $bg = sanitize_hex_color(self::opt('button_bg', '#2271b1')) ?: '#2271b1';
        $color = sanitize_hex_color(self::opt('button_color', '#ffffff')) ?: '#ffffff';
        $font = Guru_Support_Desk_Core::button_font_family(true);
        $weight = max(100, min(900, (int) self::opt('button_weight', 600)));
        $size = max(10, min(30, (int) self::opt('button_size', 14)));
        $py = max(0, min(40, (int) self::opt('button_pad_y', 10)));
        $px = max(0, min(60, (int) self::opt('button_pad_x', 18)));
        $radius = max(0, min(50, (int) self::opt('button_radius', 4)));
        $bw = max(0, min(10, (int) self::opt('button_border_width', 0)));
        $bc = sanitize_hex_color(self::opt('button_border_color', $bg)) ?: $bg;

        $style = sprintf(
            'display:inline-block;background:%s;color:%s;font-family:%s;font-weight:%d;font-size:%dpx;padding:%dpx %dpx;border-radius:%dpx;border:%dpx solid %s;text-decoration:none;',
            $bg, $color, $font, $weight, $size, $py, $px, $radius, $bw, $bc
        );

        $body_bg = sanitize_hex_color(self::opt('email_body_color', '#ffffff')) ?: '#ffffff';
        $body_side_padding = max(0, min(80, (int) self::opt('email_body_side_padding', 24)));

        $html = '<div class="guru-support-email">';
        if ($header) {
            $html .= '<div class="guru-support-email-header">' . $header . '</div>' . $header_separator;
        }
        $html .= '<table role="presentation" width="100%" border="0" cellspacing="0" cellpadding="0" bgcolor="' . esc_attr($body_bg) . '" style="width:100%;border-collapse:collapse;mso-table-lspace:0;mso-table-rspace:0;background-color:' . esc_attr($body_bg) . ';"><tr><td bgcolor="' . esc_attr($body_bg) . '" style="background-color:' . esc_attr($body_bg) . ';padding-left:' . $body_side_padding . 'px;padding-right:' . $body_side_padding . 'px;">';
        if (trim((string) $agent_name) !== '') {
            $html .= '<p style="margin:0 0 12px;font-size:12px;line-height:1.5;color:#666;">'
                . esc_html__('Support Agent:', 'guru-support-desk') . ' '
                . esc_html($agent_name) . '</p>';
        }
        $html .= '<div class="guru-support-email-body">' . $body_html . '</div>';
        $html .= '<p><a href="' . esc_url($url) . '" style="' . esc_attr($style) . '">' . esc_html($button_text) . '</a></p>';
        $html .= '<p style="font-size:12px;color:#666;">' . esc_html($ticket->ticket_number) . '</p>';
        $html .= '</td></tr></table>';
        if ($footer) {
            $html .= $footer_separator . '<div class="guru-support-email-footer">' . $footer . '</div>';
        }
        $html .= '</div>';
        return $html;
    }

    public static function send_html($to, $subject, $html, $thread = array(), $attachments = array(), $inline_attachments = array(), $cc_recipients = array()) {
        $to = sanitize_email($to);
        if (!$to) {
            return new WP_Error('email', __('A valid email address is required.', 'guru-support-desk'));
        }

        $notification = !empty($thread['notification']);
        $cc_recipients = self::normalize_cc_recipients($cc_recipients, $to);

        self::$context = array(
            'message_id' => $thread['message_id'] ?? '',
            'in_reply_to' => $thread['in_reply_to'] ?? '',
            'references' => $thread['references'] ?? '',
            'notification' => $notification,
            'reply_to' => $notification ? '' : self::support_reply_email(),
            'alt_body' => wp_strip_all_tags($html),
            'inline_attachments' => is_array($inline_attachments) ? $inline_attachments : array(),
            'cc_recipients' => $cc_recipients,
        );

        if (trim((string) self::opt('smtp_host'))) {
            $sent = self::send_via_smtp($to, $subject, $html, $attachments);
        } else {
            add_filter('wp_mail_content_type', array(__CLASS__, 'mail_content_type'), 999);
            add_filter('wp_mail_from', array(__CLASS__, 'mail_from'), 999);
            add_filter('wp_mail_from_name', array(__CLASS__, 'mail_from_name'), 999);
            add_action('phpmailer_init', array(__CLASS__, 'configure_phpmailer'), 999);

            $sent = wp_mail($to, $subject, $html, array(), $attachments);

            remove_filter('wp_mail_content_type', array(__CLASS__, 'mail_content_type'), 999);
            remove_filter('wp_mail_from', array(__CLASS__, 'mail_from'), 999);
            remove_filter('wp_mail_from_name', array(__CLASS__, 'mail_from_name'), 999);
            remove_action('phpmailer_init', array(__CLASS__, 'configure_phpmailer'), 999);

            if (!$sent) {
                $sent = new WP_Error('mail_send', __('WordPress could not send the email.', 'guru-support-desk'));
            }
        }

        self::$context = array();

        if (is_wp_error($sent)) {
            Guru_Support_Desk_Log::error(
                'outbound_email_failed',
                $sent->get_error_message(),
                array(
                    'transport' => trim((string) self::opt('smtp_host')) ? 'smtp' : 'wp_mail',
                    'recipient' => $to,
                )
            );
            return $sent;
        }

        update_option('guru_support_last_mail_sent', Guru_Support_Desk_DB::now(), false);
        return true;
    }

    /**
     * Forward a full ticket conversation without changing its status or customer.
     * The original customer headers are included so Project Manager can identify forwards.
     */
    public static function forward_ticket($ticket, $recipient) {
        $recipient = sanitize_email($recipient);
        if (!$ticket || !is_email($recipient)) {
            return new WP_Error('forward_recipient', __('Invalid forwarding destination.', 'guru-support-desk'));
        }
        $messages = Guru_Support_Desk_DB::get_messages((int) $ticket->id);
        $html = '<h2>' . esc_html($ticket->subject) . '</h2>';
        $html .= '<p><strong>Ticket:</strong> ' . esc_html($ticket->ticket_number) . '</p>';
        $html .= '<p><strong>From:</strong> ' . esc_html($ticket->customer_name ?: $ticket->customer_email)
            . ' &lt;' . esc_html($ticket->customer_email) . '&gt;</p>';
        $html .= '<p><strong>Subject:</strong> ' . esc_html($ticket->subject) . '</p><hr>';
        $attachments = array();
        $total_attachment_bytes = 0;
        foreach ($messages as $message) {
            if ('note' === $message->author_type || 'system' === $message->author_type) {
                continue; // Never disclose private agent notes or system events.
            }
            $sender = sanitize_email($message->sender_email);
            $html .= '<p><strong>From:</strong> ' . esc_html($message->sender_name ?: $sender)
                . ' &lt;' . esc_html($sender) . '&gt;<br><strong>Date:</strong> '
                . esc_html($message->created_at) . '</p>';
            $html .= wp_kses_post($message->body_html) . '<hr>';
            foreach (Guru_Support_Desk_DB::get_attachments((int) $message->id) as $attachment) {
                $path = Guru_Support_Desk_Core::attachment_file_path($attachment);
                if (!$path || !is_file($path)) {
                    continue;
                }
                $size = filesize($path);
                if (false === $size || $total_attachment_bytes + $size > 15 * 1024 * 1024) {
                    return new WP_Error('forward_attachment_limit', __('Ticket attachments exceed the 15 MB forwarding limit.', 'guru-support-desk'));
                }
                $total_attachment_bytes += $size;
                $attachments[] = array(
                    'path' => $path,
                    'name' => sanitize_file_name((string) $attachment->original_name) ?: basename($path),
                );
            }
        }
        return self::send_via_smtp(
            $recipient,
            'Fwd: ' . sanitize_text_field($ticket->subject),
            $html,
            $attachments
        );
    }

    private static function send_via_smtp($to, $subject, $html, $attachments = array()) {
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

        $from_email = sanitize_email(self::opt('smtp_from_email'));
        if (!$from_email) {
            $from_email = sanitize_email(self::opt('smtp_user'));
        }
        if (!$from_email) {
            $from_email = sanitize_email(get_option('admin_email'));
        }
        if (!$from_email) {
            return new WP_Error('smtp_from', __('A valid SMTP From Email is required.', 'guru-support-desk'));
        }

        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->CharSet = get_bloginfo('charset') ?: 'UTF-8';
            $mail->isHTML(true);
            $mail->setFrom(
                $from_email,
                sanitize_text_field(self::opt('smtp_from_name', get_bloginfo('name')))
            );
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->Body = $html;

            self::configure_phpmailer($mail);

            foreach ((array) $attachments as $attachment) {
                $path = is_array($attachment) ? (string) ($attachment['path'] ?? '') : (string) $attachment;
                $name = is_array($attachment) ? (string) ($attachment['name'] ?? '') : '';
                if ($path && is_file($path)) {
                    $mail->addAttachment($path, $name ?: basename($path));
                }
            }

            $mail->send();
            return true;
        } catch (Throwable $e) {
            return new WP_Error('smtp_send', sanitize_text_field($e->getMessage()));
        }
    }

    public static function mail_content_type() {
        return 'text/html';
    }

    public static function mail_from($email) {
        $configured = sanitize_email(self::opt('smtp_from_email'));
        return $configured ?: $email;
    }

    public static function mail_from_name($name) {
        $configured = sanitize_text_field(self::opt('smtp_from_name'));
        return $configured ?: $name;
    }

    public static function configure_phpmailer($phpmailer) {
        $host = trim((string) self::opt('smtp_host'));
        if ($host) {
            $phpmailer->isSMTP();
            $phpmailer->Host = $host;
            $phpmailer->Port = max(1, (int) self::opt('smtp_port', 587));
            $phpmailer->SMTPAuth = (bool) trim((string) self::opt('smtp_user'));
            $phpmailer->Username = trim((string) self::opt('smtp_user'));
            $phpmailer->Password = self::smtp_password();
            $security = self::opt('smtp_security', 'tls');
            $phpmailer->SMTPSecure = in_array($security, array('ssl', 'tls'), true) ? $security : '';
            $phpmailer->SMTPAutoTLS = 'none' !== $security;
            $phpmailer->Timeout = 20;
        }

        if (!empty(self::$context['message_id'])) {
            $phpmailer->MessageID = self::$context['message_id'];
        }
        if (!empty(self::$context['in_reply_to'])) {
            $phpmailer->addCustomHeader('In-Reply-To', self::$context['in_reply_to']);
        }
        if (!empty(self::$context['references'])) {
            $phpmailer->addCustomHeader('References', self::$context['references']);
        }
        if (!empty(self::$context['reply_to'])) {
            $phpmailer->clearReplyTos();
            $phpmailer->addReplyTo(
                self::$context['reply_to'],
                sanitize_text_field(self::opt('smtp_from_name', get_bloginfo('name')))
            );
        }

        foreach ((array) (self::$context['cc_recipients'] ?? array()) as $recipient) {
            $email = sanitize_email($recipient['email'] ?? '');
            if ($email) {
                $phpmailer->addCC($email, sanitize_text_field($recipient['name'] ?? ''));
            }
        }

        foreach ((array) (self::$context['inline_attachments'] ?? array()) as $attachment) {
            $path = (string) ($attachment['path'] ?? '');
            $cid = (string) ($attachment['cid'] ?? '');
            if (!$path || !$cid || !is_file($path)) {
                continue;
            }

            $phpmailer->addEmbeddedImage(
                $path,
                $cid,
                (string) ($attachment['name'] ?? basename($path)),
                'base64',
                (string) ($attachment['mime'] ?? '')
            );
        }

        $phpmailer->addCustomHeader('X-Guru-Support', '1');
        if (!empty(self::$context['alt_body'])) {
            $phpmailer->AltBody = self::$context['alt_body'];
        }
    }

    public static function test_smtp() {
        $host = trim((string) self::opt('smtp_host'));
        if (!$host) {
            return new WP_Error('smtp_config', __('SMTP is not configured.', 'guru-support-desk'));
        }

        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = $host;
            $mail->Port = max(1, (int) self::opt('smtp_port', 587));
            $mail->SMTPAuth = (bool) trim((string) self::opt('smtp_user'));
            $mail->Username = trim((string) self::opt('smtp_user'));
            $mail->Password = self::smtp_password();
            $security = self::opt('smtp_security', 'tls');
            $mail->SMTPSecure = in_array($security, array('ssl', 'tls'), true) ? $security : '';
            $mail->SMTPAutoTLS = 'none' !== $security;
            $mail->Timeout = 20;
            if (!$mail->smtpConnect()) {
                return new WP_Error('smtp_connect', __('Could not connect to SMTP.', 'guru-support-desk'));
            }
            $mail->smtpClose();
            return __('SMTP connected successfully.', 'guru-support-desk');
        } catch (Throwable $e) {
            return new WP_Error('smtp_connect', $e->getMessage());
        }
    }

    public static function send_test_email($to) {
        $to = sanitize_email($to);
        if (!$to) {
            return new WP_Error('email', __('Enter a valid test email address.', 'guru-support-desk'));
        }
        $ticket = (object) array(
            'id' => 0,
            'ticket_number' => 'GS-TEST',
            'subject' => __('Test Support Ticket', 'guru-support-desk'),
        );
        $body = '<p>' . esc_html__('Guru Support Desk successfully sent this test email using the configured outgoing mail settings.', 'guru-support-desk') . '</p>';
        return self::send_html(
            $to,
            __('Guru Support Desk SMTP Test', 'guru-support-desk'),
            self::customer_email_wrapper($ticket, $body, __('View Support Ticket', 'guru-support-desk')),
            array('notification' => true)
        );
    }

    public static function delete_ticket_server_mail($ticket_id) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if ('closed' !== $ticket->status && !$ticket->trashed_at) {
            Guru_Support_Desk_DB::update_ticket($ticket_id, array('imap_cleanup_pending' => 0));
            return true;
        }

        $messages = Guru_Support_Desk_DB::imap_messages_for_ticket($ticket_id);
        if (!$messages) {
            Guru_Support_Desk_DB::update_ticket($ticket_id, array('imap_cleanup_pending' => 0));
            Guru_Support_Desk_Log::info('imap_cleanup_no_messages', __('Ticket has no stored inbound IMAP references to remove.', 'guru-support-desk'), array('ticket_id' => (int) $ticket_id));
            return true;
        }

        $stream = self::connect_imap();
        if (is_wp_error($stream)) {
            Guru_Support_Desk_DB::update_ticket($ticket_id, array('imap_cleanup_pending' => 1));
            Guru_Support_Desk_Log::error('imap_cleanup_connect_failed', $stream->get_error_message(), array('ticket_id' => (int) $ticket_id));
            return $stream;
        }

        $message_ids = array();
        foreach ($messages as $message) {
            $id = self::normalize_message_id($message->message_id ?? '');
            if ($id) {
                $message_ids[$id] = true;
            }
        }

        $reference = self::mailbox_reference();
        $current_mailbox = self::mailbox_string();
        $mailboxes = @imap_getmailboxes($stream, $reference, '*');
        $failed = false;
        $targets = array();
        $removed = 0;
        $searched = 0;
        $errors = array();

        if (is_array($mailboxes)) {
            foreach ($mailboxes as $mailbox) {
                if (!empty($mailbox->name) && (!defined('LATT_NOSELECT') || !((int) $mailbox->attributes & LATT_NOSELECT))) {
                    $targets[] = (string) $mailbox->name;
                }
            }
        } else {
            $failed = true;
            $errors[] = 'Could not enumerate server folders.';
        }

        if (!in_array($current_mailbox, $targets, true)) {
            array_unshift($targets, $current_mailbox);
        }

        foreach (array_unique($targets) as $mailbox_name) {
            if (!@imap_reopen($stream, $mailbox_name)) {
                $failed = true;
                $errors[] = 'Could not open ' . self::display_mailbox_folder(self::mailbox_relative_folder($mailbox_name));
                continue;
            }

            $folder_deleted = false;
            $relative_folder = trim(self::mailbox_relative_folder($mailbox_name));
            $status = @imap_status($stream, $mailbox_name, SA_UIDVALIDITY);
            $current_uidvalidity = $status && !empty($status->uidvalidity) ? (int) $status->uidvalidity : 0;
            $configured_folder = trim((string) self::opt('imap_folder', 'INBOX'));
            $candidate_uids = array();

            // A stored UID is valid only in its original folder and UIDVALIDITY epoch.
            foreach ($messages as $message) {
                $uid = (int) $message->imap_uid;
                $stored_validity = (int) $message->imap_uidvalidity;
                $expected_folder = trim((string) $message->imap_folder) ?: $configured_folder;
                if ($uid && $stored_validity && $current_uidvalidity && $stored_validity === $current_uidvalidity && 0 === strcasecmp($expected_folder, $relative_folder) && @imap_msgno($stream, $uid)) {
                    $candidate_uids[$uid] = true;
                }
            }

            // Message-ID searches locate mail that was moved between folders since import.
            foreach (array_keys($message_ids) as $message_id) {
                $search_id = trim($message_id, '<>');
                $search_id = str_replace(array('"', "\r", "\n", "\\"), '', $search_id);
                if (!$search_id) {
                    continue;
                }
                $searched++;
                $matches = @imap_search($stream, 'HEADER Message-ID "' . $search_id . '"', SE_UID);
                if (is_array($matches)) {
                    foreach ($matches as $uid) {
                        $candidate_uids[(int) $uid] = true;
                    }
                }
            }

            foreach (array_keys($candidate_uids) as $uid) {
                $msgno = @imap_msgno($stream, $uid);
                if (!$msgno) {
                    continue;
                }
                // Verify a known Message-ID whenever possible before deleting.
                $header = @imap_headerinfo($stream, $msgno);
                $actual_id = $header ? self::normalize_message_id($header->message_id ?? '') : '';
                if ($actual_id && $message_ids && !isset($message_ids[$actual_id])) {
                    continue;
                }
                if (@imap_delete($stream, (string) $uid, FT_UID)) {
                    $folder_deleted = true;
                    $removed++;
                } else {
                    $failed = true;
                    $errors[] = 'Could not mark UID ' . $uid . ' deleted in ' . $relative_folder;
                }
            }

            if ($folder_deleted && !@imap_expunge($stream)) {
                $failed = true;
                $errors[] = 'Could not expunge ' . $relative_folder;
            }
        }

        @imap_close($stream);
        Guru_Support_Desk_DB::update_ticket($ticket_id, array('imap_cleanup_pending' => $failed ? 1 : 0));
        $context = array('ticket_id' => (int) $ticket_id, 'matched_deleted' => $removed, 'message_id_searches' => $searched, 'folders' => count($targets));
        if ($errors) {
            $context['errors'] = $errors;
        }
        if ($failed) {
            Guru_Support_Desk_Log::error('imap_cleanup_failed', __('One or more mailbox folders could not be fully cleaned; retry scheduled.', 'guru-support-desk'), $context);
            return new WP_Error('imap_delete', __('One or more mailbox folders could not be fully cleaned.', 'guru-support-desk'));
        }
        Guru_Support_Desk_Log::info('imap_cleanup_complete', __('Mailbox cleanup finished.', 'guru-support-desk'), $context);
        return true;
    }

    public static function retry_pending_cleanup() {
        $ids = Guru_Support_Desk_DB::pending_cleanup_ticket_ids(10);
        foreach ($ids as $ticket_id) {
            self::delete_ticket_server_mail((int) $ticket_id);
        }
    }
}
