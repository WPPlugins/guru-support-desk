<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Guru_Support_Desk_Admin {
    private static $instance = null;
    private $frontend_agent = false;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('admin_post_guru_support_download', array($this, 'download_attachment'));
        add_action('admin_post_guru_support_download_logs', array($this, 'download_logs'));

        $ajax = array(
            'guru_support_tab' => 'ajax_tab',
            'guru_support_reply' => 'ajax_reply',
            'guru_support_forward_ticket' => 'ajax_forward_ticket',
            'guru_support_add_cc' => 'ajax_add_cc',
            'guru_support_note' => 'ajax_note',
            'guru_support_priority' => 'ajax_priority',
            'guru_support_subject' => 'ajax_subject',
            'guru_support_status' => 'ajax_status',
            'guru_support_reopen' => 'ajax_reopen',
            'guru_support_close_no_response' => 'ajax_close_no_response',
            'guru_support_assign' => 'ajax_assign',
            'guru_support_trash' => 'ajax_trash',
            'guru_support_restore' => 'ajax_restore',
            'guru_support_delete' => 'ajax_delete',
            'guru_support_merge_candidates' => 'ajax_merge_candidates',
            'guru_support_merge' => 'ajax_merge',
            'guru_support_bulk_close' => 'ajax_bulk_close',
            'guru_support_bulk_reopen' => 'ajax_bulk_reopen',
            'guru_support_bulk_trash' => 'ajax_bulk_trash',
            'guru_support_bulk_delete' => 'ajax_bulk_delete',
            'guru_support_empty_trash' => 'ajax_empty_trash',
            'guru_support_retry' => 'ajax_retry',
            'guru_support_add_ticket' => 'ajax_add_ticket',
            'guru_support_customer_lookup' => 'ajax_customer_lookup',
            'guru_support_customer_search' => 'ajax_customer_search',
            'guru_support_customer_tickets' => 'ajax_customer_tickets',
            'guru_support_ticket_search' => 'ajax_ticket_search',
            'guru_support_agent_lookup' => 'ajax_agent_lookup',
            'guru_support_agents' => 'ajax_agents',
            'guru_support_agent_view' => 'ajax_agent_view',
            'guru_support_agent_role' => 'ajax_agent_role',
            'guru_support_agent_disable' => 'ajax_agent_disable',
            'guru_support_customer_agent' => 'ajax_customer_agent',
            'guru_support_email_settings' => 'ajax_email_settings',
            'guru_support_general_settings' => 'ajax_general_settings',
            'guru_support_check_mail' => 'ajax_check_mail',
            'guru_support_mail_status' => 'ajax_mail_status',
            'guru_support_test_imap' => 'ajax_test_imap',
            'guru_support_test_smtp' => 'ajax_test_smtp',
            'guru_support_send_test' => 'ajax_send_test',
            'guru_support_log_settings' => 'ajax_log_settings',
            'guru_support_refresh_nonce' => 'ajax_refresh_nonce',
        );

        foreach ($ajax as $action => $method) {
            add_action('wp_ajax_' . $action, array($this, $method));
        }
    }

    /**
     * Render the native WordPress editor, including AJAX navigation support.
     */
    private function email_design_editor($option, $id, $name) {
        $value = (string) get_option($option, '');
        if (wp_doing_ajax()) {
            // AJAX-loaded settings are initialized by wp.editor.initialize() in admin.js.
            echo '<textarea id="' . esc_attr($id) . '" class="gs-rich-editor" name="' . esc_attr($name) . '" rows="12">' . esc_textarea($value) . '</textarea>';
            return;
        }
        wp_editor($value, $id, array(
            'textarea_name' => $name,
            'textarea_rows' => 12,
            'media_buttons' => true,
            'teeny' => false,
            'quicktags' => true,
            'tinymce' => array(
                'wpautop' => true,
                'toolbar1' => 'formatselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,fullscreen,wp_adv',
                'toolbar2' => 'strikethrough,hr,forecolor,pastetext,removeformat,charmap,outdent,indent,undo,redo,wp_help',
            ),
        ));
    }

    public function menu() {
        $count = $this->response_new_count();
        $title = __('Guru Support Desk', 'guru-support-desk');
        if ($count) {
            $title .= ' <span class="awaiting-mod count-' . (int) $count . '"><span class="pending-count">' . (int) $count . '</span></span>';
        }

        add_menu_page(
            __('Guru Support Desk', 'guru-support-desk'),
            $title,
            'guru_support_access',
            'guru-support-desk',
            array($this, 'page'),
            'dashicons-tickets-alt',
            81
        );
    }

    public function assets($hook) {
        if ('toplevel_page_guru-support-desk' !== $hook) {
            return;
        }

        wp_enqueue_editor();
        wp_enqueue_media();
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_style('guru-support-admin', GURU_SUPPORT_DESK_URL . 'assets/admin.css', array('wp-color-picker'), Guru_Support_Desk_Core::asset_version('assets/admin.css'));
        wp_add_inline_style('guru-support-admin', $this->attention_inline_css());

        wp_enqueue_script('guru-support-emojis', GURU_SUPPORT_DESK_URL . 'assets/emojis.js', array(), Guru_Support_Desk_Core::asset_version('assets/emojis.js'), true);
        wp_enqueue_script('guru-support-admin', GURU_SUPPORT_DESK_URL . 'assets/admin.js', array('jquery', 'editor', 'quicktags', 'wp-color-picker', 'guru-support-emojis'), Guru_Support_Desk_Core::asset_version('assets/admin.js'), true);
        wp_localize_script('guru-support-admin', 'GuruSupportAdmin', $this->script_data(admin_url('admin.php?page=guru-support-desk')));
    }

    public function frontend_assets($page_url) {
        wp_enqueue_editor();
        wp_enqueue_style('dashicons');
        wp_add_inline_style('guru-support-front', $this->attention_inline_css());

        wp_enqueue_script('guru-support-emojis', GURU_SUPPORT_DESK_URL . 'assets/emojis.js', array(), Guru_Support_Desk_Core::asset_version('assets/emojis.js'), true);
        wp_enqueue_script('guru-support-admin', GURU_SUPPORT_DESK_URL . 'assets/admin.js', array('jquery', 'editor', 'quicktags', 'guru-support-emojis'), Guru_Support_Desk_Core::asset_version('assets/admin.js'), true);
        wp_localize_script('guru-support-admin', 'GuruSupportAdmin', $this->script_data($page_url, true));
    }

    private function attention_inline_css() {
        $attention_bg = sanitize_hex_color(get_option('guru_support_attention_bg', '#fffaf0')) ?: '#fffaf0';
        $attention_text = sanitize_hex_color(get_option('guru_support_attention_text', '#92400e')) ?: '#92400e';
        $urgent_bg = sanitize_hex_color(get_option('guru_support_urgent_bg', '#fff1f2')) ?: '#fff1f2';
        $urgent_text = sanitize_hex_color(get_option('guru_support_urgent_text', '#991b1b')) ?: '#991b1b';

        return sprintf(
            '.gs-row-attention td{background:%1$s!important}.gs-row-attention td:first-child{box-shadow:inset 4px 0 0 %2$s}.gs-aging-attention{background:%1$s;color:%2$s}.gs-row-urgent td{background:%3$s!important}.gs-row-urgent td:first-child{box-shadow:inset 4px 0 0 %4$s}.gs-aging-urgent{background:%3$s;color:%4$s}',
            $attention_bg,
            $attention_text,
            $urgent_bg,
            $urgent_text
        );
    }

    private function script_data($page_url, $frontend_agent = false) {
        $mail_status = $this->mail_status_data();

        return array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('guru_support_admin'),
            'inlineNonce' => wp_create_nonce('guru_support_inline'),
            'inlineToken' => Guru_Support_Desk_Core::create_inline_token(),
            'pageUrl' => esc_url_raw($page_url),
            'frontendAgent' => $frontend_agent ? 1 : 0,
            'currentUserId' => get_current_user_id(),
            'mailPolling' => $mail_status['polling'] ? 1 : 0,
            'lastMailCheck' => (int) $mail_status['lastCheck'],
            'nextMailCheck' => (int) $mail_status['nextCheck'],
            'currentTime' => (int) $mail_status['currentTime'],
            'currentTimeOffset' => (int) $mail_status['currentTimeOffset'],
            'clock24' => $mail_status['clock24'] ? 1 : 0,
            'confirmTrash' => __('Move this ticket to the Trash?', 'guru-support-desk'),
            'confirmDelete' => __('Permanently delete this ticket and all of its messages and attachments? This cannot be undone.', 'guru-support-desk'),
            'confirmClose' => __('Close this ticket without sending a reply? The customer will only be emailed that the ticket was closed.', 'guru-support-desk'),
            'confirmCloseNoReply' => __('Close this ticket without sending a reply or closure email to the customer?', 'guru-support-desk'),
            'confirmTitle' => __('Please Confirm', 'guru-support-desk'),
            'confirmCloseLabel' => __('Close & Notify', 'guru-support-desk'),
            'confirmCloseNoReplyLabel' => __('Close Without Email', 'guru-support-desk'),
            'confirmTrashLabel' => __('Move to Trash', 'guru-support-desk'),
            'confirmDeleteLabel' => __('Delete Permanently', 'guru-support-desk'),
            'unsavedTitle' => __('Unsaved Changes', 'guru-support-desk'),
            'unsavedReplyMessage' => __('You have an unsaved reply. Leave this ticket and discard it?', 'guru-support-desk'),
            'unsavedNoteMessage' => __('You have an unsaved note. Leave this ticket and discard it?', 'guru-support-desk'),
            'unsavedLeave' => __('Leave Ticket', 'guru-support-desk'),
            'unsavedStay' => __('Stay on Ticket', 'guru-support-desk'),
            'mergeTitle' => __('Merge Ticket', 'guru-support-desk'),
            'mergeSearchPlaceholder' => __('Search ticket number or subject', 'guru-support-desk'),
            'mergeNoResults' => __('No open, unmerged main tickets found for this customer.', 'guru-support-desk'),
            'mergeConfirmLabel' => __('Merge Tickets', 'guru-support-desk'),
            'mergeDirectionTitle' => __('Which ticket should remain as the main ticket?', 'guru-support-desk'),
            /* translators: %s: Ticket number that will remain as the main ticket. */
            'mergeKeepLabel' => __('Keep %s', 'guru-support-desk'),
            /* translators: 1: Source ticket number, 2: Destination ticket number. */
            'mergeIntoLabel' => __('Merge %1$s into %2$s', 'guru-support-desk'),
            /* translators: 1: Source ticket number, 2: Destination ticket number. */
            'mergeFinalMessage' => __('%1$s will be merged into %2$s. %2$s will remain the main ticket. This cannot be undone.', 'guru-support-desk'),
            'mergeBackLabel' => __('Back', 'guru-support-desk'),
            'mergeCancelLabel' => __('Cancel', 'guru-support-desk'),
            'mergeDirectionRequired' => __('Choose which ticket should remain as the main ticket.', 'guru-support-desk'),
            /* translators: %d: Number of selected tickets. */
            'confirmBulkCloseOne' => __('Close %d selected ticket? The customer will be emailed that the ticket was closed.', 'guru-support-desk'),
            /* translators: %d: Number of selected tickets. */
            'confirmBulkCloseMany' => __('Close %d selected tickets? Each customer will be emailed that their ticket was closed.', 'guru-support-desk'),
            /* translators: %d: Number of selected tickets. */
            'confirmBulkTrashOne' => __('Move %d selected ticket to Trash?', 'guru-support-desk'),
            /* translators: %d: Number of selected tickets. */
            'confirmBulkTrashMany' => __('Move %d selected tickets to Trash?', 'guru-support-desk'),
            /* translators: %d: Number of selected tickets. */
            'confirmBulkDeleteOne' => __('Permanently delete %d selected ticket? Its messages and attachments will also be permanently deleted. This cannot be undone.', 'guru-support-desk'),
            /* translators: %d: Number of selected tickets. */
            'confirmBulkDeleteMany' => __('Permanently delete %d selected tickets? Their messages and attachments will also be permanently deleted. This cannot be undone.', 'guru-support-desk'),
            'confirmEmptyTrashOne' => __('Permanently delete the 1 ticket in Trash? Its messages and attachments will also be permanently deleted. This cannot be undone.', 'guru-support-desk'),
            /* translators: %d: Number of tickets currently in Trash. */
            'confirmEmptyTrashMany' => __('Permanently delete all %d tickets in Trash? Their messages and attachments will also be permanently deleted. This cannot be undone.', 'guru-support-desk'),
            'confirmBulkCloseLabel' => __('Close', 'guru-support-desk'),
            'confirmBulkTrashLabel' => __('Move to Trash', 'guru-support-desk'),
            'confirmBulkDeleteLabel' => __('Delete Selected', 'guru-support-desk'),
            'confirmEmptyTrashLabel' => __('Empty Trash', 'guru-support-desk'),
            'closeNoReplyDisabled' => __('Clear the reply before closing without a reply.', 'guru-support-desk'),
            'closeDisabledWithReply' => __('Send or clear your reply before closing the ticket.', 'guru-support-desk'),
            'uploadingImage' => __('Uploading image...', 'guru-support-desk'),
            'uploadImageFailed' => __('The pasted image could not be uploaded.', 'guru-support-desk'),
            'waitForImages' => __('Wait for pasted images to finish uploading before continuing.', 'guru-support-desk'),
            'emojiButtonLabel' => __('Emoji', 'guru-support-desk'),
            'emojiPickerLabel' => __('Emoji picker', 'guru-support-desk'),
            'emojiSearchPlaceholder' => __('Search emojis', 'guru-support-desk'),
            'emojiMostUsed' => __('Most Used', 'guru-support-desk'),
            'emojiAll' => __('All', 'guru-support-desk'),
            'emojiNoResults' => __('No emojis found.', 'guru-support-desk'),
            'emojiCloseLabel' => __('Close emoji picker', 'guru-support-desk'),
            'emojiPickerFailure' => __('Emoji picker could not be displayed.', 'guru-support-desk'),
            'ccSelectAll' => __('Select All', 'guru-support-desk'),
            'ccUnselectAll' => __('Unselect All', 'guru-support-desk'),
            'ccEmailRequired' => __('Enter a valid CC email address.', 'guru-support-desk'),
            /* translators: %s: Support Agent display name. */
            'disableAgentOne' => __('1 ticket is currently assigned to %s. Reassign it before disabling this agent.', 'guru-support-desk'),
            /* translators: 1: Number of assigned tickets. 2: Support Agent display name. */
            'disableAgentMany' => __('%1$d tickets are currently assigned to %2$s. Reassign them before disabling this agent.', 'guru-support-desk'),
        );
    }

    public function frontend_agent_desk($user) {
        if (
            !$user instanceof WP_User ||
            !Guru_Support_Desk_Core::is_agent((int) $user->ID) ||
            !current_user_can('guru_support_access') ||
            !current_user_can('guru_support_manage_tickets')
        ) {
            return '<div class="guru-support-portal"><div class="gs-front-card"><p>' .
                esc_html__('You do not have permission to access the support desk.', 'guru-support-desk') .
                '</p></div></div>';
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These GET values only select read-only front-end ticket views.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'tickets';
        if (!in_array($tab, array('tickets', 'customers'), true)) {
            $tab = 'tickets';
        }

        $args = array(
            'ticket' => isset($_GET['ticket']) ? absint($_GET['ticket']) : 0,
            'filter' => isset($_GET['filter']) ? sanitize_key(wp_unslash($_GET['filter'])) : 'working',
            'search' => isset($_GET['search']) ? sanitize_text_field(wp_unslash($_GET['search'])) : '',
            'paged' => isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1,
            'queue_status' => isset($_GET['queue_status']) ? sanitize_key(wp_unslash($_GET['queue_status'])) : '',
            'priority' => isset($_GET['priority']) ? sanitize_key(wp_unslash($_GET['priority'])) : '',
            'date_from' => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to' => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
            'customer_user' => isset($_GET['customer_user']) ? absint($_GET['customer_user']) : 0,
            'customer_email' => isset($_GET['customer_email']) ? sanitize_email(wp_unslash($_GET['customer_email'])) : '',
        );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $this->frontend_agent = true;
        ob_start();

        echo '<div class="guru-support-portal guru-support-agent-desk">';
        echo '<div id="gs-notice" class="gs-front-notice gs-notice" role="status" hidden></div>';
        echo '<div id="gs-auto-refresh-modal" class="gs-auto-refresh-modal" hidden aria-hidden="true">';
        echo '<div class="gs-auto-refresh-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-auto-refresh-title">';
        echo '<span class="spinner is-active" aria-hidden="true"></span>';
        echo '<div><strong id="gs-auto-refresh-title">' . esc_html__('Checking for ticket updates...', 'guru-support-desk') . '</strong>';
        echo '<span>' . esc_html__('Refreshing the ticket list.', 'guru-support-desk') . '</span></div>';
        echo '</div></div>';
        echo '<div id="gs-confirm-modal" class="gs-confirm-modal" hidden aria-hidden="true">';
        echo '<div class="gs-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-confirm-title" aria-describedby="gs-confirm-message">';
        echo '<h2 id="gs-confirm-title">' . esc_html__('Please Confirm', 'guru-support-desk') . '</h2>';
        echo '<p id="gs-confirm-message"></p>';
        echo '<div class="gs-confirm-actions">';
        echo '<button type="button" class="button gs-confirm-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button button-primary gs-confirm-ok">' . esc_html__('Confirm', 'guru-support-desk') . '</button>';
        echo '</div></div></div>';
        echo '<div id="gs-content" data-tab="' . esc_attr($tab) . '">';
        echo $this->render_tab($tab, $args); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_tab() escapes dynamic output.
        echo '</div></div>';

        $html = ob_get_clean();
        $this->frontend_agent = false;

        return $html;
    }

    public function page() {
        if (!current_user_can('guru_support_access')) {
            wp_die(esc_html__('You do not have permission to access Guru Support Desk.', 'guru-support-desk'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation parameter.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'tickets';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation parameter.
        $settings_section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : 'general';

        if ('email' === $tab) {
            $tab = 'settings';
            $settings_section = 'email';
        }

        $allowed = array('tickets', 'customers', 'agents', 'activity', 'settings');
        if (!in_array($tab, $allowed, true)) {
            $tab = 'tickets';
        }
        if (!in_array($settings_section, array('general', 'email', 'logs'), true)) {
            $settings_section = 'general';
        }

        echo '<div class="wrap gs-admin">';
        echo '<div class="gs-header">';
        echo '<div><h1>' . esc_html__('Guru Support Desk', 'guru-support-desk') . '</h1>';
        echo '<a class="gs-documentation-link" href="' . esc_url(GURU_SUPPORT_DESK_URL . 'documentation/guru-support-desk-documentation.pdf') . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-media-document" aria-hidden="true"></span>' . esc_html__('View Documentation', 'guru-support-desk') . '</a></div>';
        echo '<div class="gs-health-wrap">';
        $this->render_health();
        echo '<span class="gs-dashboard-version">' . esc_html('v' . GURU_SUPPORT_DESK_VERSION) . '</span>';
        echo '</div>';
        echo '</div>';

        echo '<nav class="gs-tabs" aria-label="' . esc_attr__('Guru Support Desk sections', 'guru-support-desk') . '">';
        $tabs = array(
            'tickets' => __('Tickets', 'guru-support-desk'),
            'customers' => __('Customers', 'guru-support-desk'),
            'agents' => __('Agents', 'guru-support-desk'),
            'activity' => __('Activity', 'guru-support-desk'),
            'settings' => __('Settings', 'guru-support-desk'),
        );
        foreach ($tabs as $key => $label) {
            if (in_array($key, array('agents', 'activity', 'settings'), true) && !current_user_can('guru_support_manage_settings')) {
                continue;
            }
            printf(
                '<button type="button" class="gs-tab %s" data-tab="%s">%s</button>',
                $key === $tab ? 'is-active' : '',
                esc_attr($key),
                esc_html($label)
            );
        }
        echo '</nav>';

        echo '<div id="gs-notice" class="gs-notice" role="status" hidden></div>';
        echo '<div id="gs-auto-refresh-modal" class="gs-auto-refresh-modal" hidden aria-hidden="true">';
        echo '<div class="gs-auto-refresh-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-auto-refresh-title">';
        echo '<span class="spinner is-active" aria-hidden="true"></span>';
        echo '<div><strong id="gs-auto-refresh-title">' . esc_html__('Checking for ticket updates...', 'guru-support-desk') . '</strong>';
        echo '<span>' . esc_html__('Refreshing the ticket list.', 'guru-support-desk') . '</span></div>';
        echo '</div></div>';
        echo '<div id="gs-confirm-modal" class="gs-confirm-modal" hidden aria-hidden="true">';
        echo '<div class="gs-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-confirm-title" aria-describedby="gs-confirm-message">';
        echo '<h2 id="gs-confirm-title">' . esc_html__('Please Confirm', 'guru-support-desk') . '</h2>';
        echo '<p id="gs-confirm-message"></p>';
        echo '<div class="gs-confirm-actions">';
        echo '<button type="button" class="button gs-confirm-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button button-primary gs-confirm-ok">' . esc_html__('Confirm', 'guru-support-desk') . '</button>';
        echo '</div></div></div>';
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These GET values only select read-only admin views.
        $tab_args = array(
            'ticket' => isset($_GET['ticket']) ? absint($_GET['ticket']) : 0,
            'filter' => isset($_GET['filter']) ? sanitize_key(wp_unslash($_GET['filter'])) : 'working',
            'search' => isset($_GET['search']) ? sanitize_text_field(wp_unslash($_GET['search'])) : '',
            'paged' => isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1,
            'queue_status' => isset($_GET['queue_status']) ? sanitize_key(wp_unslash($_GET['queue_status'])) : '',
            'priority' => isset($_GET['priority']) ? sanitize_key(wp_unslash($_GET['priority'])) : '',
            'date_from' => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to' => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
            'customer_user' => isset($_GET['customer_user']) ? absint($_GET['customer_user']) : 0,
            'customer_email' => isset($_GET['customer_email']) ? sanitize_email(wp_unslash($_GET['customer_email'])) : '',
            'activity_agent' => isset($_GET['activity_agent']) ? absint($_GET['activity_agent']) : 0,
            'activity_event' => isset($_GET['activity_event']) ? sanitize_key(wp_unslash($_GET['activity_event'])) : '',
            'activity_search' => isset($_GET['activity_search']) ? sanitize_text_field(wp_unslash($_GET['activity_search'])) : '',
            'activity_from' => isset($_GET['activity_from']) ? sanitize_text_field(wp_unslash($_GET['activity_from'])) : '',
            'activity_to' => isset($_GET['activity_to']) ? sanitize_text_field(wp_unslash($_GET['activity_to'])) : '',
            'activity_page' => isset($_GET['activity_page']) ? max(1, absint($_GET['activity_page'])) : 1,
            'section' => $settings_section,
        );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        echo '<div id="gs-content" data-tab="' . esc_attr($tab) . '">';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_tab() composes markup from render methods that escape all dynamic values.
        echo $this->render_tab($tab, $tab_args);
        echo '</div></div>';
    }

    private function mail_status_data() {
        $polling = (bool) get_option('guru_support_mail_enabled', 0);
        $last = get_option('guru_support_last_mail_check');
        $last_timestamp = $last ? strtotime($last . ' UTC') : 0;
        $cron_health = Guru_Support_Desk_Core::cron_health();
        $schema_health = Guru_Support_Desk_DB::schema_health();
        $next = $cron_health['next'];
        $current = current_datetime();
        $clock24 = (bool) preg_match('/[GH]/', (string) get_option('time_format'));

        $next_refresh = $next ? (int) (floor(((int) $next + 90) / MINUTE_IN_SECONDS) * MINUTE_IN_SECONDS) : 0;

        return array(
            'polling' => $polling,
            'cronHealth' => $cron_health['status'],
            'cronHealthLabel' => $cron_health['label'],
            'lastCheck' => $last_timestamp ? (int) $last_timestamp : 0,
            'lastCheckLabel' => $last_timestamp ? wp_date(get_option('time_format'), $last_timestamp) : __('Never', 'guru-support-desk'),
            'nextCheck' => $next ? (int) $next : 0,
            'nextCheckLabel' => $polling
                ? ($next_refresh ? wp_date(get_option('time_format'), $next_refresh) : __('Not scheduled', 'guru-support-desk'))
                : __('Paused', 'guru-support-desk'),
            'currentTime' => (int) $current->getTimestamp(),
            'currentTimeOffset' => (int) $current->getOffset(),
            'currentTimeLabel' => $current->format($clock24 ? 'H:i:s' : 'g:i:s a'),
            'clock24' => $clock24,
        );
    }

    private function render_health() {
        $imap = trim((string) get_option('guru_support_imap_host')) ? __('Configured', 'guru-support-desk') : __('Not configured', 'guru-support-desk');
        $smtp = trim((string) get_option('guru_support_smtp_host')) ? __('Configured', 'guru-support-desk') : __('Not configured', 'guru-support-desk');
        $mail_status = $this->mail_status_data();

        echo '<div class="gs-health">';
        echo '<span><strong>' . esc_html__('Polling:', 'guru-support-desk') . '</strong> <span class="gs-health-polling">' . esc_html($mail_status['polling'] ? __('On', 'guru-support-desk') : __('Paused', 'guru-support-desk')) . '</span></span>';
        echo '<span><strong>' . esc_html__('Cron:', 'guru-support-desk') . '</strong> <span class="gs-health-cron">' . esc_html($mail_status['cronHealthLabel']) . '</span></span>';
        echo '<span><strong>IMAP:</strong> ' . esc_html($imap) . '</span>';
        echo '<span><strong>SMTP:</strong> ' . esc_html($smtp) . '</span>';
        echo '<span><strong>' . esc_html__('Last check:', 'guru-support-desk') . '</strong> <span class="gs-health-last-check">' . esc_html($mail_status['lastCheckLabel']) . '</span></span>';
        echo '<span><strong>' . esc_html__('Next refresh:', 'guru-support-desk') . '</strong> <span class="gs-health-next-check">' . esc_html($mail_status['nextCheckLabel']) . '</span></span>';
        echo '<span><strong>' . esc_html__('Current Time:', 'guru-support-desk') . '</strong> <span class="gs-health-current-time">' . esc_html($mail_status['currentTimeLabel']) . '</span></span>';
        echo '</div>';
    }

    private static function display_time($gmt) {
        if (!$gmt) {
            return '';
        }
        return get_date_from_gmt($gmt, get_option('date_format') . ' ' . get_option('time_format'));
    }

    private function render_tab($tab, $args = array()) {
        ob_start();
        switch ($tab) {
            case 'customers':
                $this->render_customers($args);
                break;
            case 'agents':
                $this->require_settings_cap();
                $this->render_agents();
                break;
            case 'activity':
                $this->require_settings_cap();
                $this->render_activity($args);
                break;
            case 'email':
                $this->require_settings_cap();
                $args['section'] = 'email';
                $this->render_settings($args);
                break;
            case 'settings':
                $this->require_settings_cap();
                $this->render_settings($args);
                break;
            case 'tickets':
            default:
                if (!empty($args['ticket'])) {
                    $this->render_ticket((int) $args['ticket']);
                } else {
                    $this->render_tickets($args);
                }
                break;
        }
        return ob_get_clean();
    }

    private function require_settings_cap() {
        if (!current_user_can('guru_support_manage_settings')) {
            wp_die(esc_html__('You do not have permission to manage Guru Support Desk settings.', 'guru-support-desk'));
        }
    }

    public function ajax_tab() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();

        $frontend_requested = !empty($_POST['frontend_agent']);
        $frontend_agent = $this->apply_ajax_agent_context($frontend_requested);
        $tab = isset($_POST['tab']) ? sanitize_key(wp_unslash($_POST['tab'])) : 'tickets';

        if ($frontend_agent && !in_array($tab, array('tickets', 'customers'), true)) {
            $tab = 'tickets';
        }

        $legacy_email = 'email' === $tab;
        if ($legacy_email) {
            $tab = 'settings';
        }

        $allowed = array('tickets', 'customers', 'agents', 'activity', 'settings');
        if (!in_array($tab, $allowed, true)) {
            $tab = 'tickets';
        }
        if (in_array($tab, array('agents', 'activity', 'settings'), true) && !current_user_can('guru_support_manage_settings')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $args = array(
            'ticket' => isset($_POST['ticket']) ? absint($_POST['ticket']) : 0,
            'filter' => isset($_POST['filter']) ? sanitize_key(wp_unslash($_POST['filter'])) : 'working',
            'search' => isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '',
            'paged' => isset($_POST['paged']) ? max(1, absint($_POST['paged'])) : 1,
            'queue_status' => isset($_POST['queue_status']) ? sanitize_key(wp_unslash($_POST['queue_status'])) : '',
            'priority' => isset($_POST['priority']) ? sanitize_key(wp_unslash($_POST['priority'])) : '',
            'date_from' => isset($_POST['date_from']) ? sanitize_text_field(wp_unslash($_POST['date_from'])) : '',
            'date_to' => isset($_POST['date_to']) ? sanitize_text_field(wp_unslash($_POST['date_to'])) : '',
            'customer_user' => isset($_POST['customer_user']) ? absint($_POST['customer_user']) : 0,
            'customer_email' => isset($_POST['customer_email']) ? sanitize_email(wp_unslash($_POST['customer_email'])) : '',
            'activity_agent' => isset($_POST['activity_agent']) ? absint($_POST['activity_agent']) : 0,
            'activity_event' => isset($_POST['activity_event']) ? sanitize_key(wp_unslash($_POST['activity_event'])) : '',
            'activity_search' => isset($_POST['activity_search']) ? sanitize_text_field(wp_unslash($_POST['activity_search'])) : '',
            'activity_from' => isset($_POST['activity_from']) ? sanitize_text_field(wp_unslash($_POST['activity_from'])) : '',
            'activity_to' => isset($_POST['activity_to']) ? sanitize_text_field(wp_unslash($_POST['activity_to'])) : '',
            'activity_page' => isset($_POST['activity_page']) ? max(1, absint($_POST['activity_page'])) : 1,
            'section' => $legacy_email ? 'email' : (isset($_POST['section']) ? sanitize_key(wp_unslash($_POST['section'])) : 'general'),
        );

        if (!in_array($args['section'], array('general', 'email', 'logs'), true)) {
            $args['section'] = 'general';
        }

        try {
            $html = $this->render_tab($tab, $args);
        } catch (Throwable $e) {
            $this->frontend_agent = false;
            $response = array(
                'message' => __('Could not load Guru Support Desk.', 'guru-support-desk'),
            );

            if (current_user_can('manage_options')) {
                $response['debug'] = sprintf(
                    '%s in %s on line %d',
                    $e->getMessage(),
                    wp_basename($e->getFile()),
                    $e->getLine()
                );
            }

            wp_send_json_error($response, 500);
        }

        $new_count = $this->response_new_count();
        $this->frontend_agent = false;

        wp_send_json_success(array(
            'html' => $html,
            'newCount' => $new_count,
        ));
    }

    private function render_tickets($args) {
        $allowed_filters = array('working', 'new', 'open', 'pending', 'needs_reply', 'awaiting_reply', 'closed', 'trash');
        $filter = !empty($args['filter']) ? sanitize_key($args['filter']) : 'working';
        if (!in_array($filter, $allowed_filters, true)) {
            $filter = 'working';
        }
        $search = isset($args['search']) ? sanitize_text_field($args['search']) : '';
        $page = !empty($args['paged']) ? max(1, (int) $args['paged']) : 1;
        $queue_status = !empty($args['queue_status']) ? sanitize_key($args['queue_status']) : '';
        $priority = !empty($args['priority']) ? sanitize_key($args['priority']) : '';
        $date_from = !empty($args['date_from']) ? sanitize_text_field($args['date_from']) : '';
        $date_to = !empty($args['date_to']) ? sanitize_text_field($args['date_to']) : '';

        if (!in_array($queue_status, array('new', 'open', 'pending', 'awaiting_reply'), true)) {
            $queue_status = '';
        }
        if (!in_array($priority, array('urgent', 'high', 'normal', 'low'), true)) {
            $priority = '';
        }
        if (!$this->valid_filter_date($date_from)) {
            $date_from = '';
        }
        if (!$date_from || !$this->valid_filter_date($date_to) || $date_to < $date_from) {
            $date_to = '';
        }

        $criteria = array(
            'status' => $queue_status,
            'priority' => $priority,
            'date_from' => $date_from,
            'date_to' => $date_to,
        );
        $counts = Guru_Support_Desk_DB::status_counts($this->ticket_scope_id());

        if ($this->frontend_agent) {
            $agent = wp_get_current_user();
            $agent_name = $agent->display_name ?: $agent->user_login;
            /* translators: %s: Support agent display name. */
            $heading = sprintf(__('Tickets - %s', 'guru-support-desk'), $agent_name);
            echo wp_kses_post('<div class="gs-section-head"><div><h2 class="gs-agent-heading"><span>' . esc_html($heading) . '</span>' . $this->agent_avatar_html($agent->ID, $agent_name, 'gs-agent-heading-avatar', true) . '</h2></div>');
        } else {
            echo '<div class="gs-section-head"><div><h2>' . esc_html__('Tickets', 'guru-support-desk') . '</h2><p>' . esc_html__('The ticket queue is the support inbox.', 'guru-support-desk') . '</p></div>';
        }

        echo '<div class="gs-section-actions' . ($this->frontend_agent ? ' gs-front-section-actions' : '') . '">';
        echo '<button type="button" class="button button-primary gs-add-ticket">' . esc_html__('Add New', 'guru-support-desk') . '</button>';
        if ($this->frontend_agent) {
            echo '<button type="button" class="button gs-customers-button">' . esc_html__('Customers', 'guru-support-desk') . '</button>';
        }
        echo '<button type="button" class="button gs-check-mail">' . esc_html__('Check Mail Now', 'guru-support-desk') . '</button>';
        echo '</div></div>';

        $this->render_add_ticket_modal();

        $filters = array(
            'working' => array(__('Working', 'guru-support-desk'), $counts['working']),
            'new' => array(__('New', 'guru-support-desk'), $counts['new']),
            'open' => array(__('Open', 'guru-support-desk'), $counts['open']),
            'pending' => array(__('Pending', 'guru-support-desk'), $counts['pending']),
            'needs_reply' => array(__('Needs Reply', 'guru-support-desk'), $counts['needs_reply']),
            'awaiting_reply' => array(__('Awaiting Reply', 'guru-support-desk'), $counts['awaiting_reply']),
            'closed' => array(__('Closed', 'guru-support-desk'), $counts['closed']),
            'trash' => array(__('Trash', 'guru-support-desk'), $counts['trash']),
        );

        echo '<div class="gs-ticket-tools' . ($this->frontend_agent ? ' gs-agent-ticket-tools' : '') . '">';
        echo '<div class="gs-filters">';
        foreach ($filters as $key => $data) {
            printf(
                '<button type="button" class="gs-filter %s" data-filter="%s">%s <span>%d</span></button>',
                $key === $filter ? 'is-active' : '',
                esc_attr($key),
                esc_html($data[0]),
                (int) $data[1]
            );
        }
        echo '</div>';

        if ($this->frontend_agent) {
            $this->render_frontend_queue_health();
        } else {
            $this->render_ticket_search($search);
        }
        echo '</div>';

        if ($this->frontend_agent) {
            echo '<div class="gs-agent-search-row">';
            $this->render_ticket_search($search);
            echo '</div>';
        }

        echo '<div class="gs-ticket-results" aria-live="polite">';
        $this->render_ticket_results($filter, $search, $page, $criteria);
        echo '</div>';
    }

    private function valid_filter_date($date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }

        list($year, $month, $day) = array_map('intval', explode('-', $date));
        return checkdate($month, $day, $year);
    }

    private function render_ticket_search($search) {
        echo '<form class="gs-ticket-search">';
        echo '<label class="gs-ticket-search-label" for="gs-ticket-search-input">' . esc_html__('Search Tickets', 'guru-support-desk') . '</label>';
        echo '<span class="gs-ticket-search-field"><input id="gs-ticket-search-input" type="search" name="search" value="' . esc_attr($search) . '" autocomplete="off" aria-busy="false"><span class="gs-ticket-search-spinner" aria-hidden="true"></span></span>';
        echo '</form>';
    }

    private function render_frontend_queue_health() {
        $mail_status = $this->mail_status_data();

        echo '<div class="gs-agent-queue-health">';
        echo '<span><strong>' . esc_html__('Next Refresh:', 'guru-support-desk') . '</strong> <span class="gs-health-next-check">' . esc_html($mail_status['nextCheckLabel']) . '</span></span>';
        echo '<span><strong>' . esc_html__('Current Time:', 'guru-support-desk') . '</strong> <span class="gs-health-current-time">' . esc_html($mail_status['currentTimeLabel']) . '</span></span>';
        echo '</div>';
    }

    private function render_ticket_results($filter, $search = '', $page = 1, $criteria = array()) {
        $scope_id = $this->ticket_scope_id();
        $result = Guru_Support_Desk_DB::query_tickets($filter, $search, $page, 20, $scope_id, $criteria);
        $page = (int) $result['page'];
        $counts = Guru_Support_Desk_DB::status_counts($scope_id);
        $can_bulk_delete = current_user_can('guru_support_delete_tickets');
        $can_assign = $this->can_reassign_current_user();
        $agents = $can_assign ? $this->agent_users() : array();
        $show_select = in_array($filter, array('working', 'closed'), true) || ('trash' === $filter && $can_bulk_delete);
        $columns = $show_select ? 7 : 6;

        if ('working' === $filter) {
            $queue_status = isset($criteria['status']) ? $criteria['status'] : '';
            $priority = isset($criteria['priority']) ? $criteria['priority'] : '';
            $date_from = isset($criteria['date_from']) ? $criteria['date_from'] : '';
            $date_to = isset($criteria['date_to']) ? $criteria['date_to'] : '';

            echo '<div class="gs-bulk-actions gs-working-toolbar">';
            echo '<div class="gs-working-toolbar-left">';
            echo '<button type="button" class="button gs-bulk-close-selected" data-label="' . esc_attr__('Close', 'guru-support-desk') . '" disabled>' . esc_html__('Close', 'guru-support-desk') . '</button>';
            echo '<button type="button" class="button gs-bulk-trash-selected" data-label="' . esc_attr__('Move to Trash', 'guru-support-desk') . '" disabled>' . esc_html__('Move to Trash', 'guru-support-desk') . '</button>';
            echo '<span class="gs-bulk-selected-count" aria-live="polite"></span>';
            echo '</div>';
            echo '<form class="gs-working-filters" method="get">';
            if (!$this->frontend_agent) {
                echo '<input type="hidden" name="page" value="guru-support-desk">';
            }
            echo '<input type="hidden" name="filter" value="working">';
            if ($search !== '') {
                echo '<input type="hidden" name="search" value="' . esc_attr($search) . '">';
            }

            echo '<label><span>' . esc_html__('Status', 'guru-support-desk') . '</span><select name="queue_status">';
            echo '<option value="">' . esc_html__('All Statuses', 'guru-support-desk') . '</option>';
            foreach (array('new', 'open', 'pending', 'awaiting_reply') as $status_key) {
                echo '<option value="' . esc_attr($status_key) . '"' . selected($queue_status, $status_key, false) . '>' . esc_html(Guru_Support_Desk_Core::status_label($status_key)) . '</option>';
            }
            echo '</select></label>';

            echo '<label><span>' . esc_html__('Priority', 'guru-support-desk') . '</span><select name="priority">';
            echo '<option value="">' . esc_html__('All Priorities', 'guru-support-desk') . '</option>';
            foreach (array('urgent' => __('Urgent', 'guru-support-desk'), 'high' => __('High', 'guru-support-desk'), 'normal' => __('Normal', 'guru-support-desk'), 'low' => __('Low', 'guru-support-desk')) as $priority_key => $priority_label) {
                echo '<option value="' . esc_attr($priority_key) . '"' . selected($priority, $priority_key, false) . '>' . esc_html($priority_label) . '</option>';
            }
            echo '</select></label>';

            echo '<label><span>' . esc_html__('From', 'guru-support-desk') . '</span><input type="date" name="date_from" value="' . esc_attr($date_from) . '"></label>';
            echo '<label><span>' . esc_html__('To', 'guru-support-desk') . '</span><input type="date" name="date_to" value="' . esc_attr($date_to) . '"' . (!$date_from ? ' disabled' : '') . '></label>';
            echo '<button type="submit" class="button button-primary">' . esc_html__('Filter', 'guru-support-desk') . '</button>';

            $clear_url = $this->frontend_agent ? '?filter=working' : admin_url('admin.php?page=guru-support-desk');
            echo '<a class="button gs-clear-filters" href="' . esc_url($clear_url) . '">' . esc_html__('Clear Filters', 'guru-support-desk') . '</a>';
            echo '</form>';
            echo '</div>';
        } elseif ('closed' === $filter) {
            echo '<div class="gs-bulk-actions">';
            echo '<button type="button" class="button gs-bulk-reopen-selected" data-label="' . esc_attr__('Reopen Selected', 'guru-support-desk') . '" disabled>' . esc_html__('Reopen Selected', 'guru-support-desk') . '</button>';
            echo '<button type="button" class="button gs-bulk-trash-selected" data-label="' . esc_attr__('Move Selected to Trash', 'guru-support-desk') . '" disabled>' . esc_html__('Move Selected to Trash', 'guru-support-desk') . '</button>';
            echo '<span class="gs-bulk-selected-count" aria-live="polite"></span>';
            echo '</div>';
        } elseif ('trash' === $filter && $can_bulk_delete) {
            echo '<div class="gs-bulk-actions">';
            echo '<button type="button" class="button gs-bulk-delete-selected" data-label="' . esc_attr__('Delete Selected', 'guru-support-desk') . '" disabled>' . esc_html__('Delete Selected', 'guru-support-desk') . '</button>';
            echo '<button type="button" class="button gs-empty-trash" data-count="' . (int) $counts['trash'] . '"' . (!$counts['trash'] ? ' disabled' : '') . '>' . esc_html__('Empty Trash', 'guru-support-desk') . '</button>';
            echo '<span class="gs-bulk-selected-count" aria-live="polite"></span>';
            echo '</div>';
        }

        $table_classes = $this->frontend_agent ? 'gs-ticket-table' : 'widefat fixed striped gs-ticket-table';
        echo '<div class="gs-table-wrap"><table class="' . esc_attr($table_classes) . '" data-filter="' . esc_attr($filter) . '" data-search="' . esc_attr($search) . '" data-page="' . (int) $page . '"><thead><tr>';
        if ($show_select) {
            echo '<th class="gs-select-col"><label><span>' . esc_html__('Select', 'guru-support-desk') . '</span><input type="checkbox" class="gs-ticket-select-all" aria-label="' . esc_attr__('Select all tickets on this page', 'guru-support-desk') . '"' . (!$result['items'] ? ' disabled' : '') . '></label></th>';
        }
        echo '<th class="gs-col-ticket">' . esc_html__('Ticket', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-status">' . esc_html__('Status', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-customer">' . esc_html__('Customer', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-subject">' . esc_html__('Subject', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-agent">' . esc_html__('Agent', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-activity">' . esc_html__('Last Activity', 'guru-support-desk') . '</th>';
        echo '</tr></thead><tbody>';

        if (!$result['items']) {
            echo '<tr><td colspan="' . (int) $columns . '">' . esc_html__('No tickets found.', 'guru-support-desk') . '</td></tr>';
        }

        $trash_pair_index = 0;
        $customer_ticket_counts = array();
        foreach ($result['items'] as $ticket) {
            $level = Guru_Support_Desk_Core::needs_reply_level($ticket);
            $customer_responded = Guru_Support_Desk_Core::customer_responded($ticket);
            $agent = get_user_by('id', (int) $ticket->agent_user_id);
            $row_class = in_array($level, array('attention', 'urgent'), true) ? 'gs-row-' . $level : '';
            $trash_pair_class = '';
            if ('trash' === $filter) {
                $trash_pair_index++;
                $trash_pair_class = 'gs-trash-pair gs-trash-pair-' . (1 === $trash_pair_index % 2 ? 'odd' : 'even');
                $row_class = trim($row_class . ' ' . $trash_pair_class);
            }
            echo '<tr class="' . esc_attr($row_class) . '">';
            if ($show_select) {
                /* translators: %s: Ticket number. */
                $select_label = sprintf(__('Select ticket %s', 'guru-support-desk'), $ticket->ticket_number);
                echo '<td class="gs-select-col"><input type="checkbox" class="gs-ticket-select" value="' . (int) $ticket->id . '" aria-label="' . esc_attr($select_label) . '"></td>';
            }
            echo '<td class="gs-col-ticket"><button type="button" class="gs-ticket-link" data-ticket="' . (int) $ticket->id . '">' . esc_html($ticket->ticket_number) . '</button></td>';
            echo '<td class="gs-col-status"><div class="gs-status-stack"><div class="gs-status-badges"><span class="gs-status gs-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span>';
            $ticket_priority = !empty($ticket->priority) ? sanitize_key($ticket->priority) : 'normal';
            if (!in_array($ticket_priority, array('urgent', 'high', 'normal', 'low'), true)) {
                $ticket_priority = 'normal';
            }
            echo '<span class="gs-priority gs-priority-' . esc_attr($ticket_priority) . '">' . esc_html(ucfirst($ticket_priority)) . '</span>';
            if ('trash' === $filter) {
                echo ' <span class="gs-trash-label">' . esc_html__('Trashed', 'guru-support-desk') . '</span>';
            } else {
                if ($customer_responded) {
                    $customer_reply_label = 'pending' === $ticket->status
                        ? __('Customer Replied', 'guru-support-desk')
                        : __('Customer Responded', 'guru-support-desk');
                    echo '<span class="gs-status-line"><span class="gs-aging gs-customer-responded">' . esc_html($customer_reply_label) . '</span></span>';
                }
                if (in_array($level, array('attention', 'urgent'), true)) {
                    echo '<span class="gs-status-line"><span class="gs-aging gs-aging-attention">' . esc_html__('Needs Reply', 'guru-support-desk') . '</span></span>';
                }
                if ('urgent' === $level) {
                    echo '<span class="gs-status-line"><span class="gs-aging gs-aging-urgent">' . esc_html__('Urgent', 'guru-support-desk') . '</span></span>';
                } elseif ('new' === $ticket->status && !empty($ticket->staff_created) && !$customer_responded) {
                    echo ' <span class="gs-staff-created">' . esc_html__('Staff Created', 'guru-support-desk') . '</span>';
                }
            }
            echo '</div>';
            if ($ticket->waiting_since && 'trash' !== $filter && in_array($ticket->status, array('new', 'open'), true)) {
                echo '<small class="gs-waiting">' . esc_html(Guru_Support_Desk_Core::waiting_label($ticket->waiting_since)) . '</small>';
            }
            echo '</div></td>';
            $customer_name = Guru_Support_Desk_Core::customer_display_name((int) $ticket->customer_user_id, $ticket->customer_email, $ticket->customer_name);
            echo '<td class="gs-col-customer"><strong>' . esc_html($customer_name ?: $ticket->customer_email) . '</strong>';
            if (!$this->frontend_agent || $this->customer_access_allowed((int) $ticket->customer_user_id)) {
                $customer_count_key = (int) $ticket->customer_user_id . '|' . strtolower((string) $ticket->customer_email);
                if (!isset($customer_ticket_counts[$customer_count_key])) {
                    $customer_ticket_counts[$customer_count_key] = $this->customer_ticket_count((int) $ticket->customer_user_id, $ticket->customer_email);
                }
                echo ' <span class="gs-customer-ticket-count">(<a href="#" class="gs-customer-count-link gs-customer-link" data-user="' . (int) $ticket->customer_user_id . '" data-email="' . esc_attr($ticket->customer_email) . '">' . (int) $customer_ticket_counts[$customer_count_key] . '</a>)</span>';
            }
            echo '<br><small>' . esc_html($ticket->customer_email) . '</small></td>';
            echo '<td class="gs-col-subject">' . esc_html($ticket->subject) . '</td>';
            echo '<td class="gs-col-agent">';
            if ($can_assign) {
                $this->render_ticket_agent_select($ticket, $agents, 'gs-ticket-agent gs-ticket-agent-inline');
            } else {
                echo $agent
                    ? wp_kses_post($this->agent_name_html($agent))
                    : esc_html__('Former Agent', 'guru-support-desk');
            }
            echo '</td>';
            echo '<td class="gs-col-activity">' . esc_html(self::display_time($ticket->last_message_at)) . '</td>';
            echo '</tr>';

            if ('trash' === $filter) {
                echo '<tr class="gs-trash-actions ' . esc_attr($trash_pair_class) . '"><td colspan="' . (int) $columns . '">';
                echo '<button type="button" class="button gs-restore-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Restore', 'guru-support-desk') . '</button> ';
                if ($can_bulk_delete) {
                    echo '<button type="button" class="button gs-delete-ticket gs-button-danger-outline" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Delete Permanently', 'guru-support-desk') . '</button>';
                }
                echo '</td></tr>';
            }
        }

        echo '</tbody></table></div>';

        if ($result['pages'] > 1) {
            echo '<nav class="gs-pagination" aria-label="' . esc_attr__('Ticket pages', 'guru-support-desk') . '">';
            for ($i = 1; $i <= $result['pages']; $i++) {
                printf(
                    '<button type="button" class="button gs-page %s" data-page="%s"%s>%s</button>',
                    $i === $page ? 'button-primary' : '',
                    esc_attr((string) $i),
                    $i === $page ? ' aria-current="page"' : '',
                    esc_html((string) $i)
                );
            }
            echo '</nav>';
        }
    }

    private function render_ticket($ticket_id) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || !$this->ticket_access_allowed($ticket)) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Ticket not found or access denied.', 'guru-support-desk') . '</p></div>';
            return;
        }

        if (!empty($ticket->merged_into_ticket_id)) {
            $destination = Guru_Support_Desk_DB::get_ticket((int) $ticket->merged_into_ticket_id);
            echo '<div class="gs-section-head"><div><h2>' . esc_html($ticket->ticket_number . ' - ' . $ticket->subject) . '</h2></div></div>';
            echo '<div class="gs-card gs-merged-ticket-notice">';
            if ($destination && $this->ticket_access_allowed($destination)) {
                echo '<p><strong>' . esc_html__('This ticket was merged into another ticket.', 'guru-support-desk') . '</strong></p>';
                echo '<p>' . esc_html(sprintf(
                    /* translators: %s: Destination ticket number. */
                    __('The conversation is now part of %s.', 'guru-support-desk'),
                    $destination->ticket_number
                )) . '</p>';
                echo '<button type="button" class="button button-primary gs-ticket-link" data-ticket="' . (int) $destination->id . '">' . esc_html(sprintf(
                    /* translators: %s: Destination ticket number. */
                    __('Open %s', 'guru-support-desk'),
                    $destination->ticket_number
                )) . '</button>';
            } else {
                echo '<p><strong>' . esc_html__('This ticket was merged into another ticket.', 'guru-support-desk') . '</strong></p>';
            }
            echo '</div>';
            echo '<div class="gs-customer-back gs-customer-back-bottom gs-ticket-bottom-nav"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div>';
            return;
        }

        if ($ticket->trashed_at) {
            echo '<div class="gs-section-head"><div><button type="button" class="button-link gs-back-tickets" data-filter="trash">&larr; ' . esc_html__('Back to Trash', 'guru-support-desk') . '</button>';
            echo '<h2>' . esc_html($ticket->ticket_number . ' - ' . $ticket->subject) . '</h2></div></div>';
            echo '<div class="gs-card"><p>' . esc_html__('This ticket is in the Trash.', 'guru-support-desk') . '</p>';
            echo '<button type="button" class="button button-primary gs-restore-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Restore', 'guru-support-desk') . '</button> ';
            if (current_user_can('guru_support_delete_tickets')) {
                echo '<button type="button" class="button-link-delete gs-delete-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Delete Permanently', 'guru-support-desk') . '</button>';
            }
            echo '</div>';
            return;
        }

        $messages = Guru_Support_Desk_DB::get_messages($ticket->id);
        $ccs = Guru_Support_Desk_DB::get_ticket_ccs($ticket->id);
        $agents = $this->agent_users();
        $customer_user = $ticket->customer_user_id ? get_user_by('id', (int) $ticket->customer_user_id) : null;
        if (!$customer_user && $ticket->customer_email) {
            $customer_user = Guru_Support_Desk_Core::customer_for_email($ticket->customer_email);
        }
        if ($customer_user instanceof WP_User) {
            $canonical_name = Guru_Support_Desk_Core::customer_display_name($customer_user);
            Guru_Support_Desk_DB::associate_customer((int) $customer_user->ID, $ticket->customer_email, $canonical_name);
            $ticket->customer_user_id = (int) $customer_user->ID;
            $ticket->customer_name = $canonical_name;
        }

        echo '<div class="gs-section-head gs-ticket-edit-head"><div>';
        echo '<div class="gs-ticket-subject-wrap" data-ticket="' . (int) $ticket->id . '">';
        echo '<h2><span class="gs-ticket-number">' . esc_html($ticket->ticket_number) . ' - </span><span class="gs-ticket-subject-text">' . esc_html($ticket->subject) . '</span> <button type="button" class="button-link gs-edit-ticket-subject" aria-label="Edit ticket subject" title="Edit ticket subject">' . esc_html__('Edit Subject', 'guru-support-desk') . '</button></h2>';
        echo '<div class="gs-ticket-subject-editor" hidden>';
        echo '<input type="text" class="gs-ticket-subject-input" value="' . esc_attr($ticket->subject) . '" maxlength="255">';
        echo '<button type="button" class="button button-primary button-small gs-save-ticket-subject">' . esc_html__('Save', 'guru-support-desk') . '</button> ';
        echo '<button type="button" class="button button-small gs-cancel-ticket-subject">' . esc_html__('Cancel', 'guru-support-desk') . '</button>';
        echo '</div></div>';
        if ($this->frontend_agent) {
            echo '<div class="gs-customer-back gs-ticket-top-back"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div>';
        }
        echo '<div class="gs-ticket-actions">';
        echo '<label>' . esc_html__('Status', 'guru-support-desk') . '<select class="gs-ticket-status" data-ticket="' . (int) $ticket->id . '">';
        foreach (array('new', 'open', 'pending', 'awaiting_reply', 'closed') as $status) {
            echo '<option value="' . esc_attr($status) . '" ' . selected($ticket->status, $status, false) . '>' . esc_html(Guru_Support_Desk_Core::status_label($status)) . '</option>';
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('Agent', 'guru-support-desk');
        if ($this->can_reassign_current_user()) {
            $this->render_ticket_agent_select($ticket, $agents);
        } else {
            $assigned_agent = get_user_by('id', (int) $ticket->agent_user_id);
            $assigned_agent_html = $assigned_agent
                ? '<span class="gs-ticket-agent-name">' . $this->agent_name_html($assigned_agent) . '</span>'
                : '<span class="gs-ticket-agent-name">' . esc_html__('Former Agent', 'guru-support-desk') . '</span>';
            echo wp_kses_post($assigned_agent_html);
        }
        echo '</label>';
        echo '<button type="button" class="button-link-delete gs-trash-ticket gs-ticket-trash-action" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Trash', 'guru-support-desk') . '</button>';
        echo '</div>';
        echo wp_kses_post($this->ticket_state_html($ticket));
        echo '</div></div>';

        echo '<div class="gs-ticket-layout">';
        echo '<div class="gs-card gs-ticket-customer-card"><h3>' . esc_html__('Customer', 'guru-support-desk') . '</h3>';
        $customer_name = Guru_Support_Desk_Core::customer_display_name((int) $ticket->customer_user_id, $ticket->customer_email, $ticket->customer_name);
        $customer_website = Guru_Support_Desk_Core::customer_website($customer_user);
        echo '<p><strong>' . esc_html($customer_name ?: $ticket->customer_email) . '</strong>';
        if ($this->frontend_agent && $this->customer_access_allowed((int) $ticket->customer_user_id)) {
            $customer_ticket_count = $this->customer_ticket_count((int) $ticket->customer_user_id, $ticket->customer_email);
            echo ' <span class="gs-customer-ticket-count">(<a href="#" class="gs-customer-count-link gs-customer-link" data-user="' . (int) $ticket->customer_user_id . '" data-email="' . esc_attr($ticket->customer_email) . '">' . (int) $customer_ticket_count . '</a>)</span>';
        }
        echo '<br><a href="mailto:' . esc_attr($ticket->customer_email) . '">' . esc_html($ticket->customer_email) . '</a>';
        if ($customer_website) {
            echo '<br><span><strong>' . esc_html__('Website:', 'guru-support-desk') . '</strong> <a href="' . esc_url($customer_website) . '" target="_blank" rel="noopener noreferrer">' . esc_html($customer_website) . '</a></span>';
        }
        echo '</p>';
        if ($ccs) {
            echo '<div class="gs-ticket-cc-summary"><strong>' . esc_html__('CC', 'guru-support-desk') . '</strong><ul>';
            foreach ($ccs as $cc) {
                $cc_label = $cc->name ? $cc->name . ' <' . $cc->email . '>' : $cc->email;
                echo '<li>' . esc_html($cc_label) . '</li>';
            }
            echo '</ul></div>';
        }
        if ($customer_user instanceof WP_User) {
            echo '<p><span class="dashicons dashicons-yes-alt"></span> ' . esc_html__('WordPress customer', 'guru-support-desk') . '</p>';
            echo '<p><a href="' . esc_url(get_edit_user_link($customer_user->ID)) . '">' . esc_html__('View User', 'guru-support-desk') . '</a></p>';
            $this->render_woo_summary($customer_user->ID);
        } else {
            echo '<p><em>' . esc_html__('Email contact only. No WordPress or WooCommerce account association.', 'guru-support-desk') . '</em></p>';
        }
        echo '</div>';

        echo '<main class="gs-ticket-main">';
        echo '<div class="gs-thread">';
        foreach ($messages as $message) {
            $this->render_message($message, true);
        }
        echo '</div>';

        echo '<div class="gs-card gs-reply-card" data-current-status="' . esc_attr($ticket->status) . '">';
        echo '<div class="gs-composer-heading"><label class="screen-reader-text" for="gs-composer-mode">' . esc_html__('Composer mode', 'guru-support-desk') . '</label>';
        echo '<select id="gs-composer-mode" class="gs-composer-mode"><option value="reply">' . esc_html__('Reply', 'guru-support-desk') . '</option><option value="note">' . esc_html__('Add Note', 'guru-support-desk') . '</option></select></div>';

        echo '<div class="gs-reply-recipients" data-ticket="' . (int) $ticket->id . '">';
        echo '<div class="gs-recipient-row"><strong>' . esc_html__('To:', 'guru-support-desk') . '</strong> <span>' . esc_html(($customer_name ?: $ticket->customer_email) . ' <' . $ticket->customer_email . '>') . '</span></div>';
        echo '<div class="gs-cc-recipient-row">';
        echo '<div class="gs-cc-toolbar"><strong>' . esc_html__('CC:', 'guru-support-desk') . '</strong><span class="gs-cc-toolbar-actions">';
        echo '<button type="button" class="button-link gs-cc-toggle"' . (!$ccs ? ' hidden' : '') . '>' . esc_html__('Unselect All', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button-link gs-add-cc-toggle">+ ' . esc_html__('Add CC', 'guru-support-desk') . '</button>';
        echo '</span></div>';
        echo '<div class="gs-cc-list">';
        if (!$ccs) {
            echo '<span class="gs-cc-empty">' . esc_html__('No CC participants.', 'guru-support-desk') . '</span>';
        }
        foreach ($ccs as $cc) {
            $cc_label = $cc->name ? $cc->name . ' <' . $cc->email . '>' : $cc->email;
            echo '<label class="gs-cc-option"><input type="checkbox" class="gs-cc-checkbox" value="' . esc_attr($cc->email) . '" checked> <span>' . esc_html($cc_label) . '</span></label>';
        }
        echo '</div>';
        echo '<form class="gs-add-cc-form" data-ticket="' . (int) $ticket->id . '" hidden>';
        echo '<label><span>' . esc_html__('Name', 'guru-support-desk') . '</span><input type="text" class="gs-add-cc-name" autocomplete="off"></label>';
        echo '<label><span>' . esc_html__('Email', 'guru-support-desk') . '</span><input type="email" class="gs-add-cc-email" autocomplete="off" required></label>';
        echo '<div class="gs-add-cc-actions"><button type="submit" class="button gs-add-cc-submit">' . esc_html__('Add to Ticket', 'guru-support-desk') . '</button><button type="button" class="button-link gs-add-cc-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button></div>';
        echo '</form>';
        echo '</div></div>';

        echo '<textarea id="gs-agent-reply" class="gs-rich-editor" data-ticket="' . (int) $ticket->id . '" rows="8"></textarea>';
        echo '<p class="gs-agent-attachment-row"><input type="file" id="gs-agent-attachments" multiple></p>';
        $ticket_priority = !empty($ticket->priority) ? sanitize_key($ticket->priority) : 'normal';
        if (!in_array($ticket_priority, array('urgent', 'high', 'normal', 'low'), true)) {
            $ticket_priority = 'normal';
        }
        echo '<div class="gs-ticket-priority-field"><label for="gs-ticket-priority">' . esc_html__('Priority', 'guru-support-desk') . '</label>';
        echo '<select id="gs-ticket-priority" class="gs-ticket-priority" data-ticket="' . (int) $ticket->id . '" data-saved-priority="' . esc_attr($ticket_priority) . '">';
        foreach (array('urgent' => __('Urgent', 'guru-support-desk'), 'high' => __('High', 'guru-support-desk'), 'normal' => __('Normal', 'guru-support-desk'), 'low' => __('Low', 'guru-support-desk')) as $priority_key => $priority_label) {
            echo '<option value="' . esc_attr($priority_key) . '"' . selected($ticket_priority, $priority_key, false) . '>' . esc_html($priority_label) . '</option>';
        }
        echo '</select></div>';
        echo '<div class="gs-notice gs-front-notice gs-composer-notice" role="status" hidden></div>';
        echo '<div class="gs-reply-actions gs-composer-actions">';
        echo '<button type="button" class="button gs-priority-save" data-ticket="' . (int) $ticket->id . '" hidden>' . esc_html__('Save', 'guru-support-desk') . '</button>';
        if ('closed' === $ticket->status) {
            echo '<button type="button" class="button gs-reopen-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Reopen', 'guru-support-desk') . '</button>';
        }
        echo '<span class="gs-composer-primary-actions">';
        echo '<button type="button" class="button button-primary gs-composer-submit" data-ticket="' . (int) $ticket->id . '" data-reply-label="' . esc_attr__('Send Reply', 'guru-support-desk') . '" data-note-label="' . esc_attr__('Save', 'guru-support-desk') . '">' . esc_html__('Send Reply', 'guru-support-desk') . '</button>';
        echo '<span class="gs-composer-status-text">' . esc_html__('and set status as', 'guru-support-desk') . '</span>';
        echo '<label class="screen-reader-text" for="gs-composer-status">' . esc_html__('Ticket status after action', 'guru-support-desk') . '</label>';
        echo '<select id="gs-composer-status" class="gs-composer-status" data-current-status="' . esc_attr($ticket->status) . '">';
        foreach (array('awaiting_reply', 'open', 'pending') as $status) {
            echo '<option value="' . esc_attr($status) . '"' . selected('awaiting_reply', $status, false) . '>' . esc_html(Guru_Support_Desk_Core::status_label($status)) . '</option>';
        }
        echo '</select></span>';
        echo '<span class="gs-reply-close-actions">';
        echo '<button type="button" class="button gs-send-reply-close" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Send Reply & Close', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button gs-close-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Close & Notify', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button gs-close-no-reply" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Close Without Email', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button gs-merge-ticket" data-ticket="' . (int) $ticket->id . '" data-ticket-number="' . esc_attr($ticket->ticket_number) . '">' . esc_html__('Merge', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button gs-forward-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Forward', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button gs-trash-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Trash', 'guru-support-desk') . '</button>';
        echo '</span></div>';
        echo '</div>';
        echo '<div id="gs-forward-modal" class="gs-confirm-modal" hidden aria-hidden="true">';
        echo '<div class="gs-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-forward-title">';
        echo '<h2 id="gs-forward-title">' . esc_html__('Forward Ticket', 'guru-support-desk') . '</h2>';
        echo '<p>' . esc_html__('Forward this ticket conversation to another email address.', 'guru-support-desk') . '</p>';
        echo '<label class="gs-forward-label" for="gs-forward-recipient">' . esc_html__('Recipient Email', 'guru-support-desk') . '</label>';
        echo '<input type="email" id="gs-forward-recipient" class="gs-forward-recipient" autocomplete="off" required value="">';
        echo '<p class="gs-forward-error" role="alert" hidden></p>';
        echo '<div class="gs-confirm-actions"><button type="button" class="button gs-forward-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button button-primary gs-forward-submit">' . esc_html__('Forward', 'guru-support-desk') . '</button></div>';
        echo '</div></div>';
        echo '<div id="gs-merge-modal" class="gs-confirm-modal gs-merge-modal" hidden aria-hidden="true">';
        echo '<div class="gs-confirm-dialog gs-merge-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-merge-title">';
        echo '<h2 id="gs-merge-title">' . esc_html__('Merge Ticket', 'guru-support-desk') . '</h2>';
        echo '<p class="gs-merge-intro">' . esc_html__('Choose an open, unmerged main ticket from this customer. The currently open ticket will remain the main ticket by default.', 'guru-support-desk') . '</p>';
        echo '<input type="search" class="gs-merge-search" placeholder="' . esc_attr__('Search ticket number or subject', 'guru-support-desk') . '" autocomplete="off">';
        echo '<div class="gs-merge-results" data-source-ticket="' . (int) $ticket->id . '" data-source-number="' . esc_attr($ticket->ticket_number) . '" data-source-subject="' . esc_attr($ticket->subject) . '"></div>';
        echo '<div class="gs-merge-direction" hidden></div>';
        echo '<div class="gs-confirm-actions gs-merge-actions"><button type="button" class="button gs-merge-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button></div>';
        echo '</div></div>';
        echo '</main></div>';
        echo '<div class="gs-customer-back gs-customer-back-bottom gs-ticket-bottom-nav"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div>';
    }

    private function render_message($message, $admin = false) {
        $class = 'gs-message gs-message-' . sanitize_html_class($message->author_type);
        echo '<article class="' . esc_attr($class) . '" data-message="' . (int) $message->id . '">';
        $sender_name = 'customer' === $message->author_type
            ? Guru_Support_Desk_Core::customer_display_name(null, $message->sender_email, $message->sender_name)
            : ($message->sender_name ?: $message->sender_email);
        $sender_html = '<strong>' . esc_html($sender_name) . '</strong>';
        if (in_array($message->author_type, array('agent', 'note'), true) && !empty($message->agent_user_id)) {
            $sender_agent = get_user_by('id', (int) $message->agent_user_id);
            if ($sender_agent instanceof WP_User) {
                $sender_html = $this->agent_name_html($sender_agent, true);
            }
        }
        echo '<header><div>' . wp_kses_post($sender_html);
        if ('system' === $message->author_type) {
            if (false !== strpos((string) $message->body_html, 'guru-support-customer-close')) {
                $system_label = __('Ticket closed by customer', 'guru-support-desk');
            } elseif (false !== strpos((string) $message->body_html, 'guru-support-close-notice')) {
                $system_label = __('Ticket closed notification', 'guru-support-desk');
            } else {
                $system_label = __('Automatic acknowledgment', 'guru-support-desk');
            }
            echo ' <span class="gs-system-label">' . esc_html($system_label) . '</span>';
        } elseif ('note' === $message->author_type) {
            echo ' <span class="gs-note-label">' . esc_html__('Internal Note', 'guru-support-desk') . '</span>';
        } elseif ('cc' === $message->author_type) {
            echo ' <span class="gs-cc-label">' . esc_html__('CC', 'guru-support-desk') . '</span>';
        }
        echo '<br><small>' . esc_html($message->sender_email) . '</small></div><time>' . esc_html(self::display_time($message->created_at)) . '</time></header>';

        if (!empty($message->cc_recipients)) {
            $message_ccs = json_decode((string) $message->cc_recipients, true);
            if (is_array($message_ccs) && $message_ccs) {
                $labels = array();
                foreach ($message_ccs as $cc) {
                    $email = sanitize_email($cc['email'] ?? '');
                    if (!$email) {
                        continue;
                    }
                    $name = sanitize_text_field($cc['name'] ?? '');
                    $labels[] = $name ? $name . ' <' . $email . '>' : $email;
                }
                if ($labels) {
                    echo '<div class="gs-message-cc-recipients"><strong>' . esc_html__('CC:', 'guru-support-desk') . '</strong> ' . esc_html(implode(', ', $labels)) . '</div>';
                }
            }
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- message_html() returns KSES-filtered conversation markup.
        echo '<div class="gs-message-body">' . $this->message_html($message, $admin) . '</div>';

        $attachments = array_values(array_filter(Guru_Support_Desk_DB::get_attachments($message->id), static function ($attachment) use ($message) {
            return !Guru_Support_Desk_Core::attachment_is_inline($message, $attachment);
        }));
        if ($attachments) {
            echo '<div class="gs-attachments"><strong>' . esc_html__('Attachments:', 'guru-support-desk') . '</strong> ';
            foreach ($attachments as $attachment) {
                $download_url = admin_url('admin-post.php?action=guru_support_download&id=' . (int) $attachment->id);
                if ($this->frontend_agent) {
                    $download_url = add_query_arg('frontend_agent', 1, $download_url);
                }
                $url = wp_nonce_url(
                    $download_url,
                    'guru_support_download_' . (int) $attachment->id
                );
                $preview = Guru_Support_Desk_Core::attachment_is_previewable_image($attachment);
                if ($preview) {
                    $url = add_query_arg('inline', '1', $url);
                }
                echo '<a href="' . esc_url($url) . '"' . ($preview ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . esc_html($attachment->original_name) . '</a> ';
            }
            echo '</div>';
        }

        if (0 === strpos((string) $message->send_status, 'failed') && $admin) {
            echo '<div class="gs-send-failed">' . esc_html__('Send failed.', 'guru-support-desk') . ' <button type="button" class="button gs-retry-message" data-message="' . (int) $message->id . '">' . esc_html__('Retry', 'guru-support-desk') . '</button></div>';
        }
        echo '</article>';
    }

    private function ticket_state_html($ticket) {
        $level = Guru_Support_Desk_Core::needs_reply_level($ticket);
        $customer_responded = Guru_Support_Desk_Core::customer_responded($ticket);
        ob_start();
        echo '<div class="gs-ticket-state"><span class="gs-status gs-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span>';
        if ($customer_responded) {
            $customer_reply_label = 'pending' === $ticket->status
                ? __('Customer Replied', 'guru-support-desk')
                : __('Customer Responded', 'guru-support-desk');
            echo '<span class="gs-status-line"><span class="gs-aging gs-customer-responded">' . esc_html($customer_reply_label) . '</span></span>';
        }
        if (in_array($level, array('attention', 'urgent'), true)) {
            echo '<span class="gs-status-line"><span class="gs-aging gs-aging-attention">' . esc_html__('Needs Reply', 'guru-support-desk') . '</span></span>';
        }
        if ('urgent' === $level) {
            echo '<span class="gs-status-line"><span class="gs-aging gs-aging-urgent">' . esc_html__('Urgent', 'guru-support-desk') . '</span></span>';
        } elseif ('new' === $ticket->status && !empty($ticket->staff_created) && !$customer_responded) {
            echo ' <span class="gs-staff-created">' . esc_html__('Staff Created', 'guru-support-desk') . '</span>';
        }
        if ($ticket->waiting_since && in_array($ticket->status, array('new', 'open'), true)) {
            echo '<span class="gs-ticket-waiting">' . esc_html(Guru_Support_Desk_Core::waiting_label($ticket->waiting_since)) . '</span>';
        }
        echo '</div>';
        return ob_get_clean();
    }

    private function message_html($message, $admin = false) {
        return Guru_Support_Desk_Core::conversation_message_html($message, true, $this->frontend_agent);
    }

    private function render_woo_summary($user_id) {
        if (!function_exists('wc_get_customer')) {
            return;
        }
        $customer = wc_get_customer($user_id);
        if (!$customer) {
            return;
        }

        echo '<div class="gs-woo-summary"><h4>' . esc_html__('WooCommerce', 'guru-support-desk') . '</h4>';
        /* translators: 1: Number of WooCommerce orders. 2: Formatted lifetime spend amount. */
        echo '<p>' . sprintf(esc_html__('%1$d orders, %2$s lifetime spend', 'guru-support-desk'), (int) $customer->get_order_count(), esc_html(wp_strip_all_tags(wc_price($customer->get_total_spent())))) . '</p>';

        if (function_exists('wc_get_orders')) {
            $orders = wc_get_orders(array('customer' => $user_id, 'limit' => 3, 'orderby' => 'date', 'order' => 'DESC'));
            if ($orders) {
                echo '<ul>';
                foreach ($orders as $order) {
                    echo '<li><a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html($order->get_order_number()) . '</a> - ' . wp_kses_post($order->get_formatted_order_total()) . '</li>';
                }
                echo '</ul>';
            }
        }
        echo '</div>';
    }


    private function render_add_ticket_modal() {
        echo '<div class="gs-modal" id="gs-add-ticket-modal" hidden>';
        echo '<button type="button" class="gs-modal-backdrop" data-gs-modal-close aria-label="' . esc_attr__('Close Add New Ticket', 'guru-support-desk') . '"></button>';
        echo '<div class="gs-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-add-ticket-title">';
        echo '<div class="gs-modal-head"><div><h2 id="gs-add-ticket-title">' . esc_html__('Add New Ticket', 'guru-support-desk') . '</h2><p>' . esc_html__('Start a new support conversation.', 'guru-support-desk') . '</p></div>';
        echo '<button type="button" class="gs-modal-close" data-gs-modal-close aria-label="' . esc_attr__('Close', 'guru-support-desk') . '">&times;</button></div>';
        echo '<form id="gs-add-ticket-form" class="gs-form-card">';
        echo '<div class="gs-form-grid">';
        echo '<label>' . esc_html__('Customer Name', 'guru-support-desk');
        echo '<span class="gs-customer-lookup">';
        echo '<input type="text" id="gs-add-ticket-customer-name" name="customer_name" autocomplete="off" aria-autocomplete="list" aria-controls="gs-customer-lookup-results" aria-busy="false">';
        echo '<span class="gs-customer-lookup-spinner" aria-hidden="true"></span>';
        echo '<span id="gs-customer-lookup-results" class="gs-customer-lookup-results" role="listbox" hidden></span>';
        echo '</span></label>';
        echo '<label>' . esc_html__('Customer Email', 'guru-support-desk') . '<input type="email" id="gs-add-ticket-customer-email" name="customer_email" required></label>';
        echo '</div>';
        echo '<label>' . esc_html__('Subject', 'guru-support-desk') . '<input type="text" name="subject" required></label>';
        echo '<label>' . esc_html__('Message', 'guru-support-desk') . '<textarea id="gs-add-ticket-body" class="gs-rich-editor" data-ticket="0" name="body" rows="10"></textarea></label>';
        echo '<label>' . esc_html__('Attachments', 'guru-support-desk') . '<input type="file" name="attachments[]" multiple></label>';
        echo '<div class="gs-modal-actions"><button type="button" class="button" data-gs-modal-close>' . esc_html__('Cancel', 'guru-support-desk') . '</button>';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Add Ticket', 'guru-support-desk') . '</button></div>';
        echo '</form></div></div>';
    }

    private function frontend_customer_scope_agent_id() {
        if (!$this->frontend_agent) {
            return 0;
        }

        $user_id = get_current_user_id();
        if (current_user_can('manage_options')) {
            return 0;
        }

        $role = Guru_Support_Desk_Core::agent_role($user_id);
        return in_array($role, array('main_agent', 'manager'), true) ? 0 : $user_id;
    }

    private function customer_access_allowed($user_id) {
        if (!$this->frontend_agent) {
            return true;
        }

        $agent_id = $this->frontend_customer_scope_agent_id();
        if (!$agent_id) {
            return true;
        }

        $user_id = (int) $user_id;
        if (!$user_id) {
            return false;
        }

        return absint(get_user_meta($user_id, 'guru_support_default_agent', true)) === $agent_id;
    }

    private function customer_ticket_count($user_id, $email) {
        $criteria = array(
            'customer_user' => (int) $user_id,
            'customer_email' => sanitize_email($email),
        );
        $result = Guru_Support_Desk_DB::query_tickets(
            'customer',
            '',
            1,
            1,
            $this->frontend_customer_scope_agent_id(),
            $criteria
        );
        return (int) $result['total'];
    }

    private function render_frontend_customer_results($rows) {
        echo '<div class="gs-table-wrap"><table class="gs-customer-table gs-front-customer-table"><thead><tr>';
        echo '<th>' . esc_html__('Customer', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Email', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Assigned Agent', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Tickets', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Latest Activity', 'guru-support-desk') . '</th>';
        echo '</tr></thead><tbody>';

        if (!$rows) {
            echo '<tr><td colspan="5">' . esc_html__('No customers found.', 'guru-support-desk') . '</td></tr>';
        }

        foreach ($rows as $row) {
            $user = !empty($row->customer_user_id) ? get_user_by('id', (int) $row->customer_user_id) : null;
            $name = $user ? $this->customer_display_name($user) : ($row->customer_name ?: $row->customer_email);
            $assigned_id = $user ? absint(get_user_meta((int) $user->ID, 'guru_support_default_agent', true)) : 0;
            $assigned_id = $assigned_id ?: Guru_Support_Desk_Core::main_agent_id();
            $assigned = $assigned_id ? get_user_by('id', $assigned_id) : false;
            $ticket_count = (int) $row->ticket_count;

            echo '<tr>';
            echo '<td><button type="button" class="gs-customer-link" data-user="' . (int) $row->customer_user_id . '" data-email="' . esc_attr($row->customer_email) . '"><strong>' . esc_html($name) . '</strong></button></td>';
            echo '<td><a href="mailto:' . esc_attr($row->customer_email) . '">' . esc_html($row->customer_email) . '</a></td>';
            echo '<td>';
            if ($assigned instanceof WP_User) {
                echo wp_kses_post($this->agent_name_html($assigned));
            } else {
                echo esc_html__('Former Agent', 'guru-support-desk');
            }
            echo '</td>';
            echo '<td>' . (int) $ticket_count . '</td>';
            echo '<td>' . esc_html(!empty($row->last_activity) ? self::display_time($row->last_activity) : '') . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';
    }

    private function render_frontend_customer_detail($user_id, $email, $args) {
        $user_id = (int) $user_id;
        $email = sanitize_email($email);
        $user = $user_id ? get_user_by('id', $user_id) : null;

        if (!$user && $email) {
            $user = Guru_Support_Desk_Core::customer_for_email($email);
            if ($user) {
                $user_id = (int) $user->ID;
            }
        }

        if (!$email && $user) {
            $email = $this->customer_user_email($user);
        }

        if (!$this->customer_access_allowed($user_id)) {
            echo '<div class="gs-front-card"><p>' . esc_html__('Customer not found or access denied.', 'guru-support-desk') . '</p></div>';
            return;
        }

        $status = !empty($args['queue_status']) ? sanitize_key($args['queue_status']) : '';
        $priority = !empty($args['priority']) ? sanitize_key($args['priority']) : '';
        $date_from = !empty($args['date_from']) ? sanitize_text_field($args['date_from']) : '';
        $date_to = !empty($args['date_to']) ? sanitize_text_field($args['date_to']) : '';
        $page = !empty($args['paged']) ? max(1, (int) $args['paged']) : 1;

        if (!in_array($status, array('new', 'open', 'pending', 'awaiting_reply', 'closed', 'trash'), true)) {
            $status = '';
        }
        if (!in_array($priority, array('urgent', 'high', 'normal', 'low'), true)) {
            $priority = '';
        }
        if (!$this->valid_filter_date($date_from)) {
            $date_from = '';
        }
        if (!$date_from || !$this->valid_filter_date($date_to) || $date_to < $date_from) {
            $date_to = '';
        }

        $criteria = array(
            'status' => $status,
            'priority' => $priority,
            'date_from' => $date_from,
            'date_to' => $date_to,
            'customer_user' => $user_id,
            'customer_email' => $email,
        );

        $result = Guru_Support_Desk_DB::query_tickets(
            'customer',
            '',
            $page,
            20,
            $this->frontend_customer_scope_agent_id(),
            $criteria
        );

        $summary_result = Guru_Support_Desk_DB::query_tickets(
            'customer',
            '',
            1,
            1,
            $this->frontend_customer_scope_agent_id(),
            array(
                'customer_user' => $user_id,
                'customer_email' => $email,
            )
        );

        if (!$user && !$summary_result['total']) {
            echo '<div class="gs-front-card"><p>' . esc_html__('Customer not found.', 'guru-support-desk') . '</p></div>';
            return;
        }

        $name = $user ? $this->customer_display_name($user) : $email;
        if (!$name && !empty($result['items'][0])) {
            $name = $result['items'][0]->customer_name ?: $email;
        }

        $assigned_id = $user ? absint(get_user_meta($user_id, 'guru_support_default_agent', true)) : 0;
        $assigned_id = $assigned_id ?: Guru_Support_Desk_Core::main_agent_id();
        $assigned = $assigned_id ? get_user_by('id', $assigned_id) : false;

        echo '<div class="gs-section-head"><div>';
        echo '<div class="gs-customer-back gs-customer-back-top"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div></div></div>';

        echo '<div class="gs-customer-detail-grid">';
        echo '<section class="gs-card">';
        echo '<h3>' . esc_html($name ?: $email) . '</h3>';
        echo '<p><a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a></p>';
        echo '<p><strong>' . esc_html__('Assigned Agent:', 'guru-support-desk') . '</strong> ';
        echo $assigned instanceof WP_User ? wp_kses_post($this->agent_name_html($assigned)) : esc_html__('Former Agent', 'guru-support-desk');
        echo '</p></section>';
        echo '<section class="gs-card"><h3>' . esc_html__('Support Summary', 'guru-support-desk') . '</h3>';
        echo '<dl class="gs-customer-stats">';
        echo '<div><dt>' . esc_html__('Total Tickets', 'guru-support-desk') . '</dt><dd>' . (int) $summary_result['total'] . '</dd></div>';
        echo '<div><dt>' . esc_html__('Latest Activity', 'guru-support-desk') . '</dt><dd>' . esc_html(!empty($summary_result['items'][0]) ? self::display_time($summary_result['items'][0]->last_message_at) : __('No tickets yet', 'guru-support-desk')) . '</dd></div>';
        echo '</dl></section></div>';

        echo '<section class="gs-card gs-customer-history"><h3>' . esc_html__('Tickets', 'guru-support-desk') . '</h3>';
        echo '<div class="gs-bulk-actions gs-working-toolbar gs-customer-ticket-toolbar">';
        echo '<form class="gs-working-filters gs-customer-ticket-filters" method="get">';
        echo '<input type="hidden" name="tab" value="customers">';
        echo '<input type="hidden" name="customer_user" value="' . (int) $user_id . '">';
        echo '<input type="hidden" name="customer_email" value="' . esc_attr($email) . '">';

        echo '<label><span>' . esc_html__('Status', 'guru-support-desk') . '</span><select name="queue_status">';
        echo '<option value="">' . esc_html__('All Statuses', 'guru-support-desk') . '</option>';
        foreach (array('new', 'open', 'pending', 'awaiting_reply', 'closed') as $status_key) {
            echo '<option value="' . esc_attr($status_key) . '"' . selected($status, $status_key, false) . '>' . esc_html(Guru_Support_Desk_Core::status_label($status_key)) . '</option>';
        }
        echo '<option value="trash"' . selected($status, 'trash', false) . '>' . esc_html__('Trash', 'guru-support-desk') . '</option>';
        echo '</select></label>';

        echo '<label><span>' . esc_html__('Priority', 'guru-support-desk') . '</span><select name="priority">';
        echo '<option value="">' . esc_html__('All Priorities', 'guru-support-desk') . '</option>';
        foreach (array('urgent' => __('Urgent', 'guru-support-desk'), 'high' => __('High', 'guru-support-desk'), 'normal' => __('Normal', 'guru-support-desk'), 'low' => __('Low', 'guru-support-desk')) as $priority_key => $priority_label) {
            echo '<option value="' . esc_attr($priority_key) . '"' . selected($priority, $priority_key, false) . '>' . esc_html($priority_label) . '</option>';
        }
        echo '</select></label>';

        echo '<label><span>' . esc_html__('From', 'guru-support-desk') . '</span><input type="date" name="date_from" value="' . esc_attr($date_from) . '"></label>';
        echo '<label><span>' . esc_html__('To', 'guru-support-desk') . '</span><input type="date" name="date_to" value="' . esc_attr($date_to) . '"' . (!$date_from ? ' disabled' : '') . '></label>';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Filter', 'guru-support-desk') . '</button>';
        $clear_url = add_query_arg(
            array(
                'tab' => 'customers',
                'customer_user' => $user_id,
                'customer_email' => $email,
            ),
            Guru_Support_Desk_Core::ticket_url()
        );
        echo '<a class="button gs-clear-filters" href="' . esc_url($clear_url) . '">' . esc_html__('Clear Filters', 'guru-support-desk') . '</a>';
        echo '</form></div>';

        $this->render_customer_ticket_table($result, $criteria);
        echo '</section>';

        echo '<div class="gs-customer-back gs-customer-back-bottom"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div>';
    }

    private function render_customer_ticket_table($result, $criteria) {
        $page = (int) $result['page'];
        $can_assign = $this->can_reassign_current_user();
        $agents = $can_assign ? $this->agent_users() : array();
        $table_classes = $this->frontend_agent ? 'gs-ticket-table' : 'widefat fixed striped gs-ticket-table';

        echo '<div class="gs-table-wrap"><table class="' . esc_attr($table_classes) . '" data-filter="customer" data-page="' . esc_attr($page) . '"><thead><tr>';
        echo '<th class="gs-col-ticket">' . esc_html__('Ticket', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-status">' . esc_html__('Status', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-customer">' . esc_html__('Customer', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-subject">' . esc_html__('Subject', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-agent">' . esc_html__('Agent', 'guru-support-desk') . '</th>';
        echo '<th class="gs-col-activity">' . esc_html__('Last Activity', 'guru-support-desk') . '</th>';
        echo '</tr></thead><tbody>';

        if (!$result['items']) {
            echo '<tr><td colspan="6">' . esc_html__('No tickets found.', 'guru-support-desk') . '</td></tr>';
        }

        $trash_pair_index = 0;
        foreach ($result['items'] as $ticket) {
            $agent = get_user_by('id', (int) $ticket->agent_user_id);
            $ticket_priority = !empty($ticket->priority) ? sanitize_key($ticket->priority) : 'normal';
            if (!in_array($ticket_priority, array('urgent', 'high', 'normal', 'low'), true)) {
                $ticket_priority = 'normal';
            }

            $trash_pair_class = '';
            if (!empty($ticket->trashed_at)) {
                $trash_pair_index++;
                $trash_pair_class = 'gs-trash-pair gs-trash-pair-' . (1 === $trash_pair_index % 2 ? 'odd' : 'even');
            }

            echo '<tr' . ($trash_pair_class ? ' class="' . esc_attr($trash_pair_class) . '"' : '') . '>';
            echo '<td class="gs-col-ticket"><button type="button" class="gs-ticket-link" data-ticket="' . (int) $ticket->id . '">' . esc_html($ticket->ticket_number) . '</button></td>';
            echo '<td class="gs-col-status"><div class="gs-status-stack"><div class="gs-status-badges"><span class="gs-status gs-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span>';
            echo '<span class="gs-priority gs-priority-' . esc_attr($ticket_priority) . '">' . esc_html(ucfirst($ticket_priority)) . '</span>';
            if (!empty($ticket->trashed_at)) {
                echo '<span class="gs-trash-label">' . esc_html__('Trashed', 'guru-support-desk') . '</span>';
            }
            echo '</div></div></td>';

            $customer_name = Guru_Support_Desk_Core::customer_display_name((int) $ticket->customer_user_id, $ticket->customer_email, $ticket->customer_name);
            echo '<td class="gs-col-customer"><strong>' . esc_html($customer_name ?: $ticket->customer_email) . '</strong><br><small>' . esc_html($ticket->customer_email) . '</small></td>';
            echo '<td class="gs-col-subject">' . esc_html($ticket->subject) . '</td>';
            echo '<td class="gs-col-agent">';
            if ($can_assign && empty($ticket->trashed_at)) {
                $this->render_ticket_agent_select($ticket, $agents, 'gs-ticket-agent gs-ticket-agent-inline');
            } else {
                echo $agent ? wp_kses_post($this->agent_name_html($agent)) : esc_html__('Former Agent', 'guru-support-desk');
            }
            echo '</td>';
            echo '<td class="gs-col-activity">' . esc_html(self::display_time($ticket->last_message_at)) . '</td>';
            echo '</tr>';

            if (!empty($ticket->trashed_at)) {
                echo '<tr class="gs-trash-actions ' . esc_attr($trash_pair_class) . '"><td colspan="6">';
                echo '<button type="button" class="button gs-restore-ticket" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Restore', 'guru-support-desk') . '</button>';
                if (current_user_can('guru_support_delete_tickets')) {
                    echo ' <button type="button" class="button gs-delete-ticket gs-button-danger-outline" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Delete Permanently', 'guru-support-desk') . '</button>';
                }
                echo '</td></tr>';
            }
        }

        echo '</tbody></table></div>';

        if ($result['pages'] > 1) {
            echo '<nav class="gs-pagination gs-customer-ticket-pagination" aria-label="' . esc_attr__('Customer ticket pages', 'guru-support-desk') . '">';
            for ($i = 1; $i <= $result['pages']; $i++) {
                printf(
                    '<button type="button" class="button gs-customer-ticket-page %s" data-page="%s" data-user="%d" data-email="%s"%s>%s</button>',
                    $i === $page ? 'button-primary' : '',
                    esc_attr($i),
                    (int) $criteria['customer_user'],
                    esc_attr($criteria['customer_email']),
                    disabled($i, $page, false),
                    esc_html($i)
                );
            }
            echo '</nav>';
        }
    }

    private function render_customers($args) {
        $search = !empty($args['search']) ? sanitize_text_field($args['search']) : '';
        $customer_user = !empty($args['customer_user']) ? absint($args['customer_user']) : 0;
        $customer_email = !empty($args['customer_email']) ? sanitize_email($args['customer_email']) : '';

        if ($customer_user || $customer_email) {
            $this->render_customer_detail($customer_user, $customer_email, $args);
            return;
        }

        if ($this->frontend_agent) {
            echo '<div class="gs-section-head"><div><h2>' . esc_html__('Customers', 'guru-support-desk') . '</h2>';
            echo '<p>' . esc_html__('Customers available to your support account.', 'guru-support-desk') . '</p>';
            echo '<div class="gs-customer-back gs-customer-back-top"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div></div></div>';
            echo '<div class="gs-ticket-tools gs-customer-tools">';
            echo '<form class="gs-ticket-search gs-customer-search">';
            echo '<label class="gs-customer-search-label" for="gs-customer-search-input">' . esc_html__('Search Customers', 'guru-support-desk') . '</label>';
            echo '<span class="gs-customer-search-field"><input id="gs-customer-search-input" type="search" name="search" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Name or email', 'guru-support-desk') . '" autocomplete="off" aria-busy="false"><span class="gs-customer-search-spinner" aria-hidden="true"></span></span>';
            echo '</form></div>';
            echo '<div class="gs-customer-results" aria-live="polite">';
            $this->render_frontend_customer_results($this->customer_directory_rows($search));
            echo '</div>';
            echo '<div class="gs-customer-back gs-customer-back-bottom"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div>';
            return;
        }

        echo '<div class="gs-section-head"><div><h2>' . esc_html__('Customers', 'guru-support-desk') . '</h2><p>' . esc_html__('Support contacts with optional WordPress and WooCommerce customer associations.', 'guru-support-desk') . '</p></div></div>';
        echo '<div class="gs-ticket-tools gs-customer-tools">';
        echo '<form class="gs-ticket-search gs-customer-search">';
        echo '<label class="gs-customer-search-label" for="gs-customer-search-input">' . esc_html__('Search Customers', 'guru-support-desk') . '</label>';
        echo '<span class="gs-customer-search-field"><input id="gs-customer-search-input" type="search" name="search" value="' . esc_attr($search) . '" autocomplete="off" aria-busy="false"><span class="gs-customer-search-spinner" aria-hidden="true"></span></span>';
        echo '</form>';
        echo '</div>';

        echo '<div class="gs-customer-results" aria-live="polite">';
        $this->render_customer_results($this->customer_directory_rows($search), $search);
        echo '</div>';

        $this->render_customer_tickets_modal();
    }

    private function render_customer_results($rows, $search = '') {
        if ($this->frontend_agent) {
            $this->render_frontend_customer_results($rows);
            return;
        }

        echo '<div class="gs-table-wrap"><table class="widefat fixed striped gs-customer-table"><thead><tr>';
        echo '<th>' . esc_html__('Customer', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Association', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Default Support Agent', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Active Tickets', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Last Ticket', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Actions', 'guru-support-desk') . '</th>';
        echo '</tr></thead><tbody>';

        if (!$rows) {
            echo '<tr><td colspan="6">' . esc_html__('No customers found.', 'guru-support-desk') . '</td></tr>';
        }

        foreach ($rows as $row) {
            $user = !empty($row->customer_user_id) ? get_user_by('id', (int) $row->customer_user_id) : null;
            $name = $user ? $this->customer_display_name($user) : ($row->customer_name ?: $row->customer_email);

            $website = Guru_Support_Desk_Core::customer_website($user);

            echo '<tr>';
            echo '<td><button type="button" class="gs-customer-link" data-user="' . (int) $row->customer_user_id . '" data-email="' . esc_attr($row->customer_email) . '"><strong>' . esc_html($name) . '</strong></button><br><small>' . esc_html($row->customer_email) . '</small>';
            if ($website) {
                echo '<br><small><a href="' . esc_url($website) . '" target="_blank" rel="noopener noreferrer">' . esc_html($website) . '</a></small>';
            }
            echo '</td>';
            echo '<td><span class="gs-customer-type">' . esc_html($this->customer_type_label($user)) . '</span></td>';
            echo '<td>';
            if ($user) {
                $this->render_customer_agent_select((int) $user->ID);
            } else {
                echo wp_kses_post($this->main_agent_html());
            }
            echo '</td>';
            /* translators: %d: Total number of support tickets for the customer. */
            $ticket_total = sprintf(esc_html__('%d total', 'guru-support-desk'), (int) $row->ticket_count);
            echo '<td><strong>' . esc_html((string) (int) $row->active_ticket_count) . '</strong><br><small>' . esc_html($ticket_total) . '</small></td>';
            echo '<td>';
            if (!empty($row->last_ticket_number)) {
                if (!empty($row->last_ticket_id)) {
                    echo '<button type="button" class="gs-ticket-link" data-ticket="' . (int) $row->last_ticket_id . '">' . esc_html($row->last_ticket_number) . '</button>';
                } else {
                    echo '<span class="gs-ticket-number">' . esc_html($row->last_ticket_number) . '</span>';
                }
                $last_ticket_at = !empty($row->last_ticket_at) ? $row->last_ticket_at : $row->last_activity;
                if (!empty($last_ticket_at)) {
                    echo '<br><small>' . esc_html(self::display_time($last_ticket_at)) . '</small>';
                }
            } else {
                echo '<span class="gs-muted">' . esc_html__('No tickets yet', 'guru-support-desk') . '</span>';
            }
            echo '</td>';
            echo '<td class="gs-customer-actions"><button type="button" class="button gs-view-customer-tickets" data-user="' . (int) $row->customer_user_id . '" data-email="' . esc_attr($row->customer_email) . '" data-name="' . esc_attr($name) . '">' . esc_html__('View Tickets', 'guru-support-desk') . '</button></td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';

        if ('' === $search) {
            echo '<p class="description gs-customer-note">' . esc_html__('This list shows customers with Guru Support Desk ticket history. Each customer appears once, and live search only filters this support-customer list.', 'guru-support-desk') . '</p>';
        }
    }

    private function render_customer_tickets_modal() {
        echo '<div class="gs-modal" id="gs-customer-tickets-modal" hidden>';
        echo '<button type="button" class="gs-modal-backdrop" data-gs-customer-tickets-close aria-label="' . esc_attr__('Close Customer Tickets', 'guru-support-desk') . '"></button>';
        echo '<div class="gs-modal-dialog gs-customer-tickets-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-customer-tickets-title">';
        echo '<div class="gs-modal-head"><div><h2 id="gs-customer-tickets-title">' . esc_html__('Customer Tickets', 'guru-support-desk') . '</h2><p id="gs-customer-tickets-email"></p></div>';
        echo '<button type="button" class="gs-modal-close" data-gs-customer-tickets-close aria-label="' . esc_attr__('Close', 'guru-support-desk') . '">&times;</button></div>';
        echo '<div id="gs-customer-tickets-body" class="gs-customer-tickets-body" aria-live="polite"></div>';
        echo '</div></div>';
    }

    private function customer_ticket_history_html($tickets) {
        ob_start();

        if (!$tickets) {
            echo '<p class="gs-customer-ticket-empty">' . esc_html__('No tickets found for this customer.', 'guru-support-desk') . '</p>';
            return ob_get_clean();
        }

        echo '<div class="gs-customer-ticket-list">';
        foreach ($tickets as $ticket) {
            $available = !empty($ticket->ticket_id);
            echo '<div class="gs-customer-ticket-row">';
            echo '<div class="gs-customer-ticket-main"><div class="gs-customer-ticket-heading">';
            if ($available) {
                echo '<button type="button" class="gs-customer-ticket-link" data-ticket="' . (int) $ticket->ticket_id . '">' . esc_html($ticket->ticket_number) . '</button>';
            } else {
                echo '<strong class="gs-customer-ticket-number">' . esc_html($ticket->ticket_number) . '</strong>';
            }
            if ($available && !empty($ticket->subject)) {
                echo '<span class="gs-customer-ticket-subject">' . esc_html($ticket->subject) . '</span>';
            }
            echo '</div>';
            if (!empty($ticket->issued_at)) {
                echo '<small>' . esc_html(self::display_time($ticket->issued_at)) . '</small>';
            }
            echo '</div>';

            echo '<div class="gs-customer-ticket-state">';
            if (!$available) {
                echo '<span class="gs-customer-ticket-deleted">' . esc_html__('Permanently Deleted', 'guru-support-desk') . '</span>';
            } else {
                echo '<span class="gs-status gs-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span>';
                if (!empty($ticket->trashed_at)) {
                    echo '<span class="gs-trash-label">' . esc_html__('Trashed', 'guru-support-desk') . '</span>';
                }
            }
            echo '</div>';
            echo '</div>';
        }
        echo '</div>';

        return ob_get_clean();
    }


    private function customer_directory_rows($search = '') {
        $directory = array();
        $customer_user_ids = null;
        $scope_agent_id = $this->frontend_customer_scope_agent_id();

        if ($scope_agent_id) {
            $customer_user_ids = get_users(array(
                'fields' => 'ids',
                'number' => -1,
                'meta_key' => 'guru_support_default_agent',
                'meta_value' => (string) $scope_agent_id,
            ));
        }

        foreach (Guru_Support_Desk_DB::customer_rows($search, $customer_user_ids, $scope_agent_id) as $row) {
            $email = sanitize_email($row->customer_email);
            if (!$email) {
                continue;
            }

            $user = !empty($row->customer_user_id) ? get_user_by('id', (int) $row->customer_user_id) : Guru_Support_Desk_Core::customer_for_email($email);
            $user_id = $user ? (int) $user->ID : 0;
            $key = $user_id ? 'user:' . $user_id : 'email:' . strtolower($email);
            $name = $user ? $this->customer_display_name($user) : ($row->customer_name ?: $email);
            if ($user) {
                Guru_Support_Desk_DB::associate_customer($user_id, $email, $name);
            }

            if (!isset($directory[$key])) {
                $directory[$key] = (object) array(
                    'customer_name' => $name,
                    'customer_email' => $email,
                    'customer_user_id' => $user_id,
                    'ticket_count' => (int) $row->ticket_count,
                    'active_ticket_count' => (int) $row->active_ticket_count,
                    'last_activity' => (string) $row->last_activity,
                    'last_ticket_at' => (string) $row->last_ticket_at,
                    'last_ticket_id' => (int) $row->last_ticket_id,
                    'last_ticket_number' => (string) $row->last_ticket_number,
                );
                continue;
            }

            $customer = $directory[$key];
            $customer->ticket_count += (int) $row->ticket_count;
            $customer->active_ticket_count += (int) $row->active_ticket_count;

            if (!empty($row->last_activity) && (empty($customer->last_activity) || $row->last_activity > $customer->last_activity)) {
                $customer->customer_name = $name;
                $customer->customer_email = $email;
                $customer->last_activity = (string) $row->last_activity;
            }

            if (!empty($row->last_ticket_number)) {
                $current_number = (int) preg_replace('/\D+/', '', (string) $customer->last_ticket_number);
                $row_number = (int) preg_replace('/\D+/', '', (string) $row->last_ticket_number);
                if (!$customer->last_ticket_number || $row_number > $current_number) {
                    $customer->last_ticket_at = (string) $row->last_ticket_at;
                    $customer->last_ticket_id = (int) $row->last_ticket_id;
                    $customer->last_ticket_number = (string) $row->last_ticket_number;
                }
            }
        }

        $rows = array_values($directory);

        if ($this->frontend_agent) {
            $rows = array_values(array_filter($rows, function ($row) {
                return $this->customer_access_allowed((int) $row->customer_user_id);
            }));
        }

        if ('' !== $search) {
            $needle = strtolower($search);
            $rows = array_values(array_filter($rows, static function ($row) use ($needle) {
                return false !== strpos(strtolower((string) $row->customer_name), $needle)
                    || false !== strpos(strtolower((string) $row->customer_email), $needle);
            }));
        }

        usort($rows, static function ($a, $b) {
            if ($a->last_activity && $b->last_activity && $a->last_activity !== $b->last_activity) {
                return strcmp($b->last_activity, $a->last_activity);
            }
            if ($a->last_activity && !$b->last_activity) {
                return -1;
            }
            if (!$a->last_activity && $b->last_activity) {
                return 1;
            }
            return strcasecmp((string) $a->customer_name, (string) $b->customer_name);
        });

        return $rows;
    }

    private function customer_display_name($user) {
        return Guru_Support_Desk_Core::customer_display_name($user);
    }

    private function customer_user_email($user) {
        if (!$user instanceof WP_User) {
            return '';
        }

        $billing_email = sanitize_email((string) get_user_meta($user->ID, 'billing_email', true));
        return $billing_email ?: sanitize_email($user->user_email);
    }

    private function customer_type_label($user) {
        if (!$user instanceof WP_User) {
            return __('Email Contact', 'guru-support-desk');
        }

        return $this->is_woo_customer($user)
            ? __('WooCommerce Customer', 'guru-support-desk')
            : __('WordPress User', 'guru-support-desk');
    }

    private function is_woo_customer($user) {
        if (!$user instanceof WP_User || !class_exists('WooCommerce')) {
            return false;
        }

        $roles = (array) $user->roles;
        return in_array('customer', $roles, true) || (bool) get_user_meta($user->ID, 'billing_email', true);
    }

    private function main_agent_label() {
        $main = get_user_by('id', Guru_Support_Desk_Core::main_agent_id());
        if ($main) {
            /* translators: %s: Main support agent display name. */
            return sprintf(__('Main Agent: %s', 'guru-support-desk'), $main->display_name);
        }
        return __('Main Agent', 'guru-support-desk');
    }

    private function main_agent_html() {
        $main = get_user_by('id', Guru_Support_Desk_Core::main_agent_id());
        return $main instanceof WP_User
            ? '<span class="gs-main-agent-fallback">' . $this->agent_name_html($main) . '</span>'
            : '<span class="gs-main-agent-fallback">' . esc_html__('Main Agent', 'guru-support-desk') . '</span>';
    }

    private function render_customer_agent_select($user_id) {
        $user_id = (int) $user_id;
        $assigned = absint(get_user_meta($user_id, 'guru_support_default_agent', true));
        if ($assigned && !Guru_Support_Desk_Core::is_agent($assigned)) {
            $assigned = 0;
        }

        $agents = $this->agent_users();
        $active_id = $assigned ?: Guru_Support_Desk_Core::main_agent_id();
        $active = $active_id ? get_user_by('id', $active_id) : false;
        $active_name = $active instanceof WP_User ? ($active->display_name ?: $active->user_login) : '';

        echo '<span class="gs-agent-select-wrap">';
        $active_avatar_html = $active instanceof WP_User
            ? $this->agent_avatar_html($active->ID, $active_name, 'gs-agent-select-avatar')
            : '<img class="gs-agent-avatar gs-agent-select-avatar" src="" alt="" hidden>';
        echo wp_kses_post($active_avatar_html);
        echo '<select class="gs-customer-agent" data-user="' . esc_attr((string) $user_id) . '" aria-label="' . esc_attr__('Default Support Agent', 'guru-support-desk') . '">';
        $main_id = Guru_Support_Desk_Core::main_agent_id();
        echo '<option value="0" data-avatar="' . esc_url($this->agent_avatar_url($main_id)) . '"' . selected(0, $assigned, false) . '>' . esc_html($this->main_agent_label()) . '</option>';
        foreach ($agents as $agent) {
            echo '<option value="' . (int) $agent->ID . '" data-avatar="' . esc_url($this->agent_avatar_url($agent->ID)) . '"' . selected((int) $agent->ID, $assigned, false) . '>' . esc_html($agent->display_name ?: $agent->user_login) . '</option>';
        }
        echo '</select></span>';
    }

    private function render_customer_detail($user_id, $email, $args = array()) {
        if ($this->frontend_agent) {
            $this->render_frontend_customer_detail($user_id, $email, $args);
            return;
        }

        $user_id = (int) $user_id;
        $email = sanitize_email($email);
        $user = $user_id ? get_user_by('id', $user_id) : null;

        if (!$user && $email) {
            $user = Guru_Support_Desk_Core::customer_for_email($email);
            if ($user) {
                $user_id = (int) $user->ID;
            }
        }

        if (!$email && $user) {
            $email = $this->customer_user_email($user);
        }

        $tickets = Guru_Support_Desk_DB::customer_tickets_admin($user_id, $email);
        if (!$user && !$tickets) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Customer not found.', 'guru-support-desk') . '</p></div>';
            return;
        }

        $name = $user ? $this->customer_display_name($user) : '';
        if (!$name && $tickets) {
            $name = $tickets[0]->customer_name ?: $email;
        }

        $active = 0;
        foreach ($tickets as $ticket) {
            if (in_array($ticket->status, array('new', 'open', 'pending', 'awaiting_reply'), true)) {
                $active++;
            }
        }

        echo '<div class="gs-section-head"><div>';
        echo '<button type="button" class="button-link gs-back-customers">&larr; ' . esc_html__('Back to Customers', 'guru-support-desk') . '</button>';
        echo '<h2>' . esc_html($name ?: $email) . '</h2>';
        echo '<p>' . esc_html($email) . ' <span class="gs-customer-type">' . esc_html($this->customer_type_label($user)) . '</span></p>';
        echo '</div></div>';

        echo '<div class="gs-customer-detail-grid">';
        echo '<section class="gs-card"><h3>' . esc_html__('Customer', 'guru-support-desk') . '</h3>';
        if ($user) {
            $edit_user_link = get_edit_user_link($user_id);
            echo '<p><strong>' . esc_html__('WordPress User:', 'guru-support-desk') . '</strong> ';
            if ($edit_user_link) {
                echo '<a href="' . esc_url($edit_user_link) . '">' . esc_html($user->user_login) . '</a>';
            } else {
                echo esc_html($user->user_login);
            }
            echo '</p>';
            echo '<label class="gs-customer-agent-field"><span>' . esc_html__('Default Support Agent', 'guru-support-desk') . '</span>';
            $this->render_customer_agent_select($user_id);
            echo '</label>';
            echo '<p class="description">' . esc_html__('Choose Main Agent to use the global fallback for future tickets.', 'guru-support-desk') . '</p>';
            if ($this->is_woo_customer($user)) {
                $this->render_woo_summary($user_id);
            }
        } else {
            echo '<p>' . esc_html__('This is an email-only support contact. Future tickets use the Main Agent until the email is associated with a WordPress customer.', 'guru-support-desk') . '</p>';
            echo wp_kses_post('<p><strong>' . esc_html__('Default Support Agent:', 'guru-support-desk') . '</strong> ' . $this->main_agent_html() . '</p>');
        }
        echo '</section>';

        echo '<section class="gs-card"><h3>' . esc_html__('Support Summary', 'guru-support-desk') . '</h3>';
        echo '<dl class="gs-customer-stats">';
        echo '<div><dt>' . esc_html__('Active Tickets', 'guru-support-desk') . '</dt><dd>' . (int) $active . '</dd></div>';
        echo '<div><dt>' . esc_html__('Total Tickets', 'guru-support-desk') . '</dt><dd>' . esc_html((string) count($tickets)) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Last Activity', 'guru-support-desk') . '</dt><dd>' . esc_html($tickets ? self::display_time($tickets[0]->last_message_at) : __('No tickets yet', 'guru-support-desk')) . '</dd></div>';
        echo '</dl>';
        echo '</section>';
        echo '</div>';

        echo '<section class="gs-card gs-customer-history"><h3>' . esc_html__('Ticket History', 'guru-support-desk') . '</h3>';
        echo '<div class="gs-table-wrap"><table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Ticket', 'guru-support-desk') . '</th><th>' . esc_html__('Status', 'guru-support-desk') . '</th><th>' . esc_html__('Subject', 'guru-support-desk') . '</th><th>' . esc_html__('Last Activity', 'guru-support-desk') . '</th>';
        echo '</tr></thead><tbody>';

        if (!$tickets) {
            echo '<tr><td colspan="4">' . esc_html__('No tickets yet.', 'guru-support-desk') . '</td></tr>';
        }

        foreach ($tickets as $ticket) {
            echo '<tr>';
            echo '<td><button type="button" class="gs-ticket-link" data-ticket="' . (int) $ticket->id . '">' . esc_html($ticket->ticket_number) . '</button></td>';
            echo '<td><span class="gs-status gs-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span></td>';
            echo '<td>' . esc_html($ticket->subject) . '</td>';
            echo '<td>' . esc_html(self::display_time($ticket->last_message_at)) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div></section>';
        echo '<div class="gs-customer-back gs-customer-back-bottom"><button type="button" class="button gs-back-tickets">&larr; ' . esc_html__('Back to Tickets', 'guru-support-desk') . '</button></div>';
    }


    private function render_activity($args = array()) {
        $agent_id = !empty($args['activity_agent']) ? absint($args['activity_agent']) : 0;
        $event = !empty($args['activity_event']) ? sanitize_key($args['activity_event']) : '';
        $search = !empty($args['activity_search']) ? sanitize_text_field($args['activity_search']) : '';
        $date_from = !empty($args['activity_from']) ? sanitize_text_field($args['activity_from']) : '';
        $date_to = !empty($args['activity_to']) ? sanitize_text_field($args['activity_to']) : '';
        $page = !empty($args['activity_page']) ? max(1, (int) $args['activity_page']) : 1;

        if (!$this->valid_filter_date($date_from)) {
            $date_from = '';
        }
        if (!$this->valid_filter_date($date_to) || ($date_from && $date_to < $date_from)) {
            $date_to = '';
        }

        $criteria = array(
            'actor_user_id' => $agent_id,
            'event_type' => $event,
            'search' => $search,
            'date_from' => $date_from,
            'date_to' => $date_to,
        );
        $result = Guru_Support_Desk_DB::query_activity($criteria, $page, 30);
        $agents = $this->agent_users();
        $event_types = Guru_Support_Desk_DB::activity_event_types();

        echo '<div class="gs-section-head"><div><h2>' . esc_html__('Activity', 'guru-support-desk') . '</h2><p>' . esc_html__('Audit trail of important Guru Support Desk actions.', 'guru-support-desk') . '</p></div></div>';
        echo '<form class="gs-card gs-activity-filters" method="get" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="guru-support-desk"><input type="hidden" name="tab" value="activity">';

        echo '<label><span>' . esc_html__('Agent', 'guru-support-desk') . '</span><select name="activity_agent"><option value="0">' . esc_html__('All Agents', 'guru-support-desk') . '</option>';
        foreach ($agents as $agent) {
            echo '<option value="' . (int) $agent->ID . '"' . selected($agent_id, (int) $agent->ID, false) . '>' . esc_html($agent->display_name ?: $agent->user_login) . '</option>';
        }
        echo '</select></label>';

        echo '<label><span>' . esc_html__('Event', 'guru-support-desk') . '</span><select name="activity_event"><option value="">' . esc_html__('All Events', 'guru-support-desk') . '</option>';
        foreach ($event_types as $event_type) {
            echo '<option value="' . esc_attr($event_type) . '"' . selected($event, $event_type, false) . '>' . esc_html(ucwords(str_replace('_', ' ', $event_type))) . '</option>';
        }
        echo '</select></label>';

        echo '<label class="gs-activity-search"><span>' . esc_html__('Ticket / Customer', 'guru-support-desk') . '</span><input type="search" name="activity_search" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Ticket number, customer, or action', 'guru-support-desk') . '"></label>';
        echo '<label><span>' . esc_html__('From', 'guru-support-desk') . '</span><input type="date" name="activity_from" value="' . esc_attr($date_from) . '"></label>';
        echo '<label><span>' . esc_html__('To', 'guru-support-desk') . '</span><input type="date" name="activity_to" value="' . esc_attr($date_to) . '"></label>';
        echo '<div class="gs-activity-filter-actions"><button type="submit" class="button button-primary">' . esc_html__('Filter', 'guru-support-desk') . '</button><a class="button" href="' . esc_url(admin_url('admin.php?page=guru-support-desk&tab=activity')) . '">' . esc_html__('Clear Filters', 'guru-support-desk') . '</a></div>';
        echo '</form>';

        echo '<div class="gs-table-wrap"><table class="widefat striped gs-activity-table"><thead><tr><th>' . esc_html__('Date / Time', 'guru-support-desk') . '</th><th>' . esc_html__('Agent', 'guru-support-desk') . '</th><th>' . esc_html__('Action', 'guru-support-desk') . '</th><th>' . esc_html__('Ticket', 'guru-support-desk') . '</th><th>' . esc_html__('Customer', 'guru-support-desk') . '</th></tr></thead><tbody>';
        if (!$result['items']) {
            echo '<tr><td colspan="5">' . esc_html__('No activity found.', 'guru-support-desk') . '</td></tr>';
        }
        foreach ($result['items'] as $item) {
            $actor = $item->actor_user_id ? get_user_by('id', (int) $item->actor_user_id) : false;
            $actor_name = $actor instanceof WP_User ? ($actor->display_name ?: $actor->user_login) : __('System', 'guru-support-desk');
            echo '<tr><td>' . esc_html(self::display_time($item->created_at)) . '</td><td>' . esc_html($actor_name) . '</td>';
            echo '<td><strong>' . esc_html(ucwords(str_replace('_', ' ', $item->event_type))) . '</strong><br><span>' . esc_html($item->message) . '</span></td><td>';
            if ($item->ticket_id && Guru_Support_Desk_DB::get_ticket((int) $item->ticket_id)) {
                echo '<button type="button" class="gs-ticket-link" data-ticket="' . (int) $item->ticket_id . '">' . esc_html($item->ticket_number ?: ('#' . (int) $item->ticket_id)) . '</button>';
            } else {
                echo esc_html($item->ticket_number);
            }
            echo '</td><td>';
            if ($item->customer_name) {
                echo '<strong>' . esc_html($item->customer_name) . '</strong>';
            }
            if ($item->customer_email) {
                echo ($item->customer_name ? '<br>' : '') . '<small>' . esc_html($item->customer_email) . '</small>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';

        if ($result['pages'] > 1) {
            echo '<nav class="gs-pagination" aria-label="' . esc_attr__('Activity pages', 'guru-support-desk') . '">';
            for ($i = 1; $i <= $result['pages']; $i++) {
                $url = add_query_arg(array_filter(array(
                    'page' => 'guru-support-desk',
                    'tab' => 'activity',
                    'activity_agent' => $agent_id ?: null,
                    'activity_event' => $event ?: null,
                    'activity_search' => $search ?: null,
                    'activity_from' => $date_from ?: null,
                    'activity_to' => $date_to ?: null,
                    'activity_page' => $i,
                )), admin_url('admin.php'));
                echo '<a class="button ' . ($i === (int) $result['page'] ? 'button-primary' : '') . '" href="' . esc_url($url) . '"' . ($i === (int) $result['page'] ? ' aria-current="page"' : '') . '>' . esc_html((string) $i) . '</a>';
            }
            echo '</nav>';
        }

        // Download-only diagnostics. Never print sensitive log contents in the Activity UI.
        $debug_url = wp_nonce_url(
            admin_url('admin-post.php?action=guru_support_download_logs'),
            'guru_support_download_logs'
        );
        echo '<p class="gs-activity-debug-download"><a class="button button-primary" href="' . esc_url($debug_url) . '">' .
            esc_html__('Download Debug', 'guru-support-desk') . '</a></p>';
    }

    private function audit_ticket_event($event, $ticket, $message, $old_value = '', $new_value = '', $metadata = array()) {
        if (!$ticket) {
            return;
        }
        Guru_Support_Desk_DB::add_activity($event, $message, array(
            'ticket_id' => (int) $ticket->id,
            'ticket_number' => (string) $ticket->ticket_number,
            'customer_user_id' => (int) $ticket->customer_user_id,
            'customer_name' => (string) $ticket->customer_name,
            'customer_email' => (string) $ticket->customer_email,
            'old_value' => $old_value,
            'new_value' => $new_value,
            'metadata' => $metadata,
        ));
    }

    private function audit_user_name($user_id) {
        $user = $user_id ? get_user_by('id', (int) $user_id) : false;
        return $user instanceof WP_User ? ($user->display_name ?: $user->user_login) : __('Former Agent', 'guru-support-desk');
    }

    private function render_agents() {
        $users = $this->agent_users();
        $main = Guru_Support_Desk_Core::main_agent_id();

        echo '<div class="gs-section-head"><div><h2>' . esc_html__('Support Agents', 'guru-support-desk') . '</h2><p>' . esc_html__('Enable WordPress users as agents, control ticket visibility, and assign Guru Support Desk roles.', 'guru-support-desk') . '</p></div></div>';

        echo '<form id="gs-agents-form" class="gs-card">';
        echo '<div class="gs-inline gs-add-agent">';
        echo '<span class="gs-agent-lookup"><input id="gs-agent-lookup-input" type="text" name="new_agent" placeholder="' . esc_attr__('WordPress username or email', 'guru-support-desk') . '" autocomplete="off" aria-busy="false"><input type="hidden" name="new_agent_id" value="0"><span class="gs-agent-lookup-spinner" aria-hidden="true"></span><span class="gs-agent-lookup-results" role="listbox" hidden></span></span>';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Add Agent', 'guru-support-desk') . '</button></div>';
        echo '<p class="description">' . esc_html__('Any WordPress user can be enabled as a Support Agent without changing their existing WordPress role. New agents start as Support Agent with All Tickets view.', 'guru-support-desk') . '</p>';
        echo '</form>';

        echo '<section class="gs-card gs-agents-card">';
        echo '<table class="widefat striped gs-agents-table" data-main-agent="' . (int) $main . '"><thead><tr>';
        echo '<th>' . esc_html__('Agent', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Enabled', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Agent View', 'guru-support-desk') . '</th>';
        echo '<th>' . esc_html__('Role', 'guru-support-desk') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($users as $user) {
            $user_id = (int) $user->ID;
            $role = Guru_Support_Desk_Core::agent_role($user_id);
            $view = Guru_Support_Desk_Core::agent_view($user_id);
            $forced_all = in_array($role, array('main_agent', 'manager'), true);

            echo '<tr data-agent="' . esc_attr((string) $user_id) . '" data-agent-name="' . esc_attr($user->display_name ?: $user->user_login) . '">';
            echo wp_kses_post('<td>' . $this->agent_name_html($user, true) . '<br><small>' . esc_html($user->user_email) . '</small></td>');
            echo '<td><label class="gs-agent-enabled-label"><input type="checkbox" class="gs-agent-enabled" data-agent="' . esc_attr((string) $user_id) . '" checked' . ($user_id === $main ? ' disabled' : '') . '> ' . esc_html__('Enabled', 'guru-support-desk') . '</label>';
            if ($user_id === $main) {
                echo '<small class="gs-agent-field-note">' . esc_html__('Choose another Main Agent before disabling.', 'guru-support-desk') . '</small>';
            }
            echo '</td>';

            echo '<td><select class="gs-agent-view" data-agent="' . esc_attr((string) $user_id) . '" data-previous="' . esc_attr($view) . '"' . ($forced_all ? ' disabled' : '') . '>';
            echo '<option value="assigned"' . selected('assigned', $view, false) . '>' . esc_html__('Only Assigned Tickets', 'guru-support-desk') . '</option>';
            echo '<option value="all"' . selected('all', $view, false) . '>' . esc_html__('All Tickets', 'guru-support-desk') . '</option>';
            echo '</select>';
            if ($forced_all) {
                echo '<small class="gs-agent-field-note">' . esc_html__('This role always has All Tickets view.', 'guru-support-desk') . '</small>';
            }
            echo '</td>';

            echo '<td><select class="gs-agent-role" data-agent="' . esc_attr((string) $user_id) . '" data-previous="' . esc_attr($role) . '">';
            echo '<option value="main_agent"' . selected('main_agent', $role, false) . '>' . esc_html__('Main Agent', 'guru-support-desk') . '</option>';
            echo '<option value="manager"' . selected('manager', $role, false) . '>' . esc_html__('Manager', 'guru-support-desk') . '</option>';
            echo '<option value="support_agent"' . selected('support_agent', $role, false) . '>' . esc_html__('Support Agent', 'guru-support-desk') . '</option>';
            echo '</select></td>';
            echo '</tr>';
        }

        if (!$users) {
            echo '<tr><td colspan="4">' . esc_html__('No Support Agents are enabled.', 'guru-support-desk') . '</td></tr>';
        }

        echo '</tbody></table></section>';

        echo '<div id="gs-agent-disable-modal" class="gs-confirm-modal gs-agent-disable-modal" hidden aria-hidden="true">';
        echo '<div class="gs-confirm-dialog gs-agent-disable-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-agent-disable-title" aria-describedby="gs-agent-disable-message">';
        echo '<h2 id="gs-agent-disable-title">' . esc_html__('Disable Support Agent', 'guru-support-desk') . '</h2>';
        echo '<p id="gs-agent-disable-message"></p>';
        echo '<label for="gs-agent-disable-destination"><strong>' . esc_html__('Reassign tickets to', 'guru-support-desk') . '</strong></label>';
        $main_user = $main ? get_user_by('id', $main) : false;
        echo '<span class="gs-agent-select-wrap">';
        $main_avatar_html = $main_user instanceof WP_User
            ? $this->agent_avatar_html($main_user->ID, $main_user->display_name ?: $main_user->user_login, 'gs-agent-select-avatar')
            : '<img class="gs-agent-avatar gs-agent-select-avatar" src="" alt="" hidden>';
        echo wp_kses_post($main_avatar_html);
        echo '<select id="gs-agent-disable-destination" class="gs-agent-avatar-select">';
        foreach ($users as $user) {
            echo '<option value="' . (int) $user->ID . '" data-avatar="' . esc_url($this->agent_avatar_url($user->ID)) . '"' . selected($main, (int) $user->ID, false) . '>' . esc_html($user->display_name ?: $user->user_login) . '</option>';
        }
        echo '</select></span>';
        echo '<div class="gs-confirm-actions">';
        echo '<button type="button" class="button gs-agent-disable-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button>';
        echo '<button type="button" class="button button-primary gs-agent-disable-confirm">' . esc_html__('Reassign & Disable', 'guru-support-desk') . '</button>';
        echo '</div></div></div>';
    }

    private function render_email_settings() {
        echo '<div class="gs-settings-panel-head"><h3>' . esc_html__('Email', 'guru-support-desk') . '</h3><p>' . esc_html__('Connect the support mailbox and design the shared email wrapper.', 'guru-support-desk') . '</p></div>';
        echo '<form id="gs-email-form">';
        echo '<div class="gs-settings-grid">';

        echo '<section class="gs-card"><h3>' . esc_html__('Incoming Mail', 'guru-support-desk') . '</h3>';
        $this->input('imap_host', __('IMAP Host', 'guru-support-desk'));
        $this->input('imap_port', __('Port', 'guru-support-desk'), 'number');
        $this->select('imap_security', __('Security', 'guru-support-desk'), array('ssl' => 'SSL', 'tls' => 'TLS', 'none' => __('None', 'guru-support-desk')));
        $this->input('imap_user', __('Username', 'guru-support-desk'));
        $this->password('imap_pass', __('Password', 'guru-support-desk'));
        $this->input('imap_folder', __('Folder', 'guru-support-desk'));
        $this->input('imap_spam_folders', __('Spam/Junk Folder Override', 'guru-support-desk'));
        echo '<p class="description">' . esc_html__('Leave the Spam/Junk override blank for automatic detection. If your server uses a custom name, enter one or more folder names separated by commas. Guru Support Desk scans those folders for support mail, including brand-new customer requests.', 'guru-support-desk') . '</p>';
        echo '<p><button type="button" class="button gs-test-imap">' . esc_html__('Test IMAP Connection', 'guru-support-desk') . '</button> <button type="button" class="button gs-check-mail">' . esc_html__('Check Mail Now', 'guru-support-desk') . '</button></p>';
        echo '</section>';

        echo '<section class="gs-card"><h3>' . esc_html__('Outgoing Mail', 'guru-support-desk') . '</h3>';
        $this->input('smtp_host', __('SMTP Host', 'guru-support-desk'));
        $this->input('smtp_port', __('Port', 'guru-support-desk'), 'number');
        $this->select('smtp_security', __('Security', 'guru-support-desk'), array('tls' => 'TLS', 'ssl' => 'SSL', 'none' => __('None', 'guru-support-desk')));
        $this->input('smtp_user', __('Username', 'guru-support-desk'));
        $this->password('smtp_pass', __('Password', 'guru-support-desk'));
        $this->input('smtp_from_name', __('From Name', 'guru-support-desk'));
        $this->input('smtp_from_email', __('From Email', 'guru-support-desk'), 'email');
        echo '<p><button type="button" class="button gs-test-smtp">' . esc_html__('Test SMTP Connection', 'guru-support-desk') . '</button></p>';
        echo '<label>' . esc_html__('Send Test To', 'guru-support-desk') . '<div class="gs-inline"><input type="email" id="gs-test-email" value=""><button type="button" class="button gs-send-test">' . esc_html__('Send Test Email', 'guru-support-desk') . '</button></div></label>';
        echo '</section>';

        echo '</div>';

        echo '<section class="gs-card"><h3>' . esc_html__('Email Header', 'guru-support-desk') . '</h3><p>' . esc_html__('This appears above the standardized Guru Support Desk email body.', 'guru-support-desk') . '</p>';
        $this->email_design_editor('guru_support_email_header', 'gs-email-header', 'email_header');
        echo '</section>';
        echo '<section class="gs-card"><h3>' . esc_html__('Email Footer', 'guru-support-desk') . '</h3><p>' . esc_html__('This appears below the standardized Guru Support Desk email body.', 'guru-support-desk') . '</p>';
        $this->email_design_editor('guru_support_email_footer', 'gs-email-footer', 'email_footer');
        echo '</section>';

        echo '<section class="gs-card"><h3>' . esc_html__('Email Separators', 'guru-support-desk') . '</h3><p>' . esc_html__('The separators fade between the Line Color and Email Body Color. The header fades down into the body, and the footer fades up from the body into the line.', 'guru-support-desk') . '</p><div class="gs-design-grid">';
        $this->color_input('separator_color', __('Line Color', 'guru-support-desk'), '#dcdcde');
        $this->color_input('email_body_color', __('Email Body Color', 'guru-support-desk'), '#ffffff');
        echo '<label>' . esc_html__('Body Side Padding (px)', 'guru-support-desk') . '<input type="number" min="0" max="80" name="email_body_side_padding" value="' . esc_attr((int) get_option('guru_support_email_body_side_padding', 24)) . '"></label>';
        echo '<label>' . esc_html__('Shadow Height (px)', 'guru-support-desk') . '<input type="number" min="0" max="40" name="separator_shadow_height" value="' . esc_attr((int) get_option('guru_support_separator_shadow_height', 12)) . '"></label>';
        echo '<label>' . esc_html__('Spacing Above (px)', 'guru-support-desk') . '<input type="number" min="0" max="80" name="separator_space_above" value="' . esc_attr((int) get_option('guru_support_separator_space_above', 18)) . '"></label>';
        echo '<label>' . esc_html__('Spacing Below (px)', 'guru-support-desk') . '<input type="number" min="0" max="80" name="separator_space_below" value="' . esc_attr((int) get_option('guru_support_separator_space_below', 18)) . '"></label>';
        echo '</div></section>';

        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save Email Settings', 'guru-support-desk') . '</button></p></form>';
    }

    private function render_settings($args = array()) {
        $section = isset($args['section']) ? sanitize_key($args['section']) : 'general';
        if (!in_array($section, array('general', 'email', 'logs'), true)) {
            $section = 'general';
        }

        echo '<div class="gs-section-head"><div><h2>' . esc_html__('Settings', 'guru-support-desk') . '</h2><p>' . esc_html__('Configure Guru Support Desk, customer workflows, email, and appearance.', 'guru-support-desk') . '</p></div></div>';
        $this->render_setup_notice();
        echo '<nav class="gs-settings-tabs" aria-label="' . esc_attr__('Settings sections', 'guru-support-desk') . '">';
        printf(
            '<button type="button" class="gs-settings-tab %1$s" data-section="general"%2$s>%3$s</button>',
            'general' === $section ? 'is-active' : '',
            'general' === $section ? ' aria-current="page"' : '',
            esc_html__('General', 'guru-support-desk')
        );
        printf(
            '<button type="button" class="gs-settings-tab %1$s" data-section="email"%2$s>%3$s</button>',
            'email' === $section ? 'is-active' : '',
            'email' === $section ? ' aria-current="page"' : '',
            esc_html__('Email', 'guru-support-desk')
        );
        printf(
            '<button type="button" class="gs-settings-tab %1$s" data-section="logs"%2$s>%3$s</button>',
            'logs' === $section ? 'is-active' : '',
            'logs' === $section ? ' aria-current="page"' : '',
            esc_html__('Logs', 'guru-support-desk')
        );
        echo '</nav>';

        if ('email' === $section) {
            $this->render_email_settings();
            return;
        }

        if ('logs' === $section) {
            $this->render_logs_settings();
            return;
        }

        $this->render_general_settings();
    }

    private function render_setup_notice() {
        $status = Guru_Support_Desk_Core::setup_status();
        $needs_attention = $status['unconfigured']
            || !$status['support_page']
            || !$status['main_agent']
            || (!$status['imap_extension'] && ($status['imap'] || $status['mail_enabled']))
            || ($status['mail_enabled'] && !$status['imap']);

        if (!$needs_attention) {
            return;
        }

        $general_url = admin_url('admin.php?page=guru-support-desk&tab=settings&section=general');
        $email_url = admin_url('admin.php?page=guru-support-desk&tab=settings&section=email');

        echo '<div class="notice notice-warning inline gs-setup-notice">';
        echo '<h3>' . esc_html__('Guru Support Desk Setup Needs Attention', 'guru-support-desk') . '</h3>';

        if ($status['unconfigured']) {
            echo '<p><strong>' . esc_html__('No core Guru Support Desk setup was found.', 'guru-support-desk') . '</strong> ' .
                esc_html__('Complete the items below before relying on the Support Desk for customer tickets and email.', 'guru-support-desk') . '</p>';
        } else {
            echo '<p>' . esc_html__('One or more setup items still need attention.', 'guru-support-desk') . '</p>';
        }

        echo '<ul class="gs-setup-checklist">';

        echo '<li><strong>' . esc_html__('Support Page:', 'guru-support-desk') . '</strong> ';
        if ($status['support_page']) {
            echo esc_html__('Configured.', 'guru-support-desk');
        } else {
            echo esc_html__('Missing. Create or select a published WordPress page containing [guru_support] or [guru_support_desk], then choose it under Settings > General.', 'guru-support-desk');
        }
        echo '</li>';

        echo '<li><strong>' . esc_html__('Main Agent:', 'guru-support-desk') . '</strong> ';
        echo esc_html($status['main_agent']
            ? __('Configured.', 'guru-support-desk')
            : __('Missing. Open Support Agents and choose the person who should receive tickets when no other assignment applies.', 'guru-support-desk'));
        echo '</li>';

        echo '<li><strong>' . esc_html__('Incoming Email (IMAP):', 'guru-support-desk') . '</strong> ';
        if ($status['imap']) {
            echo esc_html__('Configured. Run Test IMAP Connection before enabling automatic mailbox processing.', 'guru-support-desk');
        } else {
            echo esc_html__('Not configured. If customer email should create tickets or replies, enter the IMAP host, username, and password under Settings > Email, then test the connection.', 'guru-support-desk');
        }
        echo '</li>';

        echo '<li><strong>' . esc_html__('PHP IMAP:', 'guru-support-desk') . '</strong> ';
        echo esc_html($status['imap_extension']
            ? __('Available.', 'guru-support-desk')
            : __('Missing. Enable the PHP IMAP extension on the server before using inbound email or mailbox cleanup.', 'guru-support-desk'));
        echo '</li>';

        echo '<li><strong>' . esc_html__('Automatic Mail Processing:', 'guru-support-desk') . '</strong> ';
        echo esc_html($status['mail_enabled']
            ? __('Enabled.', 'guru-support-desk')
            : __('Paused. After IMAP tests successfully, enable automatic mailbox processing under Settings > General.', 'guru-support-desk'));
        echo '</li>';

        echo '<li><strong>' . esc_html__('Outgoing Email:', 'guru-support-desk') . '</strong> ';
        echo esc_html($status['smtp']
            ? __('Dedicated SMTP is configured. Test it under Settings > Email.', 'guru-support-desk')
            : __('Guru Support Desk will use the site WordPress mailer. Configure SMTP under Settings > Email only if you want Guru Support Desk to use its own SMTP connection.', 'guru-support-desk'));
        echo '</li>';

        echo '</ul>';
        echo '<p class="gs-setup-actions"><a class="button button-primary" href="' . esc_url($general_url) . '">' .
            esc_html__('Open General Settings', 'guru-support-desk') . '</a> <a class="button" href="' . esc_url($email_url) . '">' .
            esc_html__('Open Email Settings', 'guru-support-desk') . '</a></p>';
        echo '</div>';
    }

    private function render_logs_settings() {
        Guru_Support_Desk_Log::purge();
        $download_url = wp_nonce_url(
            admin_url('admin-post.php?action=guru_support_download_logs'),
            'guru_support_download_logs'
        );

        echo '<div class="gs-settings-panel-head"><h3>' . esc_html__('Logs', 'guru-support-desk') . '</h3><p>' .
            esc_html__('Diagnostic logging is enabled by default and retained for 10 days.', 'guru-support-desk') . '</p></div>';
        echo '<section class="gs-card">';
        echo '<label class="gs-checkbox-field"><input type="checkbox" class="gs-logging-toggle" value="1" ' .
            checked(Guru_Support_Desk_Log::enabled(), true, false) . '> <span>' .
            esc_html__('Enable diagnostic logging', 'guru-support-desk') . '</span></label>';
        echo '<p class="description">' .
            esc_html__('Logs record Support Desk operational events and errors for troubleshooting. Log files older than 10 days are automatically removed.', 'guru-support-desk') .
            '</p>';
        echo '<p><a class="button button-primary" href="' . esc_url($download_url) . '">' .
            esc_html__('Download Logs', 'guru-support-desk') . '</a></p>';
        echo '</section>';
    }

    private function render_general_settings() {
        $pages = get_pages(array('sort_column' => 'post_title', 'sort_order' => 'ASC'));
        echo '<div class="gs-settings-panel-head"><h3>' . esc_html__('General', 'guru-support-desk') . '</h3><p>' . esc_html__('Workflow, customer portal, response aging, and design.', 'guru-support-desk') . '</p></div>';
        echo '<form id="gs-settings-form">';

        echo '<div class="gs-settings-grid"><section class="gs-card"><h3>' . esc_html__('General', 'guru-support-desk') . '</h3>';
        echo '<label>' . esc_html__('Support Page', 'guru-support-desk') . '<select name="support_page_id"><option value="0">' . esc_html__('Select a page', 'guru-support-desk') . '</option>';
        $selected_page = (int) get_option('guru_support_support_page_id');
        foreach ($pages as $page) {
            echo '<option value="' . (int) $page->ID . '" ' . selected($selected_page, (int) $page->ID, false) . '>' . esc_html($page->post_title) . '</option>';
        }
        echo '</select><small>' . esc_html__('Place [guru_support] on this page.', 'guru-support-desk') . '</small></label>';
        echo '<label class="gs-checkbox-field"><input type="checkbox" name="mail_enabled" value="1" ' . checked(get_option('guru_support_mail_enabled', 0), 1, false) . '> <span>' . esc_html__('Enable automatic mailbox processing', 'guru-support-desk') . '</span></label>';
        $this->input('mail_interval', __('Mail Check Interval (minutes)', 'guru-support-desk'), 'number');
        echo '<label class="gs-checkbox-field"><input type="checkbox" name="woo_my_account" value="1" ' . checked(get_option('guru_support_woo_my_account', 1), 1, false) . '> <span>' . esc_html__('Add Support to WooCommerce My Account', 'guru-support-desk') . '</span></label>';
        echo '</section>';

        echo '<section class="gs-card"><h3>' . esc_html__('Response Aging', 'guru-support-desk') . '</h3>';
        echo '<label>' . esc_html__('Needs Reply After (hours)', 'guru-support-desk') . '<input type="number" min="1" name="needs_reply_hours" value="' . esc_attr((int) get_option('guru_support_needs_reply_hours', 24)) . '"></label>';
        $this->input('urgent_hours', __('Urgent After (hours)', 'guru-support-desk'), 'number');
        echo '<p class="description">' . esc_html__('New and Open tickets become Needs Reply after the first threshold and Urgent after the second. Urgent cannot occur before Needs Reply. Pending, Awaiting Reply, and Closed tickets are excluded.', 'guru-support-desk') . '</p>';
        echo '</section></div>';

        echo '<section class="gs-card gs-button-design-card">';
        echo '<div class="gs-card-heading"><div><h3>' . esc_html__('Button Design', 'guru-support-desk') . '</h3><p>' . esc_html__('Style customer-facing Guru Support Desk buttons and ticket attention indicators.', 'guru-support-desk') . '</p></div></div>';
        echo '<div class="gs-design-layout"><div class="gs-design-controls">';

        echo '<div class="gs-design-group"><div class="gs-design-group-head"><h4>' . esc_html__('Typography', 'guru-support-desk') . '</h4><p>' . esc_html__('Font, weight, and size.', 'guru-support-desk') . '</p></div><div class="gs-design-fields gs-design-fields-typography">';
        $this->font_select();
        $font_mode = (string) get_option('guru_support_button_font', 'inherit');
        echo '<label class="gs-custom-font-field' . ('custom' === $font_mode ? '' : ' is-hidden') . '">' . esc_html__('Custom Font Family', 'guru-support-desk') . '<input type="text" name="button_font_custom" value="' . esc_attr(get_option('guru_support_button_font_custom', '')) . '" placeholder="&quot;Montserrat&quot;, sans-serif"><span class="description">' . esc_html__('Used only when Custom Font Family is selected.', 'guru-support-desk') . '</span></label>';
        $this->select('button_weight', __('Text Weight', 'guru-support-desk'), array('400' => '400', '500' => '500', '600' => '600', '700' => '700'));
        $this->input('button_size', __('Font Size (px)', 'guru-support-desk'), 'number');
        echo '</div></div>';

        echo '<div class="gs-design-group"><div class="gs-design-group-head"><h4>' . esc_html__('Button Colors', 'guru-support-desk') . '</h4></div><div class="gs-design-fields gs-design-fields-colors">';
        $this->color_input('button_bg', __('Background Color', 'guru-support-desk'), '#2271b1');
        $this->color_input('button_color', __('Text Color', 'guru-support-desk'), '#ffffff');
        $this->color_input('button_hover_bg', __('Hover Background Color', 'guru-support-desk'), '#135e96');
        $this->color_input('button_hover_color', __('Hover Text Color', 'guru-support-desk'), '#ffffff');
        $this->color_input('button_border_color', __('Border Color', 'guru-support-desk'), '#2271b1');
        echo '</div></div>';

        echo '<div class="gs-design-group"><div class="gs-design-group-head"><h4>' . esc_html__('Spacing & Border', 'guru-support-desk') . '</h4><p>' . esc_html__('Control the button shape and breathing room.', 'guru-support-desk') . '</p></div><div class="gs-design-fields gs-design-fields-spacing">';
        $this->input('button_pad_y', __('Vertical Padding (px)', 'guru-support-desk'), 'number');
        $this->input('button_pad_x', __('Horizontal Padding (px)', 'guru-support-desk'), 'number');
        $this->input('button_radius', __('Border Radius (px)', 'guru-support-desk'), 'number');
        $this->input('button_border_width', __('Border Width (px)', 'guru-support-desk'), 'number');
        echo '</div></div>';

        echo '<div class="gs-design-group"><div class="gs-design-group-head"><h4>' . esc_html__('Ticket Alert Colors', 'guru-support-desk') . '</h4><p>' . esc_html__('Colors used when a ticket needs a reply or becomes urgent.', 'guru-support-desk') . '</p></div><div class="gs-design-fields gs-design-fields-alerts">';
        $this->color_input('attention_bg', __('Needs Reply Background Color', 'guru-support-desk'), '#fffaf0');
        $this->color_input('attention_text', __('Needs Reply Text Color', 'guru-support-desk'), '#92400e');
        $this->color_input('urgent_bg', __('Urgent Background Color', 'guru-support-desk'), '#fff1f2');
        $this->color_input('urgent_text', __('Urgent Text Color', 'guru-support-desk'), '#991b1b');
        echo '</div></div>';

        echo '</div><aside class="gs-design-preview-panel">';
        echo '<span class="gs-preview-kicker">' . esc_html__('Live Preview', 'guru-support-desk') . '</span>';
        echo '<div class="gs-preview-stage"><button type="button" class="gs-preview-button">' . esc_html__('Preview Button', 'guru-support-desk') . '</button></div>';
        echo '<div class="gs-preview-divider"></div>';
        echo '<span class="gs-preview-kicker">' . esc_html__('Ticket Alerts', 'guru-support-desk') . '</span>';
        echo '<div class="gs-alert-preview"><span class="gs-aging gs-preview-attention">' . esc_html__('Needs Reply', 'guru-support-desk') . '</span><span class="gs-aging gs-preview-urgent">' . esc_html__('Urgent', 'guru-support-desk') . '</span></div>';
        echo '</aside></div></section>';

        echo '<section class="gs-card"><h3>' . esc_html__('System Status', 'guru-support-desk') . '</h3>';
        $this->system_status();
        echo '</section>';

        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save Settings', 'guru-support-desk') . '</button></p></form>';
    }

    private function font_select() {
        $value = (string) get_option('guru_support_button_font', 'inherit');
        $fonts = Guru_Support_Desk_Core::registered_font_families();
        $body_font = Guru_Support_Desk_Core::site_body_font();

        echo '<label class="gs-font-family-field">' . esc_html__('Font Family', 'guru-support-desk') . '<select name="button_font">';
        echo '<option value="inherit" data-family="' . esc_attr($body_font ?: 'inherit') . '" ' . selected($value, 'inherit', false) . '>' . esc_html__('Inherit Site Font', 'guru-support-desk') . '</option>';

        foreach ($fonts as $font) {
            $option_value = 'preset:' . $font['slug'];
            echo '<option value="' . esc_attr($option_value) . '" data-family="' . esc_attr($font['family']) . '" ' . selected($value, $option_value, false) . '>' . esc_html($font['name']) . '</option>';
        }

        echo '<option value="custom" data-family="" ' . selected($value, 'custom', false) . '>' . esc_html__('Custom Font Family...', 'guru-support-desk') . '</option>';
        echo '</select></label>';
    }

    private function input($key, $label, $type = 'text') {
        $value = get_option('guru_support_' . $key, '');
        echo '<label>' . esc_html($label) . '<input type="' . esc_attr($type) . '" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '"></label>';
    }

    private function color_input($key, $label, $default) {
        $value = $this->normalize_hex(get_option('guru_support_' . $key, $default), $default);
        $default = $this->normalize_hex($default, '#000000');
        $id = 'gs-color-' . sanitize_html_class($key);

        echo '<div class="gs-color-field">';
        echo '<label class="gs-field-label" for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        echo '<div class="gs-color-control"><input id="' . esc_attr($id) . '" type="text" class="gs-hex-color" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '" data-default-color="' . esc_attr($default) . '" maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" autocomplete="off" spellcheck="false"></div>';
        echo '</div>';
    }

    private function normalize_hex($value, $fallback = '#000000') {
        $hex = sanitize_hex_color($value);
        if (!$hex) {
            $hex = sanitize_hex_color($fallback) ?: '#000000';
        }
        if (4 === strlen($hex)) {
            $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
        }
        return strtoupper($hex);
    }

    private function password($key, $label) {
        $defined = ('imap_pass' === $key && (defined('GURU_SUPPORT_DESK_IMAP_PASSWORD') || defined('GURU_SUPPORT_IMAP_PASSWORD')))
            || ('smtp_pass' === $key && (defined('GURU_SUPPORT_DESK_SMTP_PASSWORD') || defined('GURU_SUPPORT_SMTP_PASSWORD')));
        echo '<label>' . esc_html($label) . '<input type="password" name="' . esc_attr($key) . '" value="" placeholder="' . esc_attr($defined ? __('Defined in wp-config.php', 'guru-support-desk') : __('Leave blank to keep current password', 'guru-support-desk')) . '" ' . disabled($defined, true, false) . '></label>';
    }

    private function select($key, $label, $options) {
        $value = get_option('guru_support_' . $key, '');
        echo '<label>' . esc_html($label) . '<select name="' . esc_attr($key) . '">';
        foreach ($options as $option => $text) {
            echo '<option value="' . esc_attr($option) . '" ' . selected($value, $option, false) . '>' . esc_html($text) . '</option>';
        }
        echo '</select></label>';
    }

    private function system_status() {
        $polling = (bool) get_option('guru_support_mail_enabled', 0);
        $cron_health = Guru_Support_Desk_Core::cron_health();
        $schema_health = Guru_Support_Desk_DB::schema_health();
        $next = $cron_health['next'];
        $error = get_option('guru_support_last_mail_error');
        $last_complete = get_option('guru_support_last_mail_cron_completed');
        $last_repair = get_option('guru_support_last_cron_repair');
        $last_repair_action = get_option('guru_support_last_cron_repair_action');
        $catchup = wp_next_scheduled('guru_support_mail_catchup');
        $failed_uids = get_option('guru_support_imap_failed_uids', array());
        $failed_uids = is_array($failed_uids) ? $failed_uids : array();
        $recovery = (int) get_option('guru_support_imap_recovery_version', 0) < Guru_Support_Desk_Mail::RECOVERY_VERSION;
        $recovery_cursor = (int) get_option('guru_support_imap_recovery_cursor', 0);
        $reconcile_completed = get_option('guru_support_imap_reconcile_completed');
        echo '<dl class="gs-status-list">';
        echo '<div><dt>' . esc_html__('Automatic Mail Processing', 'guru-support-desk') . '</dt><dd>' . esc_html(get_option('guru_support_mail_enabled', 0) ? __('Enabled', 'guru-support-desk') : __('Paused', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('WP-Cron Health', 'guru-support-desk') . '</dt><dd>' . esc_html($cron_health['label']) . '</dd></div>';
        echo '<div><dt>' . esc_html__('WP-Cron Mode', 'guru-support-desk') . '</dt><dd>' . esc_html($cron_health['wp_cron_disabled'] ? __('Native spawning disabled, external cron or fallback required', 'guru-support-desk') : __('Native spawning enabled', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('PHP IMAP', 'guru-support-desk') . '</dt><dd>' . esc_html(function_exists('imap_open') ? __('Available', 'guru-support-desk') : __('Missing', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Database Schema', 'guru-support-desk') . '</dt><dd>' . esc_html(
            $schema_health['healthy']
                ? sprintf(
                    /* translators: %d: Database schema version. */
                    __('Healthy, version %d', 'guru-support-desk'),
                    (int) $schema_health['version']
                )
                : __('Repair required', 'guru-support-desk')
        ) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Diagnostic Logging', 'guru-support-desk') . '</dt><dd>' . esc_html(
            Guru_Support_Desk_Log::enabled() ? __('Enabled, 10-day retention', 'guru-support-desk') : __('Disabled', 'guru-support-desk')
        ) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Private Storage', 'guru-support-desk') . '</dt><dd>' . esc_html(Guru_Support_Desk_Core::ensure_storage() ? __('Writable', 'guru-support-desk') : __('Not writable', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Last Mail Check', 'guru-support-desk') . '</dt><dd>' . esc_html(get_option('guru_support_last_mail_check') ? self::display_time(get_option('guru_support_last_mail_check')) : __('Never', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Last Cron Completion', 'guru-support-desk') . '</dt><dd>' . esc_html($last_complete ? self::display_time($last_complete) : __('Never', 'guru-support-desk')) . '</dd></div>';
        if ($last_repair) {
            echo '<div><dt>' . esc_html__('Last Cron Repair', 'guru-support-desk') . '</dt><dd>' . esc_html(self::display_time($last_repair) . ($last_repair_action ? ' | ' . $last_repair_action : '')) . '</dd></div>';
        }
        echo '<div><dt>' . esc_html__('Last Received', 'guru-support-desk') . '</dt><dd>' . esc_html(get_option('guru_support_last_mail_received') ? self::display_time(get_option('guru_support_last_mail_received')) : __('Never', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Last Sent', 'guru-support-desk') . '</dt><dd>' . esc_html(get_option('guru_support_last_mail_sent') ? self::display_time(get_option('guru_support_last_mail_sent')) : __('Never', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Next Mail Check', 'guru-support-desk') . '</dt><dd>' . esc_html($polling ? ($next ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next) : __('Not scheduled', 'guru-support-desk')) : __('Paused', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Mail Worker', 'guru-support-desk') . '</dt><dd>' . esc_html(get_transient('guru_support_mail_lock') ? __('Running', 'guru-support-desk') : __('Idle', 'guru-support-desk')) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Inbox Recovery', 'guru-support-desk') . '</dt><dd>' . esc_html(
            $recovery
                ? sprintf(
                    /* translators: %d: Last scanned IMAP message UID. */
                    __('In progress, last scanned UID %d', 'guru-support-desk'),
                    $recovery_cursor
                )
                : __('Complete', 'guru-support-desk')
        ) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Mailbox Reconciliation', 'guru-support-desk') . '</dt><dd>' . esc_html(
            $recovery
                ? __('Full server/database recovery in progress', 'guru-support-desk')
                : ($reconcile_completed
                    ? __('Continuous verification active. Last full pass: ', 'guru-support-desk') . self::display_time($reconcile_completed)
                    : __('Continuous verification active. First full pass pending', 'guru-support-desk'))
        ) . '</dd></div>';
        echo '<div><dt>' . esc_html__('Pending IMAP Retries', 'guru-support-desk') . '</dt><dd>' . esc_html((string) count($failed_uids)) . '</dd></div>';
        if ($catchup) {
            echo '<div><dt>' . esc_html__('Next Catch-up Run', 'guru-support-desk') . '</dt><dd>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $catchup)) . '</dd></div>';
        }
        if ($error) {
            echo '<div class="gs-status-error"><dt>' . esc_html__('Last Error', 'guru-support-desk') . '</dt><dd>' . esc_html($error) . '</dd></div>';
        }
        echo '</dl>';
    }

    private function agent_users() {
        $ids = Guru_Support_Desk_Core::agent_ids();
        if (!$ids) {
            return array();
        }
        return get_users(array('include' => $ids, 'orderby' => 'display_name', 'order' => 'ASC'));
    }

    private function apply_ajax_agent_context($frontend_requested = false) {
        $this->frontend_agent = Guru_Support_Desk_Core::is_agent(get_current_user_id())
            && ((bool) $frontend_requested || !current_user_can('manage_options'));

        return $this->frontend_agent;
    }

    private function ticket_scope_id() {
        if ($this->frontend_agent || !current_user_can('manage_options')) {
            return Guru_Support_Desk_Core::agent_ticket_scope(get_current_user_id());
        }

        return 0;
    }

    private function response_new_count() {
        return Guru_Support_Desk_DB::new_count($this->ticket_scope_id());
    }

    private function ticket_access_allowed($ticket) {
        return Guru_Support_Desk_Core::can_agent_access_ticket(
            $ticket,
            get_current_user_id(),
            $this->frontend_agent || !current_user_can('manage_options')
        );
    }

    private function require_ticket_access($ticket) {
        if (!$ticket || !$this->ticket_access_allowed($ticket)) {
            wp_send_json_error(array('message' => __('Ticket not found or access denied.', 'guru-support-desk')), 403);
        }
    }

    private function can_reassign_current_user() {
        return Guru_Support_Desk_Core::can_reassign_tickets(
            get_current_user_id(),
            $this->frontend_agent
        );
    }

    private function agent_avatar_url($user_id, $size = 32) {
        $user_id = absint($user_id);
        return $user_id ? get_avatar_url($user_id, array('size' => absint($size))) : '';
    }

    private function agent_avatar_html($user_id, $name = '', $class = '', $decorative = false) {
        $url = $this->agent_avatar_url($user_id);
        if (!$url) {
            return '';
        }

        $classes = trim('gs-agent-avatar ' . $class);
        return '<img class="' . esc_attr($classes) . '" src="' . esc_url($url) . '" alt="' . ($decorative ? '' : esc_attr($name)) . '" width="24" height="24" loading="lazy" decoding="async">';
    }

    private function agent_name_html($user, $strong = false) {
        if (!$user instanceof WP_User) {
            return '';
        }

        $name = $user->display_name ?: $user->user_login;
        $label = $strong ? '<strong>' . esc_html($name) . '</strong>' : '<span>' . esc_html($name) . '</span>';
        return '<span class="gs-agent-name">' . $this->agent_avatar_html($user->ID, $name) . $label . '</span>';
    }

    private function render_ticket_agent_select($ticket, $agents, $class = 'gs-ticket-agent') {
        $assigned_id = (int) $ticket->agent_user_id;
        $assigned_enabled = false;
        $assigned_agent = false;

        foreach ($agents as $agent) {
            if ((int) $agent->ID === $assigned_id) {
                $assigned_enabled = true;
                $assigned_agent = $agent;
                break;
            }
        }

        echo '<span class="gs-agent-select-wrap">';
        $assigned_avatar_html = $assigned_agent instanceof WP_User
            ? $this->agent_avatar_html($assigned_agent->ID, $assigned_agent->display_name ?: $assigned_agent->user_login, 'gs-agent-select-avatar')
            : '<img class="gs-agent-avatar gs-agent-select-avatar" src="" alt="" hidden>';
        echo wp_kses_post($assigned_avatar_html);
        echo '<select class="' . esc_attr($class) . '" data-ticket="' . (int) $ticket->id . '" data-previous="' . ($assigned_enabled ? $assigned_id : 0) . '" aria-label="' . esc_attr__('Assigned Support Agent', 'guru-support-desk') . '">';
        if (!$assigned_enabled) {
            echo '<option value="0" data-avatar="" selected disabled>' . esc_html__('Former Agent', 'guru-support-desk') . '</option>';
        }
        foreach ($agents as $agent) {
            echo '<option value="' . (int) $agent->ID . '" data-avatar="' . esc_url($this->agent_avatar_url($agent->ID)) . '" ' . selected($assigned_id, (int) $agent->ID, false) . '>' . esc_html($agent->display_name ?: $agent->user_login) . '</option>';
        }
        echo '</select></span>';
    }

    private function ajax_access($settings = false) {
        $cap = $settings ? 'guru_support_manage_settings' : 'guru_support_access';
        if (!current_user_can($cap)) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }
    }

    public function ajax_refresh_nonce() {
        $this->ajax_access();

        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        Guru_Support_Desk_Log::info(
            'frontend_agent_nonce_refreshed',
            __('Front-end agent security tokens were refreshed.', 'guru-support-desk'),
            array('agent_user_id' => get_current_user_id())
        );

        wp_send_json_success(array(
            'nonce' => wp_create_nonce('guru_support_admin'),
            'inlineNonce' => wp_create_nonce('guru_support_inline'),
        ));
    }

    private function posted_rich_body($encoded, $body) {
        if ('' !== $encoded) {
            $decoded = base64_decode($encoded, true);

            if (false === $decoded) {
                return new WP_Error(
                    'guru_support_invalid_reply_body',
                    __('Reply content could not be decoded. Reload the Support Desk page and try again.', 'guru-support-desk')
                );
            }

            return $decoded;
        }

        return $body;
    }

    private function apply_posted_priority($ticket_id) {
        check_ajax_referer('guru_support_admin', 'nonce');

        if (!isset($_POST['priority'])) {
            return;
        }

        $priority = sanitize_key(wp_unslash($_POST['priority']));
        if (!in_array($priority, array('urgent', 'high', 'normal', 'low'), true)) {
            wp_send_json_error(array('message' => __('Invalid ticket priority.', 'guru-support-desk')));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $old_priority = $ticket ? (string) $ticket->priority : '';
        if ($old_priority === $priority) {
            return;
        }

        if (!Guru_Support_Desk_DB::update_ticket($ticket_id, array('priority' => $priority))) {
            wp_send_json_error(array('message' => __('Ticket priority could not be updated.', 'guru-support-desk')));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->audit_ticket_event(
            'priority_changed',
            $ticket,
            sprintf(
                /* translators: 1: Old priority, 2: New priority. */
                __('Priority changed from %1$s to %2$s.', 'guru-support-desk'),
                ucfirst($old_priority ?: 'normal'),
                ucfirst($priority)
            ),
            $old_priority,
            $priority
        );
    }

    public function ajax_subject() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);

        if (!$ticket || $ticket->trashed_at || !empty($ticket->merged_into_ticket_id)) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }

        $subject = sanitize_text_field(wp_unslash($_POST['subject'] ?? ''));
        $subject = trim($subject);
        if ('' === $subject) {
            wp_send_json_error(array('message' => __('Enter a ticket subject.', 'guru-support-desk')));
        }

        $old_subject = (string) $ticket->subject;
        if ($old_subject === $subject) {
            wp_send_json_success(array(
                'message' => __('Ticket subject unchanged.', 'guru-support-desk'),
                'subject' => $subject,
            ));
        }

        if (!Guru_Support_Desk_DB::update_ticket($ticket_id, array('subject' => $subject))) {
            wp_send_json_error(array('message' => __('Ticket subject could not be saved.', 'guru-support-desk')));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->audit_ticket_event(
            'subject_changed',
            $ticket,
            sprintf(
                /* translators: 1: Previous ticket subject, 2: New ticket subject. */
                __('Ticket subject changed from "%1$s" to "%2$s".', 'guru-support-desk'),
                $old_subject,
                $subject
            ),
            $old_subject,
            $subject
        );

        wp_send_json_success(array(
            'message' => __('Ticket subject saved.', 'guru-support-desk'),
            'subject' => $subject,
        ));
    }

    public function ajax_priority() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);

        if ($ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }

        $this->apply_posted_priority($ticket_id);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);

        wp_send_json_success(array(
            'message' => __('Ticket priority saved.', 'guru-support-desk'),
            'priority' => $ticket->priority,
            'stateHtml' => $this->ticket_state_html($ticket),
        ));
    }

    public function ajax_forward_ticket() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if (!$ticket || $ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')), 404);
        }

        $recipient = sanitize_email(wp_unslash($_POST['recipient'] ?? ''));
        if (!$recipient || !is_email($recipient)) {
            wp_send_json_error(array('message' => __('Enter a valid forwarding email address.', 'guru-support-desk')), 400);
        }
        $result = Guru_Support_Desk_Mail::forward_ticket($ticket, $recipient);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 400);
        }
        wp_send_json_success(array('message' => sprintf(
            /* translators: %s: Recipient email address. */
            __('Ticket forwarded to %s.', 'guru-support-desk'),
            $recipient
        )));
    }

    public function ajax_reply() {
        if (!headers_sent()) {
            header('X-Guru-Support-Desk: reply');
        }

        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if ($ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $old_status = (string) $ticket->status;
        $this->apply_posted_priority($ticket_id);
        $body_b64 = isset($_POST['body_b64']) ? sanitize_text_field(wp_unslash($_POST['body_b64'])) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rich HTML is KSES-filtered by the message save/send path.
        $posted_body = isset($_POST['body']) ? wp_unslash($_POST['body']) : '';
        $body = $this->posted_rich_body($body_b64, $posted_body);
        if (is_wp_error($body)) {
            wp_send_json_error(array('message' => $body->get_error_message()));
        }
        $inline_token = sanitize_text_field(wp_unslash($_POST['inline_token'] ?? ''));
        $cc_recipients = array();
        if (isset($_POST['cc']) && is_array($_POST['cc'])) {
            $posted_cc = array_map('sanitize_text_field', wp_unslash($_POST['cc']));
            foreach ($posted_cc as $cc_email) {
                $cc_email = sanitize_email($cc_email);
                if ($cc_email) {
                    $cc_recipients[] = $cc_email;
                }
            }
        }
        $close_after_send = !empty($_POST['close']);
        $status = $close_after_send ? 'closed' : sanitize_key(wp_unslash($_POST['status'] ?? 'awaiting_reply'));

        if (!$close_after_send && !in_array($status, array('awaiting_reply', 'open', 'pending'), true)) {
            wp_send_json_error(array('message' => __('Invalid ticket status for a reply.', 'guru-support-desk')));
        }

        if (!Guru_Support_Desk_Core::message_has_content($body)) {
            wp_send_json_error(array('message' => __('Enter a reply.', 'guru-support-desk')));
        }

        $uploads = Guru_Support_Desk_Core::validate_uploaded_files('attachments');
        if (is_wp_error($uploads)) {
            wp_send_json_error(array('message' => $uploads->get_error_message()));
        }

        $result = Guru_Support_Desk_Mail::send_agent_reply($ticket_id, $body, get_current_user_id(), 'attachments', $inline_token, $status, $cc_recipients);
        if (is_wp_error($result)) {
            Guru_Support_Desk_Log::error(
                'agent_reply_failed',
                $result->get_error_message(),
                array(
                    'ticket_id' => (int) $ticket_id,
                    'frontend_agent' => !empty($_POST['frontend_agent']) ? 1 : 0,
                    'inline_token' => $inline_token ? 1 : 0,
                    'body_bytes' => strlen($body),
                )
            );
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        ob_start();
        $this->render_message($result, true);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if ($old_status !== (string) $ticket->status) {
            $this->audit_ticket_event(
                'status_changed',
                $ticket,
                sprintf(
                    /* translators: 1: Old status, 2: New status. */
                    __('Status changed from %1$s to %2$s.', 'guru-support-desk'),
                    Guru_Support_Desk_Core::status_label($old_status),
                    Guru_Support_Desk_Core::status_label($ticket->status)
                ),
                $old_status,
                (string) $ticket->status
            );
        }
        $closed_after_reply = $close_after_send && 'closed' === $ticket->status;
        $message = __('Reply sent.', 'guru-support-desk');
        if ($close_after_send) {
            $message = $closed_after_reply
                ? __('Reply sent and ticket closed.', 'guru-support-desk')
                : __('Reply sent, but the ticket could not be closed.', 'guru-support-desk');
        }
        $this->audit_ticket_event($closed_after_reply ? 'reply_sent_closed' : 'reply_sent', $ticket, $message);
        wp_send_json_success(array(
            'message' => $message,
            'html' => ob_get_clean(),
            'newCount' => $this->response_new_count(),
            'status' => Guru_Support_Desk_Core::status_label($ticket->status),
            'statusKey' => $ticket->status,
            'stateHtml' => $this->ticket_state_html($ticket),
        ));
    }

    public function ajax_add_cc() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if ($ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $email = isset($_POST['email']) ? sanitize_email(sanitize_text_field(wp_unslash($_POST['email']))) : '';

        $cc = Guru_Support_Desk_Mail::add_ticket_cc_participant($ticket_id, $name, $email);
        if (is_wp_error($cc)) {
            wp_send_json_error(array('message' => $cc->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => __('CC participant added to the ticket.', 'guru-support-desk'),
            'cc' => array(
                'name' => (string) $cc->name,
                'email' => (string) $cc->email,
            ),
        ));
    }

    public function ajax_note() {
        if (!headers_sent()) {
            header('X-Guru-Support-Desk: note');
        }

        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        if (!current_user_can('guru_support_manage_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $body_b64 = isset($_POST['body_b64']) ? sanitize_text_field(wp_unslash($_POST['body_b64'])) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rich HTML is KSES-filtered by the message save/send path.
        $posted_body = isset($_POST['body']) ? wp_unslash($_POST['body']) : '';
        $body = $this->posted_rich_body($body_b64, $posted_body);
        if (is_wp_error($body)) {
            wp_send_json_error(array('message' => $body->get_error_message()));
        }
        $inline_token = sanitize_text_field(wp_unslash($_POST['inline_token'] ?? ''));
        $status = sanitize_key(wp_unslash($_POST['status'] ?? ''));

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if ($ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $old_status = (string) $ticket->status;
        $this->apply_posted_priority($ticket_id);

        $allowed_statuses = array_values(array_unique(array($ticket->status, 'open', 'pending')));
        if (!in_array($status, $allowed_statuses, true)) {
            wp_send_json_error(array('message' => __('Invalid ticket status for a note.', 'guru-support-desk')));
        }

        if (!Guru_Support_Desk_Core::message_has_content($body)) {
            wp_send_json_error(array('message' => __('Enter a note.', 'guru-support-desk')));
        }

        $agent = wp_get_current_user();
        $message_row_id = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'internal',
            'author_type' => 'note',
            'agent_user_id' => $agent->ID,
            'sender_name' => $agent->display_name,
            'sender_email' => $agent->user_email,
            'body_html' => Guru_Support_Desk_Mail::sanitize_email_html($body),
            'body_text' => wp_strip_all_tags($body),
            'send_status' => 'internal',
        ));
        if (is_wp_error($message_row_id)) {
            wp_send_json_error(array('message' => $message_row_id->get_error_message()));
        }

        $claimed_body = Guru_Support_Desk_Core::claim_inline_images($body, $inline_token, $ticket->id, $message_row_id);
        if (is_wp_error($claimed_body)) {
            Guru_Support_Desk_DB::delete_message($message_row_id);
            wp_send_json_error(array('message' => $claimed_body->get_error_message()));
        }

        Guru_Support_Desk_DB::update_message($message_row_id, array(
            'body_html' => $claimed_body,
            'body_text' => wp_strip_all_tags($claimed_body),
        ));

        $updated = Guru_Support_Desk_Core::update_ticket_status($ticket->id, $status);
        if (is_wp_error($updated)) {
            Guru_Support_Desk_DB::delete_message($message_row_id);
            wp_send_json_error(array('message' => $updated->get_error_message()));
        }

        $message = Guru_Support_Desk_DB::get_message($message_row_id);
        if ($old_status !== (string) $updated->status) {
            $this->audit_ticket_event(
                'status_changed',
                $updated,
                sprintf(
                    /* translators: 1: Old status, 2: New status. */
                    __('Status changed from %1$s to %2$s.', 'guru-support-desk'),
                    Guru_Support_Desk_Core::status_label($old_status),
                    Guru_Support_Desk_Core::status_label($updated->status)
                ),
                $old_status,
                (string) $updated->status
            );
        }
        $this->audit_ticket_event('note_added', $updated, __('Internal note added.', 'guru-support-desk'));
        ob_start();
        $this->render_message($message, true);
        wp_send_json_success(array(
            'message' => __('Note saved.', 'guru-support-desk'),
            'html' => ob_get_clean(),
            'newCount' => $this->response_new_count(),
            'status' => Guru_Support_Desk_Core::status_label($updated->status),
            'statusKey' => $updated->status,
            'stateHtml' => $this->ticket_state_html($updated),
        ));
    }

    public function ajax_status() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $ticket_id = absint($_POST['ticket'] ?? 0);
        $status = sanitize_key(wp_unslash($_POST['status'] ?? ''));
        if (!in_array($status, array('new', 'open', 'pending', 'awaiting_reply', 'closed'), true)) {
            wp_send_json_error(array('message' => __('Invalid ticket status.', 'guru-support-desk')));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if ($ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $old_status = (string) $ticket->status;
        $this->apply_posted_priority($ticket_id);

        if ('closed' === $status && 'closed' !== $ticket->status) {
            $closed = Guru_Support_Desk_Mail::close_ticket_with_notification($ticket_id);
            if (is_wp_error($closed)) {
                wp_send_json_error(array('message' => $closed->get_error_message()));
            }

            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->audit_ticket_event(
                'status_changed',
                $ticket,
                sprintf(
                    /* translators: 1: Old status, 2: New status. */
                    __('Status changed from %1$s to %2$s.', 'guru-support-desk'),
                    Guru_Support_Desk_Core::status_label($old_status),
                    Guru_Support_Desk_Core::status_label($ticket->status)
                ),
                $old_status,
                (string) $ticket->status
            );
            wp_send_json_success(array(
                'message' => __('Ticket closed and customer notified.', 'guru-support-desk'),
                'newCount' => $this->response_new_count(),
                'status' => Guru_Support_Desk_Core::status_label($ticket->status),
                'statusKey' => $ticket->status,
                'stateHtml' => $this->ticket_state_html($ticket),
            ));
        }

        if ('closed' === $status) {
            wp_send_json_success(array(
                'message' => __('Ticket is already closed.', 'guru-support-desk'),
                'newCount' => $this->response_new_count(),
                'status' => Guru_Support_Desk_Core::status_label($ticket->status),
                'statusKey' => $ticket->status,
                'stateHtml' => $this->ticket_state_html($ticket),
            ));
        }

        $updated = Guru_Support_Desk_Core::update_ticket_status($ticket_id, $status);
        if (is_wp_error($updated)) {
            wp_send_json_error(array('message' => $updated->get_error_message()));
        }

        if ($old_status !== (string) $updated->status) {
            $this->audit_ticket_event(
                'status_changed',
                $updated,
                sprintf(
                    /* translators: 1: Old status, 2: New status. */
                    __('Status changed from %1$s to %2$s.', 'guru-support-desk'),
                    Guru_Support_Desk_Core::status_label($old_status),
                    Guru_Support_Desk_Core::status_label($updated->status)
                ),
                $old_status,
                (string) $updated->status
            );
        }

        wp_send_json_success(array(
            'message' => __('Ticket status updated.', 'guru-support-desk'),
            'newCount' => $this->response_new_count(),
            'status' => Guru_Support_Desk_Core::status_label($updated->status),
            'statusKey' => $updated->status,
            'stateHtml' => $this->ticket_state_html($updated),
        ));
    }

    private function reopen_ticket($ticket_id) {
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);

        if (!$ticket || $ticket->trashed_at) {
            return new WP_Error('ticket', __('Ticket not found.', 'guru-support-desk'));
        }

        if ('closed' !== $ticket->status) {
            return new WP_Error('status', __('Only closed tickets can be reopened.', 'guru-support-desk'));
        }

        $old_status = (string) $ticket->status;
        $updated = Guru_Support_Desk_Core::update_ticket_status($ticket_id, 'open');
        if (is_wp_error($updated)) {
            return $updated;
        }

        $this->audit_ticket_event(
            'status_changed',
            $updated,
            sprintf(
                /* translators: 1: Old status, 2: New status. */
                __('Status changed from %1$s to %2$s.', 'guru-support-desk'),
                Guru_Support_Desk_Core::status_label($old_status),
                Guru_Support_Desk_Core::status_label($updated->status)
            ),
            $old_status,
            (string) $updated->status
        );

        return $updated;
    }

    public function ajax_reopen() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);

        if (!$ticket || $ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }

        $this->apply_posted_priority($ticket_id);
        $updated = $this->reopen_ticket($ticket_id);
        if (is_wp_error($updated)) {
            wp_send_json_error(array('message' => $updated->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => __('Ticket reopened.', 'guru-support-desk'),
            'newCount' => $this->response_new_count(),
            'status' => Guru_Support_Desk_Core::status_label($updated->status),
            'statusKey' => $updated->status,
            'stateHtml' => $this->ticket_state_html($updated),
        ));
    }

    public function ajax_close_no_response() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);

        if ($ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $old_status = (string) $ticket->status;
        $this->apply_posted_priority($ticket_id);

        if ('closed' === $ticket->status) {
            wp_send_json_success(array(
                'message' => __('Ticket is already closed.', 'guru-support-desk'),
                'newCount' => $this->response_new_count(),
                'status' => Guru_Support_Desk_Core::status_label($ticket->status),
                'statusKey' => $ticket->status,
            ));
        }

        $closed = Guru_Support_Desk_Mail::close_ticket_without_notification($ticket_id);
        if (is_wp_error($closed)) {
            wp_send_json_error(array('message' => $closed->get_error_message()));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->audit_ticket_event(
            'ticket_closed_no_reply',
            $ticket,
            __('Ticket closed without sending a reply or closure email.', 'guru-support-desk'),
            $old_status,
            (string) $ticket->status
        );
        wp_send_json_success(array(
            'message' => __('Ticket closed without sending a customer email.', 'guru-support-desk'),
            'newCount' => $this->response_new_count(),
            'status' => Guru_Support_Desk_Core::status_label($ticket->status),
            'statusKey' => $ticket->status,
        ));
    }


    public function ajax_assign() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        if (!$this->can_reassign_current_user()) {
            wp_send_json_error(array('message' => __('You do not have permission to reassign tickets.', 'guru-support-desk')), 403);
        }

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $agent_id = absint($_POST['agent'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);

        if (!$ticket || !Guru_Support_Desk_Core::is_agent($agent_id)) {
            wp_send_json_error(array('message' => __('Invalid ticket or agent.', 'guru-support-desk')));
        }

        $old = (int) $ticket->agent_user_id;
        if ($old === $agent_id) {
            wp_send_json_success(array('message' => __('Ticket assignment is unchanged.', 'guru-support-desk')));
        }

        if (!Guru_Support_Desk_DB::update_ticket($ticket_id, array('agent_user_id' => $agent_id))) {
            wp_send_json_error(array('message' => __('Ticket could not be reassigned.', 'guru-support-desk')));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket->trashed_at) {
            Guru_Support_Desk_Mail::notify_reassignment($ticket, $old);
        }
        $this->audit_ticket_event(
            'ticket_assigned',
            $ticket,
            sprintf(
                /* translators: 1: Previous agent name, 2: New agent name. */
                __('Ticket assigned from %1$s to %2$s.', 'guru-support-desk'),
                $this->audit_user_name($old),
                $this->audit_user_name($agent_id)
            ),
            (string) $old,
            (string) $agent_id
        );
        Guru_Support_Desk_Log::info(
            'ticket_reassigned',
            __('A support ticket was reassigned.', 'guru-support-desk'),
            array(
                'ticket_id' => $ticket_id,
                'from_agent_user_id' => $old,
                'to_agent_user_id' => $agent_id,
                'changed_by_user_id' => get_current_user_id(),
            )
        );

        wp_send_json_success(array(
            'message' => __('Ticket reassigned.', 'guru-support-desk'),
            'agent' => $agent_id,
        ));
    }


    public function ajax_merge_candidates() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $source_id = absint($_POST['ticket'] ?? 0);
        $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
        $source = Guru_Support_Desk_DB::get_ticket($source_id);
        if (!$source) {
            Guru_Support_Desk_Log::warning('merge_source_unavailable', 'Merge candidates requested for a missing ticket.', array(
                'ticket_id' => $source_id,
                'reason' => 'not_found',
                'actor_user_id' => get_current_user_id(),
            ));
        }
        $this->require_ticket_access($source);

        if ($source->trashed_at) {
            Guru_Support_Desk_Log::warning('merge_source_ineligible', 'Merge candidates blocked: ticket is in Trash.', array(
                'ticket_id' => $source_id,
                'ticket_number' => (string) $source->ticket_number,
                'reason' => 'trashed',
                'actor_user_id' => get_current_user_id(),
            ));
            wp_send_json_error(array('message' => __('This ticket is in Trash. Restore it before merging.', 'guru-support-desk')));
        }
        if (!empty($source->merged_into_ticket_id)) {
            $merged_into = Guru_Support_Desk_DB::get_ticket((int) $source->merged_into_ticket_id);
            Guru_Support_Desk_Log::warning('merge_source_ineligible', 'Merge candidates blocked: ticket was already merged.', array(
                'ticket_id' => $source_id,
                'ticket_number' => (string) $source->ticket_number,
                'reason' => 'already_merged',
                'merged_into_ticket_id' => (int) $source->merged_into_ticket_id,
                'actor_user_id' => get_current_user_id(),
            ));
            $message = $merged_into && $this->ticket_access_allowed($merged_into)
                ? sprintf(
                    /* translators: %s: Destination ticket number. */
                    __('This ticket was already merged into %s.', 'guru-support-desk'),
                    $merged_into->ticket_number
                )
                : __('This ticket was already merged into another ticket.', 'guru-support-desk');
            wp_send_json_error(array('message' => $message));
        }

        $items = array();
        try {
            $candidates = Guru_Support_Desk_DB::merge_candidates($source_id, $search);
        } catch (Throwable $e) {
            Guru_Support_Desk_Log::error('merge_candidates_exception', 'Unable to load merge candidates.', array(
                'ticket_id' => $source_id,
                'error_type' => get_class($e),
                'error' => $e->getMessage(),
            ));
            wp_send_json_error(array('message' => __('Unable to load merge candidates. Download Debug from Activity for details.', 'guru-support-desk')), 500);
        }
        if (is_wp_error($candidates)) {
            wp_send_json_error(array('message' => __('Unable to query merge candidates. Download Debug from Activity for details.', 'guru-support-desk')), 500);
        }
        foreach ($candidates as $candidate) {
            $full = Guru_Support_Desk_DB::get_ticket((int) $candidate->id);
            if (!$full || !$this->ticket_access_allowed($full)) {
                continue;
            }
            $items[] = array(
                'id' => (int) $candidate->id,
                'ticketNumber' => (string) $candidate->ticket_number,
                'subject' => (string) $candidate->subject,
                'status' => Guru_Support_Desk_Core::status_label($candidate->status),
                'priority' => ucfirst((string) $candidate->priority),
                'lastActivity' => self::display_time($candidate->last_message_at),
            );
        }

        wp_send_json_success(array('items' => $items));
    }

    public function ajax_merge() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $source_id = absint($_POST['source'] ?? 0);
        $destination_id = absint($_POST['destination'] ?? 0);
        $source = Guru_Support_Desk_DB::get_ticket($source_id);
        $destination = Guru_Support_Desk_DB::get_ticket($destination_id);
        $this->require_ticket_access($source);
        $this->require_ticket_access($destination);

        if (!$source || !$destination || $source_id === $destination_id) {
            wp_send_json_error(array('message' => __('Choose a valid destination ticket.', 'guru-support-desk')));
        }
        foreach (array('source' => $source, 'destination' => $destination) as $role => $ticket) {
            if ($ticket->trashed_at || !empty($ticket->merged_into_ticket_id)) {
                $reason = $ticket->trashed_at ? 'trashed' : 'already_merged';
                Guru_Support_Desk_Log::warning('merge_ticket_ineligible', 'Ticket merge blocked by ticket state.', array(
                    'source_ticket_id' => $source_id,
                    'destination_ticket_id' => $destination_id,
                    'blocked_ticket_id' => (int) $ticket->id,
                    'role' => $role,
                    'reason' => $reason,
                    'merged_into_ticket_id' => (int) $ticket->merged_into_ticket_id,
                    'actor_user_id' => get_current_user_id(),
                ));
                if ($reason === 'trashed') {
                    wp_send_json_error(array('message' => sprintf(
                        /* translators: %s: Source or destination. */
                        __('The %s ticket is in Trash. Restore it before merging.', 'guru-support-desk'),
                        $role
                    )));
                }
                wp_send_json_error(array('message' => sprintf(
                    /* translators: %s: Source or destination. */
                    __('The %s ticket was already merged into another ticket.', 'guru-support-desk'),
                    $role
                )));
            }
        }
        if (!in_array($source->status, array('new', 'open', 'pending', 'awaiting_reply'), true)
            || !in_array($destination->status, array('new', 'open', 'pending', 'awaiting_reply'), true)) {
            Guru_Support_Desk_Log::warning('merge_ticket_ineligible', 'Merge blocked: both tickets must be active.', array(
                'source_ticket_id' => $source_id,
                'destination_ticket_id' => $destination_id,
                'source_status' => (string) $source->status,
                'destination_status' => (string) $destination->status,
                'reason' => 'not_open',
                'actor_user_id' => get_current_user_id(),
            ));
            wp_send_json_error(array('message' => __('Both tickets must be active (not Closed) before merging.', 'guru-support-desk')));
        }
        if (!Guru_Support_Desk_DB::same_merge_customer($source, $destination)) {
            wp_send_json_error(array('message' => __('Free ticket merging is limited to tickets from the same customer or email address.', 'guru-support-desk')));
        }

        $result = Guru_Support_Desk_DB::merge_tickets($source_id, $destination_id, get_current_user_id());
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        $destination = $result['destination'];
        Guru_Support_Desk_DB::add_activity(
            'tickets_merged',
            sprintf(
                /* translators: 1: Source ticket number, 2: Destination ticket number. */
                __('Ticket %1$s was merged into %2$s.', 'guru-support-desk'),
                $source->ticket_number,
                $destination->ticket_number
            ),
            array(
                'ticket_id' => (int) $destination->id,
                'ticket_number' => (string) $destination->ticket_number,
                'customer_user_id' => (int) $destination->customer_user_id,
                'customer_name' => (string) $destination->customer_name,
                'customer_email' => (string) $destination->customer_email,
                'old_value' => (string) $source->ticket_number,
                'new_value' => (string) $destination->ticket_number,
                'metadata' => array(
                    'source_ticket_id' => (int) $source->id,
                    'source_ticket_number' => (string) $source->ticket_number,
                    'destination_ticket_id' => (int) $destination->id,
                    'destination_ticket_number' => (string) $destination->ticket_number,
                ),
            )
        );

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: 1: Source ticket number, 2: Destination ticket number. */
                __('%1$s was merged into %2$s.', 'guru-support-desk'),
                $source->ticket_number,
                $destination->ticket_number
            ),
            'destination' => (int) $destination->id,
            'destinationNumber' => (string) $destination->ticket_number,
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_trash() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if (!$ticket) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $this->apply_posted_priority($ticket_id);
        $chain_count = count(Guru_Support_Desk_DB::merged_chain_ids($ticket_id));
        Guru_Support_Desk_DB::trash_ticket($ticket_id, get_current_user_id());
        Guru_Support_Desk_Mail::delete_ticket_server_mail($ticket_id);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->audit_ticket_event(
            'ticket_trashed',
            $ticket,
            $chain_count > 1
                ? sprintf(
                    /* translators: %d: Number of tickets in the merged chain. */
                    __('Ticket moved to Trash with %d tickets in its merged history.', 'guru-support-desk'),
                    $chain_count
                )
                : __('Ticket moved to Trash.', 'guru-support-desk'),
            '',
            '',
            array('merged_chain_count' => $chain_count)
        );
        wp_send_json_success(array('message' => __('Ticket moved to Trash.', 'guru-support-desk'), 'newCount' => $this->response_new_count()));
    }

    public function ajax_restore() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if (!$ticket) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
        }
        $chain_count = count(Guru_Support_Desk_DB::merged_chain_ids($ticket_id));
        Guru_Support_Desk_DB::restore_ticket($ticket_id);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->audit_ticket_event(
            'ticket_restored',
            $ticket,
            $chain_count > 1
                ? sprintf(
                    /* translators: %d: Number of tickets in the merged chain. */
                    __('Ticket restored from Trash with %d tickets in its merged history.', 'guru-support-desk'),
                    $chain_count
                )
                : __('Ticket restored from Trash.', 'guru-support-desk'),
            '',
            '',
            array('merged_chain_count' => $chain_count)
        );
        wp_send_json_success(array('message' => __('Ticket restored.', 'guru-support-desk'), 'newCount' => $this->response_new_count()));
    }

    public function ajax_delete() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        if (!current_user_can('guru_support_delete_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }
        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        $this->require_ticket_access($ticket);
        if (!$ticket->trashed_at) {
            wp_send_json_error(array('message' => __('Only tickets in the Trash can be permanently deleted.', 'guru-support-desk')));
        }
        $chain_count = count(Guru_Support_Desk_DB::merged_chain_ids($ticket_id));
        Guru_Support_Desk_Mail::delete_ticket_server_mail($ticket_id);
        $this->audit_ticket_event(
            'ticket_deleted',
            $ticket,
            $chain_count > 1
                ? sprintf(
                    /* translators: %d: Number of tickets in the merged chain. */
                    __('Ticket permanently deleted with %d tickets in its merged history.', 'guru-support-desk'),
                    $chain_count
                )
                : __('Ticket permanently deleted.', 'guru-support-desk'),
            '',
            '',
            array('merged_chain_count' => $chain_count)
        );
        Guru_Support_Desk_DB::delete_ticket_permanently($ticket_id);
        wp_send_json_success(array('message' => __('Ticket permanently deleted.', 'guru-support-desk'), 'newCount' => $this->response_new_count()));
    }

    private function posted_ticket_ids() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $posted = isset($_POST['tickets']) ? array_map('absint', (array) $_POST['tickets']) : array();
        return array_values(array_unique(array_filter($posted)));
    }

    public function ajax_bulk_close() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $ticket_ids = $this->posted_ticket_ids();

        if (!$ticket_ids) {
            wp_send_json_error(array('message' => __('Select at least one ticket.', 'guru-support-desk')));
        }

        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->require_ticket_access($ticket);

            if ($ticket->trashed_at) {
                wp_send_json_error(array('message' => __('Tickets in Trash cannot be closed.', 'guru-support-desk')));
            }

            if ('closed' === $ticket->status) {
                wp_send_json_error(array('message' => __('One or more selected tickets are already closed.', 'guru-support-desk')));
            }
        }

        $closed = 0;
        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $old_status = (string) $ticket->status;
            $result = Guru_Support_Desk_Mail::close_ticket_with_notification($ticket_id);

            if (is_wp_error($result)) {
                wp_send_json_error(array(
                    'message' => sprintf(
                        /* translators: 1: Number of tickets closed before the error, 2: Error message. */
                        __('%1$d ticket(s) closed before an error occurred: %2$s', 'guru-support-desk'),
                        $closed,
                        $result->get_error_message()
                    ),
                    'newCount' => $this->response_new_count(),
                ));
            }

            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->audit_ticket_event(
                'status_changed',
                $ticket,
                sprintf(
                    /* translators: 1: Old status, 2: New status. */
                    __('Status changed from %1$s to %2$s by bulk action.', 'guru-support-desk'),
                    Guru_Support_Desk_Core::status_label($old_status),
                    Guru_Support_Desk_Core::status_label($ticket->status)
                ),
                $old_status,
                (string) $ticket->status
            );
            $closed++;
        }

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: Number of tickets closed. */
                _n('%d ticket closed and customer notified.', '%d tickets closed and customers notified.', $closed, 'guru-support-desk'),
                $closed
            ),
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_bulk_reopen() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $ticket_ids = $this->posted_ticket_ids();
        if (!$ticket_ids) {
            wp_send_json_error(array('message' => __('Select at least one ticket.', 'guru-support-desk')));
        }

        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->require_ticket_access($ticket);

            if (!$ticket || $ticket->trashed_at) {
                wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')));
            }

            if ('closed' !== $ticket->status) {
                wp_send_json_error(array('message' => __('Only closed tickets can be reopened.', 'guru-support-desk')));
            }
        }

        $reopened = 0;
        foreach ($ticket_ids as $ticket_id) {
            $updated = $this->reopen_ticket($ticket_id);
            if (is_wp_error($updated)) {
                wp_send_json_error(array(
                    'message' => sprintf(
                        /* translators: 1: Number of tickets reopened before the error, 2: Error message. */
                        __('%1$d ticket(s) reopened before an error occurred: %2$s', 'guru-support-desk'),
                        $reopened,
                        $updated->get_error_message()
                    ),
                ));
            }
            $reopened++;
        }

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: Number of tickets reopened. */
                _n('%d ticket reopened.', '%d tickets reopened.', $reopened, 'guru-support-desk'),
                $reopened
            ),
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_bulk_trash() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $ticket_ids = $this->posted_ticket_ids();
        if (!$ticket_ids) {
            wp_send_json_error(array('message' => __('Select at least one ticket.', 'guru-support-desk')));
        }

        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->require_ticket_access($ticket);
            if ($ticket->trashed_at) {
                wp_send_json_error(array('message' => __('Only tickets that are not already in Trash can be moved to Trash.', 'guru-support-desk')));
            }
        }

        foreach ($ticket_ids as $ticket_id) {
            Guru_Support_Desk_DB::trash_ticket($ticket_id, get_current_user_id());
            Guru_Support_Desk_Mail::delete_ticket_server_mail($ticket_id);
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->audit_ticket_event('ticket_trashed', $ticket, __('Ticket moved to Trash by bulk action.', 'guru-support-desk'));
        }

        $count = count($ticket_ids);
        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: Number of tickets moved to Trash. */
                _n('%d ticket moved to Trash.', '%d tickets moved to Trash.', $count, 'guru-support-desk'),
                $count
            ),
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_bulk_delete() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        if (!current_user_can('guru_support_delete_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_ids = $this->posted_ticket_ids();
        if (!$ticket_ids) {
            wp_send_json_error(array('message' => __('Select at least one ticket.', 'guru-support-desk')));
        }

        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            $this->require_ticket_access($ticket);
            if (!$ticket->trashed_at) {
                wp_send_json_error(array('message' => __('Only tickets in Trash can be permanently deleted.', 'guru-support-desk')));
            }
        }

        $deleted = 0;
        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            Guru_Support_Desk_Mail::delete_ticket_server_mail($ticket_id);
            if (Guru_Support_Desk_DB::delete_ticket_permanently($ticket_id)) {
                $this->audit_ticket_event('ticket_deleted', $ticket, __('Ticket permanently deleted by bulk action.', 'guru-support-desk'));
                $deleted++;
            }
        }

        if ($deleted !== count($ticket_ids)) {
            wp_send_json_error(array('message' => __('One or more tickets could not be permanently deleted.', 'guru-support-desk')));
        }

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: Number of tickets permanently deleted. */
                _n('%d ticket permanently deleted.', '%d tickets permanently deleted.', $deleted, 'guru-support-desk'),
                $deleted
            ),
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_empty_trash() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        if (!current_user_can('guru_support_delete_tickets')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'guru-support-desk')), 403);
        }

        $ticket_ids = Guru_Support_Desk_DB::trashed_ticket_ids($this->ticket_scope_id());
        if (!$ticket_ids) {
            wp_send_json_success(array(
                'message' => __('Trash is already empty.', 'guru-support-desk'),
                'newCount' => $this->response_new_count(),
            ));
        }

        $deleted = 0;
        foreach ($ticket_ids as $ticket_id) {
            $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
            Guru_Support_Desk_Mail::delete_ticket_server_mail($ticket_id);
            if (Guru_Support_Desk_DB::delete_ticket_permanently($ticket_id)) {
                $this->audit_ticket_event('ticket_deleted', $ticket, __('Ticket permanently deleted while emptying Trash.', 'guru-support-desk'));
                $deleted++;
            }
        }

        if ($deleted !== count($ticket_ids)) {
            wp_send_json_error(array('message' => __('One or more tickets could not be permanently deleted.', 'guru-support-desk')));
        }

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: Number of tickets permanently deleted. */
                _n('%d ticket permanently deleted. Trash is empty.', '%d tickets permanently deleted. Trash is empty.', $deleted, 'guru-support-desk'),
                $deleted
            ),
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_retry() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $message_id = absint($_POST['message'] ?? 0);
        $message = Guru_Support_Desk_DB::get_message($message_id);
        $ticket = $message ? Guru_Support_Desk_DB::get_ticket($message->ticket_id) : null;
        $this->require_ticket_access($ticket);
        $result = Guru_Support_Desk_Mail::retry_message($message_id, get_current_user_id());
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        $ticket = Guru_Support_Desk_DB::get_ticket($message->ticket_id);
        wp_send_json_success(array(
            'message' => __('Message sent.', 'guru-support-desk'),
            'newCount' => $this->response_new_count(),
            'status' => $ticket ? Guru_Support_Desk_Core::status_label($ticket->status) : '',
            'statusKey' => $ticket ? $ticket->status : '',
            'stateHtml' => $ticket ? $this->ticket_state_html($ticket) : '',
        ));
    }

    public function ajax_add_ticket() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $email = sanitize_email(wp_unslash($_POST['customer_email'] ?? ''));
        $name = sanitize_text_field(wp_unslash($_POST['customer_name'] ?? ''));
        $subject = sanitize_text_field(wp_unslash($_POST['subject'] ?? ''));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rich HTML is KSES-filtered after inline-image processing.
        $body = isset($_POST['body']) ? wp_unslash($_POST['body']) : '';
        $inline_token = sanitize_text_field(wp_unslash($_POST['inline_token'] ?? ''));

        if (!$email || !$subject || !Guru_Support_Desk_Core::message_has_content($body)) {
            wp_send_json_error(array('message' => __('Customer email, subject, and message are required.', 'guru-support-desk')));
        }

        $uploads = Guru_Support_Desk_Core::validate_uploaded_files('attachments');
        if (is_wp_error($uploads)) {
            wp_send_json_error(array('message' => $uploads->get_error_message()));
        }

        $customer = Guru_Support_Desk_Core::customer_for_email($email);
        $user_id = $customer ? (int) $customer->ID : null;
        $creator_id = get_current_user_id();
        $agent_id = Guru_Support_Desk_Core::is_agent($creator_id)
            ? $creator_id
            : Guru_Support_Desk_Core::resolve_agent((int) $user_id);

        $ticket = Guru_Support_Desk_DB::create_ticket(array(
            'subject' => $subject,
            'customer_name' => $customer ? Guru_Support_Desk_Core::customer_display_name($customer) : ($name ?: $email),
            'customer_email' => $email,
            'customer_user_id' => $user_id,
            'agent_user_id' => $agent_id,
            'status' => 'new',
            'staff_created' => 1,
            'waiting_since' => null,
        ));
        if (is_wp_error($ticket)) {
            wp_send_json_error(array('message' => $ticket->get_error_message()));
        }

        $result = Guru_Support_Desk_Mail::send_agent_reply($ticket->id, $body, get_current_user_id(), 'attachments', $inline_token, 'new');
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message(), 'ticket' => $ticket->id));
        }

        $this->audit_ticket_event('ticket_created', $ticket, __('Ticket created by support staff.', 'guru-support-desk'));
        $this->audit_ticket_event('reply_sent', $ticket, __('Initial support message sent.', 'guru-support-desk'));

        wp_send_json_success(array(
            'message' => __('Ticket created and message sent.', 'guru-support-desk'),
            'ticket' => $ticket->id,
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_customer_lookup() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();

        $term = sanitize_text_field(wp_unslash($_POST['term'] ?? ''));
        if (strlen($term) < 2 || !class_exists('WooCommerce')) {
            wp_send_json_success(array('customers' => array()));
        }

        $base_args = array(
            'role' => 'customer',
            'number' => 10,
            'orderby' => 'display_name',
            'order' => 'ASC',
        );

        $users = get_users(array_merge($base_args, array(
            'search' => '*' . $term . '*',
            'search_columns' => array('display_name', 'user_email', 'user_login'),
        )));

        $meta_users = get_users(array_merge($base_args, array(
            'meta_query' => array(
                'relation' => 'OR',
                array(
                    'key' => 'billing_first_name',
                    'value' => $term,
                    'compare' => 'LIKE',
                ),
                array(
                    'key' => 'billing_last_name',
                    'value' => $term,
                    'compare' => 'LIKE',
                ),
                array(
                    'key' => 'billing_company',
                    'value' => $term,
                    'compare' => 'LIKE',
                ),
                array(
                    'key' => 'billing_email',
                    'value' => $term,
                    'compare' => 'LIKE',
                ),
            ),
        )));

        $matches = array();
        foreach (array_merge($users, $meta_users) as $user) {
            if (!$user instanceof WP_User || isset($matches[$user->ID])) {
                continue;
            }

            $billing_email = sanitize_email((string) get_user_meta($user->ID, 'billing_email', true));
            $email = $billing_email ?: sanitize_email($user->user_email);
            if (!$email) {
                continue;
            }

            $matches[$user->ID] = array(
                'id' => (int) $user->ID,
                'name' => Guru_Support_Desk_Core::customer_display_name($user),
                'email' => $email,
            );

            if (count($matches) >= 10) {
                break;
            }
        }

        wp_send_json_success(array('customers' => array_values($matches)));
    }

    public function ajax_ticket_search() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $allowed_filters = array('working', 'new', 'open', 'pending', 'needs_reply', 'awaiting_reply', 'closed', 'trash');
        $filter = sanitize_key(wp_unslash($_POST['filter'] ?? 'working'));
        if (!in_array($filter, $allowed_filters, true)) {
            $filter = 'working';
        }

        $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
        if (strlen($search) > 100) {
            $search = substr($search, 0, 100);
        }

        $page = max(1, absint($_POST['paged'] ?? 1));
        $criteria = array(
            'status' => isset($_POST['queue_status']) ? sanitize_key(wp_unslash($_POST['queue_status'])) : '',
            'priority' => isset($_POST['priority']) ? sanitize_key(wp_unslash($_POST['priority'])) : '',
            'date_from' => isset($_POST['date_from']) ? sanitize_text_field(wp_unslash($_POST['date_from'])) : '',
            'date_to' => isset($_POST['date_to']) ? sanitize_text_field(wp_unslash($_POST['date_to'])) : '',
        );
        if (!in_array($criteria['status'], array('new', 'open', 'pending', 'awaiting_reply'), true)) {
            $criteria['status'] = '';
        }
        if (!in_array($criteria['priority'], array('urgent', 'high', 'normal', 'low'), true)) {
            $criteria['priority'] = '';
        }
        if (!$this->valid_filter_date($criteria['date_from'])) {
            $criteria['date_from'] = '';
        }
        if (!$criteria['date_from'] || !$this->valid_filter_date($criteria['date_to']) || $criteria['date_to'] < $criteria['date_from']) {
            $criteria['date_to'] = '';
        }

        try {
            ob_start();
            $this->render_ticket_results($filter, $search, $page, $criteria);
            $html = ob_get_clean();
        } catch (Throwable $e) {
            if (ob_get_level()) {
                ob_end_clean();
            }
            wp_send_json_error(array('message' => __('Could not search tickets.', 'guru-support-desk')), 500);
        }

        $this->frontend_agent = false;
        wp_send_json_success(array('html' => $html));
    }

    public function ajax_agent_lookup() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $term = sanitize_text_field(wp_unslash($_POST['term'] ?? ''));
        if (strlen($term) < 2) {
            wp_send_json_success(array('users' => array()));
        }
        if (strlen($term) > 100) {
            $term = substr($term, 0, 100);
        }

        $users = get_users(array(
            'number' => 10,
            'orderby' => 'display_name',
            'order' => 'ASC',
            'search' => '*' . $term . '*',
            'search_columns' => array('display_name', 'user_email', 'user_login'),
        ));

        $enabled = array_flip(array_map('intval', Guru_Support_Desk_Core::agent_ids()));
        $matches = array();

        foreach ($users as $user) {
            if (!$user instanceof WP_User || isset($enabled[(int) $user->ID])) {
                continue;
            }

            $matches[] = array(
                'id' => (int) $user->ID,
                'name' => $user->display_name ?: $user->user_login,
                'login' => $user->user_login,
                'email' => $user->user_email,
            );
        }

        wp_send_json_success(array('users' => $matches));
    }

    public function ajax_customer_search() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
        if (strlen($search) > 100) {
            $search = substr($search, 0, 100);
        }

        try {
            ob_start();
            $this->render_customer_results($this->customer_directory_rows($search), $search);
            $html = ob_get_clean();
        } catch (Throwable $e) {
            if (ob_get_level()) {
                ob_end_clean();
            }
            wp_send_json_error(array('message' => __('Could not search customers.', 'guru-support-desk')), 500);
        }

        wp_send_json_success(array('html' => $html));
    }

    public function ajax_customer_tickets() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        $user_id = absint($_POST['user'] ?? 0);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));

        if ($user_id) {
            $user = get_user_by('id', $user_id);
            if ($user instanceof WP_User) {
                if (!$email) {
                    $email = $this->customer_user_email($user);
                }
                $name = $this->customer_display_name($user);
            }
        }

        if (!$email) {
            wp_send_json_error(array('message' => __('Customer email is unavailable.', 'guru-support-desk')), 400);
        }

        $tickets = Guru_Support_Desk_DB::customer_ticket_history($email, $user_id);
        if ($this->frontend_agent || !current_user_can('manage_options')) {
            $tickets = array_values(array_filter($tickets, function ($ticket) {
                return $this->ticket_access_allowed($ticket);
            }));
        }

        wp_send_json_success(array(
            'name' => $name ?: $email,
            'email' => $email,
            'html' => $this->customer_ticket_history_html($tickets),
        ));
    }


    public function ajax_agents() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $new_agent_id = absint($_POST['new_agent_id'] ?? 0);
        $new_agent = sanitize_text_field(wp_unslash($_POST['new_agent'] ?? ''));

        if ($new_agent_id) {
            $user = get_user_by('id', $new_agent_id);
        } elseif ($new_agent) {
            $user = is_email($new_agent) ? get_user_by('email', $new_agent) : get_user_by('login', $new_agent);
        } else {
            $user = false;
        }

        if (!$user instanceof WP_User) {
            wp_send_json_error(array('message' => __('Select a WordPress user to add as a Support Agent.', 'guru-support-desk')));
        }

        $user_id = (int) $user->ID;
        if (Guru_Support_Desk_Core::is_agent($user_id)) {
            wp_send_json_success(array('message' => __('That user is already an enabled Support Agent.', 'guru-support-desk')));
        }

        $existing_agents = Guru_Support_Desk_Core::agent_ids();
        update_user_meta($user_id, 'guru_support_agent', 1);
        Guru_Support_Desk_Core::grant_agent_caps($user_id);

        $main = (int) get_option('guru_support_main_agent', 0);
        if (!$existing_agents || !$main || !Guru_Support_Desk_Core::is_agent($main)) {
            update_option('guru_support_main_agent', $user_id, false);
            update_user_meta($user_id, 'guru_support_agent_role', 'main_agent');
            update_user_meta($user_id, 'guru_support_agent_view', 'all');
            $role = 'main_agent';
        } else {
            update_user_meta($user_id, 'guru_support_agent_role', 'support_agent');
            delete_user_meta($user_id, 'guru_support_agent_view');
            $role = 'support_agent';
        }

        Guru_Support_Desk_DB::add_activity(
            'support_agent_enabled',
            sprintf(
                /* translators: %s: Agent name. */
                __('%s was enabled as a Support Agent.', 'guru-support-desk'),
                $user->display_name ?: $user->user_login
            ),
            array('metadata' => array('agent_user_id' => $user_id, 'role' => $role))
        );
        Guru_Support_Desk_Log::info(
            'support_agent_enabled',
            __('A WordPress user was enabled as a Support Agent.', 'guru-support-desk'),
            array(
                'agent_user_id' => $user_id,
                'role' => $role,
                'changed_by_user_id' => get_current_user_id(),
            )
        );

        wp_send_json_success(array('message' => __('Support Agent enabled.', 'guru-support-desk')));
    }

    public function ajax_agent_view() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $agent_id = absint($_POST['agent'] ?? 0);
        $view = sanitize_key(wp_unslash($_POST['view'] ?? ''));
        $old_view = Guru_Support_Desk_Core::agent_view($agent_id);
        $result = Guru_Support_Desk_Core::set_agent_view($agent_id, $view);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        if ($old_view !== $result) {
            Guru_Support_Desk_DB::add_activity(
                'agent_view_changed',
                sprintf(
                    /* translators: 1: Agent name, 2: Old view, 3: New view. */
                    __('%1$s ticket view changed from %2$s to %3$s.', 'guru-support-desk'),
                    $this->audit_user_name($agent_id),
                    $old_view,
                    $result
                ),
                array(
                    'old_value' => $old_view,
                    'new_value' => $result,
                    'metadata' => array('agent_user_id' => $agent_id),
                )
            );
        }
        Guru_Support_Desk_Log::info(
            'agent_view_changed',
            __('A Support Agent ticket view was changed.', 'guru-support-desk'),
            array(
                'agent_user_id' => $agent_id,
                'old_view' => $old_view,
                'new_view' => $result,
                'changed_by_user_id' => get_current_user_id(),
            )
        );

        wp_send_json_success(array(
            'message' => __('Agent View updated.', 'guru-support-desk'),
            'view' => $result,
        ));
    }

    public function ajax_agent_role() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $agent_id = absint($_POST['agent'] ?? 0);
        $role = sanitize_key(wp_unslash($_POST['role'] ?? ''));
        $old_role = Guru_Support_Desk_Core::agent_role($agent_id);
        $result = Guru_Support_Desk_Core::set_agent_role($agent_id, $role);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        if ($old_role !== $result['role']) {
            Guru_Support_Desk_DB::add_activity(
                'agent_role_changed',
                sprintf(
                    /* translators: 1: Agent name, 2: Old role, 3: New role. */
                    __('%1$s role changed from %2$s to %3$s.', 'guru-support-desk'),
                    $this->audit_user_name($agent_id),
                    $old_role,
                    $result['role']
                ),
                array(
                    'old_value' => $old_role,
                    'new_value' => $result['role'],
                    'metadata' => array('agent_user_id' => $agent_id),
                )
            );
        }
        Guru_Support_Desk_Log::info(
            'agent_role_changed',
            __('A Support Agent role was changed.', 'guru-support-desk'),
            array(
                'agent_user_id' => $agent_id,
                'old_role' => $old_role,
                'new_role' => $result['role'],
                'previous_main_agent_user_id' => (int) $result['previous_main'],
                'changed_by_user_id' => get_current_user_id(),
            )
        );

        if (!empty($result['previous_main'])) {
            Guru_Support_Desk_Log::info(
                'agent_role_changed',
                __('The previous Main Agent was changed to Manager.', 'guru-support-desk'),
                array(
                    'agent_user_id' => (int) $result['previous_main'],
                    'old_role' => 'main_agent',
                    'new_role' => 'manager',
                    'changed_by_user_id' => get_current_user_id(),
                )
            );
        }

        wp_send_json_success(array(
            'message' => __('Support Agent role updated.', 'guru-support-desk'),
            'role' => $result['role'],
            'previousMain' => (int) $result['previous_main'],
            'mainAgent' => Guru_Support_Desk_Core::main_agent_id(),
        ));
    }

    public function ajax_agent_disable() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $agent_id = absint($_POST['agent'] ?? 0);
        $destination_id = absint($_POST['destination'] ?? 0);
        $confirmed = !empty($_POST['confirmed']);
        $main = Guru_Support_Desk_Core::main_agent_id();

        if (!$agent_id || !Guru_Support_Desk_Core::is_agent($agent_id)) {
            wp_send_json_error(array('message' => __('Invalid Support Agent.', 'guru-support-desk')));
        }

        if ($agent_id === $main) {
            wp_send_json_error(array('message' => __('Choose another Main Agent before disabling the current Main Agent.', 'guru-support-desk')));
        }

        $ticket_count = Guru_Support_Desk_DB::count_agent_tickets($agent_id);
        if ($ticket_count && !$confirmed) {
            wp_send_json_success(array(
                'needsReassignment' => true,
                'tickets' => $ticket_count,
                'mainAgent' => $main,
            ));
        }

        if (!$destination_id) {
            $destination_id = $main;
        }

        if (
            !$destination_id ||
            $destination_id === $agent_id ||
            !Guru_Support_Desk_Core::is_agent($destination_id)
        ) {
            wp_send_json_error(array('message' => __('Choose a valid enabled Support Agent for ticket reassignment.', 'guru-support-desk')));
        }

        $result = Guru_Support_Desk_Core::remove_agent($agent_id, $destination_id);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        Guru_Support_Desk_DB::add_activity(
            'support_agent_disabled',
            sprintf(
                /* translators: 1: Disabled agent name, 2: Destination agent name. */
                __('%1$s was disabled and tickets were reassigned to %2$s.', 'guru-support-desk'),
                $this->audit_user_name($agent_id),
                $this->audit_user_name($destination_id)
            ),
            array(
                'metadata' => array(
                    'agent_user_id' => $agent_id,
                    'destination_agent_user_id' => $destination_id,
                    'ticket_count' => $ticket_count,
                ),
            )
        );
        Guru_Support_Desk_Log::info(
            'support_agent_disabled',
            __('A Support Agent was disabled and their tickets were reassigned.', 'guru-support-desk'),
            array(
                'agent_user_id' => $agent_id,
                'reassigned_ticket_count' => $ticket_count,
                'destination_agent_user_id' => $destination_id,
                'changed_by_user_id' => get_current_user_id(),
            )
        );

        wp_send_json_success(array(
            'message' => __('Support Agent disabled.', 'guru-support-desk'),
            'needsReassignment' => false,
            'reassigned' => $ticket_count,
            'destination' => $destination_id,
        ));
    }

    public function ajax_customer_agent() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $user_id = absint($_POST['user'] ?? 0);
        $agent_id = absint($_POST['agent'] ?? 0);
        $customer = $user_id ? get_user_by('id', $user_id) : false;
        $old_agent_id = $customer ? absint(get_user_meta($user_id, 'guru_support_default_agent', true)) : 0;
        if (!$customer) {
            wp_send_json_error(array('message' => __('Invalid customer.', 'guru-support-desk')));
        }

        if (!$agent_id) {
            delete_user_meta($user_id, 'guru_support_default_agent');
            if ($old_agent_id) {
                Guru_Support_Desk_DB::add_activity(
                    'customer_agent_changed',
                    sprintf(
                        /* translators: 1: Customer name, 2: Old agent name. */
                        __('%1$s default agent changed from %2$s to Main Agent.', 'guru-support-desk'),
                        $this->customer_display_name($customer),
                        $this->audit_user_name($old_agent_id)
                    ),
                    array(
                        'customer_user_id' => $user_id,
                        'customer_name' => $this->customer_display_name($customer),
                        'customer_email' => $this->customer_user_email($customer),
                        'old_value' => (string) $old_agent_id,
                        'new_value' => '0',
                    )
                );
            }
            wp_send_json_success(array('message' => __('Customer will use the Main Agent for future tickets.', 'guru-support-desk')));
        }

        if (!Guru_Support_Desk_Core::is_agent($agent_id)) {
            wp_send_json_error(array('message' => __('Invalid Support Agent.', 'guru-support-desk')));
        }

        update_user_meta($user_id, 'guru_support_default_agent', $agent_id);
        if ($old_agent_id !== $agent_id) {
            Guru_Support_Desk_DB::add_activity(
                'customer_agent_changed',
                sprintf(
                    /* translators: 1: Customer name, 2: Old agent name, 3: New agent name. */
                    __('%1$s default agent changed from %2$s to %3$s.', 'guru-support-desk'),
                    $this->customer_display_name($customer),
                    $old_agent_id ? $this->audit_user_name($old_agent_id) : __('Main Agent', 'guru-support-desk'),
                    $this->audit_user_name($agent_id)
                ),
                array(
                    'customer_user_id' => $user_id,
                    'customer_name' => $this->customer_display_name($customer),
                    'customer_email' => $this->customer_user_email($customer),
                    'old_value' => (string) $old_agent_id,
                    'new_value' => (string) $agent_id,
                )
            );
        }
        wp_send_json_success(array('message' => __('Default Support Agent updated.', 'guru-support-desk')));
    }

    public function ajax_email_settings() {
        if (!headers_sent()) {
            header('X-Guru-Support-Desk: email-settings');
        }

        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $old_primary_signature = implode('|', array(
            get_option('guru_support_imap_host'),
            get_option('guru_support_imap_port'),
            get_option('guru_support_imap_security'),
            get_option('guru_support_imap_user'),
            get_option('guru_support_imap_folder'),
        ));
        $old_spam_folders = (string) get_option('guru_support_imap_spam_folders', '');

        $fields = array(
            'imap_host' => 'text',
            'imap_port' => 'int',
            'imap_security' => 'key',
            'imap_user' => 'text',
            'imap_folder' => 'text',
            'imap_spam_folders' => 'text',
            'smtp_host' => 'text',
            'smtp_port' => 'int',
            'smtp_security' => 'key',
            'smtp_user' => 'text',
            'smtp_from_name' => 'text',
            'smtp_from_email' => 'email',
        );

        foreach ($fields as $key => $type) {
            if ('int' === $type) {
                $value = absint($_POST[$key] ?? 0);
            } elseif ('email' === $type) {
                $value = sanitize_email(wp_unslash($_POST[$key] ?? ''));
            } elseif ('key' === $type) {
                $value = sanitize_key(wp_unslash($_POST[$key] ?? ''));
            } else {
                $value = sanitize_text_field(wp_unslash($_POST[$key] ?? ''));
            }
            update_option('guru_support_' . $key, $value, false);
        }

        if (!defined('GURU_SUPPORT_DESK_IMAP_PASSWORD') && !defined('GURU_SUPPORT_IMAP_PASSWORD') && !empty($_POST['imap_pass'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve administrator-entered password characters verbatim after nonce and capability checks.
            update_option('guru_support_imap_pass', (string) wp_unslash($_POST['imap_pass']), false);
        }
        if (!defined('GURU_SUPPORT_DESK_SMTP_PASSWORD') && !defined('GURU_SUPPORT_SMTP_PASSWORD') && !empty($_POST['smtp_pass'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve administrator-entered password characters verbatim after nonce and capability checks.
            update_option('guru_support_smtp_pass', (string) wp_unslash($_POST['smtp_pass']), false);
        }

        update_option('guru_support_email_header', wp_kses_post(wp_unslash($_POST['email_header'] ?? '')), false);
        update_option('guru_support_email_footer', wp_kses_post(wp_unslash($_POST['email_footer'] ?? '')), false);

        $separator_color = $this->normalize_hex(sanitize_hex_color(wp_unslash($_POST['separator_color'] ?? '')) ?: '', '#dcdcde');
        $email_body_color = $this->normalize_hex(sanitize_hex_color(wp_unslash($_POST['email_body_color'] ?? '')) ?: '', '#ffffff');
        update_option('guru_support_separator_color', $separator_color, false);
        update_option('guru_support_email_body_color', $email_body_color, false);
        update_option('guru_support_email_body_side_padding', max(0, min(80, absint($_POST['email_body_side_padding'] ?? 24))), false);
        update_option('guru_support_separator_shadow_height', max(0, min(40, absint($_POST['separator_shadow_height'] ?? 12))), false);
        update_option('guru_support_separator_space_above', max(0, min(80, absint($_POST['separator_space_above'] ?? 18))), false);
        update_option('guru_support_separator_space_below', max(0, min(80, absint($_POST['separator_space_below'] ?? 18))), false);

        $new_primary_signature = implode('|', array(
            get_option('guru_support_imap_host'),
            get_option('guru_support_imap_port'),
            get_option('guru_support_imap_security'),
            get_option('guru_support_imap_user'),
            get_option('guru_support_imap_folder'),
        ));
        $new_spam_folders = (string) get_option('guru_support_imap_spam_folders', '');

        if ($old_primary_signature !== $new_primary_signature || $old_spam_folders !== $new_spam_folders) {
            delete_option('guru_support_imap_spam_checkpoints');
            delete_option('guru_support_imap_spam_checkpoint_version');
        }

        if ($old_primary_signature !== $new_primary_signature) {
            delete_option('guru_support_imap_recovery_version');
            delete_option('guru_support_imap_recovery_cursor');
            delete_option('guru_support_imap_recovery_cursor_version');
            delete_option('guru_support_imap_reconcile_cursor');
            delete_option('guru_support_imap_reconcile_completed');
            delete_option('guru_support_imap_failed_uids');
        }

        if (
            $old_primary_signature !== $new_primary_signature
            || false === get_option('guru_support_imap_last_uid', false)
        ) {
            $checkpoint = Guru_Support_Desk_Mail::initialize_mailbox_checkpoint();
            if (is_wp_error($checkpoint)) {
                wp_send_json_success(array(
                    'message' => __('Email settings saved. IMAP checkpoint could not be initialized: ', 'guru-support-desk') . $checkpoint->get_error_message(),
                ));
            }
        }

        wp_send_json_success(array('message' => __('Email settings saved.', 'guru-support-desk')));
    }

    public function ajax_general_settings() {
        if (!headers_sent()) {
            header('X-Guru-Support-Desk: general-settings');
        }

        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $interval = max(1, min(1440, absint($_POST['mail_interval'] ?? 10)));
        $needs_reply = max(1, min(720, absint($_POST['needs_reply_hours'] ?? 24)));
        $urgent = max($needs_reply, min(1440, absint($_POST['urgent_hours'] ?? 48)));

        $was_mail_enabled = (bool) get_option('guru_support_mail_enabled', 0);
        $mail_enabled = !empty($_POST['mail_enabled']);

        update_option('guru_support_support_page_id', absint($_POST['support_page_id'] ?? 0), false);
        update_option('guru_support_mail_enabled', $mail_enabled ? 1 : 0, false);
        update_option('guru_support_mail_interval', $interval, false);

        if ($mail_enabled && !$was_mail_enabled) {
            update_option('guru_support_mail_enabled_since', Guru_Support_Desk_DB::now(), false);
            Guru_Support_Desk_Log::info('mail_polling_enabled', __('Automatic mailbox processing was enabled.', 'guru-support-desk'));
        } elseif (!$mail_enabled && $was_mail_enabled) {
            delete_option('guru_support_mail_enabled_since');
            Guru_Support_Desk_Log::info('mail_polling_disabled', __('Automatic mailbox processing was paused.', 'guru-support-desk'));
        } elseif ($mail_enabled && !get_option('guru_support_mail_enabled_since')) {
            update_option('guru_support_mail_enabled_since', Guru_Support_Desk_DB::now(), false);
        }
        update_option('guru_support_needs_reply_hours', $needs_reply, false);
        update_option('guru_support_urgent_hours', $urgent, false);
        update_option('guru_support_woo_my_account', !empty($_POST['woo_my_account']) ? 1 : 0, false);

        $button_font = sanitize_text_field(wp_unslash($_POST['button_font'] ?? 'inherit'));
        if ('inherit' !== $button_font && 'custom' !== $button_font && 0 !== strpos($button_font, 'preset:')) {
            $button_font = 'inherit';
        }
        if (0 === strpos($button_font, 'preset:')) {
            $slug = sanitize_title(substr($button_font, 7));
            $button_font = $slug ? 'preset:' . $slug : 'inherit';
        }
        update_option('guru_support_button_font', $button_font, false);
        update_option('guru_support_button_font_custom', Guru_Support_Desk_Core::sanitize_font_family(sanitize_text_field(wp_unslash($_POST['button_font_custom'] ?? ''))), false);

        $color_keys = array(
            'button_bg' => '#2271b1',
            'button_color' => '#ffffff',
            'button_hover_bg' => '#135e96',
            'button_hover_color' => '#ffffff',
            'button_border_color' => '#2271b1',
            'attention_bg' => '#fffaf0',
            'attention_text' => '#92400e',
            'urgent_bg' => '#fff1f2',
            'urgent_text' => '#991b1b',
        );
        foreach ($color_keys as $key => $default) {
            $posted_color = sanitize_hex_color(wp_unslash($_POST[$key] ?? '')) ?: '';
            update_option('guru_support_' . $key, $this->normalize_hex($posted_color, $default), false);
        }

        update_option('guru_support_button_weight', (string) max(400, min(700, absint($_POST['button_weight'] ?? 600))), false);
        update_option('guru_support_button_size', max(10, min(30, absint($_POST['button_size'] ?? 14))), false);
        update_option('guru_support_button_pad_y', max(0, min(40, absint($_POST['button_pad_y'] ?? 10))), false);
        update_option('guru_support_button_pad_x', max(0, min(60, absint($_POST['button_pad_x'] ?? 18))), false);
        update_option('guru_support_button_radius', max(0, min(50, absint($_POST['button_radius'] ?? 4))), false);
        update_option('guru_support_button_border_width', max(0, min(10, absint($_POST['button_border_width'] ?? 0))), false);

        Guru_Support_Desk_Core::reschedule_cron();
        flush_rewrite_rules(false);
        wp_send_json_success(array('message' => __('Settings saved.', 'guru-support-desk')));
    }

    public function ajax_mail_status() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));
        $status = $this->mail_status_data();
        $status['newCount'] = $this->response_new_count();
        wp_send_json_success($status);
    }

    public function ajax_check_mail() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access();
        $this->apply_ajax_agent_context(!empty($_POST['frontend_agent']));

        // Manual checks use the exact same worker as scheduled mail polling.
        $result = Guru_Support_Desk_Mail::run_mail_check('manual');
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        $message = sprintf(
            /* translators: %d: Number of new mailbox messages processed. */
            _n('%d new mailbox message processed.', '%d new mailbox messages processed.', (int) $result, 'guru-support-desk'),
            (int) $result
        );

        wp_send_json_success(array(
            'message' => $message,
            'newCount' => $this->response_new_count(),
        ));
    }

    public function ajax_test_imap() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);
        $result = Guru_Support_Desk_Mail::test_imap();
        if (is_wp_error($result)) {
            Guru_Support_Desk_Log::error('imap_test_failed', $result->get_error_message(), array('code' => $result->get_error_code()));
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        Guru_Support_Desk_Log::info('imap_test_succeeded', __('IMAP connection test succeeded.', 'guru-support-desk'));
        wp_send_json_success(array('message' => $result));
    }

    public function ajax_test_smtp() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);
        $result = Guru_Support_Desk_Mail::test_smtp();
        is_wp_error($result)
            ? wp_send_json_error(array('message' => $result->get_error_message()))
            : wp_send_json_success(array('message' => $result));
    }

    public function ajax_send_test() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);
        $result = Guru_Support_Desk_Mail::send_test_email(sanitize_email(wp_unslash($_POST['email'] ?? '')));
        is_wp_error($result)
            ? wp_send_json_error(array('message' => $result->get_error_message()))
            : wp_send_json_success(array('message' => __('Test email sent.', 'guru-support-desk')));
    }

    public function ajax_log_settings() {
        check_ajax_referer('guru_support_admin', 'nonce');
        $this->ajax_access(true);

        $enabled = !empty($_POST['enabled']);
        $was_enabled = Guru_Support_Desk_Log::enabled();

        if ($was_enabled && !$enabled) {
            Guru_Support_Desk_Log::info('logging_disabled', __('Diagnostic logging was disabled in Support Desk settings.', 'guru-support-desk'));
        }

        update_option('guru_support_logging_enabled', $enabled ? 1 : 0, false);

        if ($enabled && !$was_enabled) {
            Guru_Support_Desk_Log::info('logging_enabled', __('Diagnostic logging was enabled in Support Desk settings.', 'guru-support-desk'));
        }

        Guru_Support_Desk_Log::purge();
        wp_send_json_success(array(
            'message' => $enabled
                ? __('Diagnostic logging enabled.', 'guru-support-desk')
                : __('Diagnostic logging disabled.', 'guru-support-desk'),
        ));
    }

    public function download_logs() {
        if (!current_user_can('guru_support_manage_settings')) {
            wp_die(esc_html__('You do not have permission to download Support Desk logs.', 'guru-support-desk'), 403);
        }

        check_admin_referer('guru_support_download_logs');

        $contents = Guru_Support_Desk_Log::download_contents();
        $filename = 'guru-support-desk-logs-' . gmdate('Ymd-His') . '.txt';

        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        header('Content-Length: ' . strlen($contents));
        echo $contents; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text diagnostic download generated by the plugin.
        exit;
    }

    public function download_attachment() {
        $attachment_id = absint($_GET['id'] ?? 0);
        if (!$attachment_id || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'guru_support_download_' . $attachment_id)) {
            wp_die(esc_html__('Invalid attachment link.', 'guru-support-desk'), 403);
        }

        $attachment = Guru_Support_Desk_DB::get_attachment($attachment_id);
        if (!$attachment) {
            wp_die(esc_html__('Attachment not found.', 'guru-support-desk'), 404);
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($attachment->ticket_id);
        $frontend_agent = !empty($_GET['frontend_agent']);
        $allowed = false;

        if (current_user_can('guru_support_access') && $ticket) {
            $allowed = Guru_Support_Desk_Core::can_agent_access_ticket(
                $ticket,
                get_current_user_id(),
                $frontend_agent || !current_user_can('manage_options')
            );
        }

        if (!$allowed && is_user_logged_in() && $ticket && (int) $ticket->customer_user_id === get_current_user_id() && !$ticket->trashed_at) {
            $allowed = true;
        }
        if (!$allowed) {
            wp_die(esc_html__('You do not have permission to download this attachment.', 'guru-support-desk'), 403);
        }

        $path = Guru_Support_Desk_Core::attachment_file_path($attachment, true);
        if (!$path || !is_file($path)) {
            wp_die(esc_html__('Attachment file not found.', 'guru-support-desk'), 404);
        }

        $inline = !empty($_GET['inline']) && Guru_Support_Desk_Core::attachment_is_previewable_image($attachment, $path);

        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . ($inline ? strtolower((string) $attachment->mime_type) : 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . rawurlencode($attachment->original_name) . '"');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream a validated private attachment without loading it into memory.
        readfile($path);
        exit;
    }
}
