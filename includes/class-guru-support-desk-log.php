<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Guru_Support_Desk_Log {
    const RETENTION_DAYS = 10;

    public static function bootstrap() {
        if (false === get_option('guru_support_logging_enabled', false)) {
            add_option('guru_support_logging_enabled', 1, '', false);
        }

        if (!get_transient('guru_support_log_cleanup')) {
            self::purge();
            set_transient('guru_support_log_cleanup', 1, DAY_IN_SECONDS);
        }
    }

    public static function enabled() {
        return (bool) get_option('guru_support_logging_enabled', 1);
    }

    public static function info($event, $message, $context = array()) {
        self::write('INFO', $event, $message, $context);
    }

    public static function warning($event, $message, $context = array()) {
        self::write('WARNING', $event, $message, $context);
    }

    public static function error($event, $message, $context = array()) {
        self::write('ERROR', $event, $message, $context);
    }

    private static function directory() {
        return trailingslashit(Guru_Support_Desk_Core::storage_dir()) . 'logs';
    }

    private static function prepare_directory() {
        if (!Guru_Support_Desk_Core::ensure_storage()) {
            return false;
        }

        $dir = self::directory();
        if (!wp_mkdir_p($dir)) {
            return false;
        }

        $index = trailingslashit($dir) . 'index.html';
        if (!file_exists($index)) {
            @file_put_contents($index, '');
        }

        return is_dir($dir) && wp_is_writable($dir);
    }

    private static function clean_context($value, $depth = 0) {
        if ($depth > 4) {
            return '[depth-limit]';
        }

        if (is_wp_error($value)) {
            return array(
                'code' => $value->get_error_code(),
                'message' => sanitize_text_field($value->get_error_message()),
            );
        }

        if (is_array($value)) {
            $clean = array();
            foreach ($value as $key => $item) {
                $key = sanitize_key((string) $key);
                if (!$key) {
                    $key = 'item';
                }
                $clean[$key] = self::clean_context($item, $depth + 1);
            }
            return $clean;
        }

        if (is_object($value)) {
            return self::clean_context(get_object_vars($value), $depth + 1);
        }

        if (is_bool($value) || is_int($value) || is_float($value) || null === $value) {
            return $value;
        }

        $value = sanitize_text_field((string) $value);
        return strlen($value) > 1000 ? substr($value, 0, 1000) . '...' : $value;
    }

    private static function write($level, $event, $message, $context = array()) {
        if (!self::enabled() || !self::prepare_directory()) {
            return;
        }

        self::purge();

        $event = sanitize_key((string) $event) ?: 'event';
        $message = sanitize_text_field((string) $message);
        $context = self::clean_context($context);
        $line = sprintf('[%s UTC] %s %s: %s', gmdate('Y-m-d H:i:s'), $level, $event, $message);

        if ($context) {
            $json = wp_json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json) {
                $line .= ' | ' . $json;
            }
        }

        $file = trailingslashit(self::directory()) . 'guru-support-desk-' . gmdate('Y-m-d') . '.log';
        @file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    public static function purge() {
        $dir = self::directory();
        if (!is_dir($dir)) {
            return;
        }

        // Logs are daily UTC files. Retain today and the previous nine UTC dates,
        // irrespective of the file mtime (which may change during backups/restores).
        $oldest_date = gmdate('Y-m-d', time() - ((self::RETENTION_DAYS - 1) * DAY_IN_SECONDS));
        foreach (glob(trailingslashit($dir) . 'guru-support-desk-*.log') ?: array() as $file) {
            if (preg_match('/^guru-support-desk-(\d{4}-\d{2}-\d{2})\.log$/', basename($file), $matches)
                && $matches[1] < $oldest_date) {
                wp_delete_file($file);
            }
        }
    }

    public static function download_contents() {
        self::purge();

        $lines = array(
            'Guru Support Desk Logs',
            'Generated: ' . gmdate('Y-m-d H:i:s') . ' UTC',
            'Retention: ' . self::RETENTION_DAYS . ' days',
            'Logging: ' . (self::enabled() ? 'Enabled' : 'Disabled'),
            str_repeat('=', 60),
            '',
        );

        $dir = self::directory();
        $files = is_dir($dir) ? (glob(trailingslashit($dir) . 'guru-support-desk-*.log') ?: array()) : array();
        sort($files, SORT_STRING);

        if (!$files) {
            $lines[] = 'No log entries are available.';
            return implode(PHP_EOL, $lines) . PHP_EOL;
        }

        foreach ($files as $file) {
            $lines[] = 'FILE: ' . basename($file);
            $lines[] = str_repeat('-', 60);
            $contents = @file_get_contents($file);
            $lines[] = false === $contents ? '[Unable to read this log file.]' : rtrim($contents);
            $lines[] = '';
        }

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }
}
