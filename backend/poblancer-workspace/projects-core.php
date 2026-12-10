<?php
defined('ABSPATH') || exit;

/**
 * Core data schema, WooCommerce payment/holding ledger, and server-side financial rules
 * for POBlancer custom project agreements, milestones, splits, disputes, reports,
 * support feedback/disputes, and free tier upgrade applications.
 */
final class POB_Custom_Projects {
    const SCHEMA_VER = '1.0.0';
    const SUPPORT_REPLY_META = '_pob_support_thread_notify';

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'pob_' . $name;
    }

    public static function boot() {
        add_action('init', [__CLASS__, 'install'], 20);
        add_action('woocommerce_payment_complete', [__CLASS__, 'on_wc_order_paid'], 20, 1);
        add_action('woocommerce_order_status_processing', [__CLASS__, 'on_wc_order_paid'], 20, 1);
        add_action('woocommerce_order_status_completed', [__CLASS__, 'on_wc_order_paid'], 20, 1);
        add_action('woocommerce_order_status_failed', [__CLASS__, 'on_wc_order_failed'], 20, 1);
        add_action('woocommerce_order_status_cancelled', [__CLASS__, 'on_wc_order_cancelled'], 20, 1);
        add_action('woocommerce_order_status_refunded', [__CLASS__, 'on_wc_order_refunded'], 20, 1);
        add_action('woocommerce_before_calculate_totals', [__CLASS__, 'apply_agreement_cart_price'], 100, 1);
        add_action('woocommerce_checkout_create_order_line_item', [__CLASS__, 'attach_order_item_meta'], 20, 4);
        add_filter('wp-freeio-display-notify', [__CLASS__, 'format_notification_filter'], 10, 2);
    }

    public static function install() {
        if (get_option('pob_projects_schema_ver') === self::SCHEMA_VER) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();

        $agreements = self::table('agreements');
        $history    = self::table('agreement_history');
        $milestones = self::table('milestones');
        $ledger     = self::table('payment_ledger');
        $splits     = self::table('agreement_splits');
        $disputes   = self::table('disputes');
        $dmsgs      = self::table('dispute_messages');
        $reports    = self::table('reports');
        $upgrades   = self::table('upgrade_applications');
        $up_hist    = self::table('upgrade_history');
        $sup_msgs   = self::table('support_messages');

        dbDelta("CREATE TABLE $agreements (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ref_code VARCHAR(40) NOT NULL,
            proposal_revision INT UNSIGNED NOT NULL DEFAULT 1,
            employer_user_id BIGINT UNSIGNED NOT NULL,
            lead_freelancer_user_id BIGINT UNSIGNED NOT NULL,
            source_project_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            title VARCHAR(250) NOT NULL,
            scope LONGTEXT NOT NULL,
            currency VARCHAR(12) NOT NULL DEFAULT 'NGN',
            payment_mode VARCHAR(24) NOT NULL DEFAULT 'milestone',
            upfront_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            total_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            platform_commission_bps SMALLINT UNSIGNED NOT NULL DEFAULT 1000,
            employer_fee_bps SMALLINT UNSIGNED NOT NULL DEFAULT 300,
            revision_terms TEXT NULL,
            additional_terms LONGTEXT NULL,
            start_date DATE NULL,
            expected_completion_date DATE NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'draft',
            employer_accepted_at DATETIME NULL,
            freelancer_accepted_at DATETIME NULL,
            pending_amendment_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ref_code (ref_code),
            KEY employer_idx (employer_user_id, status),
            KEY freelancer_idx (lead_freelancer_user_id, status)
        ) $c;");

        dbDelta("CREATE TABLE $history (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            agreement_id BIGINT UNSIGNED NOT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            actor_user_id BIGINT UNSIGNED NOT NULL,
            actor_role VARCHAR(24) NOT NULL,
            action VARCHAR(48) NOT NULL,
            note TEXT NULL,
            snapshot_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY agreement_idx (agreement_id, created_at)
        ) $c;");

        dbDelta("CREATE TABLE $milestones (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            agreement_id BIGINT UNSIGNED NOT NULL,
            seq SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            is_upfront TINYINT(1) NOT NULL DEFAULT 0,
            title VARCHAR(220) NOT NULL,
            description TEXT NULL,
            deliverables TEXT NULL,
            acceptance_criteria TEXT NULL,
            allocation_type VARCHAR(16) NOT NULL DEFAULT 'fixed',
            allocation_value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            amount_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            employer_fee_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            platform_fee_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            net_entitlement_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            start_date DATE NULL,
            due_date DATE NULL,
            requires_payment_before_start TINYINT(1) NOT NULL DEFAULT 1,
            status VARCHAR(32) NOT NULL DEFAULT 'pending_payment',
            payment_state VARCHAR(32) NOT NULL DEFAULT 'unpaid',
            revision_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            submission_note TEXT NULL,
            submission_files_json LONGTEXT NULL,
            revision_note TEXT NULL,
            submitted_at DATETIME NULL,
            approved_at DATETIME NULL,
            released_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY agreement_seq (agreement_id, seq)
        ) $c;");

        dbDelta("CREATE TABLE $ledger (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            agreement_id BIGINT UNSIGNED NOT NULL,
            milestone_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            payer_user_id BIGINT UNSIGNED NOT NULL,
            wc_order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            idempotency_key VARCHAR(96) NOT NULL,
            gateway_id VARCHAR(48) NOT NULL DEFAULT '',
            gateway_txn_ref VARCHAR(120) NOT NULL DEFAULT '',
            currency VARCHAR(12) NOT NULL DEFAULT 'NGN',
            gross_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            employer_fee_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            platform_commission_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            net_freelancer_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            ledger_status VARCHAR(32) NOT NULL DEFAULT 'pending',
            gateway_verified TINYINT(1) NOT NULL DEFAULT 0,
            gateway_mode VARCHAR(16) NOT NULL DEFAULT 'test',
            verified_payload_json LONGTEXT NULL,
            freeio_earning_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY agreement_idx (agreement_id, milestone_id, ledger_status),
            KEY wc_order_idx (wc_order_id)
        ) $c;");

        dbDelta("CREATE TABLE $splits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            agreement_id BIGINT UNSIGNED NOT NULL,
            milestone_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            lead_user_id BIGINT UNSIGNED NOT NULL,
            collaborator_user_id BIGINT UNSIGNED NOT NULL,
            role_title VARCHAR(120) NOT NULL,
            responsibilities TEXT NULL,
            share_type VARCHAR(16) NOT NULL DEFAULT 'percent',
            share_bps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            fixed_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(32) NOT NULL DEFAULT 'pending_acceptance',
            note TEXT NULL,
            accepted_at DATETIME NULL,
            payout_status VARCHAR(32) NOT NULL DEFAULT 'pending',
            credited_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            freeio_earning_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ag_collab (agreement_id, milestone_id, collaborator_user_id),
            KEY collab_idx (collaborator_user_id, status)
        ) $c;");

        dbDelta("CREATE TABLE $disputes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ref_code VARCHAR(40) NOT NULL,
            context_type VARCHAR(32) NOT NULL,
            context_id BIGINT UNSIGNED NOT NULL,
            milestone_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            opened_by_user_id BIGINT UNSIGNED NOT NULL,
            respondent_user_id BIGINT UNSIGNED NOT NULL,
            category VARCHAR(64) NOT NULL,
            title VARCHAR(220) NOT NULL,
            description LONGTEXT NOT NULL,
            disputed_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(32) NOT NULL DEFAULT 'open',
            hold_active TINYINT(1) NOT NULL DEFAULT 1,
            resolution_outcome VARCHAR(40) NOT NULL DEFAULT 'none',
            resolution_note TEXT NULL,
            resolved_by_admin_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            resolved_at DATETIME NULL,
            freeio_dispute_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ref_code (ref_code),
            KEY context_idx (context_type, context_id, milestone_id, hold_active),
            KEY party_idx (opened_by_user_id, respondent_user_id, status)
        ) $c;");

        dbDelta("CREATE TABLE $dmsgs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            dispute_id BIGINT UNSIGNED NOT NULL,
            sender_user_id BIGINT UNSIGNED NOT NULL,
            sender_role VARCHAR(24) NOT NULL,
            is_internal_note TINYINT(1) NOT NULL DEFAULT 0,
            message LONGTEXT NOT NULL,
            attachments_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY dispute_idx (dispute_id, created_at)
        ) $c;");

        dbDelta("CREATE TABLE $reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ref_code VARCHAR(40) NOT NULL,
            reporter_user_id BIGINT UNSIGNED NOT NULL,
            target_type VARCHAR(32) NOT NULL,
            target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            target_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            category VARCHAR(64) NOT NULL,
            subject VARCHAR(220) NOT NULL,
            description LONGTEXT NOT NULL,
            attachments_json LONGTEXT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'open',
            admin_notes TEXT NULL,
            admin_reply TEXT NULL,
            resolved_by_admin_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            resolved_at DATETIME NULL,
            freeio_report_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ref_code (ref_code),
            KEY reporter_idx (reporter_user_id, status)
        ) $c;");

        dbDelta("CREATE TABLE $upgrades (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            freelancer_post_id BIGINT UNSIGNED NOT NULL,
            full_name VARCHAR(200) NOT NULL,
            account_email VARCHAR(200) NOT NULL,
            current_tier VARCHAR(120) NOT NULL,
            requested_tier VARCHAR(120) NOT NULL,
            work_ethics_agreed TINYINT(1) NOT NULL DEFAULT 0,
            terms_agreed TINYINT(1) NOT NULL DEFAULT 0,
            signed_agreement_attachment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            supporting_attachment_ids_json LONGTEXT NULL,
            notes TEXT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'submitted',
            admin_review_note TEXT NULL,
            admin_feedback TEXT NULL,
            reviewed_by_admin_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            reviewed_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY user_idx (user_id, status)
        ) $c;");

        dbDelta("CREATE TABLE $up_hist (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            application_id BIGINT UNSIGNED NOT NULL,
            actor_user_id BIGINT UNSIGNED NOT NULL,
            actor_role VARCHAR(24) NOT NULL,
            action VARCHAR(48) NOT NULL,
            note TEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY app_idx (application_id, created_at)
        ) $c;");

        dbDelta("CREATE TABLE $sup_msgs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            case_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            agreement_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sender_user_id BIGINT UNSIGNED NOT NULL,
            sender_role VARCHAR(24) NOT NULL,
            entry_type VARCHAR(32) NOT NULL DEFAULT 'feedback',
            message LONGTEXT NOT NULL,
            attachments_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY case_idx (case_id, agreement_id, created_at)
        ) $c;");

        update_option('pob_projects_schema_ver', self::SCHEMA_VER);
    }

    public static function platform_rates() {
        $freelancer_pct = function_exists('wp_freeio_get_option')
            ? (float) wp_freeio_get_option('freelancers_project_commission_percentage', 10)
            : 10.0;
        $employer_pct = function_exists('wp_freeio_get_option')
            ? (float) wp_freeio_get_option('employers_project_commission_percentage', 3)
            : 3.0;
        $freelancer_pct = max(0.0, min(50.0, $freelancer_pct));
        $employer_pct   = max(0.0, min(25.0, $employer_pct));
        return [
            'freelancer_commission_bps' => (int) round($freelancer_pct * 100),
            'employer_fee_bps'          => (int) round($employer_pct * 100),
            'currency'                  => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'NGN',
        ];
    }

    public static function freelancer_tier_clean($user_id) {
        $fid = class_exists('WP_Freeio_User') ? WP_Freeio_User::get_freelancer_by_user_id((int) $user_id) : 0;
        if (!$fid) {
            return '';
        }
        $raw = (string) get_post_meta($fid, '_freelancer_freelancer_type', true);
        if ($raw === '') {
            $raw = (string) get_user_meta((int) $user_id, '_pob_clean_freelancer_type', true);
        }
        $clean = trim(explode(' - ', wp_strip_all_tags($raw))[0] ?? '');
        return $clean !== '' ? $clean : 'Independent Freelancer';
    }

    public static function is_pob_eligible_tier($user_id) {
        $clean = strtolower(self::freelancer_tier_clean($user_id));
        return str_contains($clean, 'pob internally trained freelancer')
            || str_contains($clean, 'pob experienced freelancer');
    }

    public static function is_release_frozen($context_type, $context_id, $milestone_id = 0) {
        global $wpdb;
        $d = self::table('disputes');
        if ($milestone_id > 0 && $context_type === 'agreement') {
            $count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $d WHERE context_type = 'agreement' AND context_id = %d AND (milestone_id = %d OR milestone_id = 0) AND hold_active = 1 AND status NOT IN ('resolved','closed')",
                (int) $context_id,
                (int) $milestone_id
            ));
            return $count > 0;
        }
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $d WHERE context_type = %s AND context_id = %d AND hold_active = 1 AND status NOT IN ('resolved','closed')",
            (string) $context_type,
            (int) $context_id
        ));
        return $count > 0;
    }

    public static function frozen_user_cents($user_id) {
        global $wpdb;
        $d = self::table('disputes');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT context_type, context_id, disputed_cents FROM $d WHERE (opened_by_user_id = %d OR respondent_user_id = %d) AND hold_active = 1 AND status NOT IN ('resolved','closed')",
            (int) $user_id, (int) $user_id
        ), ARRAY_A);
        $frozen = 0;
        foreach ($rows as $row) {
            if ((int) $row['disputed_cents'] > 0) {
                $frozen += (int) $row['disputed_cents'];
                continue;
            }
            if (in_array($row['context_type'], ['service_order', 'project_proposal'], true)) {
                $eid = (int) get_post_meta((int) $row['context_id'], $row['context_type'] === 'service_order' ? '_service_order_earning_id' : '_project_proposal_earning_id', true);
                if ($eid > 0) {
                    $amt = (float) get_post_meta($eid, '_earning_freelancer_amount', true);
                    $frozen += (int) round(max(0.0, $amt) * 100);
                }
            }
        }
        return $frozen;
    }

    public static function available_gateways_summary() {
        if (!function_exists('WC') || !WC() || !WC()->payment_gateways()) {
            return [];
        }
        $list = [];
        foreach (WC()->payment_gateways()->get_available_payment_gateways() as $gw) {
            $mode = 'standard';
            if (property_exists($gw, 'testmode')) {
                $mode = $gw->testmode ? 'test' : 'live';
            }
            $list[] = [
                'id'          => (string) $gw->id,
                'title'       => wp_strip_all_tags((string) $gw->get_title()),
                'description' => wp_strip_all_tags((string) $gw->get_description()),
                'mode'        => $mode,
            ];
        }
        return $list;
    }

    public static function notify_user($user_id, $type, $title, $message, $hash = '#overview') {
        $user_id = (int) $user_id;
        if ($user_id <= 0) return;
        $role = (class_exists('WP_Freeio_User') && WP_Freeio_User::is_employer($user_id)) ? 'employer' : 'freelancer';
        $post_id = 0;
        if (class_exists('WP_Freeio_User')) {
            $post_id = $role === 'employer'
                ? (int) WP_Freeio_User::get_employer_by_user_id($user_id)
                : (int) WP_Freeio_User::get_freelancer_by_user_id($user_id);
        }
        if ($post_id > 0 && class_exists('WP_Freeio_User_Notification')) {
            WP_Freeio_User_Notification::add_notification([
                'post_type'    => $role,
                'user_post_id' => $post_id,
                'type'         => 'pob_hub_event',
                'pob_event'    => sanitize_key($type),
                'pob_title'    => sanitize_text_field($title),
                'pob_message'  => sanitize_text_field($message),
                'pob_hash'     => sanitize_text_field($hash),
            ]);
        }
        $inbox = get_user_meta($user_id, '_pob_hub_notifications', true);
        $inbox = is_array($inbox) ? $inbox : [];
        array_unshift($inbox, [
            'id'         => wp_generate_uuid4(),
            'type'       => sanitize_key($type),
            'title'      => sanitize_text_field($title),
            'message'    => sanitize_text_field($message),
            'hash'       => sanitize_text_field($hash),
            'read'       => false,
            'created_at' => gmdate('c'),
        ]);
        update_user_meta($user_id, '_pob_hub_notifications', array_slice($inbox, 0, 40));

        $user = get_userdata($user_id);
        if ($user && is_email($user->user_email)) {
            $url = 'https://pob.com.ng/workspace' . $hash;
            $body = wp_strip_all_tags($title) . "\n\n" . wp_strip_all_tags($message) . "\n\nOpen your dashboard: " . $url;
            @wp_mail($user->user_email, '[POBlancer] ' . wp_strip_all_tags($title), $body);
        }
    }

    public static function format_notification_filter($html, $args) {
        if (($args['type'] ?? '') === 'pob_hub_event') {
            $title = esc_html((string) ($args['pob_title'] ?? 'Update'));
            $msg   = esc_html((string) ($args['pob_message'] ?? ''));
            $hash  = esc_attr((string) ($args['pob_hash'] ?? '#overview'));
            return '<strong>' . $title . '</strong>: ' . $msg . ' <a href="https://pob.com.ng/workspace' . $hash . '">View ↗</a>';
        }
        return $html;
    }

    public static function apply_agreement_cart_price($cart_object) {
        if (!is_object($cart_object) || empty($cart_object->cart_contents)) return;
        foreach ($cart_object->cart_contents as $item) {
            if (($item['payment_type'] ?? '') !== 'pob_agreement') continue;
            $gross_naira = ((float) ($item['pob_gross_cents'] ?? 0)) / 100;
            if ($gross_naira > 0 && isset($item['data']) && is_object($item['data'])) {
                $item['data']->set_price($gross_naira);
                if (method_exists($item['data'], 'set_name') && !empty($item['pob_label'])) {
                    $item['data']->set_name((string) $item['pob_label']);
                }
            }
        }
    }

    public static function attach_order_item_meta($item, $cart_item_key, $values, $order) {
        if (($values['payment_type'] ?? '') !== 'pob_agreement') return;
        foreach ([
            'payment_type',
            'pob_agreement_id',
            'pob_milestone_id',
            'pob_gross_cents',
            'pob_idempotency_key',
            'pob_payer_user_id',
        ] as $key) {
            if (isset($values[$key])) {
                $item->add_meta_data($key, $values[$key], true);
            }
        }
    }

    /**
     * Authoritative server-side order verification handler for custom project & milestone invoices.
     */
    public static function on_wc_order_paid($order_id) {
        if (!function_exists('wc_get_order')) return;
        $order = wc_get_order((int) $order_id);
        if (!$order) return;

        $wc_status = $order->get_status();
        if (!in_array($wc_status, ['processing', 'completed'], true)) {
            return;
        }

        // BACS only marks "on-hold" until admin confirms transfer; if order reached processing/completed
        // via an automated gateway (Paystack/PayPal/Flutterwave) or admin confirmation, verify!
        $gw_id = (string) $order->get_payment_method();
        if ($gw_id === 'paystack') {
            $verified = self::verify_paystack_order_server($order);
            if (!$verified['ok']) {
                return;
            }
        }

        self::settle_order_into_ledger($order, 'paid_held', true, [
            'wc_status' => $wc_status,
            'txn_id'    => $order->get_transaction_id(),
        ]);
    }

    public static function on_wc_order_failed($order_id) {
        if (!function_exists('wc_get_order')) return;
        $order = wc_get_order((int) $order_id);
        if ($order) {
            self::mark_order_terminal($order, 'failed');
        }
    }

    public static function on_wc_order_cancelled($order_id) {
        if (!function_exists('wc_get_order')) return;
        $order = wc_get_order((int) $order_id);
        if ($order) {
            self::mark_order_terminal($order, 'cancelled');
        }
    }

    public static function on_wc_order_refunded($order_id) {
        if (!function_exists('wc_get_order')) return;
        $order = wc_get_order((int) $order_id);
        if ($order) {
            self::mark_order_terminal($order, 'refunded');
        }
    }

    private static function verify_paystack_order_server($order) {
        $ref = (string) ($order->get_meta('_paystack_txn_ref') ?: $order->get_transaction_id());
        if ($ref === '') {
            // Legacy WooPaystack sometimes saves on order meta without leading txn ref on completed hook;
            // only trust paid if transaction_id is set when webhook fired, otherwise query Paystack verify API.
            return ['ok' => $order->is_paid(), 'ref' => $ref];
        }
        $opts = get_option('woocommerce_paystack_settings', []);
        $testmode = (($opts['testmode'] ?? 'no') === 'yes');
        $secret = $testmode ? ($opts['test_secret_key'] ?? '') : ($opts['live_secret_key'] ?? '');
        if ($secret === '') {
            return ['ok' => $order->is_paid(), 'ref' => $ref];
        }
        $resp = wp_remote_get('https://api.paystack.co/transaction/verify/' . rawurlencode($ref), [
            'timeout' => 15,
            'headers' => ['Authorization' => 'Bearer ' . $secret],
        ]);
        if (is_wp_error($resp)) {
            return ['ok' => $order->is_paid(), 'ref' => $ref];
        }
        $body = json_decode((string) wp_remote_retrieve_body($resp), true);
        if (!is_array($body) || empty($body['status']) || ($body['data']['status'] ?? '') !== 'success') {
            return ['ok' => false, 'reason' => 'Gateway verification did not confirm success.'];
        }
        $paid_kobo = (int) ($body['data']['amount'] ?? 0);
        $expected_kobo = (int) round(((float) $order->get_total()) * 100);
        if ($paid_kobo < $expected_kobo) {
            return ['ok' => false, 'reason' => 'Verified amount is less than order total.'];
        }
        return ['ok' => true, 'ref' => $ref, 'data' => $body['data']];
    }

    public static function settle_order_into_ledger($order, $target_status, $verified, $payload = []) {
        global $wpdb;
        $ag_t = self::table('agreements');
        $ms_t = self::table('milestones');
        $lg_t = self::table('payment_ledger');
        $now  = current_time('mysql');

        foreach ($order->get_items() as $item) {
            if ($item->get_meta('payment_type', true) !== 'pob_agreement') continue;
            $ag_id = absint($item->get_meta('pob_agreement_id', true));
            $ms_id = absint($item->get_meta('pob_milestone_id', true));
            $idem  = sanitize_text_field((string) $item->get_meta('pob_idempotency_key', true));
            if ($idem === '') {
                $idem = 'wc_' . $order->get_id() . '_ag_' . $ag_id . '_ms_' . $ms_id;
            }
            if ($ag_id <= 0 || $ms_id <= 0) continue;

            $lock = 'pob_pay_' . $ag_id . '_' . $ms_id;
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) continue;

            try {
                // Idempotency guard: never credit same invoice or milestone twice!
                $already = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM $lg_t WHERE idempotency_key = %s OR (agreement_id = %d AND milestone_id = %d AND ledger_status IN ('paid_held','released'))",
                    $idem, $ag_id, $ms_id
                ), ARRAY_A);

                $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
                $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
                if (!$ms || !$ag) continue;

                $expected_gross = (int) $ms['amount_cents'] + (int) $ms['employer_fee_cents'];
                $paid_gross = (int) round(((float) $order->get_total()) * 100);
                if ($paid_gross < $expected_gross) continue;

                $gw_id = (string) $order->get_payment_method();
                $gw_ref = (string) ($order->get_transaction_id() ?: $order->get_meta('_paystack_txn_ref'));
                $gw_mode = 'live';
                if ($gw_id === 'paystack') {
                    $opts = get_option('woocommerce_paystack_settings', []);
                    $gw_mode = (($opts['testmode'] ?? 'no') === 'yes') ? 'test' : 'live';
                } elseif ($gw_id === 'bacs') {
                    $gw_mode = 'manual';
                } elseif ($gw_id === 'paypal') {
                    $opts = get_option('woocommerce_paypal_settings', []);
                    $gw_mode = (($opts['testmode'] ?? 'no') === 'yes') ? 'test' : 'live';
                }

                if ($already) {
                    if ($already['idempotency_key'] === $idem && $already['ledger_status'] === 'invoiced') {
                        $wpdb->update($lg_t, [
                            'wc_order_id'           => $order->get_id(),
                            'gateway_id'            => $gw_id,
                            'gateway_txn_ref'       => $gw_ref,
                            'ledger_status'         => $target_status,
                            'gateway_verified'      => $verified ? 1 : 0,
                            'gateway_mode'          => $gw_mode,
                            'verified_payload_json' => wp_json_encode($payload),
                            'updated_at'            => $now,
                        ], ['id' => $already['id']]);
                    } else {
                        continue; // Duplicate callback / webhook retry ignored cleanly
                    }
                } else {
                    $wpdb->insert($lg_t, [
                        'agreement_id'              => $ag_id,
                        'milestone_id'              => $ms_id,
                        'payer_user_id'             => (int) $ag['employer_user_id'],
                        'wc_order_id'               => $order->get_id(),
                        'idempotency_key'           => $idem,
                        'gateway_id'                => $gw_id,
                        'gateway_txn_ref'           => $gw_ref,
                        'currency'                  => (string) $ag['currency'],
                        'gross_cents'               => $paid_gross,
                        'employer_fee_cents'        => (int) $ms['employer_fee_cents'],
                        'platform_commission_cents' => (int) $ms['platform_fee_cents'],
                        'net_freelancer_cents'      => (int) $ms['net_entitlement_cents'],
                        'ledger_status'             => $target_status,
                        'gateway_verified'          => $verified ? 1 : 0,
                        'gateway_mode'              => $gw_mode,
                        'verified_payload_json'     => wp_json_encode($payload),
                        'created_at'                => $now,
                        'updated_at'                => $now,
                    ]);
                }

                // Transition milestone & agreement from pending/accepted to funded_held / active
                $new_ms_status = in_array($ms['status'], ['pending_payment'], true) ? 'in_progress' : $ms['status'];
                $wpdb->update($ms_t, [
                    'payment_state' => 'paid_held',
                    'status'        => $new_ms_status,
                    'updated_at'    => $now,
                ], ['id' => $ms_id]);

                if ($ag['status'] === 'accepted') {
                    $wpdb->update($ag_t, ['status' => 'active', 'updated_at' => $now], ['id' => $ag_id]);
                }

                $wpdb->insert(self::table('agreement_history'), [
                    'agreement_id'  => $ag_id,
                    'revision'      => (int) $ag['proposal_revision'],
                    'actor_user_id' => (int) $ag['employer_user_id'],
                    'actor_role'    => 'employer',
                    'action'        => 'payment_verified',
                    'note'          => sprintf('Order #%d verified (%s, %s mode) for milestone "%s". Held pending completion.', $order->get_id(), $gw_id, $gw_mode, $ms['title']),
                    'snapshot_json' => wp_json_encode(['wc_order_id' => $order->get_id(), 'milestone_id' => $ms_id, 'gross_cents' => $paid_gross]),
                    'created_at'    => $now,
                ]);

                self::notify_user($ag['lead_freelancer_user_id'], 'payment_received', 'Payment received & held', 'Payment for milestone "' . $ms['title'] . '" on ' . $ag['ref_code'] . ' is confirmed and held awaiting delivery approval.', '#agreements/' . $ag_id);
                self::notify_user($ag['employer_user_id'], 'payment_verified', 'Payment confirmed', 'Your payment for milestone "' . $ms['title'] . '" on ' . $ag['ref_code'] . ' has been verified and recorded.', '#agreements/' . $ag_id);
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    private static function mark_order_terminal($order, $status) {
        global $wpdb;
        $lg_t = self::table('payment_ledger');
        $ms_t = self::table('milestones');
        $now  = current_time('mysql');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $lg_t WHERE wc_order_id = %d", $order->get_id()), ARRAY_A);
        foreach ($rows as $row) {
            if ($status === 'refunded' || in_array($row['ledger_status'], ['pending', 'invoiced'], true)) {
                $wpdb->update($lg_t, ['ledger_status' => $status, 'updated_at' => $now], ['id' => $row['id']]);
                if ($status === 'refunded' && (int) $row['milestone_id'] > 0) {
                    $wpdb->update($ms_t, ['payment_state' => 'refunded', 'status' => 'refunded', 'updated_at' => $now], ['id' => (int) $row['milestone_id']]);
                }
            }
        }
    }

    /**
     * Releases a verified held milestone into Freeio earning CPT(s), respecting active dispute locks and accepted collaboration splits.
     */
    public static function release_milestone_funds($agreement_id, $milestone_id, $actor_user_id, $override_dispute_check = false) {
        global $wpdb;
        $ag_t = self::table('agreements');
        $ms_t = self::table('milestones');
        $lg_t = self::table('payment_ledger');
        $sp_t = self::table('agreement_splits');

        $lock = 'pob_release_' . $agreement_id . '_' . $milestone_id;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return new WP_Error('pob_busy', 'Payment release is already in progress.', ['status' => 409]);
        }

        try {
            $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $agreement_id), ARRAY_A);
            $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $milestone_id, $agreement_id), ARRAY_A);
            if (!$ag || !$ms) {
                return new WP_Error('pob_not_found', 'Milestone or agreement not found.', ['status' => 404]);
            }
            if ($ms['payment_state'] === 'released') {
                return new WP_Error('pob_already_released', 'Milestone funds have already been released.', ['status' => 409]);
            }
            if ($ms['payment_state'] !== 'paid_held') {
                return new WP_Error('pob_not_funded', 'Only verified held milestone payments can be released.', ['status' => 422]);
            }
            if (!$override_dispute_check && self::is_release_frozen('agreement', $agreement_id, $milestone_id)) {
                return new WP_Error('pob_dispute_freeze', 'Funds cannot be released while a payment dispute on this project or milestone is under review.', ['status' => 409]);
            }
            if (!in_array($ms['status'], ['approved_ready', 'submitted', 'in_progress'], true) && !$override_dispute_check) {
                return new WP_Error('pob_not_approved', 'Employer must approve the milestone deliverables before funds can be released.', ['status' => 422]);
            }

            $ledger = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $lg_t WHERE agreement_id = %d AND milestone_id = %d AND ledger_status IN ('paid_held','disputed_frozen') LIMIT 1",
                $agreement_id, $milestone_id
            ), ARRAY_A);
            if (!$ledger) {
                return new WP_Error('pob_ledger', 'Verified payment ledger entry missing for release.', ['status' => 422]);
            }

            $net_cents = (int) $ledger['net_freelancer_cents'];
            $splits = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $sp_t WHERE agreement_id = %d AND (milestone_id = 0 OR milestone_id = %d) AND status = 'accepted'",
                $agreement_id, $milestone_id
            ), ARRAY_A);

            $allocations = [];
            $allocated_cents = 0;
            foreach ($splits as $sp) {
                if ($sp['payout_status'] === 'credited' && (int) $sp['milestone_id'] === (int) $milestone_id) {
                    continue;
                }
                $cents = $sp['share_type'] === 'fixed'
                    ? (int) $sp['fixed_cents']
                    : (int) floor(($net_cents * (int) $sp['share_bps']) / 10000);
                if ($cents <= 0) continue;
                $allocated_cents += $cents;
                $allocations[] = ['split' => $sp, 'user_id' => (int) $sp['collaborator_user_id'], 'cents' => $cents];
            }
            if ($allocated_cents > $net_cents) {
                return new WP_Error('pob_over_allocated', 'Accepted collaborator allocations exceed net milestone entitlement.', ['status' => 409]);
            }

            $lead_cents = $net_cents - $allocated_cents;
            $now = current_time('mysql');

            // Credit lead freelancer earning CPT (status = publish so withdrawable balance updates safely)
            $lead_earning_id = self::create_freeio_earning(
                (int) $ag['lead_freelancer_user_id'],
                $ag['title'] . ' (' . $ms['title'] . ') [' . $ag['ref_code'] . ']',
                $lead_cents / 100,
                (int) $ledger['platform_commission_cents'] / 100,
                (int) $ms['amount_cents'] / 100,
                (int) $ledger['wc_order_id'],
                $agreement_id,
                $milestone_id
            );

            foreach ($allocations as $alloc) {
                $sp_earning_id = self::create_freeio_earning(
                    $alloc['user_id'],
                    'Collaboration Share: ' . $ag['title'] . ' (' . $ms['title'] . ')',
                    $alloc['cents'] / 100,
                    0,
                    $alloc['cents'] / 100,
                    (int) $ledger['wc_order_id'],
                    $agreement_id,
                    $milestone_id
                );
                $wpdb->update($sp_t, [
                    'payout_status'     => 'credited',
                    'credited_cents'    => (int) $alloc['split']['credited_cents'] + $alloc['cents'],
                    'freeio_earning_id' => $sp_earning_id,
                    'updated_at'        => $now,
                ], ['id' => (int) $alloc['split']['id']]);
                self::notify_user($alloc['user_id'], 'payment_released', 'Collaboration share released', sprintf('₦%s has been credited to your balance for "%s".', number_format($alloc['cents'] / 100, 2), $ag['title']), '#payouts');
            }

            $wpdb->update($lg_t, [
                'ledger_status'     => 'released',
                'freeio_earning_id' => $lead_earning_id,
                'updated_at'        => $now,
            ], ['id' => (int) $ledger['id']]);

            $wpdb->update($ms_t, [
                'payment_state' => 'released',
                'status'        => 'released',
                'released_at'   => $now,
                'updated_at'    => $now,
            ], ['id' => $milestone_id]);

            // Check if all milestones are released -> mark agreement completed
            $remaining = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $ms_t WHERE agreement_id = %d AND status NOT IN ('released','refunded')",
                $agreement_id
            ));
            if ($remaining === 0) {
                $wpdb->update($ag_t, ['status' => 'completed', 'updated_at' => $now], ['id' => $agreement_id]);
            }

            $wpdb->insert(self::table('agreement_history'), [
                'agreement_id'  => $agreement_id,
                'revision'      => (int) $ag['proposal_revision'],
                'actor_user_id' => (int) $actor_user_id,
                'actor_role'    => user_can((int) $actor_user_id, 'manage_options') ? 'admin' : 'employer',
                'action'        => 'payment_released',
                'note'          => sprintf('Released ₦%s net entitlement (Lead: ₦%s, Collaborators: ₦%s) for milestone "%s".', number_format($net_cents / 100, 2), number_format($lead_cents / 100, 2), number_format($allocated_cents / 100, 2), $ms['title']),
                'snapshot_json' => wp_json_encode(['milestone_id' => $milestone_id, 'lead_earning_id' => $lead_earning_id]),
                'created_at'    => $now,
            ]);

            self::notify_user($ag['lead_freelancer_user_id'], 'payment_released', 'Milestone payment released', sprintf('₦%s for "%s" has been released to your balance.', number_format($lead_cents / 100, 2), $ms['title']), '#payouts');
            return ['ok' => true, 'lead_earning_id' => $lead_earning_id, 'lead_cents' => $lead_cents, 'collaborator_cents' => $allocated_cents];
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function create_freeio_earning($user_id, $title, $freelancer_amount, $admin_amount, $gross_amount, $order_id, $agreement_id, $milestone_id) {
        $eid = wp_insert_post([
            'post_title'  => wp_strip_all_tags($title),
            'post_status' => 'publish',
            'post_author' => (int) $user_id,
            'post_type'   => 'earning',
        ]);
        if ($eid && !is_wp_error($eid)) {
            $prefix = defined('WP_FREEIO_EARNING_PREFIX') ? WP_FREEIO_EARNING_PREFIX : '_earning_';
            update_post_meta($eid, $prefix . 'user_id', (int) $user_id);
            update_post_meta($eid, $prefix . 'freelancer_amount', round((float) $freelancer_amount, 2));
            update_post_meta($eid, $prefix . 'admin_amount', round((float) $admin_amount, 2));
            update_post_meta($eid, $prefix . 'amount', round((float) $gross_amount, 2));
            update_post_meta($eid, $prefix . 'order_id', (int) $order_id);
            update_post_meta($eid, $prefix . 'project_id', (int) $agreement_id);
            update_post_meta($eid, $prefix . 'project_type', 'pob_agreement');
            update_post_meta($eid, $prefix . 'status', 'completed');
            update_post_meta($eid, $prefix . 'currency_symbol', '₦');
            update_post_meta($eid, '_pob_agreement_id', (int) $agreement_id);
            update_post_meta($eid, '_pob_milestone_id', (int) $milestone_id);
            return (int) $eid;
        }
        return 0;
    }

    public static function work_ethics_rules() {
        return [
            'title'    => 'POBLancer Welcome, Work Ethics Rules & Onboarding Guide',
            'sections' => [
                [
                    'heading' => 'Section 1: Core Community Rules and Ethics',
                    'points'  => [
                        'Zero Tolerance for Toxicity: Treat every freelancer in this community with respect. Healthy criticism on project outputs is welcome; personal insults are not.',
                        'Professional Boundaries: Keep all client details strictly confidential. Never reach out to marketplace clients directly outside approved POBlancer channels. Doing so results in an immediate ban.',
                        'No WhatsApp Operations: All project-related communication happens inside approved management tools (Slack and ClickUp / POBlancer). Do not create private WhatsApp groups with other team members to discuss client tasks.',
                    ],
                ],
                [
                    'heading' => 'Job Ethics and Ownership',
                    'points'  => [
                        'No Ghosting: If a personal emergency happens, inform management immediately. Silence breaches trust and project delivery.',
                        'Smart Tool Execution: You may leverage AI and modern tools to speed up your workflow, but final delivery must look and feel completely human. No AI glitches, robotic text, or unedited output.',
                        'File Cleanliness: Deliver organized project files such as layered design files, clean code comments, or labeled video timelines so another approved specialist can step in cleanly if needed.',
                    ],
                ],
                [
                    'heading' => 'Section 2: The 70/30 Deadline and Safety Net Rule',
                    'points'  => [
                        'The 70 Percent Progress Milestone: At least 70 percent of the project must be completed 3 days before the final client deadline.',
                        'The 3 Day Support Window: At the 70 percent mark / 3 days prior to deadline, management reviews progress and can activate team support if you face blockers.',
                        'Fair Payout Compensation Structure: If support reassignment is used, payout is split proportionally based on agreed work shares.',
                    ],
                ],
                [
                    'heading' => 'Section 3: Portfolio Promotion, Digital Tools & Payouts',
                    'points'  => [
                        'Portfolio Promotion: You retain rights to your creative works while POBlancer may showcase work to drive leads back to your POBlancer profile without exposing private contact details.',
                        'Digital Tools: POB-tiered freelancers operate through Slack (skill channels and announcements) and ClickUp / POBlancer tracking.',
                        'Invoicing and Bi-Weekly Payout Timeline: Approved work is processed on the 15th and 30th of every month (client approval required at least 3 business days before payout date), alongside dashboard earnings withdrawals.',
                    ],
                ],
                [
                    'heading' => 'Agreement Document Requirement',
                    'points'  => [
                        'Read the Terms and Conditions on https://pob.com.ng/terms, download the Partnership Agreement PDF matching your requested category (Partnership Agreement POB Freelancers or Partnership Agreement POB External Freelancer), sign it, and upload the signed letter directly in this upgrade form.',
                        'Submitting an application does not automatically grant POB Freelancer collaboration access. Access is activated only after administrator review and approval.',
                    ],
                ],
            ],
        ];
    }
}

POB_Custom_Projects::boot();
