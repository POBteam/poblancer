<?php
defined('ABSPATH') || exit;

final class POB_EC_Core {
    const META_EXCLUSIVE        = '_pob_exclusive_freelancer';
    const META_EXCLUSIVE_AT     = '_pob_exclusive_granted_at';
    const META_TRAINING_ORIGIN  = '_pob_training_origin';
    const META_PORTFOLIO_TOUCH  = '_pob_ec_portfolio_updated_at';

    const TYPE_POB_TRAINED  = 'POB Internally Trained Freelancer - Trained and reviewed under POB standards.';
    const TYPE_POB_EXP      = 'POB Experienced Freelancer - Experienced professional working under POB quality standards.';
    const TYPE_RISING       = 'Rising Talent Freelancer - Newer freelancer building experience and visibility.';
    const TYPE_INDEPENDENT  = 'Independent Freelancer - Works independently under their own profile and reputation.';

    const VALID_TIERS = [
        'POB Internally Trained Freelancer' => self::TYPE_POB_TRAINED,
        'POB Experienced Freelancer'        => self::TYPE_POB_EXP,
        'Rising Talent Freelancer'          => self::TYPE_RISING,
        'Independent Freelancer'            => self::TYPE_INDEPENDENT,
    ];

    public static function boot() {
        add_action('user_register', [__CLASS__, 'prepare_invite_category_on_register'], 5, 1);
        add_action('user_register', [__CLASS__, 'on_user_register_claim_invite'], 25, 1);
        add_action('save_post_freelancer', [__CLASS__, 'on_freelancer_profile_updated'], 30, 3);
        add_action('wp_freeio_after_save_service_order', [__CLASS__, 'on_activity_touch'], 20, 1);
        add_action('comment_post', [__CLASS__, 'on_review_activity'], 20, 2);
    }

    public static function now_utc() {
        return gmdate('Y-m-d H:i:s');
    }

    public static function frontend_origin() {
        if (function_exists('pob_next_frontend_url')) {
            return rtrim(pob_next_frontend_url(), '/');
        }
        $opt = trim((string) get_option('pob_frontend_origin', ''));
        return $opt ? rtrim($opt, '/') : 'https://pob.com.ng';
    }

    public static function is_exclusive($user_id) {
        return get_user_meta((int) $user_id, self::META_EXCLUSIVE, true) === '1';
    }

    public static function can_access_ai_endpoints($user_id = 0) {
        $uid = $user_id ? (int) $user_id : get_current_user_id();
        if (!$uid) {
            return false;
        }
        if (user_can($uid, 'manage_options') || user_can($uid, POB_EC_Schema::AI_CAP)) {
            return true;
        }
        $u = get_userdata($uid);
        return $u && strtolower((string) $u->user_email) === 'ai@pob.com.ng';
    }

    public static function clean_freelancer_tier($raw) {
        $txt = wp_strip_all_tags((string) $raw);
        $parts = explode(' - ', $txt);
        return trim((string) ($parts[0] ?? ''));
    }

    public static function get_freelancer_tier($user_id, $post_id = 0) {
        $user_id = (int) $user_id;
        if (!$post_id && class_exists('WP_Freeio_User')) {
            $post_id = (int) WP_Freeio_User::get_freelancer_by_user_id($user_id);
        }
        $raw = $post_id ? (string) get_post_meta($post_id, '_freelancer_freelancer_type', true) : '';
        if ($raw === '') {
            $raw = (string) get_user_meta($user_id, '_freelancer_freelancer_type', true);
        }
        $clean = self::clean_freelancer_tier($raw);
        if ($clean === '') {
            $clean = trim((string) get_user_meta($user_id, '_pob_clean_freelancer_type', true));
        }
        return ['raw' => $raw, 'clean' => $clean ?: 'Independent Freelancer', 'post_id' => $post_id];
    }

    public static function log_audit($entity_type, $entity_id, $actor_uid, $actor_role, $action, $old = '', $new = '', $note = '', $meta = []) {
        global $wpdb;
        $wpdb->insert(POB_EC_Schema::table('audit'), [
            'entity_type'   => sanitize_key($entity_type),
            'entity_id'     => (int) $entity_id,
            'actor_user_id' => (int) $actor_uid,
            'actor_role'    => sanitize_key($actor_role),
            'action'        => sanitize_key($action),
            'old_value'     => mb_substr(sanitize_text_field((string) $old), 0, 250),
            'new_value'     => mb_substr(sanitize_text_field((string) $new), 0, 250),
            'note'          => sanitize_textarea_field((string) $note),
            'meta_json'     => $meta ? wp_json_encode($meta) : null,
            'created_at'    => self::now_utc(),
        ]);
    }

    public static function set_exclusive_status($target_user_id, $grant, $admin_uid, $note = '') {
        if (!user_can($admin_uid, 'manage_options')) {
            return new WP_Error('pob_ec_403', 'Only authorized POB administrators can change Exclusive Freelancer status.', ['status' => 403]);
        }
        $target_user_id = (int) $target_user_id;
        if (!$target_user_id || !get_userdata($target_user_id)) {
            return new WP_Error('pob_ec_user', 'Freelancer account not found.', ['status' => 404]);
        }
        $old = self::is_exclusive($target_user_id) ? '1' : '0';
        $new = $grant ? '1' : '0';
        update_user_meta($target_user_id, self::META_EXCLUSIVE, $new);
        if ($grant) {
            update_user_meta($target_user_id, self::META_EXCLUSIVE_AT, self::now_utc());
        }
        $post_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($target_user_id) : 0;
        if ($post_id) {
            update_post_meta($post_id, self::META_EXCLUSIVE, $new);
        }
        self::log_audit('exclusive_status', $target_user_id, $admin_uid, 'admin', $grant ? 'granted' : 'revoked', $old, $new, $note);
        return ['user_id' => $target_user_id, 'exclusive' => (bool) $grant];
    }

