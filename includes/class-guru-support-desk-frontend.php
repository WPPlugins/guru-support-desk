<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Guru_Support_Desk_Frontend {
    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->register_shortcode();
        add_action('init', array($this, 'register_shortcode'), 5);
        add_action('template_redirect', array($this, 'prevent_support_page_cache'), 0);
        add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_assets'));
        add_filter('the_content', array($this, 'support_page_shortcode_fallback'), 99);
        add_action('wp_ajax_guru_support_front_new', array($this, 'ajax_new_ticket'));
        add_action('wp_ajax_guru_support_front_reply', array($this, 'ajax_reply'));
        add_action('wp_ajax_guru_support_front_close', array($this, 'ajax_close_ticket'));
        add_action('wp_ajax_guru_support_front_tickets', array($this, 'ajax_tickets'));
    }

    public function register_shortcode() {
        add_shortcode('guru_support_desk', array($this, 'shortcode'));
        add_shortcode('guru_support', array($this, 'shortcode'));
    }

    public function prevent_support_page_cache() {
        $page_id = (int) get_option('guru_support_support_page_id', get_option('guru_support_page_id', 0));

        if (!$page_id || !is_page($page_id)) {
            return;
        }

        nocache_headers();
    }

    public function maybe_enqueue_assets() {
        $page_id = (int) get_option('guru_support_support_page_id', 0);

        if ($page_id && is_page($page_id)) {
            $agent = is_user_logged_in() && Guru_Support_Desk_Core::is_agent(get_current_user_id());
            $this->assets($agent);
        }
    }

    public function support_page_shortcode_fallback($content) {
        $page_id = (int) get_option('guru_support_support_page_id', get_option('guru_support_page_id', 0));

        if (!$page_id || !is_singular('page') || (int) get_queried_object_id() !== $page_id) {
            return $content;
        }

        if (false === strpos($content, '[guru_support')) {
            return $content;
        }

        $this->register_shortcode();
        return do_shortcode($content);
    }

    public function shortcode() {
        $agent = is_user_logged_in() && Guru_Support_Desk_Core::is_agent(get_current_user_id());
        $this->assets($agent);

        if (!is_user_logged_in()) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only ticket navigation parameter.
            $target = Guru_Support_Desk_Core::ticket_url(isset($_GET['gs_ticket']) ? sanitize_text_field(wp_unslash($_GET['gs_ticket'])) : '');
            return '<div class="guru-support-portal"><div class="gs-front-card"><h2>' .
                esc_html__('Support', 'guru-support-desk') .
                '</h2><p>' . esc_html__('Please sign in to view, create, and reply to your support tickets.', 'guru-support-desk') .
                '</p><p><a class="gs-front-button" href="' . esc_url(wp_login_url($target)) . '">' .
                esc_html__('Sign In', 'guru-support-desk') . '</a></p></div></div>';
        }

        $user = wp_get_current_user();
        if ($agent) {
            return Guru_Support_Desk_Admin::instance()->frontend_agent_desk($user);
        }

        Guru_Support_Desk_Core::associate_user_tickets($user->ID);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only ticket navigation parameter.
        $ticket_number = isset($_GET['gs_ticket']) ? sanitize_text_field(wp_unslash($_GET['gs_ticket'])) : '';
        if ($ticket_number) {
            $ticket = Guru_Support_Desk_DB::customer_ticket($ticket_number, $user->ID, $user->user_email);
            if (!$ticket) {
                return '<div class="guru-support-portal"><div class="gs-front-card"><p>' . esc_html__('That support ticket is not available to this account.', 'guru-support-desk') . '</p><p><a class="gs-front-button" href="' . esc_url(Guru_Support_Desk_Core::ticket_url()) . '">' . esc_html__('Back to Support', 'guru-support-desk') . '</a></p></div></div>';
            }
            return $this->ticket_view($ticket);
        }

        return $this->ticket_list($user);
    }

    private function assets($agent = false) {
        wp_enqueue_style('guru-support-front', GURU_SUPPORT_DESK_URL . 'assets/frontend.css', array(), Guru_Support_Desk_Core::asset_version('assets/frontend.css'));

        $font_family = Guru_Support_Desk_Core::button_font_family();
        $vars = sprintf(
            ':root{--gs-btn-bg:%s;--gs-btn-color:%s;--gs-btn-hover-bg:%s;--gs-btn-hover-color:%s;--gs-btn-font:%s;--gs-btn-weight:%s;--gs-btn-size:%spx;--gs-btn-py:%spx;--gs-btn-px:%spx;--gs-btn-radius:%spx;--gs-btn-border-width:%spx;--gs-btn-border-color:%s;}',
            sanitize_hex_color(get_option('guru_support_button_bg', '#2271b1')) ?: '#2271b1',
            sanitize_hex_color(get_option('guru_support_button_color', '#ffffff')) ?: '#ffffff',
            sanitize_hex_color(get_option('guru_support_button_hover_bg', '#135e96')) ?: '#135e96',
            sanitize_hex_color(get_option('guru_support_button_hover_color', '#ffffff')) ?: '#ffffff',
            $font_family,
            (int) get_option('guru_support_button_weight', 600),
            (int) get_option('guru_support_button_size', 14),
            (int) get_option('guru_support_button_pad_y', 10),
            (int) get_option('guru_support_button_pad_x', 18),
            (int) get_option('guru_support_button_radius', 4),
            (int) get_option('guru_support_button_border_width', 0),
            sanitize_hex_color(get_option('guru_support_button_border_color', '#2271b1')) ?: '#2271b1'
        );
        wp_add_inline_style('guru-support-front', $vars);

        if ($agent) {
            Guru_Support_Desk_Admin::instance()->frontend_assets(Guru_Support_Desk_Core::ticket_url());
            return;
        }

        wp_enqueue_editor();
        wp_enqueue_script('guru-support-front', GURU_SUPPORT_DESK_URL . 'assets/frontend.js', array('jquery', 'editor', 'quicktags'), Guru_Support_Desk_Core::asset_version('assets/frontend.js'), true);
        wp_localize_script('guru-support-front', 'GuruSupportFront', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('guru_support_front'),
            'inlineNonce' => wp_create_nonce('guru_support_inline'),
            'inlineToken' => Guru_Support_Desk_Core::create_inline_token(),
            'supportUrl' => Guru_Support_Desk_Core::ticket_url(),
            'uploadingImage' => __('Uploading image...', 'guru-support-desk'),
            'uploadImageFailed' => __('The pasted image could not be uploaded.', 'guru-support-desk'),
            'waitForImages' => __('Wait for pasted images to finish uploading before sending.', 'guru-support-desk'),
            'closeTicketTitle' => __('Close Ticket', 'guru-support-desk'),
            'closeTicketMessage' => __('Close this ticket? You can reopen it later by replying from the Support page or by email.', 'guru-support-desk'),
            'closeTicketButton' => __('Close Ticket', 'guru-support-desk'),
            'closeTicketDisabled' => __('Send or clear your reply before closing the ticket.', 'guru-support-desk'),
        ));
    }

    private function ticket_list($user) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination parameter.
        $page = isset($_GET['gs_page']) ? max(1, absint($_GET['gs_page'])) : 1;
        $result = Guru_Support_Desk_DB::query_customer_tickets($user->ID, $page, 20);

        ob_start();
        echo '<div class="guru-support-portal">';
        echo '<div id="gs-front-notice" class="gs-front-notice" hidden></div>';
        echo '<div class="gs-front-head"><div><h2>' . esc_html__('Support', 'guru-support-desk') . '</h2><p>' . esc_html__('View your support history, work with an existing ticket, or open a new ticket.', 'guru-support-desk') . '</p></div><button type="button" class="gs-front-button gs-open-new-ticket" aria-haspopup="dialog" aria-controls="gs-new-ticket-modal">' . esc_html__('Open New Ticket', 'guru-support-desk') . '</button></div>';

        echo '<div id="gs-new-ticket-modal" class="gs-front-modal" role="dialog" aria-modal="true" aria-labelledby="gs-new-ticket-title" aria-hidden="true" hidden>';
        echo '<div class="gs-front-modal-dialog">';
        echo '<div class="gs-front-modal-head"><h3 id="gs-new-ticket-title">' . esc_html__('Open New Ticket', 'guru-support-desk') . '</h3><button type="button" class="gs-front-modal-x gs-close-new-ticket" aria-label="' . esc_attr__('Close', 'guru-support-desk') . '">&times;</button></div>';
        echo '<div class="gs-front-modal-body"><form id="gs-front-new-form">';
        echo '<label>' . esc_html__('Subject', 'guru-support-desk') . '<input type="text" name="subject" required></label>';
        echo '<label>' . esc_html__('Message', 'guru-support-desk') . '<textarea id="gs-front-new-body" class="gs-front-editor" data-ticket="0" name="body" rows="8"></textarea></label>';
        echo '<label>' . esc_html__('Attachments', 'guru-support-desk') . '<input type="file" name="attachments[]" multiple></label>';
        echo '<div class="gs-front-modal-actions"><button type="button" class="gs-front-button gs-front-button-secondary gs-close-new-ticket">' . esc_html__('Close', 'guru-support-desk') . '</button><button type="submit" class="gs-front-button">' . esc_html__('Send', 'guru-support-desk') . '</button></div>';
        echo '</form></div></div></div>';

        echo '<section class="gs-front-card"><h3>' . esc_html__('My Support Tickets', 'guru-support-desk') . '</h3>';
        echo '<div id="gs-front-ticket-results" aria-live="polite">';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated by ticket_results_html(), which escapes every dynamic value.
        echo $this->ticket_results_html($result);
        echo '</div></section></div>';
        return ob_get_clean();
    }

    private function ticket_results_html($result) {
        ob_start();

        if (empty($result['items'])) {
            echo '<p>' . esc_html__('You do not have any support tickets yet.', 'guru-support-desk') . '</p>';
            return ob_get_clean();
        }

        echo '<div class="gs-front-ticket-list">';
        foreach ($result['items'] as $ticket) {
            $url = Guru_Support_Desk_Core::ticket_url($ticket->ticket_number);
            echo '<a class="gs-front-ticket" href="' . esc_url($url) . '">';
            echo '<div><strong>' . esc_html($ticket->ticket_number) . '</strong><span>' . esc_html($ticket->subject) . '</span></div>';
            echo '<div><span class="gs-front-status gs-front-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span><time>' . esc_html($this->display_time($ticket->last_message_at)) . '</time></div>';
            echo '</a>';
        }
        echo '</div>';

        if ((int) $result['pages'] > 1) {
            echo '<nav class="gs-front-pagination" aria-label="' . esc_attr__('Support ticket pages', 'guru-support-desk') . '">';
            for ($i = 1; $i <= (int) $result['pages']; $i++) {
                printf(
                    '<button type="button" class="gs-front-page %s" data-page="%s"%s>%s</button>',
                    $i === (int) $result['page'] ? 'is-current' : '',
                    esc_attr((string) $i),
                    $i === (int) $result['page'] ? ' aria-current="page"' : '',
                    esc_html((string) $i)
                );
            }
            echo '</nav>';
        }

        return ob_get_clean();
    }

    private function ticket_view($ticket) {
        $messages = Guru_Support_Desk_DB::get_customer_messages($ticket->id);
        ob_start();
        echo '<div class="guru-support-portal">';
        echo '<div id="gs-front-notice" class="gs-front-notice" hidden></div>';
        echo '<div class="gs-front-head"><div><a class="gs-front-back" href="' . esc_url(Guru_Support_Desk_Core::ticket_url()) . '">&larr; ' . esc_html__('All Tickets', 'guru-support-desk') . '</a>';
        echo '<h2>' . esc_html($ticket->ticket_number . ' - ' . $ticket->subject) . '</h2></div>';
        echo '<span class="gs-front-status gs-front-status-' . esc_attr($ticket->status) . '">' . esc_html(Guru_Support_Desk_Core::status_label($ticket->status)) . '</span></div>';

        echo '<div id="gs-front-thread" class="gs-front-thread">';
        foreach ($messages as $message) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- message_html() returns fully escaped and KSES-filtered conversation markup.
            echo $this->message_html($message);
        }
        echo '</div>';

        $is_closed = 'closed' === $ticket->status;
        echo '<section class="gs-front-card gs-front-reply-card"><h3 class="gs-front-reply-title">' . esc_html($is_closed ? __('Reopen Ticket', 'guru-support-desk') : __('Reply', 'guru-support-desk')) . '</h3>';
        if ($is_closed) {
            echo '<p class="gs-front-reopen-note">' . esc_html__('This ticket is closed. Send a reply below to reopen it.', 'guru-support-desk') . '</p>';
        }
        echo '<form id="gs-front-reply-form" data-ticket="' . (int) $ticket->id . '">';
        echo '<textarea id="gs-front-reply-body" class="gs-front-editor" data-ticket="' . (int) $ticket->id . '" name="body" rows="8"></textarea>';
        echo '<label>' . esc_html__('Attachments', 'guru-support-desk') . '<input type="file" name="attachments[]" multiple></label>';
        echo '<div class="gs-front-reply-actions">';
        echo '<button type="submit" class="gs-front-button">' . esc_html($is_closed ? __('Reply and Reopen', 'guru-support-desk') : __('Submit Reply', 'guru-support-desk')) . '</button>';
        echo '<button type="button" class="gs-front-button gs-front-button-secondary gs-front-close-ticket" data-ticket="' . (int) $ticket->id . '"' . ($is_closed ? ' hidden' : '') . '>' . esc_html__('Close Ticket', 'guru-support-desk') . '</button>';
        echo '</div>';
        echo '</form></section>';

        echo '<div id="gs-front-close-modal" class="gs-front-modal gs-front-confirm-modal" role="dialog" aria-modal="true" aria-labelledby="gs-front-close-title" aria-describedby="gs-front-close-message" aria-hidden="true" hidden>';
        echo '<div class="gs-front-modal-dialog gs-front-confirm-dialog">';
        echo '<div class="gs-front-modal-head"><h3 id="gs-front-close-title">' . esc_html__('Close Ticket', 'guru-support-desk') . '</h3><button type="button" class="gs-front-modal-x gs-front-close-cancel" aria-label="' . esc_attr__('Cancel', 'guru-support-desk') . '">&times;</button></div>';
        echo '<div class="gs-front-modal-body"><p id="gs-front-close-message">' . esc_html__('Close this ticket? You can reopen it later by replying from the Support page or by email.', 'guru-support-desk') . '</p>';
        echo '<div class="gs-front-modal-actions"><button type="button" class="gs-front-button gs-front-button-secondary gs-front-close-cancel">' . esc_html__('Cancel', 'guru-support-desk') . '</button><button type="button" class="gs-front-button gs-front-close-confirm" data-ticket="' . (int) $ticket->id . '">' . esc_html__('Close Ticket', 'guru-support-desk') . '</button></div>';
        echo '</div></div></div>';

        echo '</div>';
        return ob_get_clean();
    }

    private function message_html($message) {
        if ('note' === $message->author_type) {
            return '';
        }

        $html = Guru_Support_Desk_Core::conversation_message_html($message, true);
        $attachments = Guru_Support_Desk_DB::get_attachments($message->id);

        ob_start();
        echo '<article class="gs-front-message gs-front-message-' . esc_attr($message->author_type) . '" data-message="' . (int) $message->id . '">';
        $sender_name = 'customer' === $message->author_type
            ? Guru_Support_Desk_Core::customer_display_name(null, $message->sender_email, $message->sender_name)
            : ($message->sender_name ?: $message->sender_email);
        echo '<header><div><strong>' . esc_html($sender_name) . '</strong>';
        if ('system' === $message->author_type) {
            if (false !== strpos((string) $message->body_html, 'guru-support-customer-close')) {
                $system_label = __('Ticket closed by customer', 'guru-support-desk');
            } elseif (false !== strpos((string) $message->body_html, 'guru-support-close-notice')) {
                $system_label = __('Ticket closed notification', 'guru-support-desk');
            } else {
                $system_label = __('Automatic acknowledgment', 'guru-support-desk');
            }
            echo ' <span class="gs-front-system">' . esc_html($system_label) . '</span>';
        } elseif ('cc' === $message->author_type) {
            echo ' <span class="gs-front-cc-label">' . esc_html__('CC', 'guru-support-desk') . '</span>';
        }
        echo '</div><time>' . esc_html($this->display_time($message->created_at)) . '</time></header>';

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
                    echo '<div class="gs-front-message-cc-recipients"><strong>' . esc_html__('CC:', 'guru-support-desk') . '</strong> ' . esc_html(implode(', ', $labels)) . '</div>';
                }
            }
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- conversation_message_html() returns KSES-filtered HTML.
        echo '<div class="gs-front-message-body">' . $html . '</div>';
        $attachments = array_values(array_filter($attachments, static function ($attachment) use ($message) {
            return !Guru_Support_Desk_Core::attachment_is_inline($message, $attachment);
        }));
        if ($attachments) {
            echo '<div class="gs-front-attachments"><strong>' . esc_html__('Attachments:', 'guru-support-desk') . '</strong> ';
            foreach ($attachments as $attachment) {
                $preview = Guru_Support_Desk_Core::attachment_is_previewable_image($attachment);
                $base_url = admin_url('admin-post.php?action=guru_support_download&id=' . (int) $attachment->id);
                if ($preview) {
                    $base_url = add_query_arg('inline', '1', $base_url);
                }
                $url = wp_nonce_url($base_url, 'guru_support_download_' . (int) $attachment->id);
                echo '<a href="' . esc_url($url) . '"' . ($preview ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . esc_html($attachment->original_name) . '</a> ';
            }
            echo '</div>';
        }
        echo '</article>';
        return ob_get_clean();
    }

    private function display_time($gmt) {
        return get_date_from_gmt($gmt, get_option('date_format') . ' ' . get_option('time_format'));
    }

    private function ajax_access() {
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => __('Please sign in to use support.', 'guru-support-desk')), 403);
        }
    }

    public function ajax_tickets() {
        check_ajax_referer('guru_support_front', 'nonce');
        $this->ajax_access();

        $user = wp_get_current_user();
        Guru_Support_Desk_Core::associate_user_tickets($user->ID);

        $page = isset($_POST['page']) ? max(1, absint($_POST['page'])) : 1;
        $result = Guru_Support_Desk_DB::query_customer_tickets($user->ID, $page, 20);

        wp_send_json_success(array(
            'html' => $this->ticket_results_html($result),
            'page' => (int) $result['page'],
        ));
    }

    public function ajax_new_ticket() {
        check_ajax_referer('guru_support_front', 'nonce');
        $this->ajax_access();

        $user = wp_get_current_user();
        $subject = sanitize_text_field(wp_unslash($_POST['subject'] ?? ''));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rich HTML is KSES-filtered after inline-image processing.
        $body = isset($_POST['body']) ? wp_unslash($_POST['body']) : '';
        $inline_token = sanitize_text_field(wp_unslash($_POST['inline_token'] ?? ''));

        if (!$subject || !Guru_Support_Desk_Core::message_has_content($body)) {
            wp_send_json_error(array('message' => __('Subject and message are required.', 'guru-support-desk')));
        }

        $uploads = Guru_Support_Desk_Core::validate_uploaded_files('attachments');
        if (is_wp_error($uploads)) {
            wp_send_json_error(array('message' => $uploads->get_error_message()));
        }

        $ticket = Guru_Support_Desk_DB::create_ticket(array(
            'subject' => $subject,
            'customer_name' => Guru_Support_Desk_Core::customer_display_name($user),
            'customer_email' => $user->user_email,
            'customer_user_id' => $user->ID,
            'agent_user_id' => Guru_Support_Desk_Core::resolve_agent($user->ID),
            'status' => 'new',
            'waiting_since' => Guru_Support_Desk_DB::now(),
        ));
        if (is_wp_error($ticket)) {
            wp_send_json_error(array('message' => $ticket->get_error_message()));
        }

        $message_id = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'inbound',
            'author_type' => 'customer',
            'sender_name' => Guru_Support_Desk_Core::customer_display_name($user),
            'sender_email' => $user->user_email,
            'body_html' => Guru_Support_Desk_Mail::sanitize_email_html($body),
            'body_text' => wp_strip_all_tags($body),
            'send_status' => 'received',
        ));

        if (is_wp_error($message_id)) {
            Guru_Support_Desk_DB::delete_ticket_permanently($ticket->id);
            wp_send_json_error(array('message' => $message_id->get_error_message()));
        }

        $claimed_body = Guru_Support_Desk_Core::claim_inline_images($body, $inline_token, $ticket->id, $message_id);
        if (is_wp_error($claimed_body)) {
            Guru_Support_Desk_DB::delete_ticket_permanently($ticket->id);
            wp_send_json_error(array('message' => $claimed_body->get_error_message()));
        }

        Guru_Support_Desk_DB::update_message($message_id, array(
            'body_html' => $claimed_body,
            'body_text' => wp_strip_all_tags($claimed_body),
        ));

        $stored = Guru_Support_Desk_Core::store_uploaded_files($ticket->id, $message_id);
        foreach ($stored as $item) {
            if (is_wp_error($item)) {
                wp_send_json_error(array('message' => $item->get_error_message()));
            }
        }

        Guru_Support_Desk_Mail::send_auto_reply($ticket);
        Guru_Support_Desk_Mail::notify_agent($ticket, 'new');

        wp_send_json_success(array(
            'message' => __('Your support ticket was created.', 'guru-support-desk'),
            'ticketNumber' => $ticket->ticket_number,
            'url' => Guru_Support_Desk_Core::ticket_url($ticket->ticket_number),
        ));
    }

    public function ajax_reply() {
        check_ajax_referer('guru_support_front', 'nonce');
        $this->ajax_access();

        $user = wp_get_current_user();
        $ticket_id = absint($_POST['ticket'] ?? 0);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rich HTML is KSES-filtered after inline-image processing.
        $body = isset($_POST['body']) ? wp_unslash($_POST['body']) : '';
        $inline_token = sanitize_text_field(wp_unslash($_POST['inline_token'] ?? ''));

        if (!Guru_Support_Desk_Core::message_has_content($body)) {
            wp_send_json_error(array('message' => __('Enter a reply.', 'guru-support-desk')));
        }

        $uploads = Guru_Support_Desk_Core::validate_uploaded_files('attachments');
        if (is_wp_error($uploads)) {
            wp_send_json_error(array('message' => $uploads->get_error_message()));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);
        if (!$ticket || $ticket->trashed_at || (int) $ticket->customer_user_id !== (int) $user->ID) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')), 404);
        }

        $message_row_id = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'inbound',
            'author_type' => 'customer',
            'sender_name' => Guru_Support_Desk_Core::customer_display_name($user),
            'sender_email' => $user->user_email,
            'body_html' => Guru_Support_Desk_Mail::sanitize_email_html($body),
            'body_text' => wp_strip_all_tags($body),
            'send_status' => 'received',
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

        $stored = Guru_Support_Desk_Core::store_uploaded_files($ticket->id, $message_row_id);
        foreach ($stored as $item) {
            if (is_wp_error($item)) {
                wp_send_json_error(array('message' => $item->get_error_message()));
            }
        }

        $status = in_array($ticket->status, array('awaiting_reply', 'closed'), true) ? 'open' : $ticket->status;
        $agent_id = Guru_Support_Desk_Core::is_agent((int) $ticket->agent_user_id)
            ? (int) $ticket->agent_user_id
            : Guru_Support_Desk_Core::resolve_agent((int) $ticket->customer_user_id);

        Guru_Support_Desk_DB::update_ticket($ticket->id, array(
            'status' => $status,
            'closed_at' => 'closed' === $ticket->status ? null : $ticket->closed_at,
            'agent_user_id' => $agent_id,
            'waiting_since' => Guru_Support_Desk_DB::now(),
            'last_message_at' => Guru_Support_Desk_DB::now(),
            'imap_cleanup_pending' => 0,
        ));

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket->id);
        Guru_Support_Desk_Mail::notify_agent($ticket, 'reply');

        $message = Guru_Support_Desk_DB::get_message($message_row_id);
        wp_send_json_success(array(
            'message' => __('Your reply was added.', 'guru-support-desk'),
            'html' => $this->message_html($message),
            'status' => Guru_Support_Desk_Core::status_label($ticket->status),
            'statusKey' => $ticket->status,
            'replyTitle' => __('Reply', 'guru-support-desk'),
            'replyButton' => __('Submit Reply', 'guru-support-desk'),
        ));
    }

    public function ajax_close_ticket() {
        check_ajax_referer('guru_support_front', 'nonce');
        $this->ajax_access();

        $user = wp_get_current_user();
        Guru_Support_Desk_Core::associate_user_tickets($user->ID);

        $ticket_id = absint($_POST['ticket'] ?? 0);
        $ticket = Guru_Support_Desk_DB::get_ticket($ticket_id);

        if (!$ticket || $ticket->trashed_at || (int) $ticket->customer_user_id !== (int) $user->ID) {
            wp_send_json_error(array('message' => __('Ticket not found.', 'guru-support-desk')), 404);
        }

        if ('closed' === $ticket->status) {
            wp_send_json_success(array(
                'message' => __('Ticket is already closed.', 'guru-support-desk'),
                'status' => Guru_Support_Desk_Core::status_label($ticket->status),
                'statusKey' => $ticket->status,
            ));
        }

        $body = '<p class="guru-support-customer-close">' . esc_html__('Ticket closed by customer.', 'guru-support-desk') . '</p>';
        $message_id = Guru_Support_Desk_DB::add_message(array(
            'ticket_id' => $ticket->id,
            'direction' => 'system',
            'author_type' => 'system',
            'sender_name' => Guru_Support_Desk_Core::customer_display_name($user),
            'sender_email' => $user->user_email,
            'body_html' => $body,
            'body_text' => __('Ticket closed by customer.', 'guru-support-desk'),
            'send_status' => 'sent',
        ));

        if (is_wp_error($message_id)) {
            wp_send_json_error(array('message' => $message_id->get_error_message()));
        }

        $closed = Guru_Support_Desk_Mail::close_ticket_without_notification($ticket->id);
        if (is_wp_error($closed)) {
            Guru_Support_Desk_DB::delete_message($message_id);
            wp_send_json_error(array('message' => $closed->get_error_message()));
        }

        $ticket = Guru_Support_Desk_DB::get_ticket($ticket->id);
        $message = Guru_Support_Desk_DB::get_message($message_id);

        wp_send_json_success(array(
            'message' => __('Ticket closed.', 'guru-support-desk'),
            'html' => $this->message_html($message),
            'status' => Guru_Support_Desk_Core::status_label($ticket->status),
            'statusKey' => $ticket->status,
            'replyTitle' => __('Reopen Ticket', 'guru-support-desk'),
            'replyButton' => __('Reply and Reopen', 'guru-support-desk'),
            'reopenNote' => __('This ticket is closed. Send a reply below to reopen it.', 'guru-support-desk'),
        ));
    }

}
