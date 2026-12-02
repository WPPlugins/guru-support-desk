<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Guru_Support_Desk_Core {
    private static $instance = null;
    private static $cron_fallback_queued = false;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function asset_version($relative_path) {
        $path = GURU_SUPPORT_DESK_DIR . ltrim((string) $relative_path, '/');
        $modified = is_file($path) ? filemtime($path) : false;
        return $modified ? (string) $modified : GURU_SUPPORT_DESK_VERSION;
    }

    private function __construct() {
        Guru_Support_Desk_Log::bootstrap();
        Guru_Support_Desk_DB::maybe_upgrade();
        self::migrate_legacy_email_defaults();
        self::migrate_agent_permissions();

        add_filter('cron_schedules', array($this, 'cron_schedules'));
        add_action('guru_support_mail_cron', array('Guru_Support_Desk_Mail', 'cron'));
        add_action('guru_support_mail_catchup', array('Guru_Support_Desk_Mail', 'cron'));
        add_action('init', array(__CLASS__, 'ensure_cron'));
        add_action('init', array($this, 'maybe_add_woo_endpoint'));
        add_filter('woocommerce_account_menu_items', array($this, 'woo_menu_item'));
        add_action('woocommerce_account_guru-support-desk_endpoint', array($this, 'woo_endpoint'));
        add_action('woocommerce_account_guru-support_endpoint', array($this, 'woo_endpoint'));
        add_action('user_register', array($this, 'associate_registered_user'));
        add_action('profile_update', array($this, 'associate_registered_user'));
        add_action('deleted_user', array($this, 'handle_deleted_user'));
        add_action('wp_ajax_guru_support_inline_upload', array(__CLASS__, 'ajax_inline_upload'));
        add_action('wp_ajax_guru_support_inline_preview', array(__CLASS__, 'ajax_inline_preview'));

        Guru_Support_Desk_Admin::instance();
        Guru_Support_Desk_Frontend::instance();
    }

    private static function migrate_legacy_email_defaults() {
        if (get_option('guru_support_email_defaults_migrated', false)) {
            return;
        }

        $from_email = strtolower(trim((string) get_option('guru_support_smtp_from_email', '')));
        $admin_email = strtolower(trim((string) get_option('admin_email', '')));

        if ($from_email && $admin_email && $from_email === $admin_email) {
            update_option('guru_support_smtp_from_email', '', false);
        }

        update_option('guru_support_email_defaults_migrated', 1, false);
    }

    private static function migrate_agent_permissions() {
        if (get_option('guru_support_agent_permissions_migrated', false)) {
            return;
        }

        $agents = self::agent_ids();
        $main = (int) get_option('guru_support_main_agent', 0);

        if (!$main || !in_array($main, $agents, true)) {
            $main = $agents ? (int) $agents[0] : 0;
            if ($main) {
                update_option('guru_support_main_agent', $main, false);
            }
        }

        foreach ($agents as $agent_id) {
            if ((int) $agent_id === $main) {
                update_user_meta((int) $agent_id, 'guru_support_agent_role', 'main_agent');
                update_user_meta((int) $agent_id, 'guru_support_agent_view', 'all');
                continue;
            }

            $role = sanitize_key((string) get_user_meta((int) $agent_id, 'guru_support_agent_role', true));
            if (!in_array($role, array('manager', 'support_agent'), true)) {
                update_user_meta((int) $agent_id, 'guru_support_agent_role', 'support_agent');
            }

            $view = sanitize_key((string) get_user_meta((int) $agent_id, 'guru_support_agent_view', true));
            if (!in_array($view, array('', 'all', 'assigned'), true)) {
                delete_user_meta((int) $agent_id, 'guru_support_agent_view');
            }
        }

        update_option('guru_support_agent_permissions_migrated', 1, false);
    }

    public static function sanitize_font_family($value) {
        $value = trim(wp_strip_all_tags((string) $value));
        if ('' === $value || preg_match('/[;{}<>\\\\]/', $value)) {
            return '';
        }

        return trim((string) preg_replace('/[^\\p{L}\\p{N}\\s\'",._-]/u', '', $value));
    }

    public static function registered_font_families() {
        if (!function_exists('wp_get_global_settings')) {
            return array();
        }

        $settings = wp_get_global_settings();
        $families = $settings['typography']['fontFamilies'] ?? array();
        $found = array();

        $walk = static function ($items) use (&$walk, &$found) {
            if (!is_array($items)) {
                return;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                if (isset($item['slug'], $item['name'], $item['fontFamily'])) {
                    $slug = sanitize_title((string) $item['slug']);
                    $family = self::sanitize_font_family($item['fontFamily']);
                    if ($slug && $family) {
                        $found[$slug] = array(
                            'slug' => $slug,
                            'name' => sanitize_text_field($item['name']),
                            'family' => $family,
                        );
                    }
                    continue;
                }

                $walk($item);
            }
        };

        $walk($families);
        return array_values($found);
    }

    public static function site_body_font() {
        if (!function_exists('wp_get_global_styles')) {
            return '';
        }

        $family = wp_get_global_styles(
            array('typography', 'fontFamily'),
            array('transforms' => array('resolve-variables'))
        );

        return is_string($family) ? self::sanitize_font_family($family) : '';
    }

    public static function button_font_family($resolve_preset = false) {
        $mode = (string) get_option('guru_support_button_font', 'inherit');

        if ('custom' === $mode) {
            return self::sanitize_font_family(get_option('guru_support_button_font_custom', '')) ?: 'inherit';
        }

        if (0 === strpos($mode, 'preset:')) {
            $slug = sanitize_title(substr($mode, 7));
            if ($slug) {
                if ($resolve_preset) {
                    foreach (self::registered_font_families() as $font) {
                        if ($slug === $font['slug']) {
                            return $font['family'];
                        }
                    }
                    return 'inherit';
                }

                return 'var(--wp--preset--font-family--' . $slug . ', inherit)';
            }
        }

        if ($resolve_preset) {
            return self::site_body_font() ?: 'inherit';
        }

        return 'inherit';
    }

    public static function activate() {
        if (defined('GURU_SUPPORT_VERSION')) {
            wp_die(
                esc_html__('Deactivate the legacy Guru Support plugin before activating Guru Support Desk. Your existing tickets and settings will be preserved.', 'guru-support-desk'),
                esc_html__('Guru Support Desk activation', 'guru-support-desk'),
                array('back_link' => true)
            );
        }

        Guru_Support_Desk_DB::install();

        $defaults = array(
            'mail_enabled' => 0,
            'mail_interval' => 10,
            'logging_enabled' => 1,
            'needs_reply_hours' => 24,
            'urgent_hours' => 48,
            'support_page_id' => 0,
            'woo_my_account' => 1,
            'button_bg' => '#2271b1',
            'button_color' => '#ffffff',
            'button_hover_bg' => '#135e96',
            'button_hover_color' => '#ffffff',
            'button_font' => 'inherit',
            'button_font_custom' => '',
            'button_weight' => '600',
            'button_size' => '14',
            'button_pad_y' => '10',
            'button_pad_x' => '18',
            'button_radius' => '4',
            'button_border_width' => '0',
            'button_border_color' => '#2271b1',
            'attention_bg' => '#fffaf0',
            'attention_text' => '#92400e',
            'urgent_bg' => '#fff1f2',
            'urgent_text' => '#991b1b',
            'email_header' => '',
            'email_footer' => '',
            'imap_host' => '',
            'imap_port' => '993',
            'imap_security' => 'ssl',
            'imap_user' => '',
            'imap_pass' => '',
            'imap_folder' => 'INBOX',
            'imap_last_uid' => 0,
            'imap_uidvalidity' => 0,
            'imap_spam_checkpoints' => array(),
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_security' => 'tls',
            'smtp_user' => '',
            'smtp_pass' => '',
            'smtp_from_name' => get_bloginfo('name'),
            'smtp_from_email' => '',
            'last_mail_check' => '',
            'last_mail_received' => '',
            'last_mail_sent' => '',
            'last_mail_error' => '',
        );

        foreach ($defaults as $key => $value) {
            if (false === get_option('guru_support_' . $key, false)) {
                add_option('guru_support_' . $key, $value, '', false);
            }
        }

        $admin_role = get_role('administrator');
        if ($admin_role) {
            foreach (self::capabilities() as $cap) {
                $admin_role->add_cap($cap);
            }
        }

        $agents = self::agent_ids();
        foreach ($agents as $agent_id) {
            self::grant_agent_caps($agent_id);
        }

        if (!$agents) {
            $current = get_current_user_id();
            if (!$current) {
                $admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ids'));
                $current = $admins ? (int) $admins[0] : 0;
            }

            if ($current) {
                update_user_meta($current, 'guru_support_agent', 1);
                update_user_meta($current, 'guru_support_agent_role', 'main_agent');
                update_user_meta($current, 'guru_support_agent_view', 'all');
                update_option('guru_support_main_agent', $current, false);
                self::grant_agent_caps($current);
            }
        } elseif (!(int) get_option('guru_support_main_agent', 0)) {
            update_option('guru_support_main_agent', (int) $agents[0], false);
            update_user_meta((int) $agents[0], 'guru_support_agent_role', 'main_agent');
            update_user_meta((int) $agents[0], 'guru_support_agent_view', 'all');
        }

        self::ensure_storage();
        self::instance();
        self::reschedule_cron();
        add_rewrite_endpoint('guru-support-desk', EP_ROOT | EP_PAGES);
        add_rewrite_endpoint('guru-support', EP_ROOT | EP_PAGES);
        flush_rewrite_rules();

        $user_id = get_current_user_id();
        if ($user_id && self::setup_is_incomplete()) {
            update_user_meta($user_id, 'guru_support_first_run_redirect', 1);
        }
    }

    public static function setup_is_unconfigured() {
        $support_page = (int) get_option('guru_support_support_page_id', 0);
        $has_support_page = $support_page > 0 && 'publish' === get_post_status($support_page);
        $imap_host = trim((string) get_option('guru_support_imap_host', ''));
        $imap_user = trim((string) get_option('guru_support_imap_user', ''));
        $smtp_host = trim((string) get_option('guru_support_smtp_host', ''));

        return !$has_support_page && !$imap_host && !$imap_user && !$smtp_host;
    }

    public static function setup_status() {
        $support_page = (int) get_option('guru_support_support_page_id', 0);
        $main_agent = self::main_agent_id();
        $imap_host = trim((string) get_option('guru_support_imap_host', ''));
        $imap_user = trim((string) get_option('guru_support_imap_user', ''));
        $imap_password = defined('GURU_SUPPORT_DESK_IMAP_PASSWORD')
            ? (string) GURU_SUPPORT_DESK_IMAP_PASSWORD
            : (defined('GURU_SUPPORT_IMAP_PASSWORD') ? (string) GURU_SUPPORT_IMAP_PASSWORD : (string) get_option('guru_support_imap_pass', ''));
        $smtp_host = trim((string) get_option('guru_support_smtp_host', ''));
        $mail_enabled = (bool) get_option('guru_support_mail_enabled', 0);

        return array(
            'unconfigured' => self::setup_is_unconfigured(),
            'support_page' => $support_page > 0 && 'publish' === get_post_status($support_page),
            'main_agent' => $main_agent > 0 && (bool) get_userdata($main_agent),
            'imap_extension' => function_exists('imap_open'),
            'imap' => (bool) ($imap_host && $imap_user && trim($imap_password)),
            'mail_enabled' => $mail_enabled,
            'smtp' => (bool) $smtp_host,
        );
    }

    public static function setup_is_incomplete() {
        $status = self::setup_status();

        return !$status['support_page']
            || !$status['main_agent']
            || (!$status['imap_extension'] && ($status['imap'] || $status['mail_enabled']))
            || ($status['mail_enabled'] && !$status['imap']);
    }

    public static function maybe_first_run_redirect() {
        if (
            wp_doing_ajax()
            || !is_admin()
            || !current_user_can('guru_support_manage_settings')
        ) {
            return;
        }

        $user_id = get_current_user_id();
        if (!self::setup_is_incomplete()) {
            delete_user_meta($user_id, 'guru_support_first_run_redirect');
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameter.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameter.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $activation_redirect = (bool) get_user_meta($user_id, 'guru_support_first_run_redirect', true);
        $dashboard_request = 'guru-support-desk' === $page && '' === $tab;

        if (!$activation_redirect && !$dashboard_request) {
            return;
        }

        if ($activation_redirect) {
            delete_user_meta($user_id, 'guru_support_first_run_redirect');
        }

        wp_safe_redirect(admin_url('admin.php?page=guru-support-desk&tab=settings&section=general&setup=required'));
        exit;
    }

    public static function deactivate() {
        wp_clear_scheduled_hook('guru_support_mail_cron');
        wp_clear_scheduled_hook('guru_support_mail_catchup');
        flush_rewrite_rules();
    }

    public static function capabilities() {
        return array(
            'guru_support_access',
            'guru_support_manage_tickets',
            'guru_support_manage_settings',
            'guru_support_delete_tickets',
        );
    }

    public static function grant_agent_caps($user_id) {
        $user = get_user_by('id', (int) $user_id);
        if (!$user) {
            return;
        }
        $user->add_cap('guru_support_access');
        $user->add_cap('guru_support_manage_tickets');
    }

    public static function revoke_agent_caps($user_id) {
        $user = get_user_by('id', (int) $user_id);
        if (!$user) {
            return;
        }
        $user->remove_cap('guru_support_access');
        $user->remove_cap('guru_support_manage_tickets');
    }

    public static function is_agent($user_id) {
        return (bool) get_user_meta((int) $user_id, 'guru_support_agent', true);
    }

    public static function agent_ids() {
        return array_map('intval', get_users(array(
            'meta_key' => 'guru_support_agent',
            'meta_value' => '1',
            'fields' => 'ids',
        )));
    }

    public static function agent_role($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id || !self::is_agent($user_id)) {
            return '';
        }

        if ($user_id === self::main_agent_id()) {
            return 'main_agent';
        }

        $role = sanitize_key((string) get_user_meta($user_id, 'guru_support_agent_role', true));
        return 'manager' === $role ? 'manager' : 'support_agent';
    }

    public static function agent_role_label($role) {
        $labels = array(
            'main_agent' => __('Main Agent', 'guru-support-desk'),
            'manager' => __('Manager', 'guru-support-desk'),
            'support_agent' => __('Support Agent', 'guru-support-desk'),
        );

        return $labels[$role] ?? $labels['support_agent'];
    }

    public static function agent_view($user_id) {
        $role = self::agent_role($user_id);
        if (in_array($role, array('main_agent', 'manager'), true)) {
            return 'all';
        }

        return 'assigned' === sanitize_key((string) get_user_meta((int) $user_id, 'guru_support_agent_view', true))
            ? 'assigned'
            : 'all';
    }

    public static function agent_view_label($view) {
        return 'assigned' === $view
            ? __('Only Assigned Tickets', 'guru-support-desk')
            : __('All Tickets', 'guru-support-desk');
    }

    public static function agent_ticket_scope($user_id) {
        $user_id = (int) $user_id;
        return self::is_agent($user_id) && 'assigned' === self::agent_view($user_id) ? $user_id : 0;
    }

    public static function set_agent_view($user_id, $view) {
        $user_id = (int) $user_id;
        $view = sanitize_key((string) $view);

        if (!$user_id || !self::is_agent($user_id)) {
            return new WP_Error('invalid_agent', __('Invalid Support Agent.', 'guru-support-desk'));
        }

        if ('support_agent' !== self::agent_role($user_id)) {
            update_user_meta($user_id, 'guru_support_agent_view', 'all');
            return 'all';
        }

        if (!in_array($view, array('all', 'assigned'), true)) {
            return new WP_Error('invalid_agent_view', __('Invalid Agent View.', 'guru-support-desk'));
        }

        if ('all' === $view) {
            delete_user_meta($user_id, 'guru_support_agent_view');
        } else {
            update_user_meta($user_id, 'guru_support_agent_view', 'assigned');
        }

        return $view;
    }

    public static function set_agent_role($user_id, $role) {
        $user_id = (int) $user_id;
        $role = sanitize_key((string) $role);

        if (!$user_id || !self::is_agent($user_id)) {
            return new WP_Error('invalid_agent', __('Invalid Support Agent.', 'guru-support-desk'));
        }

        if (!in_array($role, array('main_agent', 'manager', 'support_agent'), true)) {
            return new WP_Error('invalid_agent_role', __('Invalid Support Agent role.', 'guru-support-desk'));
        }

        $current_main = self::main_agent_id();
        if ($user_id === $current_main && 'main_agent' !== $role) {
            return new WP_Error('main_agent_required', __('Choose another Main Agent before changing this agent role.', 'guru-support-desk'));
        }

        $previous_main = 0;
        if ('main_agent' === $role) {
            if ($current_main && $current_main !== $user_id) {
                $previous_main = $current_main;
                update_user_meta($previous_main, 'guru_support_agent_role', 'manager');
                update_user_meta($previous_main, 'guru_support_agent_view', 'all');
            }

            update_option('guru_support_main_agent', $user_id, false);
            update_user_meta($user_id, 'guru_support_agent_role', 'main_agent');
            update_user_meta($user_id, 'guru_support_agent_view', 'all');
        } else {
            update_user_meta($user_id, 'guru_support_agent_role', $role);
            if ('manager' === $role) {
                update_user_meta($user_id, 'guru_support_agent_view', 'all');
            }
        }

        return array(
            'role' => $role,
            'previous_main' => $previous_main,
        );
    }

    public static function main_agent_id() {
        $main = (int) get_option('guru_support_main_agent', 0);
        if ($main && self::is_agent($main) && get_user_by('id', $main)) {
            if ('main_agent' !== get_user_meta($main, 'guru_support_agent_role', true)) {
                update_user_meta($main, 'guru_support_agent_role', 'main_agent');
            }
            update_user_meta($main, 'guru_support_agent_view', 'all');
            return $main;
        }

        $agents = self::agent_ids();
        if ($agents) {
            $main = (int) $agents[0];
            update_option('guru_support_main_agent', $main, false);
            update_user_meta($main, 'guru_support_agent_role', 'main_agent');
            update_user_meta($main, 'guru_support_agent_view', 'all');
            return $main;
        }

        $admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ids'));
        if ($admins) {
            $main = (int) $admins[0];
            update_user_meta($main, 'guru_support_agent', 1);
            update_user_meta($main, 'guru_support_agent_role', 'main_agent');
            update_user_meta($main, 'guru_support_agent_view', 'all');
            update_option('guru_support_main_agent', $main, false);
            self::grant_agent_caps($main);
            return $main;
        }

        return 0;
    }

    public static function can_agent_access_ticket($ticket, $user_id, $frontend = true) {
        $user_id = (int) $user_id;
        if (!$ticket || !$user_id) {
            return false;
        }

        if (!$frontend && user_can($user_id, 'manage_options')) {
            return true;
        }

        if (!self::is_agent($user_id)) {
            return false;
        }

        $scope = self::agent_ticket_scope($user_id);
        return !$scope || (int) $ticket->agent_user_id === $user_id;
    }

    public static function can_reassign_tickets($user_id, $frontend = true) {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return false;
        }

        if (!$frontend) {
            return user_can($user_id, 'manage_options');
        }

        if (!self::is_agent($user_id)) {
            return false;
        }

        return in_array(self::agent_role($user_id), array('main_agent', 'manager'), true);
    }

    public static function resolve_agent($customer_user_id = 0) {
        if ($customer_user_id) {
            $preferred = (int) get_user_meta((int) $customer_user_id, 'guru_support_default_agent', true);
            if ($preferred && self::is_agent($preferred) && get_user_by('id', $preferred)) {
                return $preferred;
            }
        }
        return self::main_agent_id();
    }

    public static function remove_agent($agent_id, $destination_id = 0) {
        $agent_id = (int) $agent_id;
        $main = self::main_agent_id();

        if (!$agent_id || $agent_id === $main) {
            return new WP_Error('main_agent', __('Choose a different Main Agent before removing this agent.', 'guru-support-desk'));
        }

        $destination_id = (int) $destination_id;
        if (!$destination_id) {
            $destination_id = $main;
        }

        if (
            !$destination_id ||
            $destination_id === $agent_id ||
            !self::is_agent($destination_id) ||
            !get_user_by('id', $destination_id)
        ) {
            return new WP_Error('invalid_reassignment_agent', __('Choose a valid enabled Support Agent for ticket reassignment.', 'guru-support-desk'));
        }

        Guru_Support_Desk_DB::reassign_agent_tickets($agent_id, $destination_id);

        $customer_ids = get_users(array(
            'fields' => 'ids',
            'meta_key' => 'guru_support_default_agent',
            'meta_value' => (string) $agent_id,
        ));
        foreach ($customer_ids as $customer_id) {
            update_user_meta((int) $customer_id, 'guru_support_default_agent', $destination_id);
        }

        delete_user_meta($agent_id, 'guru_support_agent');
        delete_user_meta($agent_id, 'guru_support_agent_role');
        delete_user_meta($agent_id, 'guru_support_agent_view');
        self::revoke_agent_caps($agent_id);

        return true;
    }

    public function cron_schedules($schedules) {
        $minutes = max(1, min(1440, (int) get_option('guru_support_mail_interval', 10)));
        $schedules['guru_support_interval'] = array(
            'interval' => $minutes * MINUTE_IN_SECONDS,
            /* translators: %d: Mailbox polling interval in minutes. */
            'display' => sprintf(__('Every %d minutes', 'guru-support-desk'), $minutes),
        );
        return $schedules;
    }

    private static function cron_interval_seconds() {
        return max(1, min(1440, (int) get_option('guru_support_mail_interval', 10))) * MINUTE_IN_SECONDS;
    }

    private static function cron_option_timestamp($key) {
        $value = get_option($key);
        return $value ? (int) strtotime($value . ' UTC') : 0;
    }

    public static function cron_health() {
        $enabled = (bool) get_option('guru_support_mail_enabled', 0);
        $interval = self::cron_interval_seconds();
        $now = time();
        $next = $enabled ? wp_next_scheduled('guru_support_mail_cron') : false;
        $catchup = $enabled ? wp_next_scheduled('guru_support_mail_catchup') : false;
        $last_start = self::cron_option_timestamp('guru_support_last_mail_cron_started');
        $last_complete = self::cron_option_timestamp('guru_support_last_mail_cron_completed');
        $enabled_since = self::cron_option_timestamp('guru_support_mail_enabled_since');
        $grace = max(MINUTE_IN_SECONDS, min(5 * MINUTE_IN_SECONDS, (int) ceil($interval / 2)));
        $overdue = $next && (int) $next < ($now - $grace);
        $catchup_overdue = $catchup && (int) $catchup < ($now - MINUTE_IN_SECONDS);
        $stuck = $last_start && $last_start > $last_complete && $last_start < ($now - 5 * MINUTE_IN_SECONDS);
        $heartbeat_reference = max($last_start, $last_complete, $enabled_since);
        $heartbeat_limit = max(5 * MINUTE_IN_SECONDS, $interval + $grace);
        $stale = $enabled && $heartbeat_reference && $heartbeat_reference < ($now - $heartbeat_limit);

        if (!$enabled) {
            $status = 'paused';
            $label = __('Paused', 'guru-support-desk');
        } elseif ($stuck) {
            $status = 'stuck';
            $label = __('Previous run stalled, recovering', 'guru-support-desk');
        } elseif (!$next) {
            $status = 'missing';
            $label = __('Repair needed', 'guru-support-desk');
        } elseif ($overdue) {
            $status = 'overdue';
            $label = __('Overdue, repairing', 'guru-support-desk');
        } elseif ($catchup_overdue) {
            $status = 'catchup_overdue';
            $label = __('Catch-up run overdue, recovering', 'guru-support-desk');
        } elseif ($stale) {
            $status = 'stale';
            $label = __('No recent polling heartbeat, recovering', 'guru-support-desk');
        } else {
            $status = 'healthy';
            $label = __('Healthy', 'guru-support-desk');
        }

        return array(
            'enabled' => $enabled,
            'status' => $status,
            'label' => $label,
            'next' => $next ? (int) $next : 0,
            'catchup' => $catchup ? (int) $catchup : 0,
            'last_start' => $last_start,
            'last_complete' => $last_complete,
            'enabled_since' => $enabled_since,
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
        );
    }

    private static function queue_cron_fallback($reason) {
        if (self::$cron_fallback_queued || get_transient('guru_support_cron_fallback_guard')) {
            return;
        }

        self::$cron_fallback_queued = true;
        set_transient('guru_support_cron_fallback_guard', 1, MINUTE_IN_SECONDS);
        update_option('guru_support_last_cron_repair', Guru_Support_Desk_DB::now(), false);
        update_option('guru_support_last_cron_repair_action', sanitize_text_field($reason), false);
        Guru_Support_Desk_Log::warning('cron_fallback_queued', $reason);
        add_action('shutdown', array(__CLASS__, 'run_cron_fallback'), 1);
    }

    public static function run_cron_fallback() {
        if (!get_option('guru_support_mail_enabled', 0)) {
            return;
        }

        update_option('guru_support_last_cron_repair_action', __('Direct polling fallback executed', 'guru-support-desk'), false);
        Guru_Support_Desk_Log::info('cron_fallback_run', __('Direct polling fallback started.', 'guru-support-desk'));
        Guru_Support_Desk_Mail::cron();
    }

    public static function ensure_cron() {
        if (!get_option('guru_support_mail_enabled', 0)) {
            return;
        }

        if (
            !get_option('guru_support_mail_enabled_since')
            && !get_option('guru_support_last_mail_cron_started')
            && !get_option('guru_support_last_mail_cron_completed')
        ) {
            update_option('guru_support_mail_enabled_since', Guru_Support_Desk_DB::now(), false);
        }

        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return;
        }

        $health = self::cron_health();
        if ('healthy' === $health['status'] || 'paused' === $health['status']) {
            return;
        }

        if ('stuck' === $health['status']) {
            self::queue_cron_fallback(__('Previous polling run did not complete', 'guru-support-desk'));
            return;
        }

        if ('catchup_overdue' === $health['status']) {
            wp_clear_scheduled_hook('guru_support_mail_catchup');
            self::queue_cron_fallback(__('Mailbox catch-up event was overdue, direct polling fallback queued', 'guru-support-desk'));
            return;
        }

        if ('stale' === $health['status']) {
            wp_clear_scheduled_hook('guru_support_mail_cron');
            wp_schedule_event(time() + self::cron_interval_seconds(), 'guru_support_interval', 'guru_support_mail_cron');
            self::queue_cron_fallback(__('No recent polling heartbeat, direct polling fallback queued', 'guru-support-desk'));
            return;
        }

        if ('missing' === $health['status']) {
            $scheduled = wp_schedule_event(time(), 'guru_support_interval', 'guru_support_mail_cron', array(), true);
            if (is_wp_error($scheduled) || !$scheduled) {
                $message = is_wp_error($scheduled)
                    ? $scheduled->get_error_message()
                    : __('WordPress did not schedule the mail cron event.', 'guru-support-desk');
                Guru_Support_Desk_Log::error('cron_schedule_failed', $message);
                wp_clear_scheduled_hook('guru_support_mail_cron');
                wp_schedule_event(time() + self::cron_interval_seconds(), 'guru_support_interval', 'guru_support_mail_cron');
                self::queue_cron_fallback(__('Missing cron event could not be started normally', 'guru-support-desk'));
                return;
            }
            update_option('guru_support_last_cron_repair', Guru_Support_Desk_DB::now(), false);
            update_option('guru_support_last_cron_repair_action', __('Missing cron event recreated', 'guru-support-desk'), false);
            Guru_Support_Desk_Log::warning('cron_recreated', __('Missing mail cron event was recreated.', 'guru-support-desk'));
        }

        if (function_exists('spawn_cron') && spawn_cron(time())) {
            update_option('guru_support_last_cron_repair', Guru_Support_Desk_DB::now(), false);
            update_option('guru_support_last_cron_repair_action', __('WP-Cron spawn requested', 'guru-support-desk'), false);
            Guru_Support_Desk_Log::info('cron_spawn_requested', __('WordPress cron spawn was requested.', 'guru-support-desk'));
            return;
        }

        wp_clear_scheduled_hook('guru_support_mail_cron');
        wp_schedule_event(time() + self::cron_interval_seconds(), 'guru_support_interval', 'guru_support_mail_cron');
        self::queue_cron_fallback(__('WP-Cron did not start, direct polling fallback queued', 'guru-support-desk'));
    }

    public static function reschedule_cron() {
        wp_clear_scheduled_hook('guru_support_mail_cron');
        wp_clear_scheduled_hook('guru_support_mail_catchup');
        self::ensure_cron();
    }

    public static function storage_dir() {
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return '';
        }

        return trailingslashit(untrailingslashit($uploads['basedir'])) . 'guru-support-desk/private';
    }

    private static function path_within_root($path, $root) {
        $path = wp_normalize_path((string) $path);
        $root = trailingslashit(wp_normalize_path((string) $root));

        return $path && $root && 0 === strpos($path, $root);
    }

    // Read-only compatibility for attachments created by pre-directory-compliance builds.
    private static function legacy_attachment_path($attachment, $path) {
        if (!$attachment || !$path) {
            return false;
        }

        $needle = '/guru-support-private/ticket-' . (int) $attachment->ticket_id
            . '/message-' . (int) $attachment->message_row_id . '/';

        return false !== strpos(wp_normalize_path((string) $path), $needle);
    }

    private static function private_storage_filename($name) {
        $extension = strtolower((string) pathinfo((string) $name, PATHINFO_EXTENSION));
        $filename = strtolower(wp_generate_password(32, false, false));

        return $extension ? $filename . '.' . sanitize_key($extension) : $filename;
    }

    public static function ensure_storage() {
        $dir = self::storage_dir();
        if (!$dir || !wp_mkdir_p($dir)) {
            return false;
        }

        $files = array(
            '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
            'index.html' => '',
        );
        foreach ($files as $name => $contents) {
            $path = trailingslashit($dir) . $name;
            if (!file_exists($path) && false === @file_put_contents($path, $contents)) {
                return false;
            }
        }

        return is_dir($dir) && wp_is_writable($dir);
    }

    public static function attachment_file_path($attachment, $migrate = true) {
        if (!$attachment || empty($attachment->stored_path)) {
            return '';
        }

        $path = realpath((string) $attachment->stored_path);
        if (!$path || !is_file($path)) {
            return '';
        }

        if (self::ensure_storage()) {
            $root = realpath(self::storage_dir());
            if ($root && self::path_within_root($path, $root)) {
                return $path;
            }
        }

        if (!self::legacy_attachment_path($attachment, $path)) {
            return '';
        }

        if (!$migrate || !self::ensure_storage()) {
            return $path;
        }

        $target_dir = trailingslashit(self::storage_dir())
            . 'ticket-' . (int) $attachment->ticket_id
            . '/message-' . (int) $attachment->message_row_id;

        if (!wp_mkdir_p($target_dir)) {
            return $path;
        }

        $source_name = !empty($attachment->original_name)
            ? (string) $attachment->original_name
            : basename($path);

        if (is_wp_error(self::allowed_attachment($source_name, $path))) {
            return $path;
        }

        $destination = trailingslashit($target_dir)
            . wp_unique_filename($target_dir, self::private_storage_filename($source_name));

        if (!@copy($path, $destination)) {
            return $path;
        }

        $size = is_file($destination) ? (int) filesize($destination) : 0;
        if (!Guru_Support_Desk_DB::update_attachment_path((int) $attachment->id, $destination, $size)) {
            wp_delete_file($destination);
            return $path;
        }

        return realpath($destination) ?: $destination;
    }

    public static function delete_attachment_file($attachment) {
        if (!$attachment || empty($attachment->stored_path) || !self::ensure_storage()) {
            return;
        }

        $path = realpath((string) $attachment->stored_path);
        $root = realpath(self::storage_dir());

        if ($path && $root && self::path_within_root($path, $root) && is_file($path)) {
            wp_delete_file($path);
        }
    }

    private static function attachment_mimes() {
        return array(
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'rtf' => 'application/rtf',
            'ics' => 'text/calendar',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        );
    }

    public static function allowed_attachment($name, $tmp_path = '') {
        $name = sanitize_file_name($name);
        $allowed = self::attachment_mimes();
        $check = wp_check_filetype_and_ext($tmp_path, $name, $allowed);
        $fallback = wp_check_filetype($name, $allowed);
        $type = !empty($check['type']) ? $check['type'] : ($fallback['type'] ?? '');

        if (!$type || !in_array($type, $allowed, true)) {
            return new WP_Error(
                'attachment_type',
                __('That file type is not allowed. Use an image, PDF, ZIP, TXT, CSV, RTF, ICS, DOCX, XLSX, or PPTX file.', 'guru-support-desk')
            );
        }

        // Reject files renamed to .zip that do not have a ZIP container signature.
        if ('application/zip' === $type && $tmp_path && is_file($tmp_path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only four bytes from the local file. WP_Filesystem reads the entire attachment.
            $signature = @file_get_contents($tmp_path, false, null, 0, 4);
            if (!in_array($signature, array("PK\x03\x04", "PK\x05\x06", "PK\x07\x08"), true)) {
                return new WP_Error('attachment_type', __('That file is not a valid ZIP archive.', 'guru-support-desk'));
            }
        }

        return $type;
    }

    public static function store_attachment($ticket_id, $message_row_id, $name, $contents = null, $source_path = '', $cid = '') {
        if (!self::ensure_storage()) {
            return new WP_Error('storage', __('Guru Support Desk attachment storage is not writable.', 'guru-support-desk'));
        }

        $name = sanitize_file_name($name);
        if (!$name) {
            $name = 'attachment';
        }

        $ticket_dir = trailingslashit(self::storage_dir()) . 'ticket-' . (int) $ticket_id . '/message-' . (int) $message_row_id;
        if (!wp_mkdir_p($ticket_dir)) {
            return new WP_Error('storage', __('Could not create the private attachment folder.', 'guru-support-desk'));
        }

        $tmp_for_check = $source_path;
        if (!$tmp_for_check && null !== $contents) {
            $tmp_for_check = wp_tempnam($name);
            if (!$tmp_for_check || false === file_put_contents($tmp_for_check, $contents)) {
                return new WP_Error('storage', __('Could not validate the attachment.', 'guru-support-desk'));
            }
        }

        $mime = self::allowed_attachment($name, $tmp_for_check);
        if (is_wp_error($mime)) {
            if (!$source_path && $tmp_for_check && file_exists($tmp_for_check)) {
                wp_delete_file($tmp_for_check);
            }
            return $mime;
        }

        $filename = wp_unique_filename($ticket_dir, self::private_storage_filename($name));
        $destination = trailingslashit($ticket_dir) . $filename;
        $ok = false;

        if ($source_path) {
            $ok = @copy($source_path, $destination);
        } else {
            $ok = false !== @file_put_contents($destination, $contents);
            if ($tmp_for_check && file_exists($tmp_for_check)) {
                wp_delete_file($tmp_for_check);
            }
        }

        if (!$ok) {
            return new WP_Error('storage', __('Could not save the attachment.', 'guru-support-desk'));
        }

        $attachment_id = Guru_Support_Desk_DB::add_attachment(array(
            'ticket_id' => (int) $ticket_id,
            'message_row_id' => (int) $message_row_id,
            'original_name' => $name,
            'stored_path' => $destination,
            'mime_type' => $mime,
            'file_size' => filesize($destination),
            'cid' => $cid ? trim($cid, '<>') : null,
        ));

        if (is_wp_error($attachment_id)) {
            wp_delete_file($destination);
            return $attachment_id;
        }

        return Guru_Support_Desk_DB::get_attachment($attachment_id);
    }

    private static function handle_private_upload($file, $target_dir, $mimes = null) {
        if (!wp_mkdir_p($target_dir)) {
            return new WP_Error('storage', __('Could not create the private attachment folder.', 'guru-support-desk'));
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        $filter = static function ($uploads) use ($target_dir) {
            $uploads['path'] = $target_dir;
            $uploads['basedir'] = $target_dir;
            $uploads['subdir'] = '';
            $uploads['url'] = '';
            $uploads['baseurl'] = '';
            $uploads['error'] = false;
            return $uploads;
        };

        add_filter('upload_dir', $filter, 999);
        $overrides = array('test_form' => false);
        if (is_array($mimes)) {
            $overrides['mimes'] = $mimes;
        }
        $handled = wp_handle_upload($file, $overrides);
        remove_filter('upload_dir', $filter, 999);

        if (!is_array($handled) || !empty($handled['error']) || empty($handled['file'])) {
            $message = is_array($handled) && !empty($handled['error'])
                ? sanitize_text_field($handled['error'])
                : __('The file could not be uploaded.', 'guru-support-desk');
            return new WP_Error('upload', $message);
        }

        return $handled;
    }

    public static function validate_uploaded_files($field = 'attachments') {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload helpers are called only after nonce checks; native upload metadata is validated field-by-field.
        if (empty($_FILES[$field]) || empty($_FILES[$field]['name'])) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller verifies the nonce; native upload metadata is validated field-by-field before use.
        $files = $_FILES[$field];
        $names = is_array($files['name']) ? $files['name'] : array($files['name']);

        foreach ($names as $i => $name) {
            $error = is_array($files['error']) ? (int) $files['error'][$i] : (int) $files['error'];
            if (UPLOAD_ERR_NO_FILE === $error) {
                continue;
            }
            if (UPLOAD_ERR_OK !== $error) {
                return new WP_Error('upload', __('One attachment could not be uploaded.', 'guru-support-desk'));
            }

            $tmp = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
            $size = is_array($files['size']) ? (int) $files['size'][$i] : (int) $files['size'];
            if ($size > wp_max_upload_size()) {
                return new WP_Error('upload_size', __('An attachment exceeds the site upload limit.', 'guru-support-desk'));
            }

            $allowed = self::allowed_attachment($name, $tmp);
            if (is_wp_error($allowed)) {
                return $allowed;
            }
        }

        return true;
    }

    public static function store_uploaded_files($ticket_id, $message_row_id, $field = 'attachments') {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload helpers are called only after nonce checks; native upload metadata is validated field-by-field.
        if (empty($_FILES[$field]) || empty($_FILES[$field]['name'])) {
            return array();
        }

        if (!self::ensure_storage()) {
            return array(new WP_Error('storage', __('Guru Support Desk attachment storage is not writable.', 'guru-support-desk')));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller verifies the nonce; native upload metadata is validated field-by-field before use.
        $files = $_FILES[$field];
        $stored = array();
        $names = is_array($files['name']) ? $files['name'] : array($files['name']);
        $target_dir = trailingslashit(self::storage_dir()) . 'ticket-' . (int) $ticket_id . '/message-' . (int) $message_row_id;

        foreach ($names as $i => $name) {
            $file = array(
                'name' => is_array($files['name']) ? $files['name'][$i] : $files['name'],
                'type' => is_array($files['type']) ? $files['type'][$i] : $files['type'],
                'tmp_name' => is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'],
                'error' => is_array($files['error']) ? (int) $files['error'][$i] : (int) $files['error'],
                'size' => is_array($files['size']) ? (int) $files['size'][$i] : (int) $files['size'],
            );

            if (UPLOAD_ERR_NO_FILE === $file['error']) {
                continue;
            }
            if (UPLOAD_ERR_OK !== $file['error']) {
                $stored[] = new WP_Error('upload', __('One attachment could not be uploaded.', 'guru-support-desk'));
                continue;
            }
            if ($file['size'] > wp_max_upload_size()) {
                $stored[] = new WP_Error('upload_size', __('An attachment exceeds the site upload limit.', 'guru-support-desk'));
                continue;
            }

            $original_name = sanitize_file_name((string) $file['name']);
            $mime = self::allowed_attachment($original_name, (string) $file['tmp_name']);
            if (is_wp_error($mime)) {
                $stored[] = $mime;
                continue;
            }

            $file['name'] = self::private_storage_filename($original_name);
            $handled = self::handle_private_upload($file, $target_dir, self::attachment_mimes());
            if (is_wp_error($handled)) {
                $stored[] = $handled;
                continue;
            }

            $attachment_id = Guru_Support_Desk_DB::add_attachment(array(
                'ticket_id' => (int) $ticket_id,
                'message_row_id' => (int) $message_row_id,
                'original_name' => $original_name ?: 'attachment',
                'stored_path' => $handled['file'],
                'mime_type' => sanitize_mime_type((string) ($handled['type'] ?? $mime)),
                'file_size' => file_exists($handled['file']) ? filesize($handled['file']) : 0,
                'cid' => null,
            ));

            if (is_wp_error($attachment_id)) {
                if (is_file($handled['file'])) {
                    wp_delete_file($handled['file']);
                }
                $stored[] = $attachment_id;
                continue;
            }

            $stored[] = Guru_Support_Desk_DB::get_attachment($attachment_id);
        }

        return $stored;
    }

    private static function inline_transient_key($token) {
        return 'guru_support_inline_' . md5((string) $token);
    }

    public static function create_inline_token() {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return '';
        }

        $token = wp_generate_password(32, false, false);
        set_transient(self::inline_transient_key($token), array(
            'user_id' => (int) $user_id,
            'files' => array(),
            'created' => time(),
        ), 2 * HOUR_IN_SECONDS);

        return $token;
    }

    private static function inline_upload_data($token) {
        $token = sanitize_text_field((string) $token);
        if (!$token) {
            return false;
        }

        $data = get_transient(self::inline_transient_key($token));
        if (!is_array($data) || empty($data['user_id']) || (int) $data['user_id'] !== get_current_user_id()) {
            return false;
        }

        return $data;
    }

    private static function inline_context_allowed($ticket_id = 0, $frontend_agent = false) {
        $ticket_id = (int) $ticket_id;

        if (current_user_can('guru_support_manage_tickets')) {
            if (!$ticket_id) {
                return true;
            }

            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            return $ticket && !$ticket->trashed_at && self::can_agent_access_ticket(
                $ticket,
                get_current_user_id(),
                (bool) $frontend_agent || !current_user_can('manage_options')
            );
        }

        if (!is_user_logged_in()) {
            return false;
        }

        if (!$ticket_id) {
            return true;
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        return $ticket && !$ticket->trashed_at && (int) $ticket->customer_user_id === get_current_user_id();
    }

    private static function inline_temp_dir($token) {
        return trailingslashit(self::storage_dir()) . 'inline-temp/' . sanitize_file_name((string) $token);
    }

    public static function message_has_content($html) {
        $html = (string) $html;
        if (trim(wp_strip_all_tags($html))) {
            return true;
        }
        return (bool) preg_match('/<img\b[^>]*\bsrc\s*=/i', $html);
    }

    public static function ajax_inline_upload() {
        check_ajax_referer('guru_support_inline', 'nonce');

        $token = sanitize_text_field(wp_unslash($_POST['inline_token'] ?? ''));
        $ticket_id = absint($_POST['ticket'] ?? 0);
        $frontend_agent = !empty($_POST['frontend_agent']);
        $data = self::inline_upload_data($token);

        if (!$data || !self::inline_context_allowed($ticket_id, $frontend_agent)) {
            wp_send_json_error(array('message' => __('You do not have permission to upload this image.', 'guru-support-desk')), 403);
        }

        // PHP provides a numeric upload status; sanitize it before using it to select an error message.
        $upload_error = isset($_FILES['image']['error']) ? absint(wp_unslash($_FILES['image']['error'])) : UPLOAD_ERR_NO_FILE;
        if (empty($_FILES['image']) || UPLOAD_ERR_OK !== $upload_error) {
            $upload_messages = array(
                UPLOAD_ERR_INI_SIZE => __('The pasted image exceeds the server upload limit.', 'guru-support-desk'),
                UPLOAD_ERR_FORM_SIZE => __('The pasted image exceeds the form upload limit.', 'guru-support-desk'),
                UPLOAD_ERR_PARTIAL => __('The pasted image was only partially uploaded. Try again.', 'guru-support-desk'),
                UPLOAD_ERR_NO_FILE => __('No image was received. Paste the image again.', 'guru-support-desk'),
                UPLOAD_ERR_NO_TMP_DIR => __('The server temporary upload directory is missing.', 'guru-support-desk'),
                UPLOAD_ERR_CANT_WRITE => __('The server could not write the pasted image.', 'guru-support-desk'),
                UPLOAD_ERR_EXTENSION => __('A server PHP extension blocked the image upload.', 'guru-support-desk'),
            );
            wp_send_json_error(array('message' => $upload_messages[$upload_error] ?? __('The pasted image could not be uploaded.', 'guru-support-desk')), 400);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Handler verifies the nonce above; native upload metadata is validated before storage.
        $file = $_FILES['image'];
        $size = (int) ($file['size'] ?? 0);
        if (!$size || $size > wp_max_upload_size()) {
            wp_send_json_error(array('message' => __('The pasted image exceeds the site upload limit.', 'guru-support-desk')));
        }

        $name = sanitize_file_name((string) ($file['name'] ?? 'pasted-image.png'));
        if (!$name) {
            $name = 'pasted-image.png';
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        $image_info = @getimagesize($tmp);
        $actual_mime = is_array($image_info) ? sanitize_mime_type((string) ($image_info['mime'] ?? '')) : '';
        $extensions = array(
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        );

        if (!$actual_mime || !isset($extensions[$actual_mime])) {
            wp_send_json_error(array('message' => __('Only valid PNG, JPEG, GIF, or WebP images can be pasted into a ticket.', 'guru-support-desk')));
        }

        // Clipboard blobs may carry a filename extension that disagrees with the actual image bytes.
        $expected_extension = $extensions[$actual_mime];
        $current_extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $valid_extensions = 'image/jpeg' === $actual_mime ? array('jpg', 'jpeg', 'jpe') : array($expected_extension);
        if (!in_array($current_extension, $valid_extensions, true)) {
            $base_name = sanitize_file_name(pathinfo($name, PATHINFO_FILENAME));
            $name = ($base_name ?: 'pasted-image') . '.' . $expected_extension;
        }

        $mime = self::allowed_attachment($name, $tmp);
        if (is_wp_error($mime) || $mime !== $actual_mime) {
            wp_send_json_error(array('message' => __('Only valid PNG, JPEG, GIF, or WebP images can be pasted into a ticket.', 'guru-support-desk')));
        }

        if (!self::ensure_storage()) {
            wp_send_json_error(array('message' => __('Guru Support Desk attachment storage is not writable.', 'guru-support-desk')));
        }

        $dir = self::inline_temp_dir($token);
        if (!wp_mkdir_p($dir)) {
            wp_send_json_error(array('message' => __('Could not create temporary image storage.', 'guru-support-desk')));
        }

        $file_id = strtolower(wp_generate_password(20, false, false));
        $file['name'] = $file_id . '.' . $extensions[$actual_mime];
        $handled = self::handle_private_upload(
            $file,
            $dir,
            array(
                'jpg|jpeg|jpe' => 'image/jpeg',
                'png' => 'image/png',
                'gif' => 'image/gif',
                'webp' => 'image/webp',
            )
        );

        if (is_wp_error($handled)) {
            wp_send_json_error(array('message' => $handled->get_error_message()), 400);
        }

        $data['files'][$file_id] = array(
            'name' => $name,
            'path' => $handled['file'],
            'mime' => $mime,
            'size' => file_exists($handled['file']) ? filesize($handled['file']) : 0,
            'created' => time(),
        );
        set_transient(self::inline_transient_key($token), $data, 2 * HOUR_IN_SECONDS);

        $url = add_query_arg(array(
            'action' => 'guru_support_inline_preview',
            'token' => rawurlencode($token),
            'file' => rawurlencode($file_id),
            'nonce' => wp_create_nonce('guru_support_inline'),
        ), admin_url('admin-ajax.php'));

        wp_send_json_success(array(
            'location' => $url,
            'file' => $file_id,
        ));
    }

    public static function ajax_inline_preview() {
        check_ajax_referer('guru_support_inline', 'nonce');

        $token = sanitize_text_field(wp_unslash($_GET['token'] ?? ''));
        $file_id = sanitize_key(wp_unslash($_GET['file'] ?? ''));
        $data = self::inline_upload_data($token);

        if (!$data || !$file_id || empty($data['files'][$file_id])) {
            status_header(404);
            exit;
        }

        $file = $data['files'][$file_id];
        $path = realpath((string) ($file['path'] ?? ''));
        $root = realpath(self::inline_temp_dir($token));
        if (!$path || !$root || 0 !== strpos($path, $root) || !is_file($path)) {
            status_header(404);
            exit;
        }

        nocache_headers();
        header('Content-Type: ' . sanitize_mime_type($file['mime']));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="' . rawurlencode($file['name']) . '"');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream a validated private image without loading it into memory.
        readfile($path);
        exit;
    }

    private static function inline_src_file_id($src, $token) {
        $src = html_entity_decode((string) $src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $query = wp_parse_url($src, PHP_URL_QUERY);
        if (!$query) {
            return '';
        }

        parse_str($query, $args);
        if (
            'guru_support_inline_preview' !== ($args['action'] ?? '') ||
            (string) $token !== (string) ($args['token'] ?? '')
        ) {
            return '';
        }

        return sanitize_key($args['file'] ?? '');
    }

    private static function remove_inline_temp_token($token) {
        $data = self::inline_upload_data($token);
        if ($data && !empty($data['files'])) {
            foreach ($data['files'] as $file) {
                $path = (string) ($file['path'] ?? '');
                if ($path && is_file($path)) {
                    wp_delete_file($path);
                }
            }
        }

        $dir = self::inline_temp_dir($token);
        if (is_dir($dir)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private temporary directory.
            @rmdir($dir);
        }

        set_transient(self::inline_transient_key($token), array(
            'user_id' => get_current_user_id(),
            'files' => array(),
            'created' => time(),
        ), 2 * HOUR_IN_SECONDS);
    }

    private static function release_inline_files($token, $file_ids) {
        $data = self::inline_upload_data($token);
        if (!$data) {
            return;
        }

        foreach ((array) $file_ids as $file_id) {
            $file_id = sanitize_key($file_id);
            if (!$file_id || empty($data['files'][$file_id])) {
                continue;
            }

            $path = (string) ($data['files'][$file_id]['path'] ?? '');
            if ($path && is_file($path)) {
                wp_delete_file($path);
            }
            unset($data['files'][$file_id]);
        }

        $dir = self::inline_temp_dir($token);
        if (empty($data['files']) && is_dir($dir)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private temporary directory.
            @rmdir($dir);
        }

        $data['created'] = time();
        set_transient(self::inline_transient_key($token), $data, 2 * HOUR_IN_SECONDS);
    }

    public static function claim_inline_images($body_html, $token, $ticket_id, $message_row_id) {
        $body_html = (string) $body_html;
        $token = sanitize_text_field((string) $token);

        if (preg_match('/<img\b[^>]*\bsrc\s*=\s*(["\'])(?:data:image\/|blob:)/i', $body_html)) {
            return new WP_Error('inline_pending', __('Wait for pasted images to finish uploading before sending.', 'guru-support-desk'));
        }

        $has_inline_preview = false !== strpos(
            html_entity_decode($body_html, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'guru_support_inline_preview'
        );

        if (!$has_inline_preview) {
            return self::sanitize_inline_message_html($body_html);
        }

        if (!$token) {
            return new WP_Error('inline_token', __('The pasted image session expired. Paste the image again and resend your message.', 'guru-support-desk'));
        }

        $data = self::inline_upload_data($token);
        if (!$data) {
            return new WP_Error('inline_token', __('The pasted image session expired. Paste the image again and resend your message.', 'guru-support-desk'));
        }

        $stored = array();
        $cid_map = array();
        $error = null;
        $host = preg_replace('/[^a-z0-9.-]/i', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
        if (!$host) {
            $host = 'localhost';
        }

        $pattern = '/(<img\b[^>]*\bsrc\s*=\s*)(["\'])(.*?)\2/i';
        $body_html = preg_replace_callback($pattern, function ($match) use ($token, $ticket_id, $message_row_id, $data, &$stored, &$cid_map, &$error, $host) {
            if ($error) {
                return $match[0];
            }

            $file_id = self::inline_src_file_id($match[3], $token);
            if (!$file_id) {
                return $match[0];
            }

            if (isset($cid_map[$file_id])) {
                return $match[1] . $match[2] . 'cid:' . esc_attr($cid_map[$file_id]) . $match[2];
            }

            if (empty($data['files'][$file_id])) {
                $error = new WP_Error('inline_missing', __('A pasted image is no longer available. Paste it again and resend your message.', 'guru-support-desk'));
                return $match[0];
            }

            $file = $data['files'][$file_id];
            $source = (string) ($file['path'] ?? '');
            if (!$source || !is_file($source)) {
                $error = new WP_Error('inline_missing', __('A pasted image is no longer available. Paste it again and resend your message.', 'guru-support-desk'));
                return $match[0];
            }

            $cid = 'gs-inline-' . (int) $message_row_id . '-' . $file_id . '@' . $host;
            $attachment = self::store_attachment(
                $ticket_id,
                $message_row_id,
                (string) $file['name'],
                null,
                $source,
                $cid
            );

            if (is_wp_error($attachment)) {
                $error = $attachment;
                return $match[0];
            }

            $stored[] = $attachment;
            $cid_map[$file_id] = $cid;
            return $match[1] . $match[2] . 'cid:' . esc_attr($cid) . $match[2];
        }, $body_html);

        if ($error) {
            foreach ($stored as $attachment) {
                self::delete_attachment_file($attachment);
                Guru_Support_Desk_DB::delete_attachment((int) $attachment->id);
            }
            return $error;
        }

        self::release_inline_files($token, array_keys($cid_map));
        return self::sanitize_inline_message_html($body_html);
    }

    private static function sanitize_inline_message_html($html) {
        if (class_exists('Guru_Support_Desk_Mail')) {
            return Guru_Support_Desk_Mail::sanitize_email_html($html);
        }
        return wp_kses_post($html);
    }

    public static function cleanup_inline_temp() {
        $root = trailingslashit(self::storage_dir()) . 'inline-temp';
        if (!is_dir($root)) {
            return;
        }

        $cutoff = time() - 6 * HOUR_IN_SECONDS;
        foreach (glob(trailingslashit($root) . '*', GLOB_ONLYDIR) ?: array() as $dir) {
            $mtime = @filemtime($dir);
            if ($mtime && $mtime > $cutoff) {
                continue;
            }

            foreach (glob(trailingslashit($dir) . '*') ?: array() as $file) {
                if (is_file($file)) {
                    wp_delete_file($file);
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private temporary directory.
            @rmdir($dir);
        }
    }

    private static function html_element_bounds($html, $tag, $open_pattern) {
        if (!preg_match($open_pattern, $html, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $start = (int) $match[0][1];
        $open = $match[0][0];
        $inner_start = $start + strlen($open);
        $depth = 1;
        $offset = $inner_start;
        $token_pattern = '/<\/?' . preg_quote($tag, '/') . '\b[^>]*>/i';

        while (preg_match($token_pattern, $html, $token, PREG_OFFSET_CAPTURE, $offset)) {
            $markup = $token[0][0];
            $position = (int) $token[0][1];
            $offset = $position + strlen($markup);

            if (0 === stripos($markup, '</')) {
                $depth--;
                if (0 === $depth) {
                    return array(
                        'start' => $start,
                        'end' => $offset,
                        'inner_start' => $inner_start,
                        'inner_end' => $position,
                    );
                }
            } elseif (!preg_match('/\/\s*>$/', $markup)) {
                $depth++;
            }
        }

        return null;
    }

    private static function html_element_bounds_by_class($html, $class, $tag = 'div') {
        $pattern = '/<' . preg_quote($tag, '/') . '\b[^>]*class\s*=\s*(["\'])[^"\']*\b'
            . preg_quote($class, '/') . '\b[^"\']*\1[^>]*>/i';
        return self::html_element_bounds($html, $tag, $pattern);
    }

    private static function replace_html_range($html, $bounds, $replacement) {
        return substr($html, 0, $bounds['start'])
            . $replacement
            . substr($html, $bounds['end']);
    }

    private static function clean_conversation_email_chrome($html) {
        $html = (string) $html;
        if (!$html) {
            return $html;
        }

        while ($wrapper = self::html_element_bounds_by_class($html, 'guru-support-email')) {
            $wrapper_html = substr($html, $wrapper['start'], $wrapper['end'] - $wrapper['start']);
            $body = self::html_element_bounds_by_class($wrapper_html, 'guru-support-email-body');

            if (!$body) {
                $html = self::replace_html_range($html, $wrapper, '');
                continue;
            }

            $body_html = substr(
                $wrapper_html,
                $body['inner_start'],
                $body['inner_end'] - $body['inner_start']
            );

            $html = self::replace_html_range(
                $html,
                $wrapper,
                '<div class="gs-quoted-message-content">' . $body_html . '</div>'
            );
        }

        return $html;
    }

    private static function collapse_conversation_quotes($html) {
        $html = self::clean_conversation_email_chrome($html);
        if (!$html) {
            return $html;
        }

        $bounds = self::html_element_bounds_by_class($html, 'gmail_quote');
        if (!$bounds) {
            $bounds = self::html_element_bounds_by_class($html, 'yahoo_quoted');
        }
        if (!$bounds) {
            $bounds = self::html_element_bounds(
                $html,
                'blockquote',
                '/<blockquote\b[^>]*type\s*=\s*(["\'])cite\1[^>]*>/i'
            );
        }

        if ($bounds) {
            $quoted = substr($html, $bounds['inner_start'], $bounds['inner_end'] - $bounds['inner_start']);
            $replacement = '<details class="gs-quoted-history"><summary class="gs-quoted-history-summary">'
                . esc_html__('Show quoted history', 'guru-support-desk')
                . '</summary><div class="gs-quoted-history-content">'
                . $quoted
                . '</div></details>';
            return self::replace_html_range($html, $bounds, $replacement);
        }

        if (preg_match('/<div\b[^>]*id\s*=\s*(["\'])divRplyFwdMsg\1[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)) {
            $start = (int) $match[0][1];
            $quoted = substr($html, $start);
            return substr($html, 0, $start)
                . '<details class="gs-quoted-history"><summary class="gs-quoted-history-summary">'
                . esc_html__('Show quoted history', 'guru-support-desk')
                . '</summary><div class="gs-quoted-history-content">'
                . $quoted
                . '</div></details>';
        }

        return $html;
    }

    private static function remove_conversation_quotes($html) {
        $html = self::clean_conversation_email_chrome($html);
        if (!$html) {
            return $html;
        }

        $bounds = self::html_element_bounds_by_class($html, 'gmail_quote');
        if (!$bounds) {
            $bounds = self::html_element_bounds_by_class($html, 'yahoo_quoted');
        }
        if (!$bounds) {
            $bounds = self::html_element_bounds(
                $html,
                'blockquote',
                '/<blockquote\b[^>]*type\s*=\s*(["\'])cite\1[^>]*>/i'
            );
        }

        if ($bounds) {
            return self::replace_html_range($html, $bounds, '');
        }

        if (preg_match('/<div\b[^>]*id\s*=\s*(["\'])divRplyFwdMsg\1[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)) {
            return substr($html, 0, (int) $match[0][1]);
        }

        return $html;
    }

    public static function attachment_is_inline($message, $attachment) {
        $cid = trim((string) ($attachment->cid ?? ''), '<> ');
        if (!$cid) {
            return false;
        }

        $html = (string) ($message->body_html ?? '');
        return false !== stripos($html, 'cid:' . $cid);
    }

    /** Only verified raster image attachments may be displayed in the browser. */
    public static function attachment_is_previewable_image($attachment, $path = null) {
        $types = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp');
        $name = (string) ($attachment->original_name ?? '');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($types[$extension]) || strtolower((string) ($attachment->mime_type ?? '')) !== $types[$extension]) {
            return false;
        }
        if (null === $path) {
            $path = self::attachment_file_path($attachment, true);
        }
        if (!$path || !is_file($path)) {
            return false;
        }
        $info = @getimagesize($path);
        return is_array($info) && isset($info['mime']) && $info['mime'] === $types[$extension];
    }

    public static function conversation_message_html($message, $show_quoted_history = true, $frontend_agent = false) {
        $html = $message->body_html ?: wpautop(esc_html($message->body_text));

        if ('inbound' === $message->direction && in_array($message->author_type, array('customer', 'cc'), true)) {
            $html = $show_quoted_history
                ? self::collapse_conversation_quotes($html)
                : self::remove_conversation_quotes($html);
        } else {
            $html = self::clean_conversation_email_chrome($html);
        }

        foreach (Guru_Support_Desk_DB::get_attachments($message->id) as $attachment) {
            if (!$attachment->cid) {
                continue;
            }
            $download_url = admin_url('admin-post.php?action=guru_support_download&inline=1&id=' . (int) $attachment->id);
            if ($frontend_agent) {
                $download_url = add_query_arg('frontend_agent', 1, $download_url);
            }
            $url = wp_nonce_url(
                $download_url,
                'guru_support_download_' . (int) $attachment->id
            );
            $html = str_ireplace('cid:' . $attachment->cid, esc_url($url), $html);
        }

        $allowed = wp_kses_allowed_html('post');
        $allowed['details'] = array('class' => true, 'open' => true);
        $allowed['summary'] = array('class' => true);
        return wp_kses($html, $allowed);
    }

    public static function update_ticket_status($ticket_id, $status, $options = array()) {
        $allowed = array('new', 'open', 'pending', 'awaiting_reply', 'closed');
        if (!in_array($status, $allowed, true)) {
            return new WP_Error('status', __('Invalid ticket status.', 'guru-support-desk'));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        $options = wp_parse_args($options, array(
            'touch_last_message' => false,
            'new_without_wait' => false,
        ));

        $same_status = $status === $ticket->status;
        $data = array('status' => $status);

        if ('closed' === $status) {
            $data['closed_at'] = $same_status && $ticket->closed_at ? $ticket->closed_at : Guru_Support_Desk_DB::now();
            $data['waiting_since'] = null;
        } else {
            $data['closed_at'] = null;

            if (in_array($status, array('pending', 'awaiting_reply'), true)) {
                $data['waiting_since'] = null;
            } elseif ('new' === $status) {
                if (!empty($options['new_without_wait'])) {
                    $data['waiting_since'] = null;
                } elseif (!$same_status) {
                    $data['waiting_since'] = $ticket->waiting_since ?: Guru_Support_Desk_DB::now();
                }
            } elseif ('open' === $status) {
                if (!empty($options['touch_last_message'])) {
                    $data['waiting_since'] = null;
                } elseif (!$same_status && !$ticket->waiting_since) {
                    $data['waiting_since'] = Guru_Support_Desk_DB::now();
                }
            }
        }

        if (!empty($options['touch_last_message'])) {
            $data['last_message_at'] = Guru_Support_Desk_DB::now();
        }

        if (!Guru_Support_Desk_DB::update_ticket($ticket_id, $data)) {
            return new WP_Error('status_update', __('Could not update the ticket status.', 'guru-support-desk'));
        }

        return Guru_Support_Desk_DB::get_ticket($ticket_id);
    }

    public static function status_label($status) {
        $labels = array(
            'new' => __('New', 'guru-support-desk'),
            'open' => __('Open', 'guru-support-desk'),
            'pending' => __('Pending', 'guru-support-desk'),
            'awaiting_reply' => __('Awaiting Reply', 'guru-support-desk'),
            'closed' => __('Closed', 'guru-support-desk'),
        );
        return isset($labels[$status]) ? $labels[$status] : ucfirst((string) $status);
    }

    public static function needs_reply_level($ticket) {
        if (!$ticket || !in_array($ticket->status, array('new', 'open'), true) || !$ticket->waiting_since || $ticket->trashed_at) {
            return '';
        }

        $waiting = strtotime($ticket->waiting_since . ' UTC');
        if (!$waiting) {
            return '';
        }

        $hours = max(0, (time() - $waiting) / HOUR_IN_SECONDS);
        $needs_reply = max(1, (int) get_option('guru_support_needs_reply_hours', 24));
        $urgent = max($needs_reply, (int) get_option('guru_support_urgent_hours', 48));

        if ($hours >= $urgent) {
            return 'urgent';
        }

        if ($hours >= $needs_reply) {
            return 'attention';
        }

        return '';
    }

    public static function customer_responded($ticket) {
        if (
            !$ticket ||
            !in_array($ticket->status, array('new', 'open', 'pending'), true) ||
            $ticket->trashed_at
        ) {
            return false;
        }

        $message = Guru_Support_Desk_DB::latest_public_message((int) $ticket->id);
        if (
            !$message ||
            'inbound' !== $message->direction ||
            !in_array($message->author_type, array('customer', 'cc'), true)
        ) {
            return false;
        }

        if (in_array($ticket->status, array('open', 'pending'), true)) {
            return true;
        }

        $created = !empty($ticket->created_at) ? strtotime($ticket->created_at . ' UTC') : 0;
        $message_created = !empty($message->created_at) ? strtotime($message->created_at . ' UTC') : 0;
        return !empty($ticket->staff_created) || ($created && $message_created > $created);
    }

    public static function waiting_label($datetime) {
        if (!$datetime) {
            return '';
        }
        $seconds = max(0, time() - strtotime($datetime . ' UTC'));
        $days = (int) floor($seconds / DAY_IN_SECONDS);
        $hours = (int) floor(($seconds % DAY_IN_SECONDS) / HOUR_IN_SECONDS);
        $minutes = (int) floor(($seconds % HOUR_IN_SECONDS) / MINUTE_IN_SECONDS);

        if ($days) {
            /* translators: 1: Number of days. 2: Number of hours. */
            return sprintf(__('Waiting %1$dd %2$dh', 'guru-support-desk'), $days, $hours);
        }
        if ($hours) {
            /* translators: 1: Number of hours. 2: Number of minutes. */
            return sprintf(__('Waiting %1$dh %2$dm', 'guru-support-desk'), $hours, $minutes);
        }
        /* translators: %d: Number of minutes. */
        return sprintf(__('Waiting %dm', 'guru-support-desk'), $minutes);
    }

    public static function customer_display_name($user = null, $email = '', $fallback = '') {
        if (!$user instanceof WP_User) {
            $user = is_numeric($user) && (int) $user ? get_user_by('id', (int) $user) : null;
        }

        $email = sanitize_email($email);
        if (!$user && $email) {
            $user = self::customer_for_email($email);
        }

        if ($user instanceof WP_User) {
            $billing_name = trim(
                (string) get_user_meta($user->ID, 'billing_first_name', true) . ' ' .
                (string) get_user_meta($user->ID, 'billing_last_name', true)
            );
            if ($billing_name) {
                return $billing_name;
            }

            $display_name = trim((string) $user->display_name);
            if ($display_name) {
                return $display_name;
            }

            return (string) $user->user_login;
        }

        $fallback = sanitize_text_field((string) $fallback);
        return $fallback ?: $email;
    }

    public static function customer_website($user = null) {
        if (!$user instanceof WP_User) {
            $user = is_numeric($user) && (int) $user ? get_user_by('id', (int) $user) : null;
        }

        if (!$user instanceof WP_User) {
            return '';
        }

        return esc_url_raw(trim((string) $user->user_url), array('http', 'https'));
    }

    public static function customer_user_ids_for_search($term, $limit = 50) {
        $term = sanitize_text_field((string) $term);
        if ('' === $term) {
            return array();
        }

        $base = array(
            'number' => max(1, (int) $limit),
            'fields' => 'ids',
        );

        $ids = get_users(array_merge($base, array(
            'search' => '*' . $term . '*',
            'search_columns' => array('display_name', 'user_email', 'user_login'),
        )));

        $meta_ids = get_users(array_merge($base, array(
            'meta_query' => array(
                'relation' => 'OR',
                array('key' => 'billing_first_name', 'value' => $term, 'compare' => 'LIKE'),
                array('key' => 'billing_last_name', 'value' => $term, 'compare' => 'LIKE'),
                array('key' => 'first_name', 'value' => $term, 'compare' => 'LIKE'),
                array('key' => 'last_name', 'value' => $term, 'compare' => 'LIKE'),
                array('key' => 'billing_company', 'value' => $term, 'compare' => 'LIKE'),
                array('key' => 'billing_email', 'value' => $term, 'compare' => 'LIKE'),
            ),
        )));

        return array_values(array_unique(array_map('intval', array_merge($ids, $meta_ids))));
    }

    public static function customer_for_email($email) {
        static $cache = array();

        $email = sanitize_email($email);
        if (!$email) {
            return null;
        }

        $key = strtolower($email);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $user = get_user_by('email', $email);
        if ($user) {
            return $cache[$key] = $user;
        }

        $billing_matches = get_users(array(
            'meta_key' => 'billing_email',
            'meta_value' => $email,
            'number' => 1,
            'fields' => 'ids',
        ));
        if ($billing_matches) {
            return $cache[$key] = get_user_by('id', (int) $billing_matches[0]);
        }

        $cache[$key] = null;
        return null;
    }

    public static function ticket_url($ticket_number = '') {
        $page_id = (int) get_option('guru_support_support_page_id', 0);
        $url = $page_id ? get_permalink($page_id) : home_url('/support/');
        if ($ticket_number) {
            $url = add_query_arg('gs_ticket', rawurlencode($ticket_number), $url);
        }
        return $url;
    }

    public static function admin_ticket_url($ticket_id) {
        return add_query_arg(array(
            'page' => 'guru-support-desk',
            'tab' => 'tickets',
            'ticket' => (int) $ticket_id,
        ), admin_url('admin.php'));
    }

    public function maybe_add_woo_endpoint() {
        add_rewrite_endpoint('guru-support-desk', EP_ROOT | EP_PAGES);
        add_rewrite_endpoint('guru-support', EP_ROOT | EP_PAGES);
    }

    public function woo_menu_item($items) {
        if (!get_option('guru_support_woo_my_account', 1)) {
            return $items;
        }
        $logout = isset($items['customer-logout']) ? $items['customer-logout'] : null;
        if (null !== $logout) {
            unset($items['customer-logout']);
        }
        $items['guru-support-desk'] = __('Support', 'guru-support-desk');
        if (null !== $logout) {
            $items['customer-logout'] = $logout;
        }
        return $items;
    }

    public function woo_endpoint() {
        echo do_shortcode('[guru_support_desk]');
    }


    public function handle_deleted_user($user_id) {
        $user_id = (int) $user_id;

        if ((int) get_option('guru_support_main_agent', 0) === $user_id) {
            update_option('guru_support_main_agent', 0, false);
        }

        $main = self::main_agent_id();
        if ($main) {
            Guru_Support_Desk_DB::reassign_agent_tickets($user_id, $main);
        }
    }

    public static function associate_user_tickets($user_id) {
        $user = get_user_by('id', (int) $user_id);
        if (!$user) {
            return;
        }

        $emails = array_filter(array_unique(array(
            sanitize_email($user->user_email),
            sanitize_email((string) get_user_meta($user->ID, 'billing_email', true)),
        )));

        $name = self::customer_display_name($user);
        foreach ($emails as $email) {
            Guru_Support_Desk_DB::associate_customer((int) $user->ID, $email, $name);
        }
    }

    public function associate_registered_user($user_id) {
        self::associate_user_tickets((int) $user_id);
    }
}
