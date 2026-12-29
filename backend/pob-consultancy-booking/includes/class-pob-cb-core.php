<?php
defined('ABSPATH') || exit;

final class POB_CB_Core {
    const CRON_HOOK = 'pob_cb_expire_reservations';
    const DEFAULT_TZ = 'Africa/Lagos';

    const META_ENABLED      = '_pob_consult_enabled';
    const META_IS_FREE      = '_pob_consult_is_free';
    const META_DURATION     = '_pob_consult_duration_mins';
    const META_METHOD       = '_pob_consult_meeting_method';
    const META_MIN_NOTICE   = '_pob_consult_min_notice_hours';
    const META_TIMEZONE     = '_pob_consult_timezone';
    const META_REQUIREMENTS = '_pob_consult_requirements';
    const META_SCHEDULE     = '_pob_consult_schedule_json';

    const USER_TZ_META      = '_pob_cb_timezone';

    const METHODS = [
        'video_call'       => 'Video Call',
        'google_meet'      => 'Google Meet',
        'zoom'             => 'Zoom',
        'phone'            => 'Phone Call',
        'whatsapp'         => 'WhatsApp Call',
        'platform_message' => 'POBlancer Messages',
    ];

    const DAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    public static function boot() {
        add_filter('wp-freeio-display-notify', [__CLASS__, 'format_notification_filter'], 15, 2);
    }

    public static function now_utc() {
        return gmdate('Y-m-d H:i:s');
    }

