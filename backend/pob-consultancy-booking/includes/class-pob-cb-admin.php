<?php
defined('ABSPATH') || exit;

final class POB_CB_Admin {
    const MENU_SLUG = 'pob-consultancy';

    public static function boot() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_pob_cb_admin_action', [__CLASS__, 'handle_post']);
    }

    public static function menu() {
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $conflicts = 0;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
            $conflicts = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status = 'late_payment_conflict' OR late_payment_flag = 1");
        }
        $label = 'POB Consultancy' . ($conflicts > 0 ? ' <span class="awaiting-mod">' . $conflicts . '</span>' : '');
        add_menu_page('POB Consultancy & Calls', $label, 'manage_options', self::MENU_SLUG, [__CLASS__, 'render'], 'dashicons-calendar-alt', 30);
    }

    private static function user_label($uid) {
        $u = get_userdata((int) $uid);
        return $u ? esc_html($u->display_name . ' (' . $u->user_email . ')') : 'User #' . (int) $uid;
    }

    public static function handle_post() {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('pob_cb_admin_action');
        $act = sanitize_key((string) ($_POST['cb_action'] ?? ''));
        $id = absint($_POST['request_id'] ?? 0);
        $notice = 'Updated.';

        if ($act === 'save_settings') {
            $mins = max(10, min(1440, (int) ($_POST['expiry_mins'] ?? 60)));
            update_option(POB_CB_Schema::OPTION_EXPIRY_MINS, $mins);
            $notice = 'Reservation expiry updated to ' . $mins . ' minutes.';
        } elseif ($id > 0 && in_array($act, ['force_confirm', 'mark_for_refund', 'save_note'], true)) {
            $res = POB_CB_REST::admin_resolve_conflict($id, $act, wp_unslash((string) ($_POST['admin_note'] ?? '')));
            $notice = is_wp_error($res) ? ('Error: ' . $res->get_error_message()) : 'Booking action saved cleanly.';
        }

        $redirect = add_query_arg(['page' => self::MENU_SLUG, 'cb_notice' => rawurlencode($notice)], admin_url('admin.php'));
        if ($id > 0 && $act !== 'save_settings') {
            $redirect = add_query_arg('detail_id', $id, $redirect);
        }
        wp_safe_redirect($redirect);
        exit;
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.');
        }
        POB_CB_Core::expire_stale_reservations();
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $type = sanitize_key((string) ($_GET['type'] ?? ''));
        $status = sanitize_key((string) ($_GET['status'] ?? ''));
        $search = sanitize_text_field((string) ($_GET['s'] ?? ''));
        $detail_id = absint($_GET['detail_id'] ?? 0);

        echo '<div class="wrap"><h1>POB Consultancy &amp; Call Booking</h1>';
        if (!empty($_GET['cb_notice'])) {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['cb_notice']))) . '</p></div>';
        }

        // Settings bar
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:12px 16px;border:1px solid #ccd0d4;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">';
        wp_nonce_field('pob_cb_admin_action');
        echo '<input type="hidden" name="action" value="pob_cb_admin_action"/><input type="hidden" name="cb_action" value="save_settings"/>';
        echo '<label><strong>Paid Booking Reservation Expiry (minutes):</strong> <input type="number" name="expiry_mins" min="10" max="1440" value="' . esc_attr(POB_CB_Core::reservation_expiry_minutes()) . '" style="width:90px"/></label>';
        echo '<button class="button button-primary">Save Setting</button></form>';

        // Detail panel if selected
        if ($detail_id > 0) {
            $item = POB_CB_Core::format_request($detail_id, get_current_user_id());
            if ($item) {
                $at = POB_CB_Schema::table('audit');
                $audits = $wpdb->get_results($wpdb->prepare("SELECT * FROM $at WHERE request_id = %d ORDER BY id DESC", $detail_id), ARRAY_A);
                echo '<div style="background:#fff;padding:16px 20px;border:1px solid #ccd0d4;margin:14px 0;">';
                echo '<h2>' . esc_html($item['ref_code']) . ' — ' . esc_html(strtoupper($item['request_type'])) . ' (' . esc_html($item['status']) . ')</h2>';
                echo '<p><strong>Customer:</strong> ' . self::user_label($item['customer_user_id']) . '<br>';
                echo '<strong>Freelancer:</strong> ' . self::user_label($item['freelancer_user_id']) . '<br>';
                if ($item['service_id']) {
                    echo '<strong>Service Gig:</strong> ' . esc_html($item['service_title']) . ' (#' . (int) $item['service_id'] . ')<br>';
                }
                if ($item['wc_order_id']) {
                    echo '<strong>WooCommerce Order:</strong> #' . (int) $item['wc_order_id'] . ($item['service_order_id'] ? ' · Service Order #' . (int) $item['service_order_id'] : '') . '<br>';
                }
                echo '<strong>Slot (Africa/Lagos):</strong> ' . esc_html($item['slot']['label'] ?? '—') . ' (' . (int) $item['duration_mins'] . ' mins)<br>';
                echo '<strong>Purpose:</strong> ' . esc_html($item['purpose']) . '</p>';
                echo '<p><strong>Requirements:</strong><br>' . nl2br(esc_html($item['requirements'])) . '</p>';
                if ($item['customer_contact_note'] || $item['freelancer_contact_note']) {
                    echo '<p><strong>Private Contact/Meeting Notes:</strong> Customer: ' . esc_html($item['customer_contact_note'] ?: '—') . ' | Freelancer: ' . esc_html($item['freelancer_contact_note'] ?: '—') . '</p>';
                }
                $slot_conflict = !empty($item['slot']['utc']) && !empty($item['slot_end']['utc']) && POB_CB_Core::has_slot_conflict((int) $item['freelancer_user_id'], $item['slot']['utc'], $item['slot_end']['utc'], (int) $item['id']);
                if ($item['late_payment_flag'] || $item['status'] === 'late_payment_conflict') {
                    echo '<div class="notice notice-error inline" style="margin:12px 0;padding:10px 14px;"><p><strong>Late-Payment Conflict Requires Staff Resolution:</strong> Payment arrived after reservation expiry or overlapped another booking.';
                    if ($slot_conflict) {
                        echo ' Another confirmed/held appointment currently occupies this slot, so force-confirmation is blocked to prevent double-booking — choose <em>Cancel for Refund</em>.';
                    }
                    echo '</p></div>';
                } elseif ($slot_conflict && $item['status'] !== 'confirmed' && $item['status'] !== 'completed') {
                    echo '<div class="notice notice-warning inline" style="margin:12px 0;padding:10px 14px;"><p><strong>Slot Overlap Detected:</strong> Another active booking currently holds this slot; Confirm Appointment is disabled.</p></div>';
                }
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0;">';
                wp_nonce_field('pob_cb_admin_action');
                echo '<input type="hidden" name="action" value="pob_cb_admin_action"/><input type="hidden" name="request_id" value="' . (int) $detail_id . '"/>';
                echo '<textarea name="admin_note" rows="3" style="width:100%;max-width:640px;" placeholder="Admin audit note / resolution explanation...">' . esc_textarea((string) ($item['admin_note'] ?? '')) . '</textarea><br><br>';
                echo '<button class="button" name="cb_action" value="save_note">Save Note</button> ';
                if (!$slot_conflict) {
                    echo '<button class="button button-primary" name="cb_action" value="force_confirm">Confirm Appointment</button> ';
                } else {
                    echo '<button class="button" disabled title="Blocked: another active appointment already holds this slot">Confirm Blocked (Slot Conflict)</button> ';
                }
                echo '<button class="button" name="cb_action" value="mark_for_refund">Cancel for Refund</button>';
                echo '</form>';
                echo '<h3>Audit History</h3><table class="widefat striped"><thead><tr><th>When (UTC)</th><th>Actor</th><th>Event</th><th>Status</th><th>Note</th></tr></thead><tbody>';
                foreach ($audits as $a) {
                    echo '<tr><td>' . esc_html($a['created_at']) . '</td><td>' . esc_html($a['actor_role']) . ' (#' . (int) $a['actor_user_id'] . ')</td><td>' . esc_html($a['event_type']) . '</td><td>' . esc_html($a['old_status'] . ' → ' . $a['new_status']) . '</td><td>' . esc_html($a['note']) . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
        }

        // Filter bar
        echo '<form method="get" style="margin:12px 0;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"/>';
        echo '<select name="type"><option value="">All Types</option><option value="call"' . selected($type, 'call', false) . '>Call Requests</option><option value="consultancy"' . selected($type, 'consultancy', false) . '>Consultancies</option></select>';
        echo '<select name="status"><option value="">All Statuses</option>';
        foreach (['pending', 'pending_consultant', 'reschedule_proposed', 'accepted', 'awaiting_payment', 'confirmed', 'completed', 'declined', 'cancelled', 'expired', 'late_payment_conflict', 'payment_failed'] as $st) {
            echo '<option value="' . esc_attr($st) . '"' . selected($status, $st, false) . '>' . esc_html($st) . '</option>';
        }
        echo '</select>';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="Ref, purpose, or order ID"/>';
        echo '<button class="button">Filter</button></form>';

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
        $sql = "SELECT * FROM $t WHERE " . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 100';
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);

        echo '<table class="widefat fixed striped"><thead><tr><th>Ref</th><th>Type</th><th>Customer</th><th>Freelancer</th><th>Service / Amount</th><th>Slot (Africa/Lagos)</th><th>Status</th><th>WC / SO</th><th>Actions</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="9">No call requests or consultancy bookings found.</td></tr>';
        } else {
            foreach ($rows as $row) {
                $item = POB_CB_Core::format_request($row, get_current_user_id());
                $durl = add_query_arg(['page' => self::MENU_SLUG, 'detail_id' => $item['id']], admin_url('admin.php'));
                echo '<tr>';
                echo '<td><strong><a href="' . esc_url($durl) . '">' . esc_html($item['ref_code']) . '</a></strong></td>';
                echo '<td>' . esc_html($item['request_type']) . '</td>';
                echo '<td>' . esc_html($item['customer_name']) . '</td>';
                echo '<td>' . esc_html($item['freelancer_name']) . '</td>';
                echo '<td>' . esc_html($item['service_title'] ?: 'Direct Call') . ($item['amount_cents'] > 0 ? '<br><small>₦' . number_format($item['amount'], 2) . '</small>' : ($item['request_type'] === 'consultancy' ? '<br><small>Free</small>' : '')) . '</td>';
                echo '<td>' . esc_html($item['slot']['label'] ?? '—') . '</td>';
                echo '<td><strong>' . esc_html($item['status']) . '</strong>' . ($item['late_payment_flag'] ? '<br><span style="color:#b32d2e;">Late Payment Conflict</span>' : '') . '</td>';
                echo '<td>' . ($item['wc_order_id'] ? '#' . (int) $item['wc_order_id'] : '—') . ($item['service_order_id'] ? ' / SO#' . (int) $item['service_order_id'] : '') . '</td>';
                echo '<td><a class="button button-small" href="' . esc_url($durl) . '">Inspect &amp; Audit</a></td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table></div>';
    }
}
