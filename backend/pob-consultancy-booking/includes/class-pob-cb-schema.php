<?php
defined('ABSPATH') || exit;

final class POB_CB_Schema {
    const SCHEMA_VER = '1.0.0';
    const OPTION_SCHEMA = 'pob_cb_schema_ver';
    const OPTION_EXPIRY_MINS = 'pob_cb_reservation_expiry_mins';

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'pob_cb_' . $name;
    }

    public static function activate() {
        self::install();
        if (!wp_next_scheduled(POB_CB_Core::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', POB_CB_Core::CRON_HOOK);
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(POB_CB_Core::CRON_HOOK);
    }

    public static function maybe_install() {
        $installed = (string) get_option(self::OPTION_SCHEMA, '0.0.0');
        if (version_compare($installed, self::SCHEMA_VER, '<')) {
            self::install();
        }
        if (!wp_next_scheduled(POB_CB_Core::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', POB_CB_Core::CRON_HOOK);
        }
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $avail_t = self::table('availability');
        $req_t   = self::table('requests');
        $audit_t = self::table('audit');

        dbDelta("CREATE TABLE $avail_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Lagos',
            weekly_json LONGTEXT NULL,
            overrides_json LONGTEXT NULL,
            slot_interval_mins SMALLINT UNSIGNED NOT NULL DEFAULT 30,
            buffer_mins SMALLINT UNSIGNED NOT NULL DEFAULT 15,
            min_notice_hours SMALLINT UNSIGNED NOT NULL DEFAULT 24,
            calls_enabled TINYINT(1) NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY user_id (user_id)
        ) $charset;");

        dbDelta("CREATE TABLE $req_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ref_code VARCHAR(40) NOT NULL,
            request_type VARCHAR(20) NOT NULL DEFAULT 'call',
            customer_user_id BIGINT UNSIGNED NOT NULL,
            freelancer_user_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            package_key VARCHAR(64) NOT NULL DEFAULT '',
            package_label VARCHAR(160) NOT NULL DEFAULT '',
            amount_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            currency VARCHAR(12) NOT NULL DEFAULT 'NGN',
            purpose VARCHAR(250) NOT NULL DEFAULT '',
            requirements LONGTEXT NULL,
            comm_method VARCHAR(60) NOT NULL DEFAULT 'video_call',
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Lagos',
            slot_start_utc DATETIME NULL,
            slot_end_utc DATETIME NULL,
            duration_mins SMALLINT UNSIGNED NOT NULL DEFAULT 30,
            proposed_slot_start_utc DATETIME NULL,
            proposed_slot_end_utc DATETIME NULL,
            proposed_by_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            reservation_expires_at_utc DATETIME NULL,
            wc_order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            service_order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            message_thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            customer_contact_note TEXT NULL,
            freelancer_contact_note TEXT NULL,
            cancellation_reason TEXT NULL,
            admin_note TEXT NULL,
            late_payment_flag TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ref_code (ref_code),
            KEY freelancer_slot_idx (freelancer_user_id, status, slot_start_utc),
            KEY customer_status_idx (customer_user_id, status),
            KEY wc_order_idx (wc_order_id),
            KEY service_idx (service_id, status),
            KEY expiry_idx (status, reservation_expires_at_utc)
        ) $charset;");

        dbDelta("CREATE TABLE $audit_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_id BIGINT UNSIGNED NOT NULL,
            actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            actor_role VARCHAR(24) NOT NULL DEFAULT 'system',
            event_type VARCHAR(48) NOT NULL,
            old_status VARCHAR(32) NOT NULL DEFAULT '',
            new_status VARCHAR(32) NOT NULL DEFAULT '',
            note TEXT NULL,
            meta_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY request_idx (request_id, id)
        ) $charset;");

        if (get_option(self::OPTION_EXPIRY_MINS, false) === false) {
            update_option(self::OPTION_EXPIRY_MINS, 60);
        }
        update_option(self::OPTION_SCHEMA, self::SCHEMA_VER);
    }
}
