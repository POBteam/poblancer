<?php
defined('ABSPATH') || exit;

final class POB_CB_REST {
    public static function boot() {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function auth_permission() {
        return is_user_logged_in();
    }

    public static function admin_permission() {
        return current_user_can('manage_options');
    }

    public static function register_routes() {
        register_rest_route('poblancer/v1', '/consultancy/public-config', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'public_config'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('poblancer/v1', '/consultancy/slots', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'slots'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('poblancer/v1', '/consultancy', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'dashboard_read'], 'permission_callback' => [__CLASS__, 'auth_permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'dashboard_write'], 'permission_callback' => [__CLASS__, 'auth_permission']],
        ]);

        register_rest_route('poblancer/v1', '/consultancy/availability', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'avail_read'], 'permission_callback' => [__CLASS__, 'auth_permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'avail_write'], 'permission_callback' => [__CLASS__, 'auth_permission']],
        ]);

        register_rest_route('poblancer/v1', '/consultancy/gig', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'gig_read'], 'permission_callback' => [__CLASS__, 'auth_permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'gig_write'], 'permission_callback' => [__CLASS__, 'auth_permission']],
        ]);

        register_rest_route('poblancer/v1', '/consultancy/checkout', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'checkout_prepare'],
            'permission_callback' => [__CLASS__, 'auth_permission'],
        ]);

        register_rest_route('poblancer/v1', '/consultancy/admin', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'admin_read'], 'permission_callback' => [__CLASS__, 'admin_permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'admin_write'], 'permission_callback' => [__CLASS__, 'admin_permission']],
        ]);

        register_rest_route('poblancer/v1', '/consultancy/metrics/(?P<user_id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'metrics_read'],
            'permission_callback' => function ($r) {
                $target = (int) $r['user_id'];
                return current_user_can('manage_options') || (is_user_logged_in() && get_current_user_id() === $target);
            },
        ]);
    }

    public static function public_config($r) {
        $id = absint($r['id']);
        $post = get_post($id);
        if (!$post || $post->post_status !== 'publish' || !in_array($post->post_type, ['service', 'freelancer'], true)) {
            return new WP_Error('pob_cb_not_found', 'Listing not found.', ['status' => 404]);
        }
        $freelancer_uid = (int) $post->post_author;
        $avail = POB_CB_Core::get_availability($freelancer_uid);
        $data = [
            'id'             => $id,
            'kind'           => $post->post_type,
            'freelancer_id'  => $freelancer_uid,
            'calls_enabled'  => !empty($avail['calls_enabled']),
            'timezone'       => $avail['timezone'],
            'methods'        => POB_CB_Core::METHODS,
            'booking'        => null,
        ];
        if ($post->post_type === 'service') {
            $cfg = POB_CB_Core::get_gig_config($id);
            if ($cfg) {
                $data['booking'] = [
                    'booking_enabled'  => $cfg['booking_enabled'],
                    'is_free'          => $cfg['is_free'],
                    'duration_mins'    => $cfg['duration_mins'],
                    'meeting_method'   => $cfg['meeting_method'],
                    'method_label'     => $cfg['method_label'],
                    'min_notice_hours' => $cfg['min_notice_hours'],
                    'timezone'         => $cfg['timezone'],
                    'requirements'     => $cfg['requirements'],
                    'price_type'       => $cfg['price_type'],
                    'fixed_price'      => $cfg['fixed_price'],
                    'packages'         => $cfg['packages'],
                    'currency'         => $cfg['currency'],
                ];
            }
        }
        $res = new WP_REST_Response($data);
        $res->header('Cache-Control', 'public, max-age=60');
        return $res;
    }

    public static function slots($r) {
        $service_id = absint($r['service_id'] ?? 0);
        $freelancer_uid = absint($r['freelancer_id'] ?? 0);
        if ($service_id > 0) {
            $freelancer_uid = (int) get_post_field('post_author', $service_id);
        } elseif ($freelancer_uid > 0 && get_post_type($freelancer_uid) === 'freelancer') {
            $freelancer_uid = (int) get_post_field('post_author', $freelancer_uid);
        }
        if ($freelancer_uid <= 0) {
            return new WP_Error('pob_cb_target', 'Freelancer not found.', ['status' => 404]);
        }
        $viewer_tz = sanitize_text_field((string) ($r['timezone'] ?? ''));
        if ($viewer_tz === '' && is_user_logged_in()) {
            $viewer_tz = POB_CB_Core::get_user_timezone(get_current_user_id());
        }
        $days = absint($r['days'] ?? 14) ?: 14;
        $out = POB_CB_Core::get_available_slots($freelancer_uid, $service_id, $viewer_tz, $days);
        if (is_wp_error($out)) {
            return $out;
        }
        $res = new WP_REST_Response($out);
        $res->header('Cache-Control', 'no-store');
        return $res;
    }

    public static function dashboard_read($r) {
        POB_CB_Core::expire_stale_reservations();
        $uid = get_current_user_id();
        $view = sanitize_key((string) ($r['view'] ?? ''));
        $is_employer = class_exists('WP_Freeio_User') ? WP_Freeio_User::is_employer($uid) : false;
        $role = ($view === 'freelancer' || (!$is_employer && $view !== 'customer')) ? 'freelancer' : 'customer';
        if ($view === 'customer') {
            $role = 'customer';
        }
        $selected_id = absint($r['id'] ?? 0);

        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $col = $role === 'freelancer' ? 'freelancer_user_id' : 'customer_user_id';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $t WHERE $col = %d ORDER BY id DESC LIMIT 120",
            $uid
        ), ARRAY_A);

        $formatted = [];
        foreach ($rows as $row) {
            $formatted[] = POB_CB_Core::format_request($row, $uid);
        }

        // Also include calls/consultations the freelancer submitted as a customer when viewing all
        $as_customer = [];
        if ($role === 'freelancer') {
            $cust_rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $t WHERE customer_user_id = %d ORDER BY id DESC LIMIT 60",
                $uid
            ), ARRAY_A);
            foreach ($cust_rows as $cr) {
                $as_customer[] = POB_CB_Core::format_request($cr, $uid);
            }
        }

        $audit = [];
        if ($selected_id > 0) {
            $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $selected_id), ARRAY_A);
            if ($item && ((int) $item['customer_user_id'] === $uid || (int) $item['freelancer_user_id'] === $uid || current_user_can('manage_options'))) {
                $at = POB_CB_Schema::table('audit');
                $audit = $wpdb->get_results($wpdb->prepare("SELECT id, actor_role, event_type, old_status, new_status, note, created_at FROM $at WHERE request_id = %d ORDER BY id ASC", $selected_id), ARRAY_A) ?: [];
            }
        }

        $res = new WP_REST_Response([
            'user_id'           => $uid,
            'role'              => $role,
            'is_employer'       => $is_employer,
            'timezone'          => POB_CB_Core::get_user_timezone($uid),
            'timezones'         => self::common_timezones(),
            'methods'           => POB_CB_Core::METHODS,
            'expiry_mins'       => POB_CB_Core::reservation_expiry_minutes(),
            'items'             => $formatted,
            'submitted_calls'   => $as_customer,
            'availability'      => $role === 'freelancer' ? POB_CB_Core::get_availability($uid) : null,
            'audit'             => $audit,
        ]);
        $res->header('Cache-Control', 'private, no-store');
        return $res;
    }

    public static function dashboard_write($r) {
        $uid = get_current_user_id();
        $b = (array) $r->get_json_params();
        $action = sanitize_key((string) ($b['action'] ?? ''));

        if ($action === 'set_timezone') {
            $res = POB_CB_Core::set_user_timezone($uid, $b['timezone'] ?? '');
            return is_wp_error($res) ? $res : ['ok' => true, 'timezone' => $res];
        }
        if ($action === 'request_call') {
            $out = POB_CB_Core::create_call_request($uid, $b);
            return is_wp_error($out) ? $out : ['ok' => true, 'item' => $out, 'message' => 'Call request submitted (' . $out['ref_code'] . ').'];
        }
        if ($action === 'request_consultancy') {
            $out = POB_CB_Core::create_consultancy_booking($uid, $b);
            return is_wp_error($out) ? $out : ['ok' => true, 'item' => $out, 'message' => 'Consultancy booking requested (' . $out['ref_code'] . ').'];
        }

        $id = absint($b['id'] ?? 0);
        if (!$id) {
            return new WP_Error('pob_cb_id', 'Appointment ID is required.', ['status' => 422]);
        }
        $out = POB_CB_Core::transition_request($id, $uid, $action, $b);
        return is_wp_error($out) ? $out : ['ok' => true, 'item' => $out, 'message' => 'Appointment updated (' . $out['ref_code'] . ').'];
    }

    public static function avail_read($r) {
        $uid = get_current_user_id();
        $res = new WP_REST_Response(POB_CB_Core::get_availability($uid));
        $res->header('Cache-Control', 'private, no-store');
        return $res;
    }

    public static function avail_write($r) {
        $uid = get_current_user_id();
        if (class_exists('WP_Freeio_User') && WP_Freeio_User::is_employer($uid) && !WP_Freeio_User::is_freelancer($uid)) {
            return new WP_Error('pob_cb_role', 'Freelancer account required for availability.', ['status' => 403]);
        }
        $b = (array) $r->get_json_params();
        return ['ok' => true, 'availability' => POB_CB_Core::save_availability($uid, $b), 'message' => 'Consultancy and call availability saved.'];
    }

    public static function gig_read($r) {
        $id = absint($r['id'] ?? 0);
        $post = get_post($id);
        if (!$post || $post->post_type !== 'service') {
            return new WP_Error('pob_cb_404', 'Service listing not found.', ['status' => 404]);
        }
        if ((int) $post->post_author !== get_current_user_id() && !current_user_can('manage_options')) {
            return new WP_Error('pob_cb_403', 'You do not own this service listing.', ['status' => 403]);
        }
        $res = new WP_REST_Response([
            'config'    => POB_CB_Core::get_gig_config($id),
            'methods'   => POB_CB_Core::METHODS,
            'timezones' => self::common_timezones(),
        ]);
        $res->header('Cache-Control', 'private, no-store');
        return $res;
    }

    public static function gig_write($r) {
        $b = (array) $r->get_json_params();
        $id = absint($b['service_id'] ?? 0);
        $out = POB_CB_Core::save_gig_config($id, get_current_user_id(), $b);
        return is_wp_error($out) ? $out : ['ok' => true, 'config' => $out, 'message' => 'Consultancy booking settings saved cleanly.'];
    }

    public static function checkout_prepare($r) {
        $b = (array) $r->get_json_params();
        $id = absint($b['booking_id'] ?? 0);
        $replace = !isset($b['replace_cart']) || !empty($b['replace_cart']);
        return POB_CB_WooCommerce::prepare_checkout($id, get_current_user_id(), $replace);
    }

    public static function admin_read($r) {
        POB_CB_Core::expire_stale_reservations();
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $type = sanitize_key((string) ($r['request_type'] ?? ''));
        $status = sanitize_key((string) ($r['status'] ?? ''));
        $search = sanitize_text_field((string) ($r['search'] ?? ''));

        $where = ['1=1'];
        $args = [];
        if (in_array($type, ['call', 'consultancy'], true)) {
            $where[] = 'request_type = %s';
            $args[] = $type;
        }
        if ($status !== '') {
            $where[] = 'status = %s';
            $args[] = $status;
        }
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(ref_code LIKE %s OR purpose LIKE %s OR wc_order_id = %d)';
            $args[] = $like;
            $args[] = $like;
            $args[] = absint($search);
        }
        $sql = "SELECT * FROM $t WHERE " . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 200';
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);
        $items = [];
        foreach ($rows as $row) {
            $items[] = POB_CB_Core::format_request($row, get_current_user_id());
        }
        return new WP_REST_Response(['items' => $items, 'expiry_mins' => POB_CB_Core::reservation_expiry_minutes()]);
    }

    public static function admin_write($r) {
        $b = (array) $r->get_json_params();
        $act = sanitize_key((string) ($b['action'] ?? ''));
        $id = absint($b['id'] ?? 0);
        if ($act === 'set_expiry_mins') {
            $mins = max(10, min(1440, (int) ($b['mins'] ?? 60)));
            update_option(POB_CB_Schema::OPTION_EXPIRY_MINS, $mins);
            return ['ok' => true, 'expiry_mins' => $mins];
        }
        return self::admin_resolve_conflict($id, $act, (string) ($b['admin_note'] ?? ''));
    }

    public static function admin_resolve_conflict($id, $resolution, $admin_note = '') {
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $id), ARRAY_A);
        if (!$row) {
            return new WP_Error('pob_cb_404', 'Booking not found.', ['status' => 404]);
        }
        $now = POB_CB_Core::now_utc();
        $admin_uid = get_current_user_id();
        $note = sanitize_textarea_field($admin_note);

        if ($resolution === 'force_confirm') {
            $lock = POB_CB_Core::acquire_slot_lock((int) $row['freelancer_user_id']);
            if (!$lock) {
                return new WP_Error('pob_cb_lock', 'Another schedule update is currently in progress. Please retry.', ['status' => 409]);
            }
            try {
                $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $id), ARRAY_A);
                $old = (string) $row['status'];
                if (in_array($old, ['cancelled', 'declined'], true)) {
                    return new WP_Error('pob_cb_state', 'Closed bookings cannot be force-confirmed.', ['status' => 422]);
                }
                if (!empty($row['slot_start_utc']) && !empty($row['slot_end_utc']) && POB_CB_Core::has_slot_conflict((int) $row['freelancer_user_id'], $row['slot_start_utc'], $row['slot_end_utc'], (int) $id)) {
                    return new WP_Error('pob_cb_conflict', 'Cannot confirm: another accepted call, active reservation, or confirmed consultation already occupies this time slot. Reschedule first or cancel for refund.', ['status' => 409]);
                }
                $wpdb->update($t, ['status' => 'confirmed', 'late_payment_flag' => 0, 'reservation_expires_at_utc' => null, 'admin_note' => $note, 'updated_at' => $now], ['id' => (int) $id]);
                POB_CB_Core::log_audit($id, $admin_uid, 'admin', 'admin_confirmed', $old, 'confirmed', $note);
                POB_CB_Core::notify_parties($row, 'Booking confirmed by POB admin: ' . $row['ref_code'], $note ?: 'POB staff confirmed this appointment.');
                do_action('pob_consultancy_booking_confirmed', (int) $id, $row);
                do_action('pob_consultancy_after_status_change', (int) $id, $old, 'confirmed', $admin_uid);
            } finally {
                POB_CB_Core::release_slot_lock($lock);
            }
        } elseif ($resolution === 'mark_for_refund') {
            $old = (string) $row['status'];
            $wpdb->update($t, ['status' => 'cancelled', 'late_payment_flag' => 0, 'reservation_expires_at_utc' => null, 'admin_note' => $note, 'cancellation_reason' => 'Cancelled by POB admin for refund resolution.', 'updated_at' => $now], ['id' => (int) $id]);
            POB_CB_Core::log_audit($id, $admin_uid, 'admin', 'admin_refund_marked', $old, 'cancelled', $note);
            POB_CB_Core::notify_parties($row, 'Booking cancelled for refund: ' . $row['ref_code'], $note ?: 'POB staff cancelled this conflicting booking for refund processing.');
            do_action('pob_consultancy_after_status_change', (int) $id, $old, 'cancelled', $admin_uid);
        } elseif ($resolution === 'save_note') {
            $old = (string) $row['status'];
            $wpdb->update($t, ['admin_note' => $note, 'updated_at' => $now], ['id' => (int) $id]);
            POB_CB_Core::log_audit($id, $admin_uid, 'admin', 'admin_note', $old, $old, $note);
        } else {
            return new WP_Error('pob_cb_act', 'Unknown admin resolution action.', ['status' => 422]);
        }
        return ['ok' => true, 'item' => POB_CB_Core::format_request($id, $admin_uid)];
    }

    public static function metrics_read($r) {
        return POB_CB_Core::get_freelancer_metrics(absint($r['user_id']));
    }

    public static function common_timezones() {
        return [
            'Africa/Lagos',
            'Africa/Accra',
            'Africa/Nairobi',
            'Africa/Johannesburg',
            'Europe/London',
            'Europe/Paris',
            'America/New_York',
            'America/Chicago',
            'America/Los_Angeles',
            'Asia/Dubai',
            'UTC',
        ];
    }
}