    public static function valid_tz($tz, $fallback = self::DEFAULT_TZ) {
        $tz = trim((string) $tz);
        if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }
        return in_array($fallback, timezone_identifiers_list(), true) ? $fallback : 'UTC';
    }

    public static function get_user_timezone($user_id) {
        $tz = $user_id ? get_user_meta((int) $user_id, self::USER_TZ_META, true) : '';
        return self::valid_tz($tz ?: self::DEFAULT_TZ);
    }

    public static function set_user_timezone($user_id, $tz) {
        $valid = self::valid_tz($tz, '');
        if ($valid === '') {
            return new WP_Error('pob_cb_tz', 'Select a valid time zone.', ['status' => 422]);
        }
        update_user_meta((int) $user_id, self::USER_TZ_META, $valid);
        return $valid;
    }

    public static function reservation_expiry_minutes() {
        $mins = (int) get_option(POB_CB_Schema::OPTION_EXPIRY_MINS, 60);
        return max(10, min(1440, $mins));
    }

    public static function default_weekly_schedule() {
        return [
            'sun' => [],
            'mon' => [['start' => '09:00', 'end' => '17:00']],
            'tue' => [['start' => '09:00', 'end' => '17:00']],
            'wed' => [['start' => '09:00', 'end' => '17:00']],
            'thu' => [['start' => '09:00', 'end' => '17:00']],
            'fri' => [['start' => '09:00', 'end' => '17:00']],
            'sat' => [],
        ];
    }

    public static function sanitize_weekly_schedule($raw) {
        if (!is_array($raw)) {
            return self::default_weekly_schedule();
        }
        $clean = [];
        foreach (self::DAY_KEYS as $day) {
            $windows = isset($raw[$day]) && is_array($raw[$day]) ? $raw[$day] : [];
            $clean[$day] = [];
            foreach ($windows as $win) {
                if (!is_array($win)) {
                    continue;
                }
                $s = trim((string) ($win['start'] ?? ''));
                $e = trim((string) ($win['end'] ?? ''));
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $e)) {
                    continue;
                }
                if ($s >= $e) {
                    continue;
                }
                $clean[$day][] = ['start' => $s, 'end' => $e];
                if (count($clean[$day]) >= 4) {
                    break;
                }
            }
        }
        return $clean;
    }

    public static function sanitize_overrides($raw) {
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $date = trim((string) ($item['date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }
            $blocked = !empty($item['blocked']);
            $clean[] = ['date' => $date, 'blocked' => $blocked];
            if (count($clean) >= 60) {
                break;
            }
        }
        return $clean;
    }

    public static function parse_local_datetime_to_utc($date_ymd, $time_hi, $timezone) {
        $tz = new DateTimeZone(self::valid_tz($timezone));
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', trim($date_ymd) . ' ' . trim($time_hi), $tz);
        if (!$dt || $dt->format('Y-m-d H:i') !== trim($date_ymd) . ' ' . trim($time_hi)) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone('UTC'));
    }

    public static function format_utc_for_tz($utc_mysql, $timezone) {
        if (!$utc_mysql) {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($utc_mysql, new DateTimeZone('UTC'));
            $local = $dt->setTimezone(new DateTimeZone(self::valid_tz($timezone)));
            return [
                'utc'   => $dt->format('Y-m-d H:i:s'),
                'iso'   => $dt->format(DateTimeInterface::ATOM),
                'date'  => $local->format('Y-m-d'),
                'time'  => $local->format('H:i'),
                'label' => $local->format('D, j M Y · g:i A'),
                'tz'    => $local->getTimezone()->getName(),
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function get_availability($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        $t = POB_CB_Schema::table('availability');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE user_id = %d", $user_id), ARRAY_A);
        if (!$row) {
            return [
                'user_id'            => $user_id,
                'timezone'           => self::get_user_timezone($user_id),
                'weekly'             => self::default_weekly_schedule(),
                'overrides'          => [],
                'slot_interval_mins' => 30,
                'buffer_mins'        => 15,
                'min_notice_hours'   => 24,
                'calls_enabled'      => true,
            ];
        }
        $weekly = json_decode((string) $row['weekly_json'], true);
        $overrides = json_decode((string) $row['overrides_json'], true);
        return [
            'user_id'            => $user_id,
            'timezone'           => self::valid_tz($row['timezone']),
            'weekly'             => self::sanitize_weekly_schedule($weekly),
            'overrides'          => self::sanitize_overrides($overrides),
            'slot_interval_mins' => max(15, min(120, (int) $row['slot_interval_mins'])),
            'buffer_mins'        => max(0, min(60, (int) $row['buffer_mins'])),
            'min_notice_hours'   => max(0, min(168, (int) $row['min_notice_hours'])),
            'calls_enabled'      => !empty($row['calls_enabled']),
        ];
    }

    public static function save_availability($user_id, $input) {
        global $wpdb;
        $user_id = (int) $user_id;
        $tz = self::valid_tz($input['timezone'] ?? self::DEFAULT_TZ);
        $weekly = self::sanitize_weekly_schedule($input['weekly'] ?? null);
        $overrides = self::sanitize_overrides($input['overrides'] ?? []);
        $interval = max(15, min(120, (int) ($input['slot_interval_mins'] ?? 30)));
        $buffer = max(0, min(60, (int) ($input['buffer_mins'] ?? 15)));
        $notice = max(0, min(168, (int) ($input['min_notice_hours'] ?? 24)));
        $calls = array_key_exists('calls_enabled', $input) ? (!empty($input['calls_enabled']) ? 1 : 0) : 1;

        $t = POB_CB_Schema::table('availability');
        $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE user_id = %d", $user_id));
        $data = [
            'user_id'            => $user_id,
            'timezone'           => $tz,
            'weekly_json'        => wp_json_encode($weekly),
            'overrides_json'     => wp_json_encode($overrides),
            'slot_interval_mins' => $interval,
            'buffer_mins'        => $buffer,
            'min_notice_hours'   => $notice,
            'calls_enabled'      => $calls,
            'updated_at'         => self::now_utc(),
        ];
        if ($exists > 0) {
            $wpdb->update($t, $data, ['user_id' => $user_id]);
        } else {
            $wpdb->insert($t, $data);
        }
        update_user_meta($user_id, self::USER_TZ_META, $tz);
        return self::get_availability($user_id);
    }

    public static function get_gig_config($service_id) {
        $service_id = (int) $service_id;
        $post = get_post($service_id);
        if (!$post || $post->post_type !== 'service') {
            return null;
        }
        $freelancer_uid = (int) $post->post_author;
        $avail = self::get_availability($freelancer_uid);
        $enabled = get_post_meta($service_id, self::META_ENABLED, true) === '1';
        $is_free = get_post_meta($service_id, self::META_IS_FREE, true) === '1';
        $duration = (int) get_post_meta($service_id, self::META_DURATION, true);
        if ($duration < 15 || $duration > 480) {
            $duration = 30;
        }
        $method = (string) get_post_meta($service_id, self::META_METHOD, true);
        if (!isset(self::METHODS[$method])) {
            $method = 'video_call';
        }
        $notice_raw = get_post_meta($service_id, self::META_MIN_NOTICE, true);
        $min_notice = $notice_raw !== '' ? max(0, min(168, (int) $notice_raw)) : $avail['min_notice_hours'];
        $tz = self::valid_tz(get_post_meta($service_id, self::META_TIMEZONE, true) ?: $avail['timezone']);
        $sched_raw = get_post_meta($service_id, self::META_SCHEDULE, true);
        $schedule = is_string($sched_raw) && $sched_raw !== '' ? json_decode($sched_raw, true) : null;
        $weekly = is_array($schedule) ? self::sanitize_weekly_schedule($schedule) : $avail['weekly'];

        $price_type = (string) get_post_meta($service_id, '_service_price_type', true);
        $fixed_price = (float) get_post_meta($service_id, '_service_price', true);
        $packages = [];
        $raw_pkgs = get_post_meta($service_id, '_service_price_packages', true);
        if ($price_type === 'package' && is_array($raw_pkgs)) {
            foreach ($raw_pkgs as $idx => $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }
                $pkg_price = isset($pkg['price']) ? (float) $pkg['price'] : 0.0;
                $packages[] = [
                    'key'         => (string) $idx,
                    'name'        => wp_strip_all_tags((string) ($pkg['name'] ?? ('Package ' . ((int) $idx + 1)))),
                    'price'       => $is_free ? 0.0 : max(0.0, $pkg_price),
                    'description' => wp_strip_all_tags((string) ($pkg['description'] ?? '')),
                ];
            }
        }
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'NGN';
        return [
            'service_id'       => $service_id,
            'freelancer_id'    => $freelancer_uid,
            'title'            => get_the_title($post),
            'booking_enabled'  => $enabled,
            'is_free'          => $is_free,
            'duration_mins'    => $duration,
            'meeting_method'   => $method,
            'method_label'     => self::METHODS[$method],
            'min_notice_hours' => $min_notice,
            'timezone'         => $tz,
            'requirements'     => (string) get_post_meta($service_id, self::META_REQUIREMENTS, true),
            'weekly'           => $weekly,
            'price_type'       => $price_type ?: 'fixed',
            'fixed_price'      => $is_free ? 0.0 : max(0.0, $fixed_price),
            'packages'         => $packages,
            'currency'         => $currency,
            'buffer_mins'      => $avail['buffer_mins'],
            'overrides'        => $avail['overrides'],
        ];
    }

    public static function save_gig_config($service_id, $freelancer_uid, $input) {
        $service_id = (int) $service_id;
        $post = get_post($service_id);
        if (!$post || $post->post_type !== 'service') {
            return new WP_Error('pob_cb_gig', 'Service listing not found.', ['status' => 404]);
        }
        if ((int) $post->post_author !== (int) $freelancer_uid && !current_user_can('manage_options')) {
            return new WP_Error('pob_cb_owner', 'You do not own this service listing.', ['status' => 403]);
        }
        $enabled = !empty($input['booking_enabled']) ? '1' : '0';
        $is_free = !empty($input['is_free']) ? '1' : '0';
        $duration = max(15, min(480, (int) ($input['duration_mins'] ?? 30)));
        $method = sanitize_key((string) ($input['meeting_method'] ?? 'video_call'));
        if (!isset(self::METHODS[$method])) {
            return new WP_Error('pob_cb_method', 'Select a valid meeting method.', ['status' => 422]);
        }
        $min_notice = max(0, min(168, (int) ($input['min_notice_hours'] ?? 24)));
        $tz = self::valid_tz($input['timezone'] ?? self::DEFAULT_TZ);
        $reqs = sanitize_textarea_field((string) ($input['requirements'] ?? ''));
        $weekly = isset($input['weekly']) ? self::sanitize_weekly_schedule($input['weekly']) : null;

        update_post_meta($service_id, self::META_ENABLED, $enabled);
        update_post_meta($service_id, self::META_IS_FREE, $is_free);
        update_post_meta($service_id, self::META_DURATION, (string) $duration);
        update_post_meta($service_id, self::META_METHOD, $method);
        update_post_meta($service_id, self::META_MIN_NOTICE, (string) $min_notice);
        update_post_meta($service_id, self::META_TIMEZONE, $tz);
        update_post_meta($service_id, self::META_REQUIREMENTS, $reqs);
        if ($weekly !== null) {
            update_post_meta($service_id, self::META_SCHEDULE, wp_json_encode($weekly));
        }

        if (class_exists('POB_Frontend_Sync')) {
            POB_Frontend_Sync::post($service_id);
        }
        return self::get_gig_config($service_id);
    }

    public static function expire_stale_reservations() {
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $now = self::now_utc();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $t WHERE status = 'awaiting_payment' AND reservation_expires_at_utc IS NOT NULL AND reservation_expires_at_utc <= %s",
            $now
        ), ARRAY_A);

        $count = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $updated = $wpdb->update(
                $t,
                ['status' => 'expired', 'updated_at' => $now],
                ['id' => $id, 'status' => 'awaiting_payment']
            );
            if ($updated) {
                $count++;
                self::log_audit($id, 0, 'system', 'reservation_expired', 'awaiting_payment', 'expired', 'Payment reservation window expired.');
                self::notify_parties($row, 'Reservation expired', 'Payment reservation for ' . $row['ref_code'] . ' expired cleanly and the time slot was released.');
                do_action('pob_consultancy_after_status_change', $id, 'awaiting_payment', 'expired', 0);
            }
        }
        return $count;
    }

    public static function has_slot_conflict($freelancer_uid, $start_utc, $end_utc, $exclude_id = 0) {
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $now = self::now_utc();
        $sql = $wpdb->prepare(
            "SELECT COUNT(*) FROM $t
             WHERE freelancer_user_id = %d
               AND id != %d
               AND slot_start_utc IS NOT NULL
               AND slot_end_utc IS NOT NULL
               AND slot_start_utc < %s
               AND slot_end_utc > %s
               AND (
                   (request_type = 'call' AND status = 'accepted')
                   OR (
                       request_type = 'consultancy'
                       AND (
                           status IN ('confirmed', 'completed')
                           OR (status = 'awaiting_payment' AND (reservation_expires_at_utc IS NULL OR reservation_expires_at_utc > %s))
                       )
                   )
               )",
            (int) $freelancer_uid,
            (int) $exclude_id,
            $end_utc,
            $start_utc,
            $now
        );
        return (int) $wpdb->get_var($sql) > 0;
    }

    public static function acquire_slot_lock($freelancer_uid) {
        global $wpdb;
        $name = 'pob_cb_slot_' . (int) $freelancer_uid;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name)) === 1 ? $name : false;
    }

    public static function release_slot_lock($name) {
        if (!$name) {
            return;
        }
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    public static function get_available_slots($freelancer_uid, $service_id = 0, $viewer_tz = '', $days = 14) {
        self::expire_stale_reservations();
        $freelancer_uid = (int) $freelancer_uid;
        $service_id = (int) $service_id;
        $days = max(1, min(30, (int) $days));

        $cfg = $service_id > 0 ? self::get_gig_config($service_id) : null;
        if ($service_id > 0 && (!$cfg || !$cfg['booking_enabled'])) {
            return new WP_Error('pob_cb_not_consultancy', 'This service is not configured for consultancy booking.', ['status' => 422]);
        }
        $avail = self::get_availability($freelancer_uid);
        $host_tz = new DateTimeZone(self::valid_tz($cfg ? $cfg['timezone'] : $avail['timezone']));
        $display_tz = new DateTimeZone(self::valid_tz($viewer_tz ?: ($cfg ? $cfg['timezone'] : self::DEFAULT_TZ)));
        $duration = $cfg ? (int) $cfg['duration_mins'] : 30;
        $notice_hours = $cfg ? (int) $cfg['min_notice_hours'] : (int) $avail['min_notice_hours'];
        $weekly = $cfg ? $cfg['weekly'] : $avail['weekly'];
        $buffer = (int) $avail['buffer_mins'];
        $step_mins = max(15, $duration + $buffer);

        $blocked_dates = [];
        foreach ($avail['overrides'] as $ov) {
            if (!empty($ov['blocked'])) {
                $blocked_dates[$ov['date']] = true;
            }
        }

        $now_utc_dt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $earliest_utc_dt = $now_utc_dt->modify('+' . $notice_hours . ' hours');
        $start_host = $now_utc_dt->setTimezone($host_tz)->setTime(0, 0);

        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $range_end_utc = $start_host->modify('+' . ($days + 2) . ' days')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $busy_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT slot_start_utc, slot_end_utc FROM $t
             WHERE freelancer_user_id = %d
               AND slot_start_utc IS NOT NULL
               AND slot_end_utc IS NOT NULL
               AND slot_end_utc > %s
               AND slot_start_utc < %s
               AND (
                   (request_type = 'call' AND status = 'accepted')
                   OR (
                       request_type = 'consultancy'
                       AND (
                           status IN ('confirmed', 'completed')
                           OR (status = 'awaiting_payment' AND (reservation_expires_at_utc IS NULL OR reservation_expires_at_utc > %s))
                       )
                   )
               )",
            $freelancer_uid,
            $now_utc_dt->format('Y-m-d H:i:s'),
            $range_end_utc,
            $now_utc_dt->format('Y-m-d H:i:s')
        ), ARRAY_A);

        $days_out = [];
        for ($d = 0; $d < $days; $d++) {
            $cur_day = $start_host->modify('+' . $d . ' days');
            $ymd = $cur_day->format('Y-m-d');
            if (isset($blocked_dates[$ymd])) {
                continue;
            }
            $day_key = self::DAY_KEYS[(int) $cur_day->format('w')];
            $windows = $weekly[$day_key] ?? [];
            if (!$windows) {
                continue;
            }
            $slots = [];
            foreach ($windows as $win) {
                [$sh, $sm] = array_map('intval', explode(':', $win['start']));
                [$eh, $em] = array_map('intval', explode(':', $win['end']));
                $cursor = $cur_day->setTime($sh, $sm);
                $win_end = $cur_day->setTime($eh, $em);
                while ($cursor->modify('+' . $duration . ' minutes') <= $win_end) {
                    $slot_end = $cursor->modify('+' . $duration . ' minutes');
                    $s_utc = $cursor->setTimezone(new DateTimeZone('UTC'));
                    $e_utc = $slot_end->setTimezone(new DateTimeZone('UTC'));
                    if ($s_utc >= $earliest_utc_dt) {
                        $s_str = $s_utc->format('Y-m-d H:i:s');
                        $e_str = $e_utc->format('Y-m-d H:i:s');
                        $conflict = false;
                        foreach ($busy_rows as $b) {
                            if ($b['slot_start_utc'] < $e_str && $b['slot_end_utc'] > $s_str) {
                                $conflict = true;
                                break;
                            }
                        }
                        if (!$conflict) {
                            $local_viewer = $s_utc->setTimezone($display_tz);
                            $slots[] = [
                                'date'       => $local_viewer->format('Y-m-d'),
                                'time'       => $local_viewer->format('H:i'),
                                'label'      => $local_viewer->format('g:i A'),
                                'utc_start'  => $s_str,
                                'utc_end'    => $e_str,
                                'host_label' => $cursor->format('g:i A') . ' ' . $host_tz->getName(),
                            ];
                        }
                    }
                    $cursor = $cursor->modify('+' . $step_mins . ' minutes');
                }
            }
            if ($slots) {
                $days_out[] = [
                    'date'  => $ymd,
                    'label' => $cur_day->format('D, j M'),
                    'slots' => $slots,
                ];
            }
        }

        return [
            'freelancer_id'    => $freelancer_uid,
            'service_id'       => $service_id,
            'duration_mins'    => $duration,
            'host_timezone'    => $host_tz->getName(),
            'viewer_timezone'  => $display_tz->getName(),
            'days'             => $days_out,
        ];
    }

    private static function new_ref($prefix) {
        return $prefix . '-' . strtoupper(substr(wp_generate_password(8, false, false), 0, 8));
    }

    public static function log_audit($request_id, $actor_uid, $actor_role, $event_type, $old_status = '', $new_status = '', $note = '', $meta = []) {
        global $wpdb;
        $wpdb->insert(POB_CB_Schema::table('audit'), [
            'request_id'    => (int) $request_id,
            'actor_user_id' => (int) $actor_uid,
            'actor_role'    => sanitize_key($actor_role),
            'event_type'    => sanitize_key($event_type),
            'old_status'    => sanitize_key($old_status),
            'new_status'    => sanitize_key($new_status),
            'note'          => sanitize_textarea_field((string) $note),
            'meta_json'     => $meta ? wp_json_encode($meta) : null,
            'created_at'    => self::now_utc(),
        ]);
    }

    public static function create_call_request($customer_uid, $input) {
        $customer_uid = (int) $customer_uid;
        if (!$customer_uid || !get_userdata($customer_uid)) {
            return new WP_Error('pob_cb_auth', 'Please sign in to request a call.', ['status' => 401]);
        }
        if (!empty($input['website'])) {
            return new WP_Error('pob_cb_spam', 'Unable to submit call request.', ['status' => 400]);
        }

        $target_id = absint($input['freelancer_user_id'] ?? 0);
        $service_id = absint($input['service_id'] ?? 0);
        $listing_id = absint($input['listing_id'] ?? 0);
        if (!$target_id && $service_id) {
            $target_id = (int) get_post_field('post_author', $service_id);
        } elseif (!$target_id && $listing_id) {
            $target_id = (int) get_post_field('post_author', $listing_id);
        }
        if (!$target_id || !get_userdata($target_id)) {
            return new WP_Error('pob_cb_target', 'Freelancer account not found.', ['status' => 404]);
        }
        if ($target_id === $customer_uid) {
            return new WP_Error('pob_cb_self', 'You cannot request a call with your own account.', ['status' => 422]);
        }

        $avail = self::get_availability($target_id);
        if (empty($avail['calls_enabled'])) {
            return new WP_Error('pob_cb_calls_off', 'This freelancer is not currently accepting call requests.', ['status' => 403]);
        }

        // Spam prevention: 30s cooldown, max 5 open requests to same freelancer, max 15/24h per user
        $cool_key = 'pob_cb_cool_' . $customer_uid;
        if (get_transient($cool_key)) {
            return new WP_Error('pob_cb_rate', 'Please wait a moment before sending another call request.', ['status' => 429]);
        }
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $open_pair = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $t WHERE request_type = 'call' AND customer_user_id = %d AND freelancer_user_id = %d AND status IN ('pending','reschedule_proposed')",
            $customer_uid,
            $target_id
        ));
        if ($open_pair >= 5) {
            return new WP_Error('pob_cb_limit', 'You already have pending call requests with this freelancer.', ['status' => 429]);
        }
        $daily_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $t WHERE request_type = 'call' AND customer_user_id = %d AND created_at >= %s",
            $customer_uid,
            gmdate('Y-m-d H:i:s', time() - 86400)
        ));
        if ($daily_count >= 15) {
            return new WP_Error('pob_cb_daily_limit', 'Daily call request limit reached. Please try again tomorrow.', ['status' => 429]);
        }

        $purpose = sanitize_text_field((string) ($input['purpose'] ?? ''));
        $requirements = sanitize_textarea_field((string) ($input['requirements'] ?? ''));
        $method = sanitize_key((string) ($input['comm_method'] ?? 'video_call'));
        if (!isset(self::METHODS[$method])) {
            return new WP_Error('pob_cb_method', 'Select a preferred communication method.', ['status' => 422]);
        }
        if (mb_strlen(trim($purpose)) < 5 || mb_strlen($purpose) > 240) {
            return new WP_Error('pob_cb_purpose', 'Enter a short call purpose (5 to 240 characters).', ['status' => 422]);
        }
        if (mb_strlen(trim($requirements)) < 10 || mb_strlen($requirements) > 4000) {
            return new WP_Error('pob_cb_req', 'Describe your project or call requirements (at least 10 characters).', ['status' => 422]);
        }

        $tz = self::valid_tz($input['timezone'] ?? self::get_user_timezone($customer_uid));
        $date = sanitize_text_field((string) ($input['preferred_date'] ?? ''));
        $time = sanitize_text_field((string) ($input['preferred_time'] ?? ''));
        $start_dt = self::parse_local_datetime_to_utc($date, $time, $tz);
        if (!$start_dt || $start_dt->getTimestamp() <= time() + 300) {
            return new WP_Error('pob_cb_slot', 'Choose a future date and time in your time zone.', ['status' => 422]);
        }
        $duration = max(15, min(120, (int) ($input['duration_mins'] ?? 30)));
        $end_dt = $start_dt->modify('+' . $duration . ' minutes');
        $contact_note = sanitize_textarea_field((string) ($input['contact_note'] ?? ''));

        $now = self::now_utc();
        $ref = self::new_ref('POB-CALL');
        $inserted = $wpdb->insert($t, [
            'ref_code'               => $ref,
            'request_type'           => 'call',
            'customer_user_id'       => $customer_uid,
            'freelancer_user_id'     => $target_id,
            'service_id'             => $service_id,
            'purpose'                => $purpose,
            'requirements'           => $requirements,
            'comm_method'            => $method,
            'timezone'               => $tz,
            'slot_start_utc'         => $start_dt->format('Y-m-d H:i:s'),
            'slot_end_utc'           => $end_dt->format('Y-m-d H:i:s'),
            'duration_mins'          => $duration,
            'status'                 => 'pending',
            'customer_contact_note'  => $contact_note,
            'created_at'             => $now,
            'updated_at'             => $now,
        ]);
        if (!$inserted) {
            return new WP_Error('pob_cb_db', 'Could not save call request.', ['status' => 500]);
        }
        $id = (int) $wpdb->insert_id;
        set_transient($cool_key, 1, 30);

        // Optional linked message thread for seamless follow-up chat
        $thread_id = self::send_thread_message(
            $customer_uid,
            $target_id,
            'Call Request ' . $ref . ': ' . $purpose,
            "Call request submitted (" . $ref . ").\nPurpose: " . $purpose . "\nMethod: " . self::METHODS[$method] . "\nNotes: " . $requirements
        );
        if ($thread_id > 0) {
            $wpdb->update($t, ['message_thread_id' => $thread_id], ['id' => $id]);
        }

        self::log_audit($id, $customer_uid, 'customer', 'call_requested', '', 'pending', $purpose);
        self::notify_user($target_id, 'freelancer', $id, 'New call request', get_the_author_meta('display_name', $customer_uid) . ' requested a call (' . $ref . '): ' . $purpose);
        do_action('pob_consultancy_after_status_change', $id, '', 'pending', $customer_uid);

        return self::format_request($id, $customer_uid);
    }

    public static function create_consultancy_booking($customer_uid, $input) {
        self::expire_stale_reservations();
        $customer_uid = (int) $customer_uid;
        if (!$customer_uid || !get_userdata($customer_uid)) {
            return new WP_Error('pob_cb_auth', 'Please sign in to book a consultation.', ['status' => 401]);
        }
        $service_id = absint($input['service_id'] ?? 0);
        $cfg = self::get_gig_config($service_id);
        if (!$cfg || get_post_status($service_id) !== 'publish' || !$cfg['booking_enabled']) {
            return new WP_Error('pob_cb_service', 'Consultancy booking is not enabled on this service.', ['status' => 422]);
        }
        $freelancer_uid = (int) $cfg['freelancer_id'];
        if ($freelancer_uid === $customer_uid) {
            return new WP_Error('pob_cb_self', 'You cannot book your own consultancy gig.', ['status' => 422]);
        }

        // Determine pricing & package
        $package_key = sanitize_text_field((string) ($input['package_key'] ?? ''));
        $package_label = '';
        $price = 0.0;
        if ($cfg['is_free']) {
            $price = 0.0;
            $package_key = $package_key ?: 'free';
            $package_label = 'Free Introductory Consultation';
        } elseif ($cfg['price_type'] === 'package' && !empty($cfg['packages'])) {
            $found = null;
            foreach ($cfg['packages'] as $pkg) {
                if ((string) $pkg['key'] === (string) $package_key) {
                    $found = $pkg;
                    break;
                }
            }
            if (!$found) {
                return new WP_Error('pob_cb_pkg', 'Select a valid consultancy package tier.', ['status' => 422]);
            }
            $price = (float) $found['price'];
            $package_label = $found['name'];
        } else {
            $package_key = 'fixed';
            $package_label = 'Consultation Session';
            $price = (float) $cfg['fixed_price'];
        }

        $amount_cents = (int) round(max(0.0, $price) * 100);
        if ($amount_cents > 0 && class_exists('WP_Freeio_User') && !WP_Freeio_User::is_employer($customer_uid)) {
            return new WP_Error('pob_cb_employer_required', 'Paid consultancy purchases require an Employer account. Switch to an Employer account or send a Request a Call instead.', ['status' => 403]);
        }

        $topic = sanitize_textarea_field((string) ($input['requirements'] ?? ''));
        if (mb_strlen(trim($topic)) < 10 || mb_strlen($topic) > 5000) {
            return new WP_Error('pob_cb_topic', 'Describe what you want to discuss (at least 10 characters).', ['status' => 422]);
        }

        $tz = self::valid_tz($input['timezone'] ?? self::get_user_timezone($customer_uid));
        $start_utc_input = sanitize_text_field((string) ($input['utc_start'] ?? ''));
        if ($start_utc_input !== '') {
            $start_dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start_utc_input, new DateTimeZone('UTC'));
        } else {
            $date = sanitize_text_field((string) ($input['preferred_date'] ?? ''));
            $time = sanitize_text_field((string) ($input['preferred_time'] ?? ''));
            $start_dt = self::parse_local_datetime_to_utc($date, $time, $tz);
        }
        if (!$start_dt || $start_dt->getTimestamp() < time() + ((int) $cfg['min_notice_hours'] * 3600) - 60) {
            return new WP_Error('pob_cb_notice', 'Choose an available slot honoring the minimum booking notice (' . (int) $cfg['min_notice_hours'] . 'h).', ['status' => 422]);
        }
        $end_dt = $start_dt->modify('+' . (int) $cfg['duration_mins'] . ' minutes');
        $start_utc = $start_dt->format('Y-m-d H:i:s');
        $end_utc = $end_dt->format('Y-m-d H:i:s');

        $lock = self::acquire_slot_lock($freelancer_uid);
        if (!$lock) {
            return new WP_Error('pob_cb_lock', 'Another booking is being processed for this consultant. Please retry.', ['status' => 409]);
        }
        try {
            if (self::has_slot_conflict($freelancer_uid, $start_utc, $end_utc, 0)) {
                return new WP_Error('pob_cb_conflict', 'That appointment time is no longer available. Please pick another open slot.', ['status' => 409]);
            }
            global $wpdb;
            $t = POB_CB_Schema::table('requests');
            $now = self::now_utc();
            $ref = self::new_ref('POB-CON');
            $method = sanitize_key((string) ($input['comm_method'] ?? $cfg['meeting_method']));
            if (!isset(self::METHODS[$method])) {
                $method = $cfg['meeting_method'];
            }
            $contact_note = sanitize_textarea_field((string) ($input['contact_note'] ?? ''));

            $ok = $wpdb->insert($t, [
                'ref_code'               => $ref,
                'request_type'           => 'consultancy',
                'customer_user_id'       => $customer_uid,
                'freelancer_user_id'     => $freelancer_uid,
                'service_id'             => $service_id,
                'package_key'            => $package_key,
                'package_label'          => $package_label,
                'amount_cents'           => $amount_cents,
                'currency'               => $cfg['currency'],
                'purpose'                => $cfg['title'],
                'requirements'           => $topic,
                'comm_method'            => $method,
                'timezone'               => $tz,
                'slot_start_utc'         => $start_utc,
                'slot_end_utc'           => $end_utc,
                'duration_mins'          => (int) $cfg['duration_mins'],
                'status'                 => 'pending_consultant',
                'customer_contact_note'  => $contact_note,
                'created_at'             => $now,
                'updated_at'             => $now,
            ]);
            if (!$ok) {
                return new WP_Error('pob_cb_db', 'Could not create consultancy booking.', ['status' => 500]);
            }
            $id = (int) $wpdb->insert_id;

            self::log_audit($id, $customer_uid, 'customer', 'consultancy_requested', '', 'pending_consultant', $package_label);
            self::notify_user($freelancer_uid, 'freelancer', $id, 'New consultancy booking request', get_the_author_meta('display_name', $customer_uid) . ' requested "' . $cfg['title'] . '" (' . $ref . ').');
            do_action('pob_consultancy_after_status_change', $id, '', 'pending_consultant', $customer_uid);

            return self::format_request($id, $customer_uid);
        } finally {
            self::release_slot_lock($lock);
        }
    }

    public static function transition_request($request_id, $actor_uid, $action, $input = []) {
        self::expire_stale_reservations();
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $request_id), ARRAY_A);
        if (!$row) {
            return new WP_Error('pob_cb_404', 'Request or booking not found.', ['status' => 404]);
        }
        $cust_uid = (int) $row['customer_user_id'];
        $free_uid = (int) $row['freelancer_user_id'];
        $is_admin = user_can($actor_uid, 'manage_options');
        if ($actor_uid !== $cust_uid && $actor_uid !== $free_uid && !$is_admin) {
            return new WP_Error('pob_cb_403', 'You cannot access this appointment.', ['status' => 403]);
        }
        $actor_role = $actor_uid === $free_uid ? 'freelancer' : ($actor_uid === $cust_uid ? 'customer' : 'admin');
        $old = (string) $row['status'];
        $is_call = $row['request_type'] === 'call';
        $now = self::now_utc();

        if ($action === 'update_contact_note') {
            $note = sanitize_textarea_field((string) ($input['contact_note'] ?? ''));
            $col = $actor_uid === $free_uid ? 'freelancer_contact_note' : 'customer_contact_note';
            $wpdb->update($t, [$col => $note, 'updated_at' => $now], ['id' => (int) $row['id']]);
            self::log_audit($row['id'], $actor_uid, $actor_role, 'contact_note_updated', $old, $old, 'Private contact/meeting details updated.');
            return self::format_request($row['id'], $actor_uid);
        }

        if ($action === 'send_thread_reply') {
            $msg = sanitize_textarea_field((string) ($input['message'] ?? ''));
            if (mb_strlen(trim($msg)) < 2 || mb_strlen($msg) > 5000) {
                return new WP_Error('pob_cb_msg', 'Enter a message before sending.', ['status' => 422]);
            }
            $other = $actor_uid === $free_uid ? $cust_uid : $free_uid;
            $tid = self::send_thread_message($actor_uid, $other, 'Booking ' . $row['ref_code'], $msg, (int) $row['message_thread_id']);
            if ($tid > 0 && (int) $row['message_thread_id'] !== $tid) {
                $wpdb->update($t, ['message_thread_id' => $tid, 'updated_at' => $now], ['id' => (int) $row['id']]);
            }
            self::log_audit($row['id'], $actor_uid, $actor_role, 'thread_message_sent', $old, $old, 'Sent message in existing thread.');
            return self::format_request($row['id'], $actor_uid);
        }

        $lock = self::acquire_slot_lock($free_uid);
        if (!$lock) {
            return new WP_Error('pob_cb_lock', 'Another update is in progress for this schedule. Please retry.', ['status' => 409]);
        }
        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $request_id), ARRAY_A);
            $old = (string) $row['status'];

            if ($action === 'accept') {
                if ($actor_uid !== $free_uid) {
                    return new WP_Error('pob_cb_403', 'Only the freelancer can accept this request.', ['status' => 403]);
                }
                if (($is_call && $old !== 'pending') || (!$is_call && $old !== 'pending_consultant')) {
                    return new WP_Error('pob_cb_state', 'This request is no longer awaiting initial acceptance.', ['status' => 422]);
                }
                if (self::has_slot_conflict($free_uid, $row['slot_start_utc'], $row['slot_end_utc'], $row['id'])) {
                    return new WP_Error('pob_cb_conflict', 'This time slot now conflicts with another confirmed or held booking. Propose another time instead.', ['status' => 409]);
                }
                $updates = ['updated_at' => $now];
                if (!empty($input['contact_note'])) {
                    $updates['freelancer_contact_note'] = sanitize_textarea_field((string) $input['contact_note']);
                }
                if ($is_call) {
                    $new_status = 'accepted';
                } elseif ((int) $row['amount_cents'] === 0) {
                    $new_status = 'confirmed';
                } else {
                    $new_status = 'awaiting_payment';
                    $updates['reservation_expires_at_utc'] = gmdate('Y-m-d H:i:s', time() + (self::reservation_expiry_minutes() * 60));
                }
                $updates['status'] = $new_status;
                $wpdb->update($t, $updates, ['id' => (int) $row['id']]);
                self::log_audit($row['id'], $actor_uid, 'freelancer', 'accepted', $old, $new_status, (string) ($input['note'] ?? ''));

                $msg = $new_status === 'awaiting_payment'
                    ? 'Your consultancy slot (' . $row['ref_code'] . ') was approved. Complete checkout within ' . self::reservation_expiry_minutes() . ' minutes to confirm your booking.'
                    : 'Your ' . ($is_call ? 'call request' : 'free consultation') . ' (' . $row['ref_code'] . ') has been confirmed.';
                self::notify_user($cust_uid, 'employer', $row['id'], 'Appointment update: ' . $row['ref_code'], $msg);
                if ($new_status === 'confirmed') {
                    do_action('pob_consultancy_booking_confirmed', (int) $row['id'], $row);
                }
                do_action('pob_consultancy_after_status_change', (int) $row['id'], $old, $new_status, $actor_uid);
            } elseif ($action === 'decline') {
                if ($actor_uid !== $free_uid) {
                    return new WP_Error('pob_cb_403', 'Only the freelancer can decline this request.', ['status' => 403]);
                }
                if (in_array($old, ['completed', 'cancelled', 'declined'], true)) {
                    return new WP_Error('pob_cb_state', 'This request is already closed.', ['status' => 422]);
                }
                $reason = sanitize_textarea_field((string) ($input['reason'] ?? 'Declined by freelancer.'));
                $wpdb->update($t, ['status' => 'declined', 'cancellation_reason' => $reason, 'updated_at' => $now], ['id' => (int) $row['id']]);
                self::log_audit($row['id'], $actor_uid, 'freelancer', 'declined', $old, 'declined', $reason);
                self::notify_user($cust_uid, 'employer', $row['id'], 'Request declined: ' . $row['ref_code'], $reason);
                do_action('pob_consultancy_after_status_change', (int) $row['id'], $old, 'declined', $actor_uid);
            } elseif ($action === 'propose_reschedule') {
                if (in_array($old, ['completed', 'cancelled', 'declined', 'expired', 'late_payment_conflict'], true)) {
                    return new WP_Error('pob_cb_state', 'This appointment cannot be rescheduled in its current state.', ['status' => 422]);
                }
                $tz = self::valid_tz($input['timezone'] ?? self::get_user_timezone($actor_uid));
                $utc_in = sanitize_text_field((string) ($input['utc_start'] ?? ''));
                if ($utc_in !== '') {
                    $new_start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc_in, new DateTimeZone('UTC'));
                } else {
                    $new_start = self::parse_local_datetime_to_utc((string) ($input['proposed_date'] ?? ''), (string) ($input['proposed_time'] ?? ''), $tz);
                }
                if (!$new_start || $new_start->getTimestamp() <= time() + 300) {
                    return new WP_Error('pob_cb_slot', 'Choose a valid future date and time.', ['status' => 422]);
                }
                $new_end = $new_start->modify('+' . (int) $row['duration_mins'] . ' minutes');
                $ns = $new_start->format('Y-m-d H:i:s');
                $ne = $new_end->format('Y-m-d H:i:s');
                if (self::has_slot_conflict($free_uid, $ns, $ne, $row['id'])) {
                    return new WP_Error('pob_cb_conflict', 'The proposed time overlaps an existing booking.', ['status' => 409]);
                }
                $wpdb->update($t, [
                    'proposed_slot_start_utc' => $ns,
                    'proposed_slot_end_utc'   => $ne,
                    'proposed_by_user_id'     => $actor_uid,
                    'status'                  => 'reschedule_proposed',
                    'updated_at'              => $now,
                ], ['id' => (int) $row['id']]);
                $note = sanitize_textarea_field((string) ($input['note'] ?? 'Proposed new date/time.'));
                self::log_audit($row['id'], $actor_uid, $actor_role, 'reschedule_proposed', $old, 'reschedule_proposed', $note, ['start' => $ns, 'end' => $ne]);
                $other = $actor_uid === $free_uid ? $cust_uid : $free_uid;
                $other_role = $actor_uid === $free_uid ? 'employer' : 'freelancer';
                self::notify_user($other, $other_role, $row['id'], 'New time proposed: ' . $row['ref_code'], 'A new time was proposed for ' . $row['ref_code'] . '. Review it in Calls & Consultations.');
                do_action('pob_consultancy_after_status_change', (int) $row['id'], $old, 'reschedule_proposed', $actor_uid);
            } elseif ($action === 'accept_reschedule') {
                if ($old !== 'reschedule_proposed' || empty($row['proposed_slot_start_utc'])) {
                    return new WP_Error('pob_cb_state', 'No reschedule proposal is pending.', ['status' => 422]);
                }
                if ((int) $row['proposed_by_user_id'] === $actor_uid && !$is_admin) {
                    return new WP_Error('pob_cb_403', 'The other participant must confirm your proposed reschedule.', ['status' => 403]);
                }
                if (self::has_slot_conflict($free_uid, $row['proposed_slot_start_utc'], $row['proposed_slot_end_utc'], $row['id'])) {
                    return new WP_Error('pob_cb_conflict', 'The proposed time was taken by another booking. Please propose another slot.', ['status' => 409]);
                }
                $updates = [
                    'slot_start_utc'          => $row['proposed_slot_start_utc'],
                    'slot_end_utc'            => $row['proposed_slot_end_utc'],
                    'proposed_slot_start_utc' => null,
                    'proposed_slot_end_utc'   => null,
                    'proposed_by_user_id'     => 0,
                    'updated_at'              => $now,
                ];
                if ($is_call) {
                    $new_status = 'accepted';
                } elseif ((int) $row['amount_cents'] === 0 || (int) $row['service_order_id'] > 0) {
                    $new_status = 'confirmed';
                } else {
                    $new_status = 'awaiting_payment';
                    $updates['reservation_expires_at_utc'] = gmdate('Y-m-d H:i:s', time() + (self::reservation_expiry_minutes() * 60));
                }
                $updates['status'] = $new_status;
                $wpdb->update($t, $updates, ['id' => (int) $row['id']]);
                self::log_audit($row['id'], $actor_uid, $actor_role, 'reschedule_accepted', $old, $new_status, 'Rescheduled time accepted.');
                $other = $actor_uid === $free_uid ? $cust_uid : $free_uid;
                $other_role = $actor_uid === $free_uid ? 'employer' : 'freelancer';
                self::notify_user($other, $other_role, $row['id'], 'Reschedule confirmed: ' . $row['ref_code'], 'Updated appointment time agreed for ' . $row['ref_code'] . '.');
                if ($new_status === 'confirmed') {
                    do_action('pob_consultancy_booking_confirmed', (int) $row['id'], $row);
                }
                do_action('pob_consultancy_after_status_change', (int) $row['id'], $old, $new_status, $actor_uid);
            } elseif ($action === 'cancel') {
                if (in_array($old, ['completed', 'cancelled', 'declined'], true)) {
                    return new WP_Error('pob_cb_state', 'This item is already closed.', ['status' => 422]);
                }
                $reason = sanitize_textarea_field((string) ($input['reason'] ?? 'Cancelled by ' . $actor_role . '.'));
                $wpdb->update($t, ['status' => 'cancelled', 'cancellation_reason' => $reason, 'updated_at' => $now], ['id' => (int) $row['id']]);
                self::log_audit($row['id'], $actor_uid, $actor_role, 'cancelled', $old, 'cancelled', $reason);
                $other = $actor_uid === $free_uid ? $cust_uid : $free_uid;
                $other_role = $actor_uid === $free_uid ? 'employer' : 'freelancer';
                self::notify_user($other, $other_role, $row['id'], 'Appointment cancelled: ' . $row['ref_code'], $reason);
                do_action('pob_consultancy_after_status_change', (int) $row['id'], $old, 'cancelled', $actor_uid);
            } elseif ($action === 'complete') {
                if (!in_array($old, ['accepted', 'confirmed'], true)) {
                    return new WP_Error('pob_cb_state', 'Only accepted or confirmed appointments can be marked completed.', ['status' => 422]);
                }
                $wpdb->update($t, ['status' => 'completed', 'updated_at' => $now], ['id' => (int) $row['id']]);
                self::log_audit($row['id'], $actor_uid, $actor_role, 'completed', $old, 'completed', 'Marked as completed.');
                $other = $actor_uid === $free_uid ? $cust_uid : $free_uid;
                $other_role = $actor_uid === $free_uid ? 'employer' : 'freelancer';
                self::notify_user($other, $other_role, $row['id'], 'Session completed: ' . $row['ref_code'], 'Marked as completed.');
                do_action('pob_consultancy_after_status_change', (int) $row['id'], $old, 'completed', $actor_uid);
            } else {
                return new WP_Error('pob_cb_action', 'Unknown booking action.', ['status' => 422]);
            }
            return self::format_request($row['id'], $actor_uid);
        } finally {
            self::release_slot_lock($lock);
        }
    }

    public static function format_request($row_or_id, $viewer_uid = 0) {
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = is_array($row_or_id) ? $row_or_id : $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $row_or_id), ARRAY_A);
        if (!$row) {
            return null;
        }
        $viewer_uid = (int) $viewer_uid;
        $tz = self::get_user_timezone($viewer_uid ?: (int) $row['customer_user_id']);
        $cust = get_userdata((int) $row['customer_user_id']);
        $free = get_userdata((int) $row['freelancer_user_id']);
        $is_participant = $viewer_uid === (int) $row['customer_user_id'] || $viewer_uid === (int) $row['freelancer_user_id'] || user_can($viewer_uid, 'manage_options');

        $out = [
            'id'                        => (int) $row['id'],
            'ref_code'                  => $row['ref_code'],
            'request_type'              => $row['request_type'],
            'customer_user_id'          => (int) $row['customer_user_id'],
            'customer_name'             => $cust ? $cust->display_name : 'Customer #' . $row['customer_user_id'],
            'freelancer_user_id'        => (int) $row['freelancer_user_id'],
            'freelancer_name'           => $free ? $free->display_name : 'Freelancer #' . $row['freelancer_user_id'],
            'service_id'                => (int) $row['service_id'],
            'service_title'             => $row['service_id'] ? get_the_title((int) $row['service_id']) : '',
            'package_key'               => $row['package_key'],
            'package_label'             => $row['package_label'],
            'amount'                    => ((float) $row['amount_cents']) / 100,
            'amount_cents'              => (int) $row['amount_cents'],
            'currency'                  => $row['currency'],
            'purpose'                   => $row['purpose'],
            'requirements'              => $is_participant ? $row['requirements'] : '',
            'comm_method'               => $row['comm_method'],
            'comm_method_label'         => self::METHODS[$row['comm_method']] ?? $row['comm_method'],
            'duration_mins'             => (int) $row['duration_mins'],
            'slot'                      => self::format_utc_for_tz($row['slot_start_utc'], $tz),
            'slot_end'                  => self::format_utc_for_tz($row['slot_end_utc'], $tz),
            'proposed_slot'             => self::format_utc_for_tz($row['proposed_slot_start_utc'], $tz),
            'proposed_by_user_id'       => (int) $row['proposed_by_user_id'],
            'status'                    => $row['status'],
            'reservation_expires_at'    => self::format_utc_for_tz($row['reservation_expires_at_utc'], $tz),
            'wc_order_id'               => (int) $row['wc_order_id'],
            'service_order_id'          => (int) $row['service_order_id'],
            'message_thread_id'         => (int) $row['message_thread_id'],
            'customer_contact_note'     => $is_participant ? (string) $row['customer_contact_note'] : '',
            'freelancer_contact_note'   => $is_participant ? (string) $row['freelancer_contact_note'] : '',
            'cancellation_reason'       => (string) $row['cancellation_reason'],
            'late_payment_flag'         => !empty($row['late_payment_flag']),
            'created_at'                => self::format_utc_for_tz($row['created_at'], $tz),
            'updated_at'                => self::format_utc_for_tz($row['updated_at'], $tz),
        ];
        if (user_can($viewer_uid, 'manage_options')) {
            $out['admin_note'] = (string) $row['admin_note'];
        }
        return $out;
    }

    public static function send_thread_message($sender_uid, $recipient_uid, $subject, $body, $thread_id = 0) {
        if (!post_type_exists('private_message')) {
            return 0;
        }
        $sender_uid = (int) $sender_uid;
        $recipient_uid = (int) $recipient_uid;
        $thread_id = (int) $thread_id;

        if ($thread_id > 0) {
            $parent = get_post($thread_id);
            if ($parent && $parent->post_type === 'private_message') {
                $reply_id = wp_insert_post([
                    'post_title'   => 'RE: ' . $parent->post_title,
                    'post_type'    => 'private_message',
                    'post_content' => wp_kses_post($body),
                    'post_status'  => 'publish',
                    'post_parent'  => $thread_id,
                    'post_author'  => $sender_uid,
                ]);
                if (!is_wp_error($reply_id) && $reply_id) {
                    delete_post_meta($thread_id, '_read_' . $recipient_uid);
                    return $thread_id;
                }
            }
        }
        $pid = wp_insert_post([
            'post_title'   => sanitize_text_field($subject),
            'post_type'    => 'private_message',
            'post_content' => wp_kses_post($body),
            'post_status'  => 'publish',
            'post_author'  => $sender_uid,
        ]);
        if (!is_wp_error($pid) && $pid) {
            update_post_meta($pid, '_recipient', $recipient_uid);
            update_post_meta($pid, '_read_' . $sender_uid, 'yes');
            return (int) $pid;
        }
        return 0;
    }

    public static function notify_user($user_id, $post_type, $request_id, $title, $message) {
        if (!class_exists('WP_Freeio_User_Notification') || !class_exists('WP_Freeio_User')) {
            return;
        }
        $user_id = (int) $user_id;
        $user_post_id = $post_type === 'employer'
            ? WP_Freeio_User::get_employer_by_user_id($user_id)
            : WP_Freeio_User::get_freelancer_by_user_id($user_id);
        if (!$user_post_id) {
            return;
        }
        WP_Freeio_User_Notification::add_notification([
            'post_type'    => $post_type,
            'user_post_id' => $user_post_id,
            'type'         => 'pob_consultancy',
            'request_id'   => (int) $request_id,
            'pob_title'    => sanitize_text_field($title),
            'pob_message'  => sanitize_text_field($message),
            'pob_hash'     => '#consultations/' . (int) $request_id,
        ]);
    }

    public static function notify_parties($row, $title, $message) {
        self::notify_user((int) $row['customer_user_id'], 'employer', (int) $row['id'], $title, $message);
        self::notify_user((int) $row['freelancer_user_id'], 'freelancer', (int) $row['id'], $title, $message);
    }

    public static function format_notification_filter($html, $args) {
        if (!is_array($args) || ($args['type'] ?? '') !== 'pob_consultancy') {
            return $html;
        }
        $title = esc_html((string) ($args['pob_title'] ?? 'Consultations update'));
        $msg = esc_html((string) ($args['pob_message'] ?? ''));
        $hash = sanitize_text_field((string) ($args['pob_hash'] ?? '#consultations'));
        if (!str_starts_with($hash, '#')) {
            $hash = '#consultations';
        }
        $url = esc_url(home_url('/pob-workspace/' . $hash));
        return '<div class="pob-hub-notify"><strong>' . $title . '</strong>: ' . $msg . ' <a href="' . $url . '">Open Consultations</a></div>';
    }

    /**
     * Modular performance summary for future Community Partner & AI QA plugins.
     */
    public static function get_freelancer_metrics($freelancer_user_id) {
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $fid = (int) $freelancer_user_id;
        $counts = $wpdb->get_results($wpdb->prepare(
            "SELECT request_type, status, COUNT(*) AS cnt FROM $t WHERE freelancer_user_id = %d GROUP BY request_type, status",
            $fid
        ), ARRAY_A);
        $metrics = [
            'freelancer_user_id'          => $fid,
            'total_calls'                 => 0,
            'accepted_calls'              => 0,
            'completed_calls'             => 0,
            'total_consultations'         => 0,
            'confirmed_consultations'     => 0,
            'completed_consultations'     => 0,
            'declined_requests'           => 0,
            'late_payment_conflicts'      => 0,
        ];
        foreach ($counts as $c) {
            $cnt = (int) $c['cnt'];
            if ($c['request_type'] === 'call') {
                $metrics['total_calls'] += $cnt;
                if ($c['status'] === 'accepted') $metrics['accepted_calls'] += $cnt;
                if ($c['status'] === 'completed') $metrics['completed_calls'] += $cnt;
            } else {
                $metrics['total_consultations'] += $cnt;
                if ($c['status'] === 'confirmed') $metrics['confirmed_consultations'] += $cnt;
                if ($c['status'] === 'completed') $metrics['completed_consultations'] += $cnt;
            }
            if ($c['status'] === 'declined') $metrics['declined_requests'] += $cnt;
            if ($c['status'] === 'late_payment_conflict') $metrics['late_payment_conflicts'] += $cnt;
        }
        return apply_filters('pob_consultancy_metrics', $metrics, $fid);
    }
}
