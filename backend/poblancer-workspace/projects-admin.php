<?php
defined('ABSPATH') || exit;

final class POB_Admin_Hub {
    const MENU_SLUG = 'pob-hub';

    public static function boot() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_pob_hub_action', [__CLASS__, 'handle_post']);
    }

    public static function menu() {
        global $wpdb;
        $pending_up = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . POB_Custom_Projects::table('upgrade_applications') . " WHERE status IN ('submitted','under_review')");
        $open_dsp   = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . POB_Custom_Projects::table('disputes') . " WHERE status NOT IN ('resolved','closed')");
        $badge = $pending_up + $open_dsp;
        $label = 'POBlancer Hub' . ($badge > 0 ? ' <span class="awaiting-mod">' . $badge . '</span>' : '');
        add_menu_page('POBlancer Hub', $label, 'manage_options', self::MENU_SLUG, [__CLASS__, 'render'], 'dashicons-portfolio', 29);
    }

    private static function redirect_tab($tab, $notice = '') {
        $args = ['page' => self::MENU_SLUG, 'tab' => sanitize_key($tab)];
        if ($notice !== '') $args['pob_notice'] = rawurlencode($notice);
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private static function user_name($uid) {
        $u = get_userdata((int) $uid);
        return $u ? ($u->display_name . ' (' . $u->user_email . ')') : ('User #' . (int) $uid);
    }

    private static function money($cents) {
        return '₦' . number_format(((float) $cents) / 100, 2);
    }

    public static function handle_post() {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response' => 403]);
        check_admin_referer('pob_hub_action');
        global $wpdb;
        $admin_id = get_current_user_id();
        $act = sanitize_key((string) ($_POST['hub_action'] ?? ''));
        $tab = sanitize_key((string) ($_POST['tab'] ?? 'projects'));
        $now = current_time('mysql');

        if ($act === 'release_milestone') {
            $ag_id = absint($_POST['agreement_id'] ?? 0);
            $ms_id = absint($_POST['milestone_id'] ?? 0);
            $res = POB_Custom_Projects::release_milestone_funds($ag_id, $ms_id, $admin_id, !empty($_POST['override_freeze']));
            if (is_wp_error($res)) self::redirect_tab($tab, 'Error: ' . $res->get_error_message());
            self::redirect_tab($tab, 'Milestone funds released cleanly.');
        }

        if ($act === 'dispute_reply') {
            $did = absint($_POST['dispute_id'] ?? 0);
            $msg = wp_kses_post(wp_unslash($_POST['message'] ?? ''));
            $is_internal = !empty($_POST['is_internal_note']) ? 1 : 0;
            $status = sanitize_key((string) ($_POST['status'] ?? 'under_review'));
            if ($did > 0 && trim(wp_strip_all_tags($msg)) !== '') {
                $wpdb->insert(POB_Custom_Projects::table('dispute_messages'), [
                    'dispute_id'       => $did,
                    'sender_user_id'   => $admin_id,
                    'sender_role'      => 'admin',
                    'is_internal_note' => $is_internal,
                    'message'          => $msg,
                    'created_at'       => $now,
                ]);
                if (in_array($status, ['open', 'awaiting_response', 'under_review', 'awaiting_evidence'], true)) {
                    $wpdb->update(POB_Custom_Projects::table('disputes'), ['status' => $status, 'updated_at' => $now], ['id' => $did]);
                }
                if (!$is_internal) {
                    $d = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . POB_Custom_Projects::table('disputes') . " WHERE id = %d", $did), ARRAY_A);
                    if ($d) {
                        POB_Custom_Projects::notify_user($d['opened_by_user_id'], 'dispute_admin_reply', 'Administrator update on dispute ' . $d['ref_code'], wp_strip_all_tags($msg), '#disputes');
                        POB_Custom_Projects::notify_user($d['respondent_user_id'], 'dispute_admin_reply', 'Administrator update on dispute ' . $d['ref_code'], wp_strip_all_tags($msg), '#disputes');
                    }
                }
            }
            self::redirect_tab('disputes', 'Dispute updated.');
        }

        if ($act === 'dispute_resolve') {
            $did = absint($_POST['dispute_id'] ?? 0);
            $outcome = sanitize_key((string) ($_POST['resolution_outcome'] ?? 'dismissed'));
            $note = sanitize_textarea_field(wp_unslash($_POST['resolution_note'] ?? ''));
            $d_t = POB_Custom_Projects::table('disputes');
            $d = $wpdb->get_row($wpdb->prepare("SELECT * FROM $d_t WHERE id = %d", $did), ARRAY_A);
            if (!$d) self::redirect_tab('disputes', 'Dispute not found.');

            $wpdb->update($d_t, [
                'status'              => in_array($outcome, ['dismissed'], true) ? 'closed' : 'resolved',
                'hold_active'         => 0,
                'resolution_outcome'  => $outcome,
                'resolution_note'     => $note,
                'resolved_by_admin_id'=> $admin_id,
                'resolved_at'         => $now,
                'updated_at'          => $now,
            ], ['id' => $did]);

            $wpdb->insert(POB_Custom_Projects::table('dispute_messages'), [
                'dispute_id'       => $did,
                'sender_user_id'   => $admin_id,
                'sender_role'      => 'admin',
                'is_internal_note' => 0,
                'message'          => 'Resolution (' . str_replace('_', ' ', $outcome) . '): ' . $note,
                'created_at'       => $now,
            ]);

            if ($d['context_type'] === 'agreement') {
                $ag_id = (int) $d['context_id'];
                $ms_id = (int) $d['milestone_id'];
                if ($outcome === 'release_to_freelancer' && $ms_id > 0) {
                    $wpdb->update(POB_Custom_Projects::table('milestones'), ['status' => 'approved_ready', 'updated_at' => $now], ['id' => $ms_id]);
                    POB_Custom_Projects::release_milestone_funds($ag_id, $ms_id, $admin_id, true);
                } elseif ($outcome === 'refund_to_employer') {
                    $lg_t = POB_Custom_Projects::table('payment_ledger');
                    $ledgers = $wpdb->get_results($wpdb->prepare(
                        "SELECT * FROM $lg_t WHERE agreement_id = %d" . ($ms_id > 0 ? " AND milestone_id = " . (int) $ms_id : '') . " AND ledger_status IN ('paid_held','disputed_frozen')",
                        $ag_id
                    ), ARRAY_A);
                    foreach ($ledgers as $lg) {
                        if ((int) $lg['wc_order_id'] > 0 && function_exists('wc_create_refund')) {
                            $order = wc_get_order((int) $lg['wc_order_id']);
                            if ($order && $order->get_remaining_refund_amount() > 0) {
                                wc_create_refund([
                                    'amount'         => $order->get_remaining_refund_amount(),
                                    'reason'         => 'POBlancer Dispute ' . $d['ref_code'] . ': ' . $note,
                                    'order_id'       => $order->get_id(),
                                    'refund_payment' => false, // Use manual gateway refund / sandbox-safe record unless gateway API key active
                                ]);
                            }
                        }
                        $wpdb->update($lg_t, ['ledger_status' => 'refunded', 'updated_at' => $now], ['id' => (int) $lg['id']]);
                        if ((int) $lg['milestone_id'] > 0) {
                            $wpdb->update(POB_Custom_Projects::table('milestones'), ['payment_state' => 'refunded', 'status' => 'refunded', 'updated_at' => $now], ['id' => (int) $lg['milestone_id']]);
                        }
                    }
                }
            } elseif (in_array($d['context_type'], ['service_order', 'project_proposal'], true)) {
                $cid = (int) $d['context_id'];
                $eid = (int) get_post_meta($cid, $d['context_type'] === 'service_order' ? '_service_order_earning_id' : '_project_proposal_earning_id', true);
                if ($eid > 0) delete_post_meta($eid, '_pob_dispute_frozen');
            }

            POB_Custom_Projects::notify_user($d['opened_by_user_id'], 'dispute_resolved', 'Dispute resolved (' . $d['ref_code'] . ')', $note, '#disputes');
            POB_Custom_Projects::notify_user($d['respondent_user_id'], 'dispute_resolved', 'Dispute resolved (' . $d['ref_code'] . ')', $note, '#disputes');
            self::redirect_tab('disputes', 'Dispute resolved and logged.');
        }

        if ($act === 'support_reply') {
            $case_id = absint($_POST['case_id'] ?? 0);
            $agr_id  = absint($_POST['agreement_id'] ?? 0);
            $target_uid = absint($_POST['target_user_id'] ?? 0);
            $msg = wp_kses_post(wp_unslash($_POST['message'] ?? ''));
            $resolve_agr = !empty($_POST['resolve_agreement']) && $agr_id > 0;
            if (trim(wp_strip_all_tags($msg)) !== '') {
                $wpdb->insert(POB_Custom_Projects::table('support_messages'), [
                    'case_id'        => $case_id,
                    'agreement_id'   => $agr_id,
                    'sender_user_id' => $admin_id,
                    'sender_role'    => 'admin',
                    'entry_type'     => 'admin_reply',
                    'message'        => $msg,
                    'created_at'     => $now,
                ]);
                if ($resolve_agr) {
                    $wpdb->update($wpdb->prefix . 'pob_support_agreements', ['state' => 'active'], ['id' => $agr_id]);
                }
                if ($target_uid > 0) {
                    POB_Custom_Projects::notify_user($target_uid, 'support_admin_reply', 'Administrator reply on Project Support', wp_strip_all_tags($msg), '#support');
                }
            }
            self::redirect_tab('support', 'Reply sent to freelancer dashboard.');
        }

        if ($act === 'report_update') {
            $rid = absint($_POST['report_id'] ?? 0);
            $status = sanitize_key((string) ($_POST['status'] ?? 'under_review'));
            $notes = sanitize_textarea_field(wp_unslash($_POST['admin_notes'] ?? ''));
            $reply = sanitize_textarea_field(wp_unslash($_POST['admin_reply'] ?? ''));
            $rp_t = POB_Custom_Projects::table('reports');
            $rp = $wpdb->get_row($wpdb->prepare("SELECT * FROM $rp_t WHERE id = %d", $rid), ARRAY_A);
            if ($rp) {
                $wpdb->update($rp_t, [
                    'status'               => in_array($status, ['open', 'under_review', 'action_taken', 'dismissed', 'closed'], true) ? $status : 'under_review',
                    'admin_notes'          => $notes,
                    'admin_reply'          => $reply,
                    'resolved_by_admin_id' => in_array($status, ['action_taken', 'dismissed', 'closed'], true) ? $admin_id : 0,
                    'resolved_at'          => in_array($status, ['action_taken', 'dismissed', 'closed'], true) ? $now : null,
                    'updated_at'           => $now,
                ], ['id' => $rid]);
                if ($reply !== '') {
                    POB_Custom_Projects::notify_user($rp['reporter_user_id'], 'report_updated', 'Update on report ' . $rp['ref_code'], $reply, '#reports');
                }
            }
            self::redirect_tab('reports', 'User report updated.');
        }

        if ($act === 'upgrade_decide') {
            $app_id = absint($_POST['application_id'] ?? 0);
            $decision = sanitize_key((string) ($_POST['decision'] ?? ''));
            $feedback = sanitize_textarea_field(wp_unslash($_POST['admin_feedback'] ?? ''));
            $internal = sanitize_textarea_field(wp_unslash($_POST['admin_review_note'] ?? ''));
            $up_t = POB_Custom_Projects::table('upgrade_applications');
            $uh_t = POB_Custom_Projects::table('upgrade_history');
            $app = $wpdb->get_row($wpdb->prepare("SELECT * FROM $up_t WHERE id = %d", $app_id), ARRAY_A);
            if (!$app) self::redirect_tab('upgrades', 'Application not found.');

            $new_status = 'under_review';
            if ($decision === 'approve') {
                $new_status = 'approved';
                $target_tier = $app['requested_tier'];
                $full_val = $target_tier === 'POB Internally Trained Freelancer'
                    ? 'POB Internally Trained Freelancer - Trained and reviewed under POB standards.'
                    : 'POB Experienced Freelancer - Experienced professional working under POB quality standards.';
                $fid = (int) $app['freelancer_post_id'];
                if ($fid > 0) {
                    update_post_meta($fid, '_freelancer_freelancer_type', $full_val);
                    // Trigger Snippet 24 save_post_freelancer sync + workspace transient clear
                    wp_update_post(['ID' => $fid]);
                }
                update_user_meta((int) $app['user_id'], '_freelancer_freelancer_type', $full_val);
                update_user_meta((int) $app['user_id'], '_pob_clean_freelancer_type', $target_tier);
                if (class_exists('POB_Frontend_Sync') && $fid > 0) {
                    POB_Frontend_Sync::post($fid);
                }
                POB_Custom_Projects::notify_user($app['user_id'], 'upgrade_approved', 'Freelancer upgrade approved', 'Congratulations! You have been upgraded to ' . $target_tier . ' and can now use Project Support collaboration.', '#support');
            } elseif ($decision === 'more_info') {
                $new_status = 'more_info_needed';
                POB_Custom_Projects::notify_user($app['user_id'], 'upgrade_more_info', 'Additional details needed for your upgrade application', $feedback ?: 'Please log into your dashboard and upload the requested information.', '#upgrade');
            } elseif ($decision === 'reject') {
                $new_status = 'rejected';
                POB_Custom_Projects::notify_user($app['user_id'], 'upgrade_rejected', 'Freelancer upgrade application update', $feedback ?: 'Your upgrade request could not be approved at this time.', '#upgrade');
            }

            $wpdb->update($up_t, [
                'status'               => $new_status,
                'admin_review_note'    => $internal,
                'admin_feedback'       => $feedback,
                'reviewed_by_admin_id' => $admin_id,
                'reviewed_at'          => $now,
                'updated_at'           => $now,
            ], ['id' => $app_id]);
            $wpdb->insert($uh_t, [
                'application_id' => $app_id,
                'actor_user_id'  => $admin_id,
                'actor_role'     => 'admin',
                'action'         => $new_status,
                'note'           => $feedback ?: $internal,
                'created_at'     => $now,
            ]);
            self::redirect_tab('upgrades', 'Application updated (' . $new_status . ').');
        }

        self::redirect_tab($tab, 'No action applied.');
    }

    public static function render() {
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        global $wpdb;
        $tab = sanitize_key((string) ($_GET['tab'] ?? 'projects'));
        $notice = sanitize_text_field((string) ($_GET['pob_notice'] ?? ''));
        $tabs = [
            'projects' => 'Projects & Agreements',
            'payments' => 'Payments & Gateways',
            'splits'   => 'Collaboration Splits',
            'disputes' => 'Project Disputes',
            'support'  => 'POB Support Disputes & Feedback',
            'reports'  => 'User Reports',
            'upgrades' => 'Upgrade Applications',
        ];
        echo '<div class="wrap"><h1>POBlancer Hub</h1>';
        if ($notice !== '') echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notice) . '</p></div>';
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $k => $label) {
            $cls = 'nav-tab' . ($tab === $k ? ' nav-tab-active' : '');
            echo '<a class="' . esc_attr($cls) . '" href="' . esc_url(add_query_arg(['page' => self::MENU_SLUG, 'tab' => $k], admin_url('admin.php'))) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav><div style="margin-top:16px">';

        if ($tab === 'projects') {
            $rows = $wpdb->get_results("SELECT * FROM " . POB_Custom_Projects::table('agreements') . " ORDER BY id DESC LIMIT 100", ARRAY_A);
            echo '<h2>Custom Project Agreements (' . count($rows) . ')</h2><table class="widefat striped"><thead><tr><th>Ref</th><th>Title</th><th>Employer</th><th>Lead Freelancer</th><th>Total</th><th>Mode</th><th>Status</th><th>Dates</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                echo '<tr><td><strong>' . esc_html($r['ref_code']) . '</strong><br><small>Rev ' . (int) $r['proposal_revision'] . '</small></td><td>' . esc_html($r['title']) . '</td><td>' . esc_html(self::user_name($r['employer_user_id'])) . '</td><td>' . esc_html(self::user_name($r['lead_freelancer_user_id'])) . '</td><td>' . esc_html(self::money($r['total_cents'])) . '</td><td>' . esc_html($r['payment_mode'] . ($r['upfront_percent'] > 0 ? ' (' . $r['upfront_percent'] . '% upfront)' : '')) . '</td><td><strong>' . esc_html($r['status']) . '</strong></td><td>' . esc_html(($r['start_date'] ?: '-') . ' → ' . ($r['expected_completion_date'] ?: '-')) . '</td></tr>';
            }
            if (!$rows) echo '<tr><td colspan="8">No custom project agreements recorded yet.</td></tr>';
            echo '</tbody></table>';
        } elseif ($tab === 'payments') {
            $gateways = POB_Custom_Projects::available_gateways_summary();
            echo '<h3>Active WooCommerce Gateways</h3><ul>';
            foreach ($gateways as $g) {
                echo '<li><strong>' . esc_html($g['title']) . '</strong> (<code>' . esc_html($g['id']) . '</code> — mode: <em>' . esc_html($g['mode']) . '</em>)</li>';
            }
            echo '</ul>';
            $rows = $wpdb->get_results("SELECT l.*, a.ref_code, m.title AS ms_title FROM " . POB_Custom_Projects::table('payment_ledger') . " l LEFT JOIN " . POB_Custom_Projects::table('agreements') . " a ON a.id = l.agreement_id LEFT JOIN " . POB_Custom_Projects::table('milestones') . " m ON m.id = l.milestone_id ORDER BY l.id DESC LIMIT 100", ARRAY_A);
            echo '<h2>Payment Protection Ledger (' . count($rows) . ')</h2><table class="widefat striped"><thead><tr><th>Agreement / Milestone</th><th>WC Order</th><th>Gateway</th><th>Gross</th><th>Commission</th><th>Freelancer Net</th><th>Ledger Status</th><th>Action</th></tr></thead><tbody>';
            foreach ($rows as $l) {
                echo '<tr><td>' . esc_html(($l['ref_code'] ?: ('AG#' . $l['agreement_id'])) . ' — ' . ($l['ms_title'] ?: '')) . '</td><td>#' . (int) $l['wc_order_id'] . '</td><td>' . esc_html($l['gateway_id'] . ' (' . $l['gateway_mode'] . ')') . '</td><td>' . esc_html(self::money($l['gross_cents'])) . '</td><td>' . esc_html(self::money($l['platform_commission_cents'])) . '</td><td>' . esc_html(self::money($l['net_freelancer_cents'])) . '</td><td><strong>' . esc_html($l['ledger_status']) . '</strong></td><td>';
                if ($l['ledger_status'] === 'paid_held' && (int) $l['milestone_id'] > 0) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field('pob_hub_action', '_wpnonce', true, false) . '<input type="hidden" name="action" value="pob_hub_action"><input type="hidden" name="hub_action" value="release_milestone"><input type="hidden" name="tab" value="payments"><input type="hidden" name="agreement_id" value="' . (int) $l['agreement_id'] . '"><input type="hidden" name="milestone_id" value="' . (int) $l['milestone_id'] . '"><button class="button button-small">Release to Freelancer</button></form>';
                } else {
                    echo '—';
                }
                echo '</td></tr>';
            }
            if (!$rows) echo '<tr><td colspan="8">No payment ledger rows yet.</td></tr>';
            echo '</tbody></table>';
        } elseif ($tab === 'splits') {
            $rows = $wpdb->get_results("SELECT s.*, a.ref_code, a.title FROM " . POB_Custom_Projects::table('agreement_splits') . " s LEFT JOIN " . POB_Custom_Projects::table('agreements') . " a ON a.id = s.agreement_id ORDER BY s.id DESC LIMIT 100", ARRAY_A);
            echo '<h2>Collaboration Splits (' . count($rows) . ')</h2><table class="widefat striped"><thead><tr><th>Agreement</th><th>Lead</th><th>Collaborator</th><th>Role</th><th>Allocation</th><th>Accepted</th><th>Payout Status</th></tr></thead><tbody>';
            foreach ($rows as $s) {
                $alloc = $s['share_type'] === 'fixed' ? self::money($s['fixed_cents']) : number_format(((float) $s['share_bps']) / 100, 2) . '%';
                echo '<tr><td>' . esc_html(($s['ref_code'] ?: '') . ' ' . ($s['title'] ?: '')) . '</td><td>' . esc_html(self::user_name($s['lead_user_id'])) . '</td><td>' . esc_html(self::user_name($s['collaborator_user_id'])) . '</td><td>' . esc_html($s['role_title']) . '</td><td>' . esc_html($alloc) . '</td><td><strong>' . esc_html($s['status']) . '</strong></td><td>' . esc_html($s['payout_status'] . ' (' . self::money($s['credited_cents']) . ')') . '</td></tr>';
            }
            if (!$rows) echo '<tr><td colspan="7">No collaboration splits created yet.</td></tr>';
            echo '</tbody></table>';
        } elseif ($tab === 'disputes') {
            $rows = $wpdb->get_results("SELECT * FROM " . POB_Custom_Projects::table('disputes') . " ORDER BY id DESC LIMIT 50", ARRAY_A);
            echo '<h2>Project Disputes (' . count($rows) . ')</h2>';
            foreach ($rows as $d) {
                $msgs = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . POB_Custom_Projects::table('dispute_messages') . " WHERE dispute_id = %d ORDER BY id ASC", (int) $d['id']), ARRAY_A);
                echo '<div class="postbox" style="padding:14px;margin-bottom:14px"><h3>' . esc_html($d['ref_code'] . ' — ' . $d['title']) . ' [' . esc_html($d['status']) . ']</h3>';
                echo '<p><strong>Context:</strong> ' . esc_html($d['context_type'] . ' #' . $d['context_id']) . ' | <strong>Disputed:</strong> ' . esc_html(self::money($d['disputed_cents'])) . ' | <strong>Hold Active:</strong> ' . ($d['hold_active'] ? 'YES (Locked)' : 'No') . '</p>';
                echo '<p><strong>Opened By:</strong> ' . esc_html(self::user_name($d['opened_by_user_id'])) . ' | <strong>Respondent:</strong> ' . esc_html(self::user_name($d['respondent_user_id'])) . '</p>';
                echo '<ul>';
                foreach ($msgs as $m) {
                    echo '<li><strong>' . esc_html(self::user_name($m['sender_user_id']) . ' (' . $m['sender_role'] . ')') . ($m['is_internal_note'] ? ' [INTERNAL NOTE]' : '') . ':</strong> ' . wp_kses_post($m['message']) . ' <em>(' . esc_html($m['created_at']) . ')</em></li>';
                }
                echo '</ul>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:10px">' . wp_nonce_field('pob_hub_action', '_wpnonce', true, false) . '<input type="hidden" name="action" value="pob_hub_action"><input type="hidden" name="hub_action" value="dispute_reply"><input type="hidden" name="dispute_id" value="' . (int) $d['id'] . '"><textarea name="message" rows="2" style="width:100%" placeholder="Write reply to parties or internal admin note..."></textarea><label><input type="checkbox" name="is_internal_note" value="1"> Internal admin note only</label> <select name="status"><option value="under_review">Under Review</option><option value="awaiting_response">Awaiting Response</option><option value="awaiting_evidence">Awaiting Evidence</option></select> <button class="button">Post Update</button></form>';
                if (!in_array($d['status'], ['resolved', 'closed'], true)) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field('pob_hub_action', '_wpnonce', true, false) . '<input type="hidden" name="action" value="pob_hub_action"><input type="hidden" name="hub_action" value="dispute_resolve"><input type="hidden" name="dispute_id" value="' . (int) $d['id'] . '"><select name="resolution_outcome"><option value="release_to_freelancer">Release Held Payment to Freelancer</option><option value="refund_to_employer">Refund to Employer</option><option value="partial_split">Record Partial Settlement</option><option value="dismissed">Reject / Close Dispute</option></select> <input type="text" name="resolution_note" placeholder="Resolution reason / audit summary" required style="width:320px"> <button class="button button-primary">Resolve Dispute</button></form>';
                }
                echo '</div>';
            }
            if (!$rows) echo '<p>No project disputes filed yet.</p>';
        } elseif ($tab === 'support') {
            $msgs = $wpdb->get_results("SELECT * FROM " . POB_Custom_Projects::table('support_messages') . " ORDER BY id DESC LIMIT 100", ARRAY_A);
            echo '<h2>Internal POB Support Disputes & Feedback (' . count($msgs) . ')</h2>';
            foreach ($msgs as $m) {
                echo '<div class="postbox" style="padding:12px;margin-bottom:10px"><p><strong>Case #' . (int) $m['case_id'] . ' / Agreement #' . (int) $m['agreement_id'] . '</strong> — <em>' . esc_html(strtoupper($m['entry_type'])) . '</em> from <strong>' . esc_html(self::user_name($m['sender_user_id'])) . '</strong> (' . esc_html($m['created_at']) . ')</p><div>' . wp_kses_post($m['message']) . '</div>';
                $atts = $m['attachments_json'] ? json_decode($m['attachments_json'], true) : [];
                if ($atts) {
                    echo '<p>Evidence: ';
                    foreach ($atts as $a) echo '<a href="' . esc_url($a['url']) . '" target="_blank">' . esc_html($a['name']) . '</a> ';
                    echo '</p>';
                }
                if ($m['sender_role'] !== 'admin') {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field('pob_hub_action', '_wpnonce', true, false) . '<input type="hidden" name="action" value="pob_hub_action"><input type="hidden" name="hub_action" value="support_reply"><input type="hidden" name="case_id" value="' . (int) $m['case_id'] . '"><input type="hidden" name="agreement_id" value="' . (int) $m['agreement_id'] . '"><input type="hidden" name="target_user_id" value="' . (int) $m['sender_user_id'] . '"><input type="text" name="message" placeholder="Reply directly to freelancer (#support)..." required style="width:360px"> <label><input type="checkbox" name="resolve_agreement" value="1"> Clear dispute flag</label> <button class="button button-primary">Send Reply</button></form>';
                }
                echo '</div>';
            }
            if (!$msgs) echo '<p>No internal support disputes or feedback messages yet.</p>';
        } elseif ($tab === 'reports') {
            $rows = $wpdb->get_results("SELECT * FROM " . POB_Custom_Projects::table('reports') . " ORDER BY id DESC LIMIT 100", ARRAY_A);
            echo '<h2>User & Misconduct Reports (' . count($rows) . ')</h2>';
            foreach ($rows as $rp) {
                echo '<div class="postbox" style="padding:12px;margin-bottom:10px"><h3>' . esc_html($rp['ref_code'] . ' — ' . $rp['subject']) . ' [' . esc_html($rp['status']) . ']</h3><p><strong>Reporter:</strong> ' . esc_html(self::user_name($rp['reporter_user_id'])) . ' | <strong>Category:</strong> ' . esc_html($rp['category']) . ' | <strong>Target:</strong> ' . esc_html($rp['target_type'] . ' #' . $rp['target_id']) . '</p><p>' . esc_html($rp['description']) . '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field('pob_hub_action', '_wpnonce', true, false) . '<input type="hidden" name="action" value="pob_hub_action"><input type="hidden" name="hub_action" value="report_update"><input type="hidden" name="report_id" value="' . (int) $rp['id'] . '"><select name="status"><option value="under_review">Under Review</option><option value="action_taken">Action Taken</option><option value="dismissed">Dismissed</option><option value="closed">Closed</option></select> <input type="text" name="admin_notes" value="' . esc_attr($rp['admin_notes']) . '" placeholder="Internal note"> <input type="text" name="admin_reply" value="' . esc_attr($rp['admin_reply']) . '" placeholder="Reply shown to reporter" style="width:280px"> <button class="button">Save Report</button></form></div>';
            }
            if (!$rows) echo '<p>No user reports submitted yet.</p>';
        } elseif ($tab === 'upgrades') {
            $rows = $wpdb->get_results("SELECT * FROM " . POB_Custom_Projects::table('upgrade_applications') . " ORDER BY id DESC LIMIT 100", ARRAY_A);
            echo '<h2>Free Tier Upgrade Applications (' . count($rows) . ')</h2>';
            foreach ($rows as $a) {
                $signed_url = $a['signed_agreement_attachment_id'] ? wp_get_attachment_url((int) $a['signed_agreement_attachment_id']) : '';
                echo '<div class="postbox" style="padding:14px;margin-bottom:12px"><h3>' . esc_html($a['full_name']) . ' — Requested: ' . esc_html($a['requested_tier']) . ' [' . esc_html($a['status']) . ']</h3>';
                echo '<p><strong>Email:</strong> ' . esc_html($a['account_email']) . ' | <strong>Current Tier:</strong> ' . esc_html($a['current_tier']) . ' | <strong>Ethics & Terms Agreed:</strong> ' . ($a['work_ethics_agreed'] && $a['terms_agreed'] ? 'Yes' : 'No') . '</p>';
                if ($signed_url) echo '<p><strong>Signed Agreement Letter:</strong> <a href="' . esc_url($signed_url) . '" target="_blank">Open / Download Signed Document ↗</a></p>';
                if ($a['notes']) echo '<p><strong>Applicant Notes:</strong> ' . esc_html($a['notes']) . '</p>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field('pob_hub_action', '_wpnonce', true, false) . '<input type="hidden" name="action" value="pob_hub_action"><input type="hidden" name="hub_action" value="upgrade_decide"><input type="hidden" name="application_id" value="' . (int) $a['id'] . '"><select name="decision"><option value="approve">Approve & Upgrade Freelancer Tier</option><option value="more_info">Request More Information</option><option value="reject">Reject Application</option></select> <input type="text" name="admin_feedback" value="' . esc_attr($a['admin_feedback']) . '" placeholder="Message shown in freelancer dashboard" style="width:280px"> <input type="text" name="admin_review_note" value="' . esc_attr($a['admin_review_note']) . '" placeholder="Internal review note" style="width:220px"> <button class="button button-primary">Submit Decision</button></form>';
                echo '</div>';
            }
            if (!$rows) echo '<p>No upgrade applications yet.</p>';
        }
        echo '</div></div>';
    }
}

POB_Admin_Hub::boot();
