<?php
defined('ABSPATH') || exit;

final class POB_EC_Admin {
    const MENU_SLUG = 'pob-exclusive-community';

    public static function boot() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_pob_ec_admin_action', [__CLASS__, 'handle_post']);
    }

    public static function menu() {
        add_menu_page('POB Exclusive & Communities', 'POB Communities', 'manage_options', self::MENU_SLUG, [__CLASS__, 'render'], 'dashicons-groups', 31);
    }

    public static function handle_post() {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('pob_ec_admin_action');
        $act = sanitize_key((string) ($_POST['ec_action'] ?? ''));
        $uid = get_current_user_id();
        $notice = 'Saved cleanly.';

        if ($act === 'set_exclusive') {
            $res = POB_EC_Core::set_exclusive_status(absint($_POST['user_id'] ?? 0), !empty($_POST['grant']), $uid, sanitize_text_field((string) ($_POST['note'] ?? '')));
            $notice = is_wp_error($res) ? 'Error: ' . $res->get_error_message() : 'Exclusive status updated cleanly.';
        } elseif ($act === 'save_community') {
            $res = POB_EC_Core::save_community([
                'id'                  => absint($_POST['id'] ?? 0),
                'name'                => wp_unslash((string) ($_POST['name'] ?? '')),
                'leader_user_id'      => absint($_POST['leader_user_id'] ?? 0),
                'leader_name'         => wp_unslash((string) ($_POST['leader_name'] ?? '')),
                'specialization'      => wp_unslash((string) ($_POST['specialization'] ?? '')),
                'badge_label'         => wp_unslash((string) ($_POST['badge_label'] ?? '')),
                'logo_url'            => wp_unslash((string) ($_POST['logo_url'] ?? '')),
                'description'         => wp_unslash((string) ($_POST['description'] ?? '')),
                'verification_status' => sanitize_key((string) ($_POST['verification_status'] ?? 'community_member')),
                'status'              => sanitize_key((string) ($_POST['status'] ?? 'active')),
                'is_public'           => !empty($_POST['is_public']) ? 1 : 0,
            ], $uid);
            $notice = is_wp_error($res) ? 'Error: ' . $res->get_error_message() : 'Community saved cleanly.';
        } elseif ($act === 'badge_update') {
            global $wpdb;
            $bt = POB_EC_Schema::table('badges');
            $bid = absint($_POST['badge_id'] ?? 0);
            $ds = sanitize_key((string) ($_POST['display_status'] ?? 'active'));
            $ver = sanitize_key((string) ($_POST['verification_status'] ?? 'community_member'));
            if ($bid > 0) {
                $wpdb->update($bt, [
                    'display_status'      => in_array($ds, ['active', 'hidden', 'revoked'], true) ? $ds : 'active',
                    'verification_status' => in_array($ver, ['community_member', 'leader_confirmed', 'admin_verified'], true) ? $ver : 'community_member',
                    'is_public_approved'  => !empty($_POST['is_public_approved']) ? 1 : 0,
                    'removal_requested'   => 0,
                    'revoked_at'          => $ds === 'revoked' ? POB_EC_Core::now_utc() : null,
                    'updated_at'          => POB_EC_Core::now_utc(),
                ], ['id' => $bid]);
                POB_EC_Core::log_audit('badge_membership', $bid, $uid, 'admin', 'admin_badge_update', '', $ds);
            }
        } elseif ($act === 'record_qa') {
            $res = POB_EC_Core::record_qa_assessment([
                'freelancer_user_id'        => absint($_POST['freelancer_user_id'] ?? 0),
                'community_id'              => absint($_POST['community_id'] ?? 0),
                'portfolio_score'           => $_POST['portfolio_score'] ?? '',
                'specialization'            => wp_unslash((string) ($_POST['specialization'] ?? '')),
                'delivery_observations'     => wp_unslash((string) ($_POST['delivery_observations'] ?? '')),
                'conduct_concerns'          => wp_unslash((string) ($_POST['conduct_concerns'] ?? '')),
                'mentorship_required'       => !empty($_POST['mentorship_required']),
                'recommendations'           => wp_unslash((string) ($_POST['recommendations'] ?? '')),
            ], $uid);
            $notice = is_wp_error($res) ? 'Error: ' . $res->get_error_message() : 'Private QA assessment recorded.';
        } elseif ($act === 'category_decision') {
            $res = POB_EC_Core::apply_admin_category_decision(absint($_POST['freelancer_user_id'] ?? 0), sanitize_key((string) ($_POST['decision'] ?? '')), $uid, wp_unslash((string) ($_POST['note'] ?? '')));
            $notice = is_wp_error($res) ? 'Error: ' . $res->get_error_message() : 'Category governance decision recorded cleanly.';
        }

        wp_safe_redirect(add_query_arg(['page' => self::MENU_SLUG, 'ec_notice' => rawurlencode($notice)], admin_url('admin.php')));
        exit;
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.');
        }
        global $wpdb;
        $ct = POB_EC_Schema::table('communities');
        $bt = POB_EC_Schema::table('badges');
        $qa_t = POB_EC_Schema::table('qa_assessments');
        $comms = $wpdb->get_results("SELECT * FROM $ct ORDER BY id DESC", ARRAY_A) ?: [];
        $badges = $wpdb->get_results("SELECT b.*, c.name AS community_name FROM $bt b LEFT JOIN $ct c ON c.id = b.community_id ORDER BY b.id DESC LIMIT 60", ARRAY_A) ?: [];
        $qas = $wpdb->get_results("SELECT * FROM $qa_t ORDER BY id DESC LIMIT 40", ARRAY_A) ?: [];

        echo '<div class="wrap"><h1>POB Exclusive Freelancer &amp; Community Management</h1>';
        if (!empty($_GET['ec_notice'])) {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['ec_notice']))) . '</p></div>';
        }

        echo '<h2>1. Exclusive Freelancer Status</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:14px;border:1px solid #ccd0d4;margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">';
        wp_nonce_field('pob_ec_admin_action');
        echo '<input type="hidden" name="action" value="pob_ec_admin_action"/><input type="hidden" name="ec_action" value="set_exclusive"/>';
        echo '<label>User ID: <input type="number" name="user_id" required style="width:90px"/></label>';
        echo '<label><input type="checkbox" name="grant" value="1" checked/> Grant Exclusive Status</label>';
        echo '<label>Note: <input type="text" name="note" placeholder="Authorization note"/></label>';
        echo '<button class="button button-primary">Update Exclusive Status</button></form>';

        echo '<h2>2. Create / Update Community</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:14px;border:1px solid #ccd0d4;margin-bottom:16px;display:grid;gap:8px;max-width:720px;">';
        wp_nonce_field('pob_ec_admin_action');
        echo '<input type="hidden" name="action" value="pob_ec_admin_action"/><input type="hidden" name="ec_action" value="save_community"/>';
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap;"><input type="text" name="name" placeholder="Community Name" required style="flex:1"/> <input type="number" name="leader_user_id" placeholder="Leader User ID" required style="width:130px"/> <input type="text" name="leader_name" placeholder="Leader Display Name"/></div>';
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap;"><input type="text" name="specialization" placeholder="Specialization" style="flex:1"/> <input type="text" name="badge_label" placeholder="Badge Label" style="flex:1"/></div>';
        echo '<input type="url" name="logo_url" placeholder="Authorized Community Logo URL"/>';
        echo '<textarea name="description" rows="2" placeholder="Community description..."></textarea>';
        echo '<div style="display:flex;gap:12px;align-items:center;"><select name="verification_status"><option value="community_member">Community Membership Wording</option><option value="verified_certification">Confirmed Certification Wording</option></select><select name="status"><option value="active">Active</option><option value="suspended">Suspended</option></select><label><input type="checkbox" name="is_public" value="1" checked/> Public Directory</label><button class="button button-primary">Save Community</button></div></form>';

        echo '<h2>3. Active &amp; Suspended Communities</h2><table class="widefat striped" style="margin-bottom:20px;"><thead><tr><th>ID</th><th>Name</th><th>Leader</th><th>Specialization</th><th>Status</th></tr></thead><tbody>';
        foreach ($comms as $c) {
            echo '<tr><td>' . (int) $c['id'] . '</td><td>' . esc_html($c['name']) . '</td><td>' . esc_html($c['leader_name']) . ' (#' . (int) $c['leader_user_id'] . ')</td><td>' . esc_html($c['specialization']) . '</td><td>' . esc_html($c['status']) . '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>4. Community Badges &amp; Memberships</h2><table class="widefat striped" style="margin-bottom:20px;"><thead><tr><th>ID</th><th>Freelancer</th><th>Community</th><th>Origin</th><th>Consent</th><th>Verification / Visibility</th><th>Save</th></tr></thead><tbody>';
        foreach ($badges as $b) {
            $u = get_userdata((int) $b['freelancer_user_id']);
            echo '<tr><td>' . (int) $b['id'] . '</td><td>' . esc_html($u ? $u->display_name : '#' . $b['freelancer_user_id']) . '</td><td>' . esc_html($b['community_name']) . '</td><td>' . esc_html($b['membership_origin']) . '</td><td>' . esc_html($b['consent_status']) . (!empty($b['removal_requested']) ? '<br><span style="color:#b32d2e;">Removal Requested</span>' : '') . '</td>';
            echo '<td colspan="2"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">';
            wp_nonce_field('pob_ec_admin_action');
            echo '<input type="hidden" name="action" value="pob_ec_admin_action"/><input type="hidden" name="ec_action" value="badge_update"/><input type="hidden" name="badge_id" value="' . (int) $b['id'] . '"/>';
            echo '<select name="verification_status"><option value="community_member"' . selected($b['verification_status'], 'community_member', false) . '>Member</option><option value="leader_confirmed"' . selected($b['verification_status'], 'leader_confirmed', false) . '>Leader Confirmed</option><option value="admin_verified"' . selected($b['verification_status'], 'admin_verified', false) . '>Admin Verified</option></select>';
            echo '<select name="display_status"><option value="active"' . selected($b['display_status'], 'active', false) . '>Active</option><option value="hidden"' . selected($b['display_status'], 'hidden', false) . '>Hidden</option><option value="revoked"' . selected($b['display_status'], 'revoked', false) . '>Revoked</option></select>';
            echo '<label><input type="checkbox" name="is_public_approved" value="1"' . checked(!empty($b['is_public_approved']), true, false) . '/> Public</label>';
            echo '<button class="button button-small">Update</button></form></td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>5. Private Quality Assurance &amp; Category Governance</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:14px;border:1px solid #ccd0d4;margin-bottom:14px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">';
        wp_nonce_field('pob_ec_admin_action');
        echo '<input type="hidden" name="action" value="pob_ec_admin_action"/><input type="hidden" name="ec_action" value="category_decision"/>';
        echo '<input type="number" name="freelancer_user_id" placeholder="Freelancer User ID" required style="width:140px"/>';
        echo '<select name="decision"><option value="retain">Retain Existing Category</option><option value="recommend_mentorship">Recommend Mentorship</option><option value="request_improvements">Request Quality Improvements</option><option value="reclassify_rising_talent">Reclassify as Rising Talent Freelancer</option></select>';
        echo '<input type="text" name="note" placeholder="Audit justification"/>';
        echo '<button class="button button-primary">Apply Admin Category Decision</button></form>';

        echo '<table class="widefat striped"><thead><tr><th>ID</th><th>Freelancer</th><th>Assessor</th><th>Score</th><th>1st Paid Order</th><th>Mentorship</th><th>Assessed (UTC)</th></tr></thead><tbody>';
        foreach ($qas as $q) {
            echo '<tr><td>' . (int) $q['id'] . '</td><td>#' . (int) $q['freelancer_user_id'] . '</td><td>' . esc_html($q['assessor_type']) . '</td><td>' . ($q['portfolio_score'] !== null ? esc_html($q['portfolio_score'] . '/10') : '—') . '</td><td>' . ($q['first_paid_service_order_id'] ? '#' . (int) $q['first_paid_service_order_id'] : 'None') . '</td><td>' . (!empty($q['mentorship_required']) ? 'Yes' : 'No') . '</td><td>' . esc_html($q['assessed_at']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
