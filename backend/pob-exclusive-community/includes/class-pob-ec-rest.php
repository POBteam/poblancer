<?php
defined('ABSPATH') || exit;

final class POB_EC_REST {
    public static function boot() {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function auth_permission() {
        return is_user_logged_in();
    }

    public static function admin_permission() {
        return current_user_can('manage_options') && !POB_EC_Core::is_dedicated_ai_actor(get_current_user_id());
    }

    public static function ai_permission() {
        return POB_EC_Core::can_access_ai_endpoints(get_current_user_id());
    }

    public static function register_routes() {
        register_rest_route('poblancer/v1', '/community/public', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'public_directory'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('poblancer/v1', '/community/badges', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'public_badges'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('poblancer/v1', '/community/my', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'my_community'],
            'permission_callback' => [__CLASS__, 'auth_permission'],
        ]);

        register_rest_route('poblancer/v1', '/community/membership', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'membership_action'],
            'permission_callback' => [__CLASS__, 'auth_permission'],
        ]);

        register_rest_route('poblancer/v1', '/community/invitations', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'invitations_action'],
            'permission_callback' => [__CLASS__, 'auth_permission'],
        ]);

        register_rest_route('poblancer/v1', '/community/admin', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'admin_read'], 'permission_callback' => [__CLASS__, 'admin_permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'admin_write'], 'permission_callback' => [__CLASS__, 'admin_permission']],
        ]);

        register_rest_route('poblancer/v1', '/community/ai', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'ai_read'], 'permission_callback' => [__CLASS__, 'ai_permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'ai_write'], 'permission_callback' => [__CLASS__, 'ai_permission']],
        ]);
    }

    public static function public_badges($r) {
        $id = absint($r['id'] ?? 0);
        $ids_raw = sanitize_text_field((string) ($r['ids'] ?? ''));
        if ($id > 0 && $ids_raw === '') {
            $res = new WP_REST_Response(POB_EC_Core::format_public_badge_payload($id));
            $res->header('Cache-Control', 'public, max-age=60');
            return $res;
        }
        $ids = array_slice(array_unique(array_filter(array_map('absint', explode(',', $ids_raw)))), 0, 40);
        $map = [];
        foreach ($ids as $target) {
            $map[(string) $target] = POB_EC_Core::format_public_badge_payload($target);
        }
        $res = new WP_REST_Response(['items' => $map]);
        $res->header('Cache-Control', 'public, max-age=60');
        return $res;
    }

    public static function public_directory($r) {
        $invite = sanitize_text_field((string) ($r['invite'] ?? ''));
        if ($invite !== '') {
            $out = POB_EC_Core::validate_invitation_token($invite);
            if (is_wp_error($out)) {
                return $out;
            }
            $res = new WP_REST_Response(['invite' => $out]);
            $res->header('Cache-Control', 'no-store');
            return $res;
        }

        global $wpdb;
        $ct = POB_EC_Schema::table('communities');
        $bt = POB_EC_Schema::table('badges');
        $posts_t = $wpdb->posts;
        $slug = sanitize_title((string) ($r['slug'] ?? ''));
        $page = max(1, absint($r['page'] ?? 1));
        $per_page = max(1, min(100, absint($r['per_page'] ?? 24)));
        $offset = ($page - 1) * $per_page;

        if ($slug !== '') {
            $comm = POB_EC_Core::get_community($slug);
            if (!$comm || $comm['status'] !== 'active' || !$comm['is_public']) {
                return new WP_Error('pob_ec_404', 'Community not found.', ['status' => 404]);
            }
            $member_from = "FROM $bt b
                INNER JOIN $posts_t p ON p.post_type = 'freelancer' AND p.post_status = 'publish'
                    AND (p.ID = b.freelancer_post_id OR (b.freelancer_post_id = 0 AND p.ID = (
                        SELECT p2.ID FROM $posts_t p2 WHERE p2.post_type = 'freelancer' AND p2.post_author = b.freelancer_user_id AND p2.post_status = 'publish' ORDER BY p2.ID DESC LIMIT 1
                    )))
                WHERE b.community_id = %d AND b.consent_status = 'accepted' AND b.display_status = 'active' AND b.is_public_approved = 1";

            $total_members = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) $member_from", $comm['id']));
            $total_pages = max(1, (int) ceil($total_members / $per_page));
            if ($page > $total_pages) {
                $page = $total_pages;
                $offset = ($page - 1) * $per_page;
            }

            $members = $wpdb->get_results($wpdb->prepare(
                "SELECT b.freelancer_user_id, p.ID AS resolved_post_id, b.badge_name, b.verification_status, b.awarded_at
                 $member_from
                 ORDER BY b.id DESC LIMIT %d OFFSET %d",
                $comm['id'],
                $per_page,
                $offset
            ), ARRAY_A) ?: [];

            $member_list = [];
            $author_ids = [];
            foreach ($members as $m) {
                $uid = (int) $m['freelancer_user_id'];
                $pid = (int) $m['resolved_post_id'];
                $u = get_userdata($uid);
                $tier = POB_EC_Core::get_freelancer_tier($uid, $pid);
                $author_ids[] = $uid;
                $member_list[] = [
                    'user_id'    => $uid,
                    'post_id'    => $pid,
                    'name'       => get_the_title($pid) ?: ($u ? $u->display_name : ''),
                    'slug'       => get_post_field('post_name', $pid),
                    'avatar'     => get_the_post_thumbnail_url($pid, 'thumbnail') ?: '',
                    'job_title'  => (string) get_post_meta($pid, '_freelancer_job_title', true),
                    'tier'       => $tier['clean'],
                    'exclusive'  => POB_EC_Core::is_exclusive($uid),
                    'badge'      => POB_EC_Core::badge_display_text($m['badge_name'], $m['verification_status'], $comm['name']),
                    'verified'   => in_array($m['verification_status'], ['leader_confirmed', 'admin_verified', 'verified_certification'], true),
                ];
            }

            $services = [];
            if ($author_ids) {
                $srv_posts = get_posts([
                    'post_type'      => 'service',
                    'post_status'    => 'publish',
                    'author__in'     => array_values(array_unique($author_ids)),
                    'posts_per_page' => 24,
                ]);
                foreach ($srv_posts as $sp) {
                    $services[] = [
                        'id'     => $sp->ID,
                        'title'  => $sp->post_title,
                        'slug'   => $sp->post_name,
                        'author' => get_the_author_meta('display_name', $sp->post_author),
                        'image'  => get_the_post_thumbnail_url($sp->ID, 'medium') ?: '',
                    ];
                }
            }

            $res = new WP_REST_Response([
                'community'  => $comm,
                'members'    => $member_list,
                'services'   => $services,
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $per_page,
                    'total'       => $total_members,
                    'total_pages' => $total_pages,
                ],
            ]);
            $res->header('Cache-Control', 'public, max-age=60');
            return $res;
        }

        $total_comms = (int) $wpdb->get_var("SELECT COUNT(*) FROM $ct WHERE status = 'active' AND is_public = 1");
        $total_comm_pages = max(1, (int) ceil($total_comms / $per_page));
        if ($page > $total_comm_pages) {
            $page = $total_comm_pages;
            $offset = ($page - 1) * $per_page;
        }
        $comms = $wpdb->get_results($wpdb->prepare(
            "SELECT c.*, COUNT(b.id) AS member_count
             FROM $ct c
             LEFT JOIN $bt b ON b.community_id = c.id AND b.consent_status = 'accepted' AND b.display_status = 'active' AND b.is_public_approved = 1
             WHERE c.status = 'active' AND c.is_public = 1
             GROUP BY c.id
             ORDER BY c.id DESC
             LIMIT %d OFFSET %d",
            $per_page,
            $offset
        ), ARRAY_A) ?: [];
        foreach ($comms as &$c) {
            $c['id'] = (int) $c['id'];
            $c['member_count'] = (int) $c['member_count'];
            $c['achievements'] = json_decode((string) $c['achievements_json'], true) ?: [];
            unset($c['achievements_json']);
        }
        $res = new WP_REST_Response([
            'communities' => $comms,
            'pagination'  => [
                'page'        => $page,
                'per_page'    => $per_page,
                'total'       => $total_comms,
                'total_pages' => $total_comm_pages,
            ],
        ]);
        $res->header('Cache-Control', 'public, max-age=60');
        return $res;
    }

    public static function my_community($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $exclusive = POB_EC_Core::is_exclusive($uid);
        $tier = POB_EC_Core::get_freelancer_tier($uid);
        $bt = POB_EC_Schema::table('badges');
        $ct = POB_EC_Schema::table('communities');
        $inv_t = POB_EC_Schema::table('invitations');
        $qa_t = POB_EC_Schema::table('qa_assessments');

        $affiliations = $wpdb->get_results($wpdb->prepare(
            "SELECT b.*, c.name AS community_name, c.slug AS community_slug, c.leader_name AS comm_leader
             FROM $bt b
             JOIN $ct c ON c.id = b.community_id
             WHERE b.freelancer_user_id = %d ORDER BY b.id DESC",
            $uid
        ), ARRAY_A) ?: [];

        $led = [];
        $selected_cid = absint($r['community_id'] ?? 0);
        $active_comm = null;
        $members = [];
        $invitations = [];
        $qa_summary = null;
        $qa_notes = [];

        if ($exclusive) {
            $led = POB_EC_Core::get_leader_communities($uid);
            if ($led) {
                $active_comm = $led[0];
                if ($selected_cid > 0) {
                    foreach ($led as $lc) {
                        if ($lc['id'] === $selected_cid) {
                            $active_comm = $lc;
                            break;
                        }
                    }
                }
                $cid = (int) $active_comm['id'];
                $mem_rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM $bt WHERE community_id = %d ORDER BY id DESC LIMIT 120",
                    $cid
                ), ARRAY_A) ?: [];
                foreach ($mem_rows as $mr) {
                    $muid = (int) $mr['freelancer_user_id'];
                    $mu = get_userdata($muid);
                    $mtier = POB_EC_Core::get_freelancer_tier($muid, (int) $mr['freelancer_post_id']);
                    $so = POB_EC_Core::paid_service_order_summary($muid);
                    // Expose strictly aggregate marketplace & consultancy metrics (NO private contacts/messages)
                    $members[] = [
                        'badge_id'             => (int) $mr['id'],
                        'freelancer_user_id'   => $muid,
                        'freelancer_post_id'   => (int) $mr['freelancer_post_id'],
                        'name'                 => $mu ? $mu->display_name : 'Freelancer #' . $muid,
                        'profile_slug'         => $mtier['post_id'] ? get_post_field('post_name', $mtier['post_id']) : '',
                        'tier'                 => $mtier['clean'],
                        'consent_status'       => $mr['consent_status'],
                        'display_status'       => $mr['display_status'],
                        'verification_status'  => $mr['verification_status'],
                        'training_confirmed'   => !empty($mr['training_confirmed']),
                        'mentorship_requested' => !empty($mr['mentorship_requested']),
                        'removal_requested'    => !empty($mr['removal_requested']),
                        'paid_orders_count'    => $so['paid_order_count'],
                        'consultancy_metrics'  => $so['consultancy_metrics'],
                    ];
                }
                $inv_rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT id, student_name, student_email, training_program, training_confirmed_by_leader, status, expires_at, created_at FROM $inv_t WHERE community_id = %d ORDER BY id DESC LIMIT 150",
                    $cid
                ), ARRAY_A) ?: [];
                $invitations = $inv_rows;
                $qa_summary = POB_EC_Core::community_summary($cid);
                // Community-specific sanitized QA observations (omitting customer/payment details)
                $qa_notes = $wpdb->get_results($wpdb->prepare(
                    "SELECT freelancer_user_id, mentorship_required, recommendations, specialization, assessed_at FROM $qa_t WHERE community_id = %d ORDER BY id DESC LIMIT 50",
                    $cid
                ), ARRAY_A) ?: [];
            }
        }

        $res = new WP_REST_Response([
            'user_id'          => $uid,
            'tier'             => $tier['clean'],
            'exclusive'        => $exclusive,
            'affiliations'     => $affiliations,
            'led_communities'  => $led,
            'active_community' => $active_comm,
            'members'          => $members,
            'invitations'      => $invitations,
            'qa_summary'       => $qa_summary,
            'qa_notes'         => $qa_notes,
        ]);
        $res->header('Cache-Control', 'private, no-store');
        return $res;
    }

    public static function membership_action($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = (array) $r->get_json_params();
        $action = sanitize_key((string) ($b['action'] ?? ''));

        if ($action === 'respond_consent') {
            $badge_id = absint($b['badge_id'] ?? 0);
            $accept = !empty($b['accept']);
            $out = POB_EC_Core::respond_member_consent($badge_id, $uid, $accept);
            return is_wp_error($out) ? $out : ['ok' => true, 'badges' => $out, 'message' => $accept ? 'Community membership confirmed.' : 'Invitation declined.'];
        }

        // Remaining leader actions require Exclusive status
        if (!POB_EC_Core::is_exclusive($uid) && !current_user_can('manage_options')) {
            return new WP_Error('pob_ec_403', 'Exclusive Freelancer community leader access required.', ['status' => 403]);
        }

        if ($action === 'search_freelancers') {
            $q = sanitize_text_field((string) ($b['query'] ?? ''));
            if (mb_strlen($q) < 2) {
                return ['ok' => true, 'results' => []];
            }
            $posts = get_posts([
                'post_type'      => 'freelancer',
                'post_status'    => 'publish',
                's'              => $q,
                'posts_per_page' => 12,
            ]);
            $results = [];
            foreach ($posts as $p) {
                $fuid = (int) $p->post_author;
                if ($fuid === $uid) {
                    continue;
                }
                $tier = POB_EC_Core::get_freelancer_tier($fuid, $p->ID);
                $results[] = [
                    'user_id' => $fuid,
                    'post_id' => $p->ID,
                    'name'    => $p->post_title,
                    'tier'    => $tier['clean'],
                ];
            }
            return ['ok' => true, 'results' => $results];
        }

        $cid = absint($b['community_id'] ?? 0);
        $comm = POB_EC_Core::get_community($cid);
        if (!$comm || ((int) $comm['leader_user_id'] !== $uid && !current_user_can('manage_options'))) {
            return new WP_Error('pob_ec_403', 'You do not lead this community.', ['status' => 403]);
        }

        if ($action === 'propose_member') {
            $target_uid = absint($b['freelancer_user_id'] ?? 0);
            $confirmed = !empty($b['training_confirmed']);
            $out = POB_EC_Core::propose_member_affiliation($cid, $target_uid, $uid, [
                'membership_origin'   => 'existing_freelancer',
                'training_confirmed'  => $confirmed,
                'verification_status' => $confirmed ? 'leader_confirmed' : 'community_member',
            ]);
            return is_wp_error($out) ? $out : ['ok' => true, 'member' => $out, 'message' => 'Membership invitation sent. Freelancer confirmation is required before public display.'];
        }

        $badge_id = absint($b['badge_id'] ?? 0);
        $bt = POB_EC_Schema::table('badges');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bt WHERE id = %d AND community_id = %d", $badge_id, $cid), ARRAY_A);
        if (!$row) {
            return new WP_Error('pob_ec_404', 'Membership record not found in your community.', ['status' => 404]);
        }

        if ($action === 'recommend_mentorship') {
            $wpdb->update($bt, ['mentorship_requested' => 1, 'updated_at' => POB_EC_Core::now_utc()], ['id' => $badge_id]);
            POB_EC_Core::log_audit('badge_membership', $badge_id, $uid, 'leader', 'mentorship_recommended', '', '1', sanitize_text_field((string) ($b['note'] ?? '')));
            return ['ok' => true, 'message' => 'Mentorship recommendation recorded for POB QA team.'];
        }
        if ($action === 'request_removal') {
            $reason = sanitize_text_field((string) ($b['reason'] ?? 'Incorrect or inactive affiliation'));
            $wpdb->update($bt, ['removal_requested' => 1, 'removal_reason' => $reason, 'updated_at' => POB_EC_Core::now_utc()], ['id' => $badge_id]);
            POB_EC_Core::log_audit('badge_membership', $badge_id, $uid, 'leader', 'removal_requested', $row['display_status'], 'requested', $reason);
            return ['ok' => true, 'message' => 'Removal request submitted for administrator review.'];
        }

        return new WP_Error('pob_ec_act', 'Unknown membership action.', ['status' => 422]);
    }

    public static function invitations_action($r) {
        $uid = get_current_user_id();
        $b = (array) $r->get_json_params();
        $cid = absint($b['community_id'] ?? 0);
        $comm = POB_EC_Core::get_community($cid);
        $is_admin = current_user_can('manage_options');
        if (!$comm || ((!POB_EC_Core::is_exclusive($uid) || (int) $comm['leader_user_id'] !== $uid) && !$is_admin)) {
            return new WP_Error('pob_ec_403', 'Authorized community leader access required.', ['status' => 403]);
        }
        $action = sanitize_key((string) ($b['action'] ?? ''));

        if ($action === 'create_invite') {
            $out = POB_EC_Core::create_student_invitation($cid, $uid, (string) ($b['student_name'] ?? ''), (string) ($b['student_email'] ?? ''), (string) ($b['training_program'] ?? ''), !empty($b['training_confirmed']));
            return is_wp_error($out) ? $out : ['ok' => true, 'invite' => $out, 'message' => 'Student invitation link created.'];
        }
        if ($action === 'send_invite_email') {
            $out = POB_EC_Core::send_student_invitation_email(absint($b['invitation_id'] ?? 0), $uid, (string) ($b['raw_token'] ?? ''));
            return is_wp_error($out) ? $out : ['ok' => true, 'emailed' => $out, 'message' => 'Transactional invitation email sent to ' . $out['emailed_to'] . '.'];
        }
        if ($action === 'preview_csv') {
            $csv = (string) ($b['csv'] ?? '');
            return ['ok' => true, 'rows' => POB_EC_Core::preview_csv_invitations($cid, $csv)];
        }
        if ($action === 'send_csv') {
            $csv = (string) ($b['csv'] ?? '');
            $rows = POB_EC_Core::preview_csv_invitations($cid, $csv);
            $created = [];
            $skipped = [];
            foreach ($rows as $row) {
                if ($row['state'] !== 'ready') {
                    $skipped[] = $row;
                    continue;
                }
                $res = POB_EC_Core::create_student_invitation($cid, $uid, $row['name'], $row['email'], $row['program'], !empty($b['training_confirmed']));
                if (is_wp_error($res)) {
                    $skipped[] = array_merge($row, ['reason' => $res->get_error_message()]);
                } else {
                    $created[] = $res;
                }
            }
            return ['ok' => true, 'created' => $created, 'skipped' => $skipped, 'message' => count($created) . ' invitation(s) generated.'];
        }
        return new WP_Error('pob_ec_act', 'Unknown invitation action.', ['status' => 422]);
    }

    public static function admin_read($r) {
        global $wpdb;
        $ct = POB_EC_Schema::table('communities');
        $bt = POB_EC_Schema::table('badges');
        $qa_t = POB_EC_Schema::table('qa_assessments');
        $comms = $wpdb->get_results("SELECT * FROM $ct ORDER BY id DESC", ARRAY_A) ?: [];
        $badges = $wpdb->get_results("SELECT b.*, c.name AS community_name FROM $bt b LEFT JOIN $ct c ON c.id = b.community_id ORDER BY b.id DESC LIMIT 200", ARRAY_A) ?: [];
        $qa = $wpdb->get_results("SELECT * FROM $qa_t ORDER BY id DESC LIMIT 100", ARRAY_A) ?: [];
        return ['communities' => $comms, 'badges' => $badges, 'qa_assessments' => $qa];
    }

    public static function admin_write($r) {
        $uid = get_current_user_id();
        $b = (array) $r->get_json_params();
        $act = sanitize_key((string) ($b['action'] ?? ''));
        if ($act === 'set_exclusive') {
            return POB_EC_Core::set_exclusive_status(absint($b['user_id'] ?? 0), !empty($b['grant']), $uid, (string) ($b['note'] ?? ''));
        }
        if ($act === 'save_community') {
            return POB_EC_Core::save_community($b, $uid);
        }
        if ($act === 'category_decision') {
            return POB_EC_Core::apply_admin_category_decision(absint($b['user_id'] ?? 0), sanitize_key((string) ($b['decision'] ?? '')), $uid, (string) ($b['note'] ?? ''));
        }
        if ($act === 'record_qa') {
            return POB_EC_Core::record_qa_assessment($b, $uid);
        }
        if ($act === 'badge_status') {
            global $wpdb;
            $bt = POB_EC_Schema::table('badges');
            $bid = absint($b['badge_id'] ?? 0);
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bt WHERE id = %d", $bid), ARRAY_A);
            if (!$row) {
                return new WP_Error('pob_ec_404', 'Badge not found.', ['status' => 404]);
            }
            $ds = in_array($b['display_status'] ?? '', ['active', 'hidden', 'revoked'], true) ? $b['display_status'] : $row['display_status'];
            $ver = in_array($b['verification_status'] ?? '', ['community_member', 'leader_confirmed', 'admin_verified'], true) ? $b['verification_status'] : $row['verification_status'];
            $wpdb->update($bt, [
                'display_status'      => $ds,
                'verification_status' => $ver,
                'is_public_approved'  => isset($b['is_public_approved']) ? (!empty($b['is_public_approved']) ? 1 : 0) : (int) $row['is_public_approved'],
                'revoked_at'          => $ds === 'revoked' ? POB_EC_Core::now_utc() : null,
                'removal_requested'   => 0,
                'updated_at'          => POB_EC_Core::now_utc(),
            ], ['id' => $bid]);
            POB_EC_Core::log_audit('badge_membership', $bid, $uid, 'admin', 'badge_updated', $row['display_status'], $ds);
            return ['ok' => true];
        }
        return new WP_Error('pob_ec_act', 'Unknown admin action.', ['status' => 422]);
    }

    public static function ai_read($r) {
        global $wpdb;
        $mode = sanitize_key((string) ($r['mode'] ?? 'changed'));
        $bt = POB_EC_Schema::table('badges');
        $qa_t = POB_EC_Schema::table('qa_assessments');
        $ct = POB_EC_Schema::table('communities');

        if ($mode === 'weekly_report') {
            $cid = absint($r['community_id'] ?? 0);
            if ($cid > 0) {
                return ['community' => POB_EC_Core::get_community($cid), 'summary' => POB_EC_Core::community_summary($cid)];
            }
            $all = $wpdb->get_results("SELECT id, name, slug FROM $ct WHERE status = 'active'", ARRAY_A) ?: [];
            $reports = [];
            foreach ($all as $c) {
                $reports[] = ['community' => $c, 'summary' => POB_EC_Core::community_summary((int) $c['id'])];
            }
            return ['generated_at' => POB_EC_Core::now_utc(), 'reports' => $reports];
        }

        // Default: activity-driven delta feed so POB AI only reviews new/updated records!
        $rows = $wpdb->get_results(
            "SELECT DISTINCT b.freelancer_user_id, b.community_id, b.verification_status, b.membership_origin, b.training_confirmed, b.mentorship_requested
             FROM $bt b WHERE b.consent_status = 'accepted' AND b.display_status = 'active'
             ORDER BY b.id DESC LIMIT 100",
            ARRAY_A
        ) ?: [];
        $records = [];
        foreach ($rows as $row) {
            $fuid = (int) $row['freelancer_user_id'];
            $cur_sig = POB_EC_Core::freelancer_activity_signature($fuid);
            $last_qa = $wpdb->get_row($wpdb->prepare(
                "SELECT id, portfolio_score, activity_signature, assessed_at FROM $qa_t WHERE freelancer_user_id = %d ORDER BY id DESC LIMIT 1",
                $fuid
            ), ARRAY_A);
            $needs_review = !$last_qa || $last_qa['activity_signature'] !== $cur_sig;
            if ($mode === 'changed' && !$needs_review) {
                continue;
            }
            $tier = POB_EC_Core::get_freelancer_tier($fuid);
            $so = POB_EC_Core::paid_service_order_summary($fuid);
            $records[] = [
                'freelancer_user_id'   => $fuid,
                'freelancer_post_id'   => $tier['post_id'],
                'category'             => $tier['clean'],
                'training_origin'      => get_user_meta($fuid, POB_EC_Core::META_TRAINING_ORIGIN, true) ?: null,
                'community_id'         => (int) $row['community_id'],
                'verification_status'  => $row['verification_status'],
                'mentorship_requested' => !empty($row['mentorship_requested']),
                'paid_orders_count'    => $so['paid_order_count'],
                'first_paid_order_id'  => $so['first_paid_order_id'],
                'consultancy_metrics'  => $so['consultancy_metrics'],
                'activity_signature'   => $cur_sig,
                'last_qa'              => $last_qa,
                'needs_review'         => $needs_review,
            ];
        }
        return ['mode' => $mode, 'count' => count($records), 'records' => $records];
    }

    public static function ai_write($r) {
        $b = (array) $r->get_json_params();
        $act = sanitize_key((string) ($b['action'] ?? 'record_qa'));
        // Enforce explicit guard: AI cannot change categories, revoke certifications, or remove members
        if (in_array($act, ['category_decision', 'revoke_badge', 'remove_member', 'set_exclusive', 'badge_status'], true)) {
            return new WP_Error('pob_ec_ai_guard', 'Automated AI processes cannot independently change freelancer categories, revoke certifications, or remove community membership.', ['status' => 403]);
        }
        if ($act === 'recommend_mentorship') {
            global $wpdb;
            $fid = absint($b['freelancer_user_id'] ?? 0);
            $cid = absint($b['community_id'] ?? 0);
            if (!$fid || !get_userdata($fid)) {
                return new WP_Error('pob_ec_user', 'Freelancer not found.', ['status' => 404]);
            }
            $bt = POB_EC_Schema::table('badges');
            $where = ['freelancer_user_id' => $fid];
            if ($cid > 0) {
                $where['community_id'] = $cid;
            }
            $wpdb->update($bt, ['mentorship_requested' => 1, 'updated_at' => POB_EC_Core::now_utc()], $where);
            $qa = POB_EC_Core::record_qa_assessment([
                'freelancer_user_id'  => $fid,
                'community_id'        => $cid,
                'mentorship_required' => 1,
                'recommendations'     => (string) ($b['recommendations'] ?? $b['note'] ?? 'Mentorship recommended by POB AI review.'),
                'delivery_observations'=> (string) ($b['delivery_observations'] ?? ''),
            ], get_current_user_id());
            return is_wp_error($qa) ? $qa : ['ok' => true, 'mentorship_recommended' => true, 'assessment' => $qa];
        }
        if ($act !== 'record_qa') {
            return new WP_Error('pob_ec_act', 'Unsupported AI action.', ['status' => 422]);
        }
        $out = POB_EC_Core::record_qa_assessment($b, get_current_user_id());
        return is_wp_error($out) ? $out : ['ok' => true, 'assessment' => $out];
    }
}