    public static function save_community($input, $admin_uid) {
        if (!user_can($admin_uid, 'manage_options')) {
            return new WP_Error('pob_ec_403', 'Administrator permissions required.', ['status' => 403]);
        }
        global $wpdb;
        $t = POB_EC_Schema::table('communities');
        $id = absint($input['id'] ?? 0);
        $name = sanitize_text_field((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 3) {
            return new WP_Error('pob_ec_name', 'Enter a community name (at least 3 characters).', ['status' => 422]);
        }
        $slug = sanitize_title((string) ($input['slug'] ?? $name));
        if (!$slug) {
            $slug = 'community-' . wp_generate_password(6, false, false);
        }
        $leader_uid = absint($input['leader_user_id'] ?? 0);
        $leader_name = sanitize_text_field((string) ($input['leader_name'] ?? ''));
        if (!$leader_name && $leader_uid && ($u = get_userdata($leader_uid))) {
            $leader_name = $u->display_name;
        }
        $ver_status = sanitize_key((string) ($input['verification_status'] ?? 'community_member'));
        if (!in_array($ver_status, ['community_member', 'verified_certification'], true)) {
            $ver_status = 'community_member';
        }
        $status = sanitize_key((string) ($input['status'] ?? 'active'));
        if (!in_array($status, ['active', 'suspended'], true)) {
            $status = 'active';
        }
        $achievements = [];
        if (!empty($input['achievements']) && is_array($input['achievements'])) {
            foreach ($input['achievements'] as $a) {
                $clean = sanitize_text_field((string) $a);
                if ($clean !== '') {
                    $achievements[] = $clean;
                }
                if (count($achievements) >= 10) {
                    break;
                }
            }
        }
        $data = [
            'slug'                => $slug,
            'name'                => $name,
            'leader_user_id'      => $leader_uid,
            'leader_name'         => $leader_name,
            'description'         => wp_kses_post((string) ($input['description'] ?? '')),
            'specialization'      => sanitize_text_field((string) ($input['specialization'] ?? '')),
            'badge_label'         => sanitize_text_field((string) ($input['badge_label'] ?? ($name . ' Community Member'))),
            'logo_url'            => esc_url_raw((string) ($input['logo_url'] ?? '')),
            'verification_status' => $ver_status,
            'achievements_json'   => wp_json_encode($achievements),
            'status'              => $status,
            'is_public'           => array_key_exists('is_public', $input) ? (!empty($input['is_public']) ? 1 : 0) : 1,
            'updated_at'          => self::now_utc(),
        ];

        if ($id > 0) {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $id), ARRAY_A);
            if (!$existing) {
                return new WP_Error('pob_ec_404', 'Community not found.', ['status' => 404]);
            }
            $wpdb->update($t, $data, ['id' => $id]);
            self::log_audit('community', $id, $admin_uid, 'admin', 'updated', $existing['status'], $status, $name);
        } else {
            $dup = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE slug = %s", $slug));
            if ($dup > 0) {
                $data['slug'] = $slug . '-' . strtolower(wp_generate_password(4, false, false));
            }
            $data['created_at'] = self::now_utc();
            $wpdb->insert($t, $data);
            $id = (int) $wpdb->insert_id;
            self::log_audit('community', $id, $admin_uid, 'admin', 'created', '', $status, $name);
        }
        return self::get_community($id);
    }

    public static function get_community($id_or_slug) {
        global $wpdb;
        $t = POB_EC_Schema::table('communities');
        $row = is_numeric($id_or_slug)
            ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $id_or_slug), ARRAY_A)
            : $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE slug = %s", sanitize_title((string) $id_or_slug)), ARRAY_A);
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['leader_user_id'] = (int) $row['leader_user_id'];
        $row['is_public'] = !empty($row['is_public']);
        $row['achievements'] = json_decode((string) $row['achievements_json'], true) ?: [];
        unset($row['achievements_json']);
        return $row;
    }

    public static function get_leader_communities($user_id) {
        global $wpdb;
        $t = POB_EC_Schema::table('communities');
        if (!self::is_exclusive($user_id)) {
            return [];
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $t WHERE leader_user_id = %d AND status = 'active' ORDER BY id ASC",
            (int) $user_id
        ), ARRAY_A) ?: [];
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['leader_user_id'] = (int) $r['leader_user_id'];
            $r['achievements'] = json_decode((string) $r['achievements_json'], true) ?: [];
            unset($r['achievements_json']);
        }
        return $rows;
    }

    /**
     * Badge wording rule: certification wording is ONLY emitted when explicitly confirmed.
     */
    public static function badge_display_text($badge_name, $verification_status, $community_name) {
        if (in_array($verification_status, ['leader_confirmed', 'admin_verified', 'verified_certification'], true)) {
            return $badge_name;
        }
        return $community_name . ' Community Member';
    }

    public static function format_public_badge_payload($user_id_or_post_id) {
        global $wpdb;
        $id = (int) $user_id_or_post_id;
        $user_id = $id;
        $post_id = 0;
        $post = get_post($id);
        if ($post && $post->post_type === 'freelancer') {
            $post_id = $post->ID;
            $user_id = (int) $post->post_author;
        } elseif ($post && $post->post_type === 'service') {
            $user_id = (int) $post->post_author;
            $post_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($user_id) : 0;
        } else {
            $post_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($user_id) : 0;
        }
        $tier = self::get_freelancer_tier($user_id, $post_id);
        $exclusive = self::is_exclusive($user_id);

        $bt = POB_EC_Schema::table('badges');
        $ct = POB_EC_Schema::table('communities');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT b.*, c.slug AS community_slug, c.name AS community_name, c.status AS community_status, c.logo_url AS community_logo
             FROM $bt b
             JOIN $ct c ON c.id = b.community_id
             WHERE b.freelancer_user_id = %d
               AND b.consent_status = 'accepted'
               AND b.display_status = 'active'
               AND b.is_public_approved = 1
               AND c.status = 'active'
             ORDER BY b.id ASC",
            $user_id
        ), ARRAY_A) ?: [];

        $badges = [];
        foreach ($rows as $r) {
            $verified = in_array($r['verification_status'], ['leader_confirmed', 'admin_verified', 'verified_certification'], true);
            $badges[] = [
                'id'                  => (int) $r['id'],
                'community_id'        => (int) $r['community_id'],
                'community_slug'      => $r['community_slug'],
                'community_name'      => $r['community_name'],
                'label'               => self::badge_display_text($r['badge_name'], $r['verification_status'], $r['community_name']),
                'logo_url'            => $r['logo_url'] ?: $r['community_logo'],
                'leader_name'         => $r['leader_name'],
                'description'         => $r['description'],
                'verified'            => $verified,
                'verification_status' => $verified ? 'verified' : 'member',
                'awarded_at'          => $r['awarded_at'],
            ];
        }

        return [
            'user_id'   => $user_id,
            'post_id'   => $post_id,
            'tier'      => $tier['clean'],
            'exclusive' => $exclusive,
            'badges'    => $badges,
        ];
    }

    public static function propose_member_affiliation($community_id, $freelancer_uid, $actor_uid, $args = []) {
        global $wpdb;
        $comm = self::get_community($community_id);
        if (!$comm || $comm['status'] !== 'active') {
            return new WP_Error('pob_ec_comm', 'Community is inactive or unavailable.', ['status' => 404]);
        }
        $is_admin = user_can($actor_uid, 'manage_options');
        $is_leader = self::is_exclusive($actor_uid) && (int) $comm['leader_user_id'] === (int) $actor_uid;
        if (!$is_admin && !$is_leader) {
            return new WP_Error('pob_ec_403', 'Only an authorized community leader or POB admin can add members.', ['status' => 403]);
        }
        $freelancer_uid = (int) $freelancer_uid;
        if (!$freelancer_uid || !get_userdata($freelancer_uid)) {
            return new WP_Error('pob_ec_user', 'Freelancer account not found.', ['status' => 404]);
        }
        $post_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($freelancer_uid) : 0;

        $bt = POB_EC_Schema::table('badges');
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $bt WHERE community_id = %d AND freelancer_user_id = %d",
            $comm['id'],
            $freelancer_uid
        ), ARRAY_A);
        if ($existing && $existing['consent_status'] === 'accepted' && $existing['display_status'] === 'active') {
            return new WP_Error('pob_ec_dup', 'Freelancer is already an active member of this community.', ['status' => 409]);
        }

        $ver = sanitize_key((string) ($args['verification_status'] ?? 'community_member'));
        if (!in_array($ver, ['community_member', 'leader_confirmed', 'admin_verified'], true)) {
            $ver = 'community_member';
        }
        if ($ver === 'admin_verified' && !$is_admin) {
            $ver = 'leader_confirmed';
        }

        // Existing freelancers must confirm before public display unless explicitly confirmed during invited student onboarding
        $consent = !empty($args['auto_consent']) ? 'accepted' : 'pending_freelancer';
        $public_approved = $is_admin ? (isset($args['is_public_approved']) ? (!empty($args['is_public_approved']) ? 1 : 0) : 1) : 1;
        $now = self::now_utc();
        $row_data = [
            'community_id'        => $comm['id'],
            'freelancer_user_id'  => $freelancer_uid,
            'freelancer_post_id'  => $post_id,
            'badge_name'          => sanitize_text_field((string) ($args['badge_name'] ?? ($comm['badge_label'] ?: $comm['name']))),
            'logo_url'            => esc_url_raw((string) ($args['logo_url'] ?? $comm['logo_url'])),
            'leader_name'         => sanitize_text_field((string) ($args['leader_name'] ?? $comm['leader_name'])),
            'description'         => sanitize_textarea_field((string) ($args['description'] ?? $comm['specialization'])),
            'verification_status' => $ver,
            'membership_origin'   => sanitize_key((string) ($args['membership_origin'] ?? 'existing_freelancer')),
            'consent_status'      => $consent,
            'display_status'      => 'active',
            'is_public_approved'  => $public_approved,
            'training_confirmed'  => !empty($args['training_confirmed']) ? 1 : 0,
            'awarded_at'          => $consent === 'accepted' ? $now : null,
            'revoked_at'          => null,
            'removal_requested'   => 0,
            'created_by'          => (int) $actor_uid,
            'updated_at'          => $now,
        ];

        if ($existing) {
            $wpdb->update($bt, $row_data, ['id' => (int) $existing['id']]);
            $bid = (int) $existing['id'];
        } else {
            $row_data['created_at'] = $now;
            $wpdb->insert($bt, $row_data);
            $bid = (int) $wpdb->insert_id;
        }
        self::log_audit('badge_membership', $bid, $actor_uid, $is_admin ? 'admin' : 'leader', 'proposed', $existing['consent_status'] ?? '', $consent, $comm['name']);
        if (class_exists('WP_Freeio_User_Notification') && $post_id > 0 && $consent === 'pending_freelancer') {
            WP_Freeio_User_Notification::add_notification([
                'post_type'    => 'freelancer',
                'user_post_id' => $post_id,
                'type'         => 'pob_community',
                'pob_title'    => 'Community affiliation request',
                'pob_message'  => $comm['name'] . ' invited you to confirm community membership.',
                'pob_hash'     => '#community',
            ]);
        }
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $bt WHERE id = %d", $bid), ARRAY_A);
    }

    public static function respond_member_consent($badge_id, $freelancer_uid, $accept) {
        global $wpdb;
        $bt = POB_EC_Schema::table('badges');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bt WHERE id = %d", (int) $badge_id), ARRAY_A);
        if (!$row || (int) $row['freelancer_user_id'] !== (int) $freelancer_uid) {
            return new WP_Error('pob_ec_403', 'You cannot update this community invitation.', ['status' => 403]);
        }
        $now = self::now_utc();
        $new_status = $accept ? 'accepted' : 'declined';
        $wpdb->update($bt, [
            'consent_status' => $new_status,
            'awarded_at'     => $accept ? ($row['awarded_at'] ?: $now) : null,
            'updated_at'     => $now,
        ], ['id' => (int) $badge_id]);
        self::log_audit('badge_membership', $badge_id, $freelancer_uid, 'freelancer', 'consent_' . $new_status, $row['consent_status'], $new_status);
        return self::format_public_badge_payload($freelancer_uid);
    }

    public static function create_student_invitation($community_id, $leader_uid, $name, $email, $program = '', $training_confirmed = true) {
        global $wpdb;
        $comm = self::get_community($community_id);
        if (!$comm || $comm['status'] !== 'active') {
            return new WP_Error('pob_ec_comm', 'Community unavailable.', ['status' => 404]);
        }
        $is_admin = user_can($leader_uid, 'manage_options');
        $is_leader = self::is_exclusive($leader_uid) && (int) $comm['leader_user_id'] === (int) $leader_uid;
        if (!$is_admin && !$is_leader) {
            return new WP_Error('pob_ec_403', 'Only the community leader or an administrator can send student invitations.', ['status' => 403]);
        }

        $name = sanitize_text_field($name);
        $email = sanitize_email(strtolower(trim($email)));
        $program = sanitize_text_field($program);
        if (mb_strlen($name) < 2 || !is_email($email)) {
            return new WP_Error('pob_ec_inv_input', 'Provide a valid student name and email address.', ['status' => 422]);
        }
        // Prevent duplicate freelancer accounts if already registered
        $existing_user = get_user_by('email', $email);
        if ($existing_user) {
            return new WP_Error('pob_ec_existing_user', 'An account with ' . $email . ' already exists on POBlancer. Propose existing membership instead.', ['status' => 409, 'existing_user_id' => (int) $existing_user->ID]);
        }

        $inv_t = POB_EC_Schema::table('invitations');
        $open_inv = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $inv_t WHERE community_id = %d AND student_email = %s AND status = 'pending' AND expires_at > %s",
            $comm['id'],
            $email,
            self::now_utc()
        ));
        if ($open_inv > 0) {
            return new WP_Error('pob_ec_dup_invite', 'An active invitation already exists for ' . $email . '.', ['status' => 409]);
        }

        $raw_token = bin2hex(random_bytes(20));
        $token_hash = hash('sha256', $raw_token);
        $now = self::now_utc();
        $expires = gmdate('Y-m-d H:i:s', time() + (14 * DAY_IN_SECONDS));

        $ok = $wpdb->insert($inv_t, [
            'community_id'                 => $comm['id'],
            'invited_by_user_id'           => (int) $leader_uid,
            'student_name'                 => $name,
            'student_email'                => $email,
            'training_program'             => $program ?: $comm['specialization'],
            'training_confirmed_by_leader' => $training_confirmed ? 1 : 0,
            'token_hash'                   => $token_hash,
            'expires_at'                   => $expires,
            'status'                       => 'pending',
            'created_at'                   => $now,
            'updated_at'                   => $now,
        ]);
        if (!$ok) {
            return new WP_Error('pob_ec_db', 'Could not create invitation.', ['status' => 500]);
        }
        $inv_id = (int) $wpdb->insert_id;
        $invite_url = self::frontend_origin() . '/register?role=freelancer&invite=' . rawurlencode($raw_token);
        self::log_audit('invitation', $inv_id, $leader_uid, $is_admin ? 'admin' : 'leader', 'invited', '', 'pending', $email);

        return [
            'id'                 => $inv_id,
            'community_id'       => $comm['id'],
            'student_name'       => $name,
            'student_email'      => $email,
            'training_program'   => $program ?: $comm['specialization'],
            'training_confirmed' => (bool) $training_confirmed,
            'expires_at'         => $expires,
            'invite_url'         => $invite_url,
            'status'             => 'pending',
        ];
    }

    /**
     * Sends a single transactional invitation email after the Exclusive leader reviews recipient details.
     * Never triggered automatically during bulk CSV link generation.
     */
    public static function send_student_invitation_email($invitation_id, $leader_uid, $raw_token_override = '') {
        global $wpdb;
        $inv_t = POB_EC_Schema::table('invitations');
        $inv = $wpdb->get_row($wpdb->prepare("SELECT * FROM $inv_t WHERE id = %d", (int) $invitation_id), ARRAY_A);
        if (!$inv) {
            return new WP_Error('pob_ec_404', 'Invitation not found.', ['status' => 404]);
        }
        $comm = self::get_community((int) $inv['community_id']);
        if (!$comm || $comm['status'] !== 'active') {
            return new WP_Error('pob_ec_comm', 'Community unavailable.', ['status' => 404]);
        }
        $is_admin = user_can($leader_uid, 'manage_options') && !self::is_dedicated_ai_actor($leader_uid);
        $is_leader = self::is_exclusive($leader_uid) && (int) $comm['leader_user_id'] === (int) $leader_uid;
        if (!$is_admin && !$is_leader) {
            return new WP_Error('pob_ec_403', 'Only the community leader or an administrator can send invitation emails.', ['status' => 403]);
        }
        if ($inv['status'] !== 'pending' || $inv['expires_at'] <= self::now_utc()) {
            return new WP_Error('pob_ec_expired', 'Only active pending invitations can be emailed.', ['status' => 409]);
        }

        $throttle_key = 'pob_ec_inv_mail_' . (int) $inv['id'];
        if (get_transient($throttle_key)) {
            return new WP_Error('pob_ec_rate', 'An invitation email was recently sent for this student. Wait a minute before sending again.', ['status' => 429]);
        }

        $raw_token = trim((string) $raw_token_override);
        if ($raw_token === '' || !preg_match('/^[a-f0-9]{20,80}$/', $raw_token) || !hash_equals((string) $inv['token_hash'], hash('sha256', $raw_token))) {
            $raw_token = bin2hex(random_bytes(20));
            $expires = gmdate('Y-m-d H:i:s', time() + (14 * DAY_IN_SECONDS));
            $wpdb->update($inv_t, [
                'token_hash' => hash('sha256', $raw_token),
                'expires_at' => $expires,
                'updated_at' => self::now_utc(),
            ], ['id' => (int) $inv['id']]);
            $inv['expires_at'] = $expires;
        }

        $invite_url = self::frontend_origin() . '/register?role=freelancer&invite=' . rawurlencode($raw_token);
        $tier_line = !empty($inv['training_confirmed_by_leader'])
            ? 'Because your approved training under ' . $comm['leader_name'] . ' is confirmed, you are proposed for the POB Internally Trained Freelancer category upon accepting your community affiliation, confirming your verified training, and agreeing to POBlancer terms.'
            : 'Please select your marketplace category during registration and confirm your membership in ' . $comm['name'] . '.';

        $subject = 'POBlancer Community Invitation: ' . $comm['name'];
        $body = "Hello {$inv['student_name']},\n\n"
            . "{$comm['leader_name']} has invited you to register on POBlancer under the {$comm['name']} community"
            . ($inv['training_program'] ? " (Training track: {$inv['training_program']})" : '') . ".\n\n"
            . $tier_line . "\n\n"
            . "Use this personal registration link (expires {$inv['expires_at']} UTC):\n"
            . $invite_url . "\n\n"
            . "POBlancer Marketplace";

        $sent = wp_mail($inv['student_email'], $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
        if (!$sent) {
            return new WP_Error('pob_ec_mail', 'Could not deliver the invitation email right now. Copy and share the registration link manually.', ['status' => 502]);
        }

        set_transient($throttle_key, 1, 60);
        self::log_audit('invitation', (int) $inv['id'], $leader_uid, $is_admin ? 'admin' : 'leader', 'invite_email_sent', '', 'sent', $inv['student_email']);

        return [
            'id'         => (int) $inv['id'],
            'emailed_to' => $inv['student_email'],
            'invite_url' => $invite_url,
            'expires_at' => $inv['expires_at'],
        ];
    }

    public static function validate_invitation_token($raw_token) {
        global $wpdb;
        $raw_token = trim((string) $raw_token);
        if ($raw_token === '' || !preg_match('/^[a-f0-9]{20,80}$/', $raw_token)) {
            return new WP_Error('pob_ec_token', 'Invalid invitation link.', ['status' => 404]);
        }
        $inv_t = POB_EC_Schema::table('invitations');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $inv_t WHERE token_hash = %s",
            hash('sha256', $raw_token)
        ), ARRAY_A);
        if (!$row) {
            return new WP_Error('pob_ec_token', 'Invitation link not found.', ['status' => 404]);
        }
        if ($row['status'] !== 'pending' || $row['expires_at'] <= self::now_utc()) {
            return new WP_Error('pob_ec_expired', 'This invitation link has expired or has already been used.', ['status' => 410]);
        }
        $comm = self::get_community((int) $row['community_id']);
        if (!$comm || $comm['status'] !== 'active') {
            return new WP_Error('pob_ec_comm', 'The inviting community is currently unavailable.', ['status' => 403]);
        }
        return [
            'id'                           => (int) $row['id'],
            'community_id'                 => (int) $row['community_id'],
            'community_name'               => $comm['name'],
            'leader_name'                  => $comm['leader_name'],
            'logo_url'                     => $comm['logo_url'],
            'student_name'                 => $row['student_name'],
            'student_email'                => $row['student_email'],
            'training_program'             => $row['training_program'],
            'training_confirmed_by_leader' => !empty($row['training_confirmed_by_leader']),
            'proposed_category'            => !empty($row['training_confirmed_by_leader']) ? 'POB Internally Trained Freelancer' : '',
            'expires_at'                   => $row['expires_at'],
        ];
    }

    /**
     * Parses CSV lines strictly without saving passwords or creating accounts.
     */
    public static function preview_csv_invitations($community_id, $csv_text) {
        global $wpdb;
        $lines = preg_split('/\r\n|\r|\n/', trim((string) $csv_text));
        $seen = [];
        $rows = [];
        $inv_t = POB_EC_Schema::table('invitations');
        foreach ($lines as $idx => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $cols = str_getcsv($line);
            $name = sanitize_text_field((string) ($cols[0] ?? ''));
            $email = sanitize_email(strtolower(trim((string) ($cols[1] ?? ''))));
            $program = sanitize_text_field((string) ($cols[2] ?? ''));
            // Skip CSV header row
            if ($idx === 0 && preg_match('/^name$/i', $name) && preg_match('/email/i', (string) ($cols[1] ?? ''))) {
                continue;
            }
            if (mb_strlen($name) < 2 || !is_email($email)) {
                $rows[] = ['row' => $idx + 1, 'name' => $name, 'email' => $cols[1] ?? '', 'program' => $program, 'state' => 'invalid', 'reason' => 'Valid name and email required'];
                continue;
            }
            if (isset($seen[$email])) {
                $rows[] = ['row' => $idx + 1, 'name' => $name, 'email' => $email, 'program' => $program, 'state' => 'duplicate_in_csv', 'reason' => 'Duplicate email in CSV'];
                continue;
            }
            $seen[$email] = true;
            if (get_user_by('email', $email)) {
                $rows[] = ['row' => $idx + 1, 'name' => $name, 'email' => $email, 'program' => $program, 'state' => 'existing_user', 'reason' => 'Account already registered on POBlancer'];
                continue;
            }
            $open = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $inv_t WHERE community_id = %d AND student_email = %s AND status = 'pending' AND expires_at > %s",
                (int) $community_id,
                $email,
                self::now_utc()
            ));
            if ($open > 0) {
                $rows[] = ['row' => $idx + 1, 'name' => $name, 'email' => $email, 'program' => $program, 'state' => 'already_invited', 'reason' => 'Active invitation already pending'];
                continue;
            }
            $rows[] = ['row' => $idx + 1, 'name' => $name, 'email' => $email, 'program' => $program, 'state' => 'ready', 'reason' => 'Ready to invite'];
        }
        return $rows;
    }

    /**
     * Runs at user_register priority 5 (before WP_Freeio_User::registration_save at priority 10)
     * so CMB2 saves POB Internally Trained Freelancer into post/user meta before any webhook runs.
     */
    public static function prepare_invite_category_on_register($user_id) {
        $raw_token = sanitize_text_field((string) ($_POST['pob_community_invite'] ?? $_REQUEST['pob_community_invite'] ?? ''));
        $confirmed = !empty($_POST['pob_confirm_community_affiliation'] ?? $_REQUEST['pob_confirm_community_affiliation'] ?? '');
        $training_verified = !empty($_POST['pob_confirm_verified_training'] ?? $_REQUEST['pob_confirm_verified_training'] ?? '');
        if ($raw_token === '' || !$confirmed || !$training_verified) {
            return;
        }
        $inv = self::validate_invitation_token($raw_token);
        if (is_wp_error($inv) || empty($inv['training_confirmed_by_leader'])) {
            return;
        }
        $user = get_userdata($user_id);
        if (!$user || strtolower((string) $user->user_email) !== strtolower((string) $inv['student_email'])) {
            return;
        }
        $_POST['_freelancer_freelancer_type'] = self::TYPE_POB_TRAINED;
        $_REQUEST['_freelancer_freelancer_type'] = self::TYPE_POB_TRAINED;
        update_user_meta($user_id, '_freelancer_freelancer_type', self::TYPE_POB_TRAINED);
        update_user_meta($user_id, '_pob_clean_freelancer_type', 'POB Internally Trained Freelancer');
    }

    /**
     * Hooks user_register at priority 25 (after WP_Freeio creates the freelancer post at priority 10,
     * before Snippet #28 reads _freelancer_freelancer_type at priority 50).
     * Reuses existing signup flow and preserves Snippet #28 without creating duplicate users.
     */
    public static function on_user_register_claim_invite($user_id) {
        $raw_token = sanitize_text_field((string) ($_POST['pob_community_invite'] ?? $_REQUEST['pob_community_invite'] ?? ''));
        $confirmed = !empty($_POST['pob_confirm_community_affiliation'] ?? $_REQUEST['pob_confirm_community_affiliation'] ?? '');
        if ($raw_token === '' || !$confirmed) {
            return;
        }
        $inv = self::validate_invitation_token($raw_token);
        if (is_wp_error($inv)) {
            return;
        }
        $user = get_userdata($user_id);
        if (!$user || strtolower((string) $user->user_email) !== strtolower((string) $inv['student_email'])) {
            return;
        }
        $training_verified = !empty($_POST['pob_confirm_verified_training'] ?? $_REQUEST['pob_confirm_verified_training'] ?? '');
        self::finalize_student_invitation_claim((int) $inv['id'], (int) $user_id, $training_verified);
    }

    public static function finalize_student_invitation_claim($invitation_id, $user_id, $training_verified = false) {
        global $wpdb;
        $inv_t = POB_EC_Schema::table('invitations');
        $inv = $wpdb->get_row($wpdb->prepare("SELECT * FROM $inv_t WHERE id = %d", (int) $invitation_id), ARRAY_A);
        if (!$inv || $inv['status'] !== 'pending') {
            return false;
        }
        $comm = self::get_community((int) $inv['community_id']);
        if (!$comm) {
            return false;
        }
        $now = self::now_utc();
        $post_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($user_id) : 0;
        $eligible_trained = !empty($inv['training_confirmed_by_leader']) && (bool) $training_verified;

        // Capture actual training origin separately from category!
        update_user_meta($user_id, self::META_TRAINING_ORIGIN, [
            'community_id'     => $comm['id'],
            'community_name'   => $comm['name'],
            'leader_name'      => $comm['leader_name'],
            'training_program' => $inv['training_program'],
            'claimed_at'       => $now,
        ]);

        // Only assign POB Internally Trained Freelancer when BOTH leader confirmed AND student confirmed verified training
        if ($eligible_trained) {
            update_user_meta($user_id, '_freelancer_freelancer_type', self::TYPE_POB_TRAINED);
            update_user_meta($user_id, '_pob_clean_freelancer_type', 'POB Internally Trained Freelancer');
            if ($post_id > 0) {
                update_post_meta($post_id, '_freelancer_freelancer_type', self::TYPE_POB_TRAINED);
            }
        }

        $wpdb->update($inv_t, [
            'status'                        => 'accepted',
            'registered_user_id'            => (int) $user_id,
            'registered_freelancer_post_id' => $post_id,
            'terms_accepted_at'             => $now,
            'community_confirmed_at'        => $now,
            'updated_at'                    => $now,
        ], ['id' => (int) $inv['id']]);

        // Create approved public community badge with distinct origin
        self::propose_member_affiliation($comm['id'], $user_id, (int) $inv['invited_by_user_id'], [
            'auto_consent'        => true,
            'membership_origin'   => 'invited_student',
            'verification_status' => $eligible_trained ? 'leader_confirmed' : 'community_member',
            'training_confirmed'  => $eligible_trained,
        ]);

        self::log_audit('invitation', $inv['id'], $user_id, 'student', 'accepted', 'pending', 'accepted', $comm['name']);
        return true;
    }

    public static function on_freelancer_profile_updated($post_id, $post, $update) {
        if (wp_is_post_revision($post_id) || !$post || $post->post_author <= 0) {
            return;
        }
        $uid = (int) $post->post_author;
        update_user_meta($uid, self::META_PORTFOLIO_TOUCH, self::now_utc());
        $origin = get_user_meta($uid, self::META_TRAINING_ORIGIN, true);
        if (is_array($origin) && !empty($origin['community_id'])) {
            if (get_user_meta($uid, '_freelancer_freelancer_type', true) === self::TYPE_POB_TRAINED && get_post_meta($post_id, '_freelancer_freelancer_type', true) === '') {
                update_post_meta($post_id, '_freelancer_freelancer_type', self::TYPE_POB_TRAINED);
            }
            global $wpdb;
            $bt = POB_EC_Schema::table('badges');
            $wpdb->update($bt, ['freelancer_post_id' => (int) $post_id], ['freelancer_user_id' => $uid, 'freelancer_post_id' => 0]);
        }
    }

    public static function on_activity_touch($arg = 0) {
        update_option('pob_ec_last_order_touch', self::now_utc(), false);
    }

    public static function on_review_activity($comment_id, $approved) {
        if ($approved) {
            update_option('pob_ec_last_review_touch', self::now_utc(), false);
        }
    }

    /**
     * Counts completed PAID service orders cleanly — explicitly excluding free discovery calls/consultancies!
     */
    public static function paid_service_order_summary($freelancer_user_id) {
        global $wpdb;
        $freelancer_user_id = (int) $freelancer_user_id;
        $orders = get_posts([
            'post_type'      => 'service_order',
            'post_status'    => ['publish', 'completed'],
            'posts_per_page' => 50,
            'fields'         => 'ids',
            'meta_query'     => [
                ['key' => 'freelancer_id', 'value' => $freelancer_user_id],
            ],
        ]);
        $paid_ids = [];
        foreach ($orders as $so_id) {
            $wc_id = (int) get_post_meta($so_id, '_order_id', true);
            $price = (float) get_post_meta($so_id, 'price', true);
            if ($price <= 0 && $wc_id > 0 && function_exists('wc_get_order')) {
                $wc = wc_get_order($wc_id);
                if ($wc) {
                    $price = (float) $wc->get_total();
                }
            }
            // Also verify linked consultancy wasn't free (amount_cents = 0)
            if ($price > 0) {
                $paid_ids[] = (int) $so_id;
            }
        }
        return [
            'paid_order_count'       => count($paid_ids),
            'first_paid_order_id'    => $paid_ids[0] ?? 0,
            'consultancy_metrics'    => class_exists('POB_Consultancy_Booking')
                ? POB_Consultancy_Booking::get_freelancer_metrics($freelancer_user_id)
                : null,
        ];
    }

    public static function freelancer_activity_signature($freelancer_user_id) {
        $freelancer_user_id = (int) $freelancer_user_id;
        $profile_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($freelancer_user_id) : 0;
        $p_mod = $profile_id ? (string) get_post_field('post_modified_gmt', $profile_id) : '';
        $touch = (string) get_user_meta($freelancer_user_id, self::META_PORTFOLIO_TOUCH, true);
        $so = self::paid_service_order_summary($freelancer_user_id);
        return hash('sha256', wp_json_encode([
            $p_mod,
            $touch,
            $so['paid_order_count'],
            $so['consultancy_metrics'],
        ]));
    }

    public static function record_qa_assessment($input, $actor_uid) {
        if (!self::can_access_ai_endpoints($actor_uid)) {
            return new WP_Error('pob_ec_403', 'Authorized administrator or POB AI workforce access required.', ['status' => 403]);
        }
        global $wpdb;
        $fid = absint($input['freelancer_user_id'] ?? 0);
        if (!$fid || !get_userdata($fid)) {
            return new WP_Error('pob_ec_user', 'Freelancer not found.', ['status' => 404]);
        }
        $post_id = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($fid) : 0;
        $is_admin = user_can($actor_uid, 'manage_options') && !self::is_dedicated_ai_actor($actor_uid);
        $actor_type = $is_admin ? 'admin' : 'pob_ai';
        $score = isset($input['portfolio_score']) && $input['portfolio_score'] !== ''
            ? max(0.0, min(10.0, (float) $input['portfolio_score']))
            : null;
        $so = self::paid_service_order_summary($fid);
        $sig = self::freelancer_activity_signature($fid);
        $now = self::now_utc();

        $t = POB_EC_Schema::table('qa_assessments');
        $wpdb->insert($t, [
            'freelancer_user_id'         => $fid,
            'freelancer_post_id'         => $post_id,
            'community_id'               => absint($input['community_id'] ?? 0),
            'assessor_user_id'           => (int) $actor_uid,
            'assessor_type'              => $actor_type,
            'portfolio_score'            => $score,
            'experience_notes'           => sanitize_textarea_field((string) ($input['experience_notes'] ?? '')),
            'specialization'             => sanitize_text_field((string) ($input['specialization'] ?? '')),
            'first_paid_service_order_id'=> (int) $so['first_paid_order_id'],
            'customer_feedback_summary'  => sanitize_textarea_field((string) ($input['customer_feedback_summary'] ?? '')),
            'delivery_observations'      => sanitize_textarea_field((string) ($input['delivery_observations'] ?? '')),
            'conduct_concerns'           => sanitize_textarea_field((string) ($input['conduct_concerns'] ?? '')),
            'mentorship_required'        => !empty($input['mentorship_required']) ? 1 : 0,
            'recommendations'            => sanitize_textarea_field((string) ($input['recommendations'] ?? '')),
            'evidence_json'              => !empty($input['evidence']) && is_array($input['evidence']) ? wp_json_encode(array_map('esc_url_raw', $input['evidence'])) : null,
            'consultancy_metrics_json'   => wp_json_encode($so['consultancy_metrics']),
            'activity_signature'         => $sig,
            'assessed_at'                => $now,
            'created_at'                 => $now,
        ]);
        $qid = (int) $wpdb->insert_id;
        self::log_audit('qa_assessment', $qid, $actor_uid, $actor_type, 'recorded', '', (string) $score, 'Private QA recorded (no auto-downgrade).');
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $qid), ARRAY_A);
    }

    public static function is_dedicated_ai_actor($uid) {
        $u = get_userdata((int) $uid);
        return $u && strtolower((string) $u->user_email) === 'ai@pob.com.ng';
    }

    /**
     * Admin-only category governance! Never callable by AI or Community Leaders without manage_options.
     */
    public static function apply_admin_category_decision($freelancer_uid, $decision, $admin_uid, $note = '') {
        if (!user_can($admin_uid, 'manage_options') || self::is_dedicated_ai_actor($admin_uid)) {
            return new WP_Error('pob_ec_403', 'Only a POB human administrator may approve freelancer category decisions.', ['status' => 403]);
        }
        $freelancer_uid = (int) $freelancer_uid;
        if (!get_userdata($freelancer_uid)) {
            return new WP_Error('pob_ec_user', 'Freelancer not found.', ['status' => 404]);
        }
        $tier = self::get_freelancer_tier($freelancer_uid);
        $old = $tier['clean'];
        $new = $old;

        if ($decision === 'reclassify_rising_talent') {
            $new = 'Rising Talent Freelancer';
            update_user_meta($freelancer_uid, '_freelancer_freelancer_type', self::TYPE_RISING);
            update_user_meta($freelancer_uid, '_pob_clean_freelancer_type', $new);
            if ($tier['post_id'] > 0) {
                update_post_meta($tier['post_id'], '_freelancer_freelancer_type', self::TYPE_RISING);
            }
        } elseif (!in_array($decision, ['retain', 'recommend_mentorship', 'request_improvements'], true)) {
            return new WP_Error('pob_ec_decision', 'Invalid governance decision.', ['status' => 422]);
        }

        self::log_audit('category_governance', $freelancer_uid, $admin_uid, 'admin', $decision, $old, $new, $note);
        return ['ok' => true, 'user_id' => $freelancer_uid, 'decision' => $decision, 'old_category' => $old, 'new_category' => $new];
    }

    public static function community_summary($community_id) {
        global $wpdb;
        $bt = POB_EC_Schema::table('badges');
        $inv_t = POB_EC_Schema::table('invitations');
        $qa_t = POB_EC_Schema::table('qa_assessments');
        $cid = (int) $community_id;

        $members = $wpdb->get_results($wpdb->prepare(
            "SELECT freelancer_user_id, freelancer_post_id, consent_status, display_status, verification_status, mentorship_requested, awarded_at, created_at
             FROM $bt WHERE community_id = %d",
            $cid
        ), ARRAY_A) ?: [];

        $active_members = 0;
        $new_30d = 0;
        $mentorship_count = 0;
        $completed_paid_orders = 0;
        $consult_confirmed = 0;
        $consult_completed = 0;
        $cutoff = gmdate('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS));

        foreach ($members as $m) {
            if ($m['consent_status'] === 'accepted' && $m['display_status'] === 'active') {
                $active_members++;
                if ($m['awarded_at'] && $m['awarded_at'] >= $cutoff) {
                    $new_30d++;
                }
                if (!empty($m['mentorship_requested'])) {
                    $mentorship_count++;
                }
                $so = self::paid_service_order_summary((int) $m['freelancer_user_id']);
                $completed_paid_orders += $so['paid_order_count'];
                if ($so['consultancy_metrics']) {
                    $consult_confirmed += (int) $so['consultancy_metrics']['confirmed_consultations'];
                    $consult_completed += (int) $so['consultancy_metrics']['completed_consultations'];
                }
            }
        }

        $qa_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT portfolio_score, mentorship_required, conduct_concerns, recommendations FROM $qa_t WHERE community_id = %d ORDER BY id DESC LIMIT 100",
            $cid
        ), ARRAY_A) ?: [];
        $qa_concerns = 0;
        $qa_mentorship = 0;
        foreach ($qa_rows as $q) {
            if (!empty($q['conduct_concerns'])) $qa_concerns++;
            if (!empty($q['mentorship_required'])) $qa_mentorship++;
        }

        $inv_counts = $wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) AS cnt FROM $inv_t WHERE community_id = %d GROUP BY status",
            $cid
        ), ARRAY_A) ?: [];

        return [
            'community_id'               => $cid,
            'active_members'             => $active_members,
            'new_members_30d'            => $new_30d,
            'completed_paid_projects'    => $completed_paid_orders,
            'consultancies_confirmed'    => $consult_confirmed,
            'consultancies_completed'    => $consult_completed,
            'members_requiring_mentorship'=> max($mentorship_count, $qa_mentorship),
            'quality_concerns_flagged'   => $qa_concerns,
            'invitation_counts'          => $inv_counts,
        ];
    }
}
