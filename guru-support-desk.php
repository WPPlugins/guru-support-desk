<?php
/**
 * Plugin Name: Guru Support Desk
 * Description: Manage all customer support from one WordPress support inbox with email and web tickets, agents, private attachments, history, plus WooCommerce.
 * Version: 2.5
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Guru Plugins
 * Author URI: https://plugins.guru-is.com/
 * Plugin URI: https://plugins.guru-is.com/product/guru-support-desk/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: guru-support-desk
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GURU_SUPPORT_DESK_VERSION', '2.5');
define('GURU_SUPPORT_DESK_FILE', __FILE__);
define('GURU_SUPPORT_DESK_DIR', plugin_dir_path(__FILE__));
define('GURU_SUPPORT_DESK_URL', plugin_dir_url(__FILE__));

require_once GURU_SUPPORT_DESK_DIR . 'includes/class-guru-support-desk-log.php';
require_once GURU_SUPPORT_DESK_DIR . 'includes/class-guru-support-desk-db.php';
require_once GURU_SUPPORT_DESK_DIR . 'includes/class-guru-support-desk-core.php';
require_once GURU_SUPPORT_DESK_DIR . 'includes/class-guru-support-desk-mail.php';
require_once GURU_SUPPORT_DESK_DIR . 'includes/class-guru-support-desk-admin.php';
require_once GURU_SUPPORT_DESK_DIR . 'includes/class-guru-support-desk-frontend.php';

register_activation_hook(__FILE__, array('Guru_Support_Desk_Core', 'activate'));
register_deactivation_hook(__FILE__, array('Guru_Support_Desk_Core', 'deactivate'));
add_action('admin_init', array('Guru_Support_Desk_Core', 'maybe_first_run_redirect'));

add_filter('plugin_action_links_' . plugin_basename(GURU_SUPPORT_DESK_FILE), static function ($links) {
    $documentation = '<a href="' . esc_url(GURU_SUPPORT_DESK_URL . 'documentation/guru-support-desk-documentation.pdf') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Documentation', 'guru-support-desk') . '</a>';
    array_unshift($links, $documentation);
    return $links;
});

add_filter('plugin_row_meta', static function ($links, $file) {
    if (plugin_basename(GURU_SUPPORT_DESK_FILE) !== $file) {
        return $links;
    }

    $plugin_site = 'https://plugins.guru-is.com/';
    foreach ($links as $key => $link) {
        if (false !== strpos($link, 'plugins.guru-is.com')) {
            unset($links[$key]);
        }
    }

    $links[] = '<a href="' . esc_url($plugin_site) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Visit plugin site', 'guru-support-desk') . '</a>';
    return array_values($links);
}, 99, 2);

add_action('plugins_loaded', static function () {
    if (defined('GURU_SUPPORT_VERSION')) {
        add_action('admin_notices', static function () {
            if (current_user_can('activate_plugins')) {
                echo '<div class="notice notice-error"><p>' .
                    esc_html__('Deactivate the legacy Guru Support plugin before using Guru Support Desk. Your existing tickets and settings will be preserved.', 'guru-support-desk') .
                    '</p></div>';
            }
        });
        return;
    }

    Guru_Support_Desk_Core::instance();
});
