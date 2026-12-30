<?php
defined('ABSPATH') || exit;

final class POB_EC_Schema {
    const SCHEMA_VER = '1.0.0';
    const OPTION_SCHEMA = 'pob_ec_schema_ver';
    const AI_CAP = 'pob_ai_workforce_access';

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'pob_ec_' . $name;
    }

    public static function activate() {
        self::install();
        self::ensure_ai_capability();
    }

    public static function deactivate() {
        // Deactivation cleanly disables REST routes & hooks while preserving all community/badge/QA records.
    }

    public static function maybe_install() {
        $installed = (string) get_option(self::OPTION_SCHEMA, '0.0.0');
        if (version_compare($installed, self::SCHEMA_VER, '<')) {
            self::install();
        }
        self::ensure_ai_capability();
    }

    public static function ensure_ai_capability() {
        $admin = get_role('administrator');
        if ($admin && !$admin->has_cap(self::AI_CAP)) {
            $admin->add_cap(self::AI_CAP);
        }
        $ai_user = get_user_by('email', 'ai@pob.com.ng');
        if ($ai_user && !$ai_user->has_cap(self::AI_CAP)) {
            $ai_user->add_cap(self::AI_CAP);
        }
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $comm_t   = self::table('communities');
        $badge_t  = self::table('badges');
        $inv_t    = self::table('invitations');
        $qa_t     = self::table('qa_assessments');
        $audit_t  = self::table('audit');

        dbDelta("CREATE TABLE $comm_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(100) NOT NULL,
            name VARCHAR(180) NOT NULL,
            leader_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            leader_name VARCHAR(160) NOT NULL DEFAULT '',
            description LONGTEXT NULL,
            specialization VARCHAR(255) NOT NULL DEFAULT '',
            badge_label VARCHAR(160) NOT NULL DEFAULT '',
            logo_url VARCHAR(500) NOT NULL DEFAULT '',
            verification_status VARCHAR(32) NOT NULL DEFAULT 'community_member',
            achievements_json LONGTEXT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'active',
            is_public TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug),
            KEY leader_idx (leader_user_id, status),
            KEY status_pub_idx (status, is_public)
        ) $charset;");

        dbDelta("CREATE TABLE $badge_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            community_id BIGINT UNSIGNED NOT NULL,
            freelancer_user_id BIGINT UNSIGNED NOT NULL,
            freelancer_post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            badge_name VARCHAR(160) NOT NULL,
            logo_url VARCHAR(500) NOT NULL DEFAULT '',
            leader_name VARCHAR(160) NOT NULL DEFAULT '',
            description TEXT NULL,
            verification_status VARCHAR(32) NOT NULL DEFAULT 'community_member',
            membership_origin VARCHAR(32) NOT NULL DEFAULT 'admin_assigned',
            consent_status VARCHAR(24) NOT NULL DEFAULT 'pending_freelancer',
            consent_token_hash VARCHAR(64) NOT NULL DEFAULT '',
            display_status VARCHAR(24) NOT NULL DEFAULT 'active',
            is_public_approved TINYINT(1) NOT NULL DEFAULT 1,
            training_confirmed TINYINT(1) NOT NULL DEFAULT 0,
            mentorship_requested TINYINT(1) NOT NULL DEFAULT 0,
            removal_requested TINYINT(1) NOT NULL DEFAULT 0,
            removal_reason VARCHAR(250) NOT NULL DEFAULT '',
            awarded_at DATETIME NULL,
            revoked_at DATETIME NULL,
            created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY comm_user_idx (community_id, freelancer_user_id),
            KEY user_status_idx (freelancer_user_id, consent_status, display_status),
            KEY post_idx (freelancer_post_id),
            KEY comm_status_idx (community_id, consent_status, display_status)
        ) $charset;");

        dbDelta("CREATE TABLE $inv_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            community_id BIGINT UNSIGNED NOT NULL,
            invited_by_user_id BIGINT UNSIGNED NOT NULL,
            student_name VARCHAR(160) NOT NULL,
            student_email VARCHAR(190) NOT NULL,
            training_program VARCHAR(190) NOT NULL DEFAULT '',
            training_confirmed_by_leader TINYINT(1) NOT NULL DEFAULT 1,
            token_hash VARCHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'pending',
            registered_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            registered_freelancer_post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            terms_accepted_at DATETIME NULL,
            community_confirmed_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY token_hash (token_hash),
            KEY comm_email_idx (community_id, student_email, status),
            KEY email_idx (student_email, status),
            KEY reg_user_idx (registered_user_id)
        ) $charset;");

        dbDelta("CREATE TABLE $qa_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            freelancer_user_id BIGINT UNSIGNED NOT NULL,
            freelancer_post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            community_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            assessor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            assessor_type VARCHAR(24) NOT NULL DEFAULT 'admin',
            portfolio_score DECIMAL(4,2) NULL,
            experience_notes TEXT NULL,
            specialization VARCHAR(255) NOT NULL DEFAULT '',
            first_paid_service_order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            customer_feedback_summary TEXT NULL,
            delivery_observations TEXT NULL,
            conduct_concerns TEXT NULL,
            mentorship_required TINYINT(1) NOT NULL DEFAULT 0,
            recommendations TEXT NULL,
            evidence_json LONGTEXT NULL,
            consultancy_metrics_json LONGTEXT NULL,
            activity_signature VARCHAR(64) NOT NULL DEFAULT '',
            assessed_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY freelancer_idx (freelancer_user_id, assessed_at),
            KEY community_idx (community_id, assessed_at)
        ) $charset;");

        dbDelta("CREATE TABLE $audit_t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            entity_type VARCHAR(32) NOT NULL,
            entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            actor_role VARCHAR(32) NOT NULL DEFAULT 'system',
            action VARCHAR(64) NOT NULL,
            old_value VARCHAR(255) NOT NULL DEFAULT '',
            new_value VARCHAR(255) NOT NULL DEFAULT '',
            note TEXT NULL,
            meta_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY entity_idx (entity_type, entity_id),
            KEY created_idx (created_at)
        ) $charset;");

        update_option(self::OPTION_SCHEMA, self::SCHEMA_VER);
    }
}
