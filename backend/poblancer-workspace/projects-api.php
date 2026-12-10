<?php
defined('ABSPATH') || exit;

final class POB_Custom_Projects_API {
    public static function boot() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function permission() {
        return class_exists('POB_Workspace') && POB_Workspace::allowed() && is_user_logged_in();
    }

    public static function routes() {
        register_rest_route('poblancer/v1', '/agreements', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'agreements_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'agreements_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('poblancer/v1', '/agreements/pay', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'pay_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'pay_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('poblancer/v1', '/agreements/splits', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'splits_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'splits_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('poblancer/v1', '/disputes', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'disputes_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'disputes_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('poblancer/v1', '/reports', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'reports_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'reports_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('poblancer/v1', '/upgrade-application', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'upgrade_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'upgrade_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('poblancer/v1', '/support/messages', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'support_messages_read'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'support_messages_write'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
    }

    private static function user_display($uid) {
        $u = get_userdata((int) $uid);
        return $u ? ($u->display_name ?: $u->user_login) : ('User #' . (int) $uid);
    }

    private static function valid_files($ids, $uid) {
        $clean = [];
        foreach ((array) $ids as $raw_id) {
            $id = absint($raw_id);
            if ($id <= 0) continue;
            $post = get_post($id);
            if (!$post || $post->post_type !== 'attachment') {
                return new WP_Error('pob_file', 'Selected file could not be found.', ['status' => 422]);
            }
            if ((int) $post->post_author !== (int) $uid && !current_user_can('manage_options')) {
                return new WP_Error('pob_file', 'You can only attach files uploaded by your account.', ['status' => 403]);
            }
            $clean[] = [
                'id'   => $id,
                'name' => get_the_title($id) ?: basename((string) get_attached_file($id)),
                'url'  => wp_get_attachment_url($id),
                'mime' => get_post_mime_type($id),
            ];
        }
        return array_slice($clean, 0, 10);
    }

    private static function is_participant($ag, $uid) {
        global $wpdb;
        if ((int) $ag['employer_user_id'] === (int) $uid || (int) $ag['lead_freelancer_user_id'] === (int) $uid || current_user_can('manage_options')) {
            return true;
        }
        $sp_t = POB_Custom_Projects::table('agreement_splits');
        $found = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $sp_t WHERE agreement_id = %d AND collaborator_user_id = %d AND status IN ('pending_acceptance','accepted')",
            (int) $ag['id'], (int) $uid
        ));
        return $found > 0;
    }

    private static function hydrate_agreement($ag, $uid) {
        global $wpdb;
        $ms_t = POB_Custom_Projects::table('milestones');
        $lg_t = POB_Custom_Projects::table('payment_ledger');
        $hi_t = POB_Custom_Projects::table('agreement_history');
        $sp_t = POB_Custom_Projects::table('agreement_splits');

        $ag_id = (int) $ag['id'];
        $is_emp = (int) $ag['employer_user_id'] === (int) $uid;
        $is_lead = (int) $ag['lead_freelancer_user_id'] === (int) $uid;
        $is_admin = current_user_can('manage_options');

        $milestones = $wpdb->get_results($wpdb->prepare("SELECT * FROM $ms_t WHERE agreement_id = %d ORDER BY seq ASC, id ASC", $ag_id), ARRAY_A);
        foreach ($milestones as &$m) {
            $m['id'] = (int) $m['id'];
            $m['seq'] = (int) $m['seq'];
            $m['is_upfront'] = (bool) $m['is_upfront'];
            $m['amount_cents'] = (int) $m['amount_cents'];
            $m['employer_fee_cents'] = (int) $m['employer_fee_cents'];
            $m['platform_fee_cents'] = (int) $m['platform_fee_cents'];
            $m['net_entitlement_cents'] = (int) $m['net_entitlement_cents'];
            $m['submission_files'] = $m['submission_files_json'] ? json_decode($m['submission_files_json'], true) : [];
            $m['frozen'] = POB_Custom_Projects::is_release_frozen('agreement', $ag_id, (int) $m['id']);
            unset($m['submission_files_json']);
        }

        $ledger = $wpdb->get_results($wpdb->prepare("SELECT * FROM $lg_t WHERE agreement_id = %d ORDER BY id DESC", $ag_id), ARRAY_A);
        foreach ($ledger as &$l) {
            $l['id'] = (int) $l['id'];
            $l['gross_cents'] = (int) $l['gross_cents'];
            $l['employer_fee_cents'] = (int) $l['employer_fee_cents'];
            $l['platform_commission_cents'] = (int) $l['platform_commission_cents'];
            $l['net_freelancer_cents'] = (int) $l['net_freelancer_cents'];
            unset($l['verified_payload_json']);
        }

        $history = $wpdb->get_results($wpdb->prepare("SELECT * FROM $hi_t WHERE agreement_id = %d ORDER BY id DESC LIMIT 40", $ag_id), ARRAY_A);
        foreach ($history as &$h) {
            $h['actor_name'] = self::user_display($h['actor_user_id']);
            unset($h['snapshot_json']);
        }

        $splits_raw = $wpdb->get_results($wpdb->prepare("SELECT * FROM $sp_t WHERE agreement_id = %d ORDER BY id ASC", $ag_id), ARRAY_A);
        $splits = [];
        foreach ($splits_raw as $s) {
            $is_self_collab = (int) $s['collaborator_user_id'] === (int) $uid;
            // Employer sees participating team & responsibilities, not private lead-to-collaborator fee allocations unless admin
            $row = [
                'id'                   => (int) $s['id'],
                'milestone_id'         => (int) $s['milestone_id'],
                'collaborator_user_id' => (int) $s['collaborator_user_id'],
                'collaborator_name'    => self::user_display($s['collaborator_user_id']),
                'role_title'           => $s['role_title'],
                'responsibilities'     => $s['responsibilities'],
                'status'               => $s['status'],
                'accepted_at'          => $s['accepted_at'],
            ];
            if ($is_lead || $is_self_collab || $is_admin) {
                $row['share_type']     = $s['share_type'];
                $row['share_bps']      = (int) $s['share_bps'];
                $row['fixed_cents']    = (int) $s['fixed_cents'];
                $row['payout_status']  = $s['payout_status'];
                $row['credited_cents'] = (int) $s['credited_cents'];
                $row['note']           = $s['note'];
            }
            $splits[] = $row;
        }

        $paid_cents = 0; $held_cents = 0; $released_cents = 0; $refunded_cents = 0; $failed_cents = 0;
        $commission_cents = 0; $net_entitlement_cents = 0;
        foreach ($ledger as $l) {
            if ($l['ledger_status'] === 'paid_held') {
                $paid_cents += $l['gross_cents'];
                $held_cents += $l['net_freelancer_cents'];
                $commission_cents += $l['platform_commission_cents'];
                $net_entitlement_cents += $l['net_freelancer_cents'];
            } elseif ($l['ledger_status'] === 'released') {
                $paid_cents += $l['gross_cents'];
                $released_cents += $l['net_freelancer_cents'];
                $commission_cents += $l['platform_commission_cents'];
                $net_entitlement_cents += $l['net_freelancer_cents'];
            } elseif ($l['ledger_status'] === 'refunded') {
                $refunded_cents += $l['gross_cents'];
            } elseif ($l['ledger_status'] === 'failed') {
                $failed_cents += $l['gross_cents'];
            }
        }
        $invoiced_cents = 0; $outstanding_cents = 0;
        foreach ($milestones as $m) {
            $milestone_total = $m['amount_cents'] + $m['employer_fee_cents'];
            if (in_array($m['payment_state'], ['unpaid', 'invoiced'], true)) {
                $outstanding_cents += $milestone_total;
            }
            if ($m['payment_state'] === 'invoiced') {
                $invoiced_cents += $milestone_total;
            }
        }

        return [
            'id'                       => $ag_id,
            'ref_code'                 => $ag['ref_code'],
            'proposal_revision'        => (int) $ag['proposal_revision'],
            'employer_user_id'         => (int) $ag['employer_user_id'],
            'employer_name'            => self::user_display($ag['employer_user_id']),
            'lead_freelancer_user_id'  => (int) $ag['lead_freelancer_user_id'],
            'lead_freelancer_name'     => self::user_display($ag['lead_freelancer_user_id']),
            'source_project_id'        => (int) $ag['source_project_id'],
            'title'                    => $ag['title'],
            'scope'                    => $ag['scope'],
            'currency'                 => $ag['currency'],
            'payment_mode'             => $ag['payment_mode'],
            'upfront_percent'          => (float) $ag['upfront_percent'],
            'total_cents'              => (int) $ag['total_cents'],
            'platform_commission_bps'  => (int) $ag['platform_commission_bps'],
            'employer_fee_bps'         => (int) $ag['employer_fee_bps'],
            'revision_terms'           => $ag['revision_terms'],
            'additional_terms'         => $ag['additional_terms'],
            'start_date'               => $ag['start_date'],
            'expected_completion_date' => $ag['expected_completion_date'],
            'status'                   => $ag['status'],
            'employer_accepted_at'     => $ag['employer_accepted_at'],
            'freelancer_accepted_at'   => $ag['freelancer_accepted_at'],
            'pending_amendment'        => $ag['pending_amendment_json'] ? json_decode($ag['pending_amendment_json'], true) : null,
            'frozen'                   => POB_Custom_Projects::is_release_frozen('agreement', $ag_id, 0),
            'viewer_role'              => $is_emp ? 'employer' : ($is_lead ? 'lead_freelancer' : ($is_admin ? 'admin' : 'collaborator')),
            'financials'               => [
                'proposal_cents'        => (int) $ag['total_cents'],
                'invoiced_cents'        => $invoiced_cents,
                'paid_cents'            => $paid_cents,
                'held_cents'            => $held_cents,
                'released_cents'        => $released_cents,
                'platform_commission_cents' => $commission_cents,
                'net_entitlement_cents' => $net_entitlement_cents,
                'outstanding_cents'     => $outstanding_cents,
                'refunded_cents'        => $refunded_cents,
                'failed_cents'          => $failed_cents,
            ],
            'milestones'               => $milestones,
            'ledger'                   => $ledger,
            'splits'                   => $splits,
            'history'                  => $history,
            'created_at'               => $ag['created_at'],
            'updated_at'               => $ag['updated_at'],
        ];
    }

    public static function agreements_read($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $ag_t = POB_Custom_Projects::table('agreements');
        $sp_t = POB_Custom_Projects::table('agreement_splits');

        $id = absint($r->get_param('id'));
        if ($id > 0) {
            $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $id), ARRAY_A);
            if (!$ag || !self::is_participant($ag, $uid)) {
                return new WP_Error('pob_forbidden', 'Project agreement unavailable.', ['status' => 403]);
            }
            return new WP_REST_Response(['agreement' => self::hydrate_agreement($ag, $uid)]);
        }

        if (current_user_can('manage_options')) {
            $rows = $wpdb->get_results("SELECT * FROM $ag_t ORDER BY updated_at DESC LIMIT 100", ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT DISTINCT a.* FROM $ag_t a LEFT JOIN $sp_t s ON s.agreement_id = a.id
                 WHERE a.employer_user_id = %d OR a.lead_freelancer_user_id = %d OR (s.collaborator_user_id = %d AND s.status IN ('pending_acceptance','accepted'))
                 ORDER BY a.updated_at DESC LIMIT 100",
                $uid, $uid, $uid
            ), ARRAY_A);
        }

        $items = [];
        foreach ($rows as $row) {
            // Hide pure freelancer drafts from employer until sent
            if ($row['status'] === 'draft' && (int) $row['employer_user_id'] === (int) $uid && !current_user_can('manage_options')) {
                continue;
            }
            $items[] = self::hydrate_agreement($row, $uid);
        }

        // Employer directory choices (employers who messaged or posted projects) for freelancer proposal creation
        $employers = [];
        if (class_exists('WP_Freeio_User') && (WP_Freeio_User::is_freelancer($uid) || current_user_can('manage_options'))) {
            $emp_posts = get_posts(['post_type' => 'employer', 'post_status' => 'publish', 'numberposts' => 80]);
            foreach ($emp_posts as $ep) {
                $euid = (int) $ep->post_author;
                if ($euid && $euid !== (int) $uid) {
                    $employers[$euid] = ['user_id' => $euid, 'name' => $ep->post_title . ' (' . self::user_display($euid) . ')'];
                }
            }
        }

        $out = new WP_REST_Response([
            'agreements'     => $items,
            'employers'      => array_values($employers),
            'rates'          => POB_Custom_Projects::platform_rates(),
            'can_collaborate'=> POB_Custom_Projects::is_pob_eligible_tier($uid),
            'tier'           => POB_Custom_Projects::freelancer_tier_clean($uid),
        ]);
        $out->header('Cache-Control', 'private, no-store');
        return $out;
    }

    public static function agreements_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        if (!is_array($b)) {
            return new WP_Error('pob_bad', 'Invalid JSON request.', ['status' => 422]);
        }
        $action = sanitize_key((string) ($b['action'] ?? ''));
        $ag_t = POB_Custom_Projects::table('agreements');
        $ms_t = POB_Custom_Projects::table('milestones');
        $hi_t = POB_Custom_Projects::table('agreement_history');
        $now  = current_time('mysql');
        $rates = POB_Custom_Projects::platform_rates();

        if (in_array($action, ['create_proposal', 'save_proposal'], true)) {
            if (!class_exists('WP_Freeio_User') || (!WP_Freeio_User::is_freelancer($uid) && !current_user_can('manage_options'))) {
                return new WP_Error('pob_role', 'Only freelancers can create custom project proposals.', ['status' => 403]);
            }
            $employer_uid = absint($b['employer_user_id'] ?? 0);
            if ($employer_uid <= 0 || $employer_uid === $uid || !get_userdata($employer_uid)) {
                return new WP_Error('pob_employer', 'Select a valid employer account.', ['status' => 422]);
            }
            $title = sanitize_text_field((string) ($b['title'] ?? ''));
            $scope = wp_kses_post((string) ($b['scope'] ?? ''));
            $payment_mode = ($b['payment_mode'] ?? 'milestone') === 'full_upfront' ? 'full_upfront' : 'milestone';
            $total_naira = (float) ($b['total_amount'] ?? 0);
            $upfront_pct = $payment_mode === 'full_upfront' ? 100.0 : max(0.0, min(95.0, (float) ($b['upfront_percent'] ?? 0)));
            $start_date = sanitize_text_field((string) ($b['start_date'] ?? ''));
            $end_date = sanitize_text_field((string) ($b['expected_completion_date'] ?? ''));
            $revision_terms = sanitize_textarea_field((string) ($b['revision_terms'] ?? ''));
            $additional_terms = sanitize_textarea_field((string) ($b['additional_terms'] ?? ''));
            $send_now = !empty($b['send']);

            if ($title === '' || trim(wp_strip_all_tags($scope)) === '' || $total_naira <= 0) {
                return new WP_Error('pob_fields', 'Provide a project title, scope description, and valid agreed total price.', ['status' => 422]);
            }
            $total_cents = (int) round($total_naira * 100);

            $raw_milestones = (array) ($b['milestones'] ?? []);
            if ($payment_mode === 'full_upfront' && empty($raw_milestones)) {
                $raw_milestones = [[
                    'title'                       => 'Full Project Delivery',
                    'description'                 => $title,
                    'deliverables'                => wp_strip_all_tags($scope),
                    'acceptance_criteria'         => 'Final deliverables reviewed and approved by employer.',
                    'allocation_type'             => 'fixed',
                    'allocation_value'            => $total_naira,
                    'start_date'                  => $start_date,
                    'due_date'                    => $end_date,
                    'requires_payment_before_start'=> true,
                ]];
            }
            if (empty($raw_milestones)) {
                return new WP_Error('pob_milestones', 'Define at least one milestone for the project.', ['status' => 422]);
            }

            // Server-side milestone calculation
            $computed_ms = [];
            $upfront_cents = $payment_mode === 'milestone' && $upfront_pct > 0
                ? (int) round($total_cents * ($upfront_pct / 100))
                : 0;

            if ($upfront_cents > 0) {
                $computed_ms[] = [
                    'seq'                          => 0,
                    'is_upfront'                   => 1,
                    'title'                        => sprintf('Initial Upfront Deposit (%.2f%%)', $upfront_pct),
                    'description'                  => 'Agreed initial deposit payable before project kick-off.',
                    'deliverables'                 => 'Project kickoff, setup, and initial planning deliverables.',
                    'acceptance_criteria'          => 'Payment confirmation prior to Phase 1 kickoff.',
                    'allocation_type'              => 'percent',
                    'allocation_value'             => $upfront_pct,
                    'amount_cents'                 => $upfront_cents,
                    'start_date'                   => $start_date ?: null,
                    'due_date'                     => $start_date ?: ($end_date ?: null),
                    'requires_payment_before_start'=> 1,
                ];
            }

            $ms_sum_cents = $upfront_cents;
            $seq = 1;
            foreach ($raw_milestones as $idx => $rm) {
                $m_title = sanitize_text_field((string) ($rm['title'] ?? ('Milestone ' . $seq)));
                $alloc_type = ($rm['allocation_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
                $alloc_val = (float) ($rm['allocation_value'] ?? 0);
                if ($alloc_val <= 0 && $alloc_type === 'fixed' && isset($rm['amount'])) {
                    $alloc_val = (float) $rm['amount'];
                }
                $m_cents = $alloc_type === 'percent'
                    ? (int) round($total_cents * ($alloc_val / 100))
                    : (int) round($alloc_val * 100);
                if ($m_title === '' || $m_cents <= 0) {
                    return new WP_Error('pob_ms_val', 'Every milestone requires a title and a positive amount or percentage.', ['status' => 422]);
                }
                $ms_sum_cents += $m_cents;
                $computed_ms[] = [
                    'seq'                          => $seq++,
                    'is_upfront'                   => 0,
                    'title'                        => $m_title,
                    'description'                  => sanitize_textarea_field((string) ($rm['description'] ?? '')),
                    'deliverables'                 => sanitize_textarea_field((string) ($rm['deliverables'] ?? '')),
                    'acceptance_criteria'          => sanitize_textarea_field((string) ($rm['acceptance_criteria'] ?? '')),
                    'allocation_type'              => $alloc_type,
                    'allocation_value'             => $alloc_val,
                    'amount_cents'                 => $m_cents,
                    'start_date'                   => sanitize_text_field((string) ($rm['start_date'] ?? '')) ?: null,
                    'due_date'                     => sanitize_text_field((string) ($rm['due_date'] ?? '')) ?: null,
                    'requires_payment_before_start'=> !isset($rm['requires_payment_before_start']) || !empty($rm['requires_payment_before_start']) ? 1 : 0,
                ];
            }

            if (abs($ms_sum_cents - $total_cents) > 100) {
                return new WP_Error('pob_total_mismatch', sprintf('Upfront deposit plus milestone totals (₦%s) must equal total project price (₦%s).', number_format($ms_sum_cents / 100, 2), number_format($total_cents / 100, 2)), ['status' => 422]);
            }

            $ag_id = absint($b['agreement_id'] ?? 0);
            if ($ag_id > 0) {
                $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
                if (!$existing || (int) $existing['lead_freelancer_user_id'] !== (int) $uid) {
                    return new WP_Error('pob_forbidden', 'Cannot edit this proposal.', ['status' => 403]);
                }
                if (!in_array($existing['status'], ['draft', 'changes_requested', 'declined'], true)) {
                    return new WP_Error('pob_locked', 'Accepted or active agreements require a formal mutual amendment.', ['status' => 409]);
                }
                $rev = (int) $existing['proposal_revision'] + 1;
                $status = $send_now ? 'sent' : 'draft';
                $wpdb->update($ag_t, [
                    'proposal_revision'        => $rev,
                    'employer_user_id'         => $employer_uid,
                    'title'                    => $title,
                    'scope'                    => $scope,
                    'currency'                 => $rates['currency'],
                    'payment_mode'             => $payment_mode,
                    'upfront_percent'          => $upfront_pct,
                    'total_cents'              => $total_cents,
                    'platform_commission_bps'  => $rates['freelancer_commission_bps'],
                    'employer_fee_bps'         => $rates['employer_fee_bps'],
                    'revision_terms'           => $revision_terms,
                    'additional_terms'         => $additional_terms,
                    'start_date'               => $start_date ?: null,
                    'expected_completion_date' => $end_date ?: null,
                    'status'                   => $status,
                    'updated_at'               => $now,
                ], ['id' => $ag_id]);
                $wpdb->delete($ms_t, ['agreement_id' => $ag_id]);
            } else {
                $rev = 1;
                $status = $send_now ? 'sent' : 'draft';
                $ref_code = 'POB-AGR-' . gmdate('Y') . '-' . strtoupper(wp_generate_password(6, false, false));
                $wpdb->insert($ag_t, [
                    'ref_code'                 => $ref_code,
                    'proposal_revision'        => $rev,
                    'employer_user_id'         => $employer_uid,
                    'lead_freelancer_user_id'  => $uid,
                    'source_project_id'        => absint($b['source_project_id'] ?? 0),
                    'title'                    => $title,
                    'scope'                    => $scope,
                    'currency'                 => $rates['currency'],
                    'payment_mode'             => $payment_mode,
                    'upfront_percent'          => $upfront_pct,
                    'total_cents'              => $total_cents,
                    'platform_commission_bps'  => $rates['freelancer_commission_bps'],
                    'employer_fee_bps'         => $rates['employer_fee_bps'],
                    'revision_terms'           => $revision_terms,
                    'additional_terms'         => $additional_terms,
                    'start_date'               => $start_date ?: null,
                    'expected_completion_date' => $end_date ?: null,
                    'status'                   => $status,
                    'created_at'               => $now,
                    'updated_at'               => $now,
                ]);
                $ag_id = (int) $wpdb->insert_id;
            }

            foreach ($computed_ms as $m) {
                $emp_fee = (int) round(($m['amount_cents'] * $rates['employer_fee_bps']) / 10000);
                $plat_fee = (int) round(($m['amount_cents'] * $rates['freelancer_commission_bps']) / 10000);
                $net_ent = max(0, $m['amount_cents'] - $plat_fee);
                $wpdb->insert($ms_t, array_merge($m, [
                    'agreement_id'         => $ag_id,
                    'employer_fee_cents'   => $emp_fee,
                    'platform_fee_cents'   => $plat_fee,
                    'net_entitlement_cents'=> $net_ent,
                    'status'               => 'pending_payment',
                    'payment_state'        => 'unpaid',
                    'created_at'           => $now,
                    'updated_at'           => $now,
                ]));
            }

            $wpdb->insert($hi_t, [
                'agreement_id'  => $ag_id,
                'revision'      => $rev,
                'actor_user_id' => $uid,
                'actor_role'    => 'freelancer',
                'action'        => $send_now ? 'proposal_sent' : 'draft_saved',
                'note'          => sanitize_text_field((string) ($b['note'] ?? ($send_now ? 'Proposal sent to employer for review.' : 'Draft proposal saved.'))),
                'snapshot_json' => wp_json_encode(['total_cents' => $total_cents, 'milestones' => $computed_ms]),
                'created_at'    => $now,
            ]);

            if ($send_now) {
                POB_Custom_Projects::notify_user($employer_uid, 'proposal_received', 'New project proposal received', self::user_display($uid) . ' sent you a custom project proposal: "' . $title . '".', '#agreements/' . $ag_id);
            }
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
            return new WP_REST_Response(['ok' => true, 'agreement' => self::hydrate_agreement($row, $uid)]);
        }

        $ag_id = absint($b['agreement_id'] ?? 0);
        $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
        if (!$ag) {
            return new WP_Error('pob_not_found', 'Project agreement not found.', ['status' => 404]);
        }
        $is_emp = (int) $ag['employer_user_id'] === (int) $uid;
        $is_lead = (int) $ag['lead_freelancer_user_id'] === (int) $uid;

        if ($action === 'send_proposal') {
            if (!$is_lead || !in_array($ag['status'], ['draft', 'changes_requested'], true)) {
                return new WP_Error('pob_forbidden', 'Cannot send this proposal in its current state.', ['status' => 403]);
            }
            $wpdb->update($ag_t, ['status' => 'sent', 'updated_at' => $now], ['id' => $ag_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'freelancer', 'action' => 'proposal_sent', 'note' => 'Proposal submitted to employer.', 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['employer_user_id'], 'proposal_received', 'Project proposal submitted', self::user_display($uid) . ' submitted "' . $ag['title'] . '" for review.', '#agreements/' . $ag_id);
        } elseif ($action === 'accept_proposal') {
            if (!$is_emp || !in_array($ag['status'], ['sent'], true)) {
                return new WP_Error('pob_forbidden', 'Only the designated employer can accept a sent proposal.', ['status' => 403]);
            }
            $wpdb->update($ag_t, ['status' => 'accepted', 'employer_accepted_at' => $now, 'freelancer_accepted_at' => $ag['updated_at'], 'updated_at' => $now], ['id' => $ag_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'employer', 'action' => 'proposal_accepted', 'note' => 'Employer accepted proposal and created formal agreement ' . $ag['ref_code'] . '.', 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['lead_freelancer_user_id'], 'proposal_accepted', 'Proposal accepted', 'Your proposal "' . $ag['title'] . '" was accepted. Employer can now fund the agreement.', '#agreements/' . $ag_id);
        } elseif ($action === 'reject_proposal') {
            if (!$is_emp || !in_array($ag['status'], ['sent', 'changes_requested'], true)) {
                return new WP_Error('pob_forbidden', 'Cannot reject proposal now.', ['status' => 403]);
            }
            $reason = sanitize_textarea_field((string) ($b['note'] ?? 'Proposal declined by employer.'));
            $wpdb->update($ag_t, ['status' => 'declined', 'updated_at' => $now], ['id' => $ag_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'employer', 'action' => 'proposal_declined', 'note' => $reason, 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['lead_freelancer_user_id'], 'proposal_declined', 'Proposal declined', $reason, '#agreements/' . $ag_id);
        } elseif ($action === 'request_changes') {
            if (!$is_emp || !in_array($ag['status'], ['sent'], true)) {
                return new WP_Error('pob_forbidden', 'Only sent proposals can have changes requested.', ['status' => 403]);
            }
            $note = sanitize_textarea_field((string) ($b['note'] ?? ''));
            if ($note === '') {
                return new WP_Error('pob_note', 'Please explain the requested changes.', ['status' => 422]);
            }
            $wpdb->update($ag_t, ['status' => 'changes_requested', 'updated_at' => $now], ['id' => $ag_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'employer', 'action' => 'changes_requested', 'note' => $note, 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['lead_freelancer_user_id'], 'changes_requested', 'Changes requested on proposal', $note, '#agreements/' . $ag_id);
        } elseif ($action === 'propose_amendment') {
            if ((!$is_emp && !$is_lead) || !in_array($ag['status'], ['accepted', 'active'], true)) {
                return new WP_Error('pob_forbidden', 'Only parties to an accepted or active agreement can propose an amendment.', ['status' => 403]);
            }
            $summary = sanitize_textarea_field((string) ($b['summary'] ?? ''));
            if ($summary === '') {
                return new WP_Error('pob_amend', 'Provide amendment summary terms.', ['status' => 422]);
            }
            $amend = [
                'proposed_by_user_id'      => $uid,
                'proposed_by_role'         => $is_emp ? 'employer' : 'freelancer',
                'summary'                  => $summary,
                'expected_completion_date' => sanitize_text_field((string) ($b['expected_completion_date'] ?? $ag['expected_completion_date'])),
                'additional_terms'         => sanitize_textarea_field((string) ($b['additional_terms'] ?? '')),
                'created_at'               => $now,
            ];
            $wpdb->update($ag_t, ['pending_amendment_json' => wp_json_encode($amend), 'updated_at' => $now], ['id' => $ag_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => $is_emp ? 'employer' : 'freelancer', 'action' => 'amendment_proposed', 'note' => $summary, 'created_at' => $now]);
            $other = $is_emp ? $ag['lead_freelancer_user_id'] : $ag['employer_user_id'];
            POB_Custom_Projects::notify_user($other, 'amendment_proposed', 'Agreement amendment proposed', $summary, '#agreements/' . $ag_id);
        } elseif ($action === 'approve_amendment') {
            $amend = $ag['pending_amendment_json'] ? json_decode($ag['pending_amendment_json'], true) : null;
            if (!$amend || (int) $amend['proposed_by_user_id'] === (int) $uid || (!$is_emp && !$is_lead)) {
                return new WP_Error('pob_forbidden', 'The other party must approve the pending amendment.', ['status' => 403]);
            }
            $rev = (int) $ag['proposal_revision'] + 1;
            $new_end = !empty($amend['expected_completion_date']) ? $amend['expected_completion_date'] : $ag['expected_completion_date'];
            $new_terms = trim((string) $ag['additional_terms'] . "\n\n[Amendment #" . $rev . "]: " . $amend['summary'] . (!empty($amend['additional_terms']) ? "\n" . $amend['additional_terms'] : ''));
            $wpdb->update($ag_t, [
                'proposal_revision'        => $rev,
                'expected_completion_date' => $new_end,
                'additional_terms'         => $new_terms,
                'pending_amendment_json'   => null,
                'updated_at'               => $now,
            ], ['id' => $ag_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => $rev, 'actor_user_id' => $uid, 'actor_role' => $is_emp ? 'employer' : 'freelancer', 'action' => 'amendment_approved', 'note' => 'Both parties approved amendment: ' . $amend['summary'], 'created_at' => $now]);
            POB_Custom_Projects::notify_user($amend['proposed_by_user_id'], 'amendment_approved', 'Agreement amendment approved', 'Your proposed amendment on ' . $ag['ref_code'] . ' was approved.', '#agreements/' . $ag_id);
        } elseif ($action === 'submit_milestone') {
            $ms_id = absint($b['milestone_id'] ?? 0);
            $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
            if (!$ms) return new WP_Error('pob_ms', 'Milestone not found.', ['status' => 404]);
            if (!self::is_participant($ag, $uid) || $is_emp) {
                return new WP_Error('pob_forbidden', 'Only the project freelancer can submit deliverables.', ['status' => 403]);
            }
            if ((int) $ms['requires_payment_before_start'] === 1 && $ms['payment_state'] !== 'paid_held') {
                return new WP_Error('pob_unfunded', 'Milestone requires confirmed payment before deliverables can be submitted.', ['status' => 422]);
            }
            $note = sanitize_textarea_field((string) ($b['note'] ?? ''));
            $files = self::valid_files($b['attachment_ids'] ?? [], $uid);
            if (is_wp_error($files)) return $files;
            if ($note === '' && empty($files)) {
                return new WP_Error('pob_submit', 'Provide deliverable notes or uploaded files.', ['status' => 422]);
            }
            $wpdb->update($ms_t, [
                'status'                => 'submitted',
                'submission_note'       => $note,
                'submission_files_json' => wp_json_encode($files),
                'submitted_at'          => $now,
                'updated_at'            => $now,
            ], ['id' => $ms_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'freelancer', 'action' => 'milestone_submitted', 'note' => 'Submitted deliverables for "' . $ms['title'] . '".', 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['employer_user_id'], 'milestone_submitted', 'Milestone deliverable submitted', self::user_display($uid) . ' submitted deliverables for "' . $ms['title'] . '".', '#agreements/' . $ag_id);
        } elseif ($action === 'request_milestone_revision') {
            $ms_id = absint($b['milestone_id'] ?? 0);
            $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
            if (!$is_emp || !$ms) return new WP_Error('pob_forbidden', 'Only the employer can request milestone revisions.', ['status' => 403]);
            if (!in_array($ms['status'], ['submitted', 'in_progress'], true)) {
                return new WP_Error('pob_state', 'Milestone has no active submission under review.', ['status' => 422]);
            }
            $note = sanitize_textarea_field((string) ($b['note'] ?? ''));
            if ($note === '') return new WP_Error('pob_note', 'Explain what needs revision.', ['status' => 422]);
            $wpdb->update($ms_t, [
                'status'         => 'revision_requested',
                'revision_count' => (int) $ms['revision_count'] + 1,
                'revision_note'  => $note,
                'updated_at'     => $now,
            ], ['id' => $ms_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'employer', 'action' => 'milestone_revision', 'note' => 'Revision requested for "' . $ms['title'] . '": ' . $note, 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['lead_freelancer_user_id'], 'milestone_revision', 'Milestone revision requested', $note, '#agreements/' . $ag_id);
        } elseif ($action === 'approve_milestone') {
            $ms_id = absint($b['milestone_id'] ?? 0);
            $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
            if (!$is_emp || !$ms) return new WP_Error('pob_forbidden', 'Only the employer can approve this milestone.', ['status' => 403]);
            if (POB_Custom_Projects::is_release_frozen('agreement', $ag_id, $ms_id)) {
                return new WP_Error('pob_frozen', 'Milestone approval and payment release are paused while an active dispute is under review.', ['status' => 409]);
            }
            $wpdb->update($ms_t, ['status' => 'approved_ready', 'approved_at' => $now, 'updated_at' => $now], ['id' => $ms_id]);
            if ($ms['payment_state'] === 'paid_held') {
                $rel = POB_Custom_Projects::release_milestone_funds($ag_id, $ms_id, $uid, false);
                if (is_wp_error($rel)) return $rel;
            }
        } elseif ($action === 'request_next_payment') {
            $ms_id = absint($b['milestone_id'] ?? 0);
            $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
            if (!$is_lead || !$ms) return new WP_Error('pob_forbidden', 'Only the lead freelancer can request milestone payment.', ['status' => 403]);
            if ($ms['payment_state'] !== 'unpaid' && $ms['payment_state'] !== 'invoiced') {
                return new WP_Error('pob_state', 'Milestone is already funded or released.', ['status' => 422]);
            }
            // Enforce sequencing: every prior milestone (< seq) must be paid_held/released or approved_ready/released!
            $blocking = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $ms_t WHERE agreement_id = %d AND seq < %d AND payment_state NOT IN ('paid_held','released')",
                $ag_id, (int) $ms['seq']
            ));
            if ($blocking > 0) {
                return new WP_Error('pob_sequence', 'Previous required milestone conditions and payments must be completed before requesting this payment.', ['status' => 422]);
            }
            $wpdb->update($ms_t, ['payment_state' => 'invoiced', 'updated_at' => $now], ['id' => $ms_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'freelancer', 'action' => 'payment_requested', 'note' => 'Requested payment for "' . $ms['title'] . '".', 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['employer_user_id'], 'payment_requested', 'Milestone payment requested', self::user_display($uid) . ' requested payment for "' . $ms['title'] . '" on ' . $ag['ref_code'] . '.', '#agreements/' . $ag_id);
        } else {
            return new WP_Error('pob_action', 'Unknown agreement action.', ['status' => 422]);
        }

        $updated = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
        return new WP_REST_Response(['ok' => true, 'agreement' => self::hydrate_agreement($updated, $uid)]);
    }

    public static function pay_read($r) {
        if (!function_exists('WC') || !WC()) {
            return new WP_Error('pob_wc', 'WooCommerce checkout unavailable.', ['status' => 503]);
        }
        if (!WC()->cart) wc_load_cart();
        WC()->session->set_customer_session_cookie(true);
        return new WP_REST_Response([
            'gateways' => POB_Custom_Projects::available_gateways_summary(),
            'currency' => get_woocommerce_currency(),
            'nonce'    => wp_create_nonce('woocommerce-process_checkout'),
        ]);
    }

    public static function pay_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        $action = sanitize_key((string) ($b['action'] ?? 'prepare_checkout'));
        $ag_t = POB_Custom_Projects::table('agreements');
        $ms_t = POB_Custom_Projects::table('milestones');
        $lg_t = POB_Custom_Projects::table('payment_ledger');

        if ($action === 'verify_order') {
            $order_id = absint($b['order_id'] ?? 0);
            $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
            if (!$order || ((int) $order->get_customer_id() !== (int) $uid && !current_user_can('manage_options'))) {
                return new WP_Error('pob_order', 'Order not found.', ['status' => 404]);
            }
            if (in_array($order->get_status(), ['processing', 'completed'], true)) {
                POB_Custom_Projects::on_wc_order_paid($order_id);
            }
            return new WP_REST_Response([
                'ok'        => true,
                'order_id'  => $order_id,
                'wc_status' => $order->get_status(),
                'is_paid'   => $order->is_paid(),
            ]);
        }

        if ($action !== 'prepare_checkout') {
            return new WP_Error('pob_action', 'Unknown payment action.', ['status' => 422]);
        }

        $ag_id = absint($b['agreement_id'] ?? 0);
        $ms_id = absint($b['milestone_id'] ?? 0);
        $gateway_id = sanitize_key((string) ($b['payment_method'] ?? ''));

        $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
        $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
        if (!$ag || !$ms) {
            return new WP_Error('pob_not_found', 'Milestone or agreement not found.', ['status' => 404]);
        }
        if ((int) $ag['employer_user_id'] !== (int) $uid && !current_user_can('manage_options')) {
            return new WP_Error('pob_forbidden', 'Only the employer on this agreement can fund milestones.', ['status' => 403]);
        }
        if (!in_array($ag['status'], ['accepted', 'active', 'disputed'], true)) {
            return new WP_Error('pob_status', 'Proposal must be accepted before payment.', ['status' => 422]);
        }
        if (in_array($ms['payment_state'], ['paid_held', 'released'], true)) {
            return new WP_Error('pob_duplicate', 'This milestone is already paid.', ['status' => 409]);
        }
        $blocking = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $ms_t WHERE agreement_id = %d AND seq < %d AND payment_state NOT IN ('paid_held','released')",
            $ag_id, (int) $ms['seq']
        ));
        if ($blocking > 0) {
            return new WP_Error('pob_sequence', 'Earlier milestone payments must be settled before funding this milestone.', ['status' => 422]);
        }

        if (!WC()->cart) wc_load_cart();
        WC()->session->set_customer_session_cookie(true);
        $available = WC()->payment_gateways()->get_available_payment_gateways();
        if (!isset($available[$gateway_id])) {
            return new WP_Error('pob_gateway', 'Selected payment gateway is not enabled in WooCommerce.', ['status' => 422]);
        }

        $product_id = function_exists('wp_freeio_get_option')
            ? absint(wp_freeio_get_option('projects_woocommerce_product_id'))
            : 0;
        if ($product_id <= 0 && function_exists('wp_freeio_get_option')) {
            $product_id = absint(wp_freeio_get_option('services_woocommerce_product_id'));
        }
        if ($product_id <= 0) {
            return new WP_Error('pob_product', 'WooCommerce marketplace billing product is not configured.', ['status' => 500]);
        }

        $gross_cents = (int) $ms['amount_cents'] + (int) $ms['employer_fee_cents'];
        $idem = 'pob_inv_' . $ag_id . '_' . $ms_id . '_' . wp_generate_password(10, false, false);

        WC()->cart->empty_cart();
        WC()->cart->add_to_cart($product_id, 1, 0, [], [
            'payment_type'        => 'pob_agreement',
            'pob_agreement_id'    => $ag_id,
            'pob_milestone_id'    => $ms_id,
            'pob_gross_cents'     => $gross_cents,
            'pob_idempotency_key' => $idem,
            'pob_payer_user_id'   => $uid,
            'pob_label'           => $ag['ref_code'] . ': ' . $ms['title'],
        ]);
        WC()->cart->calculate_totals();

        $user = get_userdata($uid);
        $order = wc_create_order(['customer_id' => $uid]);
        $order->set_currency($ag['currency']);
        $order->set_billing_first_name($user ? ($user->first_name ?: $user->display_name) : 'Employer');
        $order->set_billing_last_name($user ? ($user->last_name ?: '') : '');
        $order->set_billing_email($user ? $user->user_email : '');
        $order->set_payment_method($available[$gateway_id]);

        foreach (WC()->cart->get_cart() as $cart_item) {
            $item = new WC_Order_Item_Product();
            $item->set_product($cart_item['data']);
            $item->set_quantity(1);
            $item->set_name($ag['ref_code'] . ' - ' . $ms['title']);
            $item->set_subtotal($gross_cents / 100);
            $item->set_total($gross_cents / 100);
            $item->add_meta_data('payment_type', 'pob_agreement', true);
            $item->add_meta_data('pob_agreement_id', $ag_id, true);
            $item->add_meta_data('pob_milestone_id', $ms_id, true);
            $item->add_meta_data('pob_gross_cents', $gross_cents, true);
            $item->add_meta_data('pob_idempotency_key', $idem, true);
            $item->add_meta_data('pob_payer_user_id', $uid, true);
            $order->add_item($item);
        }
        $order->calculate_totals();
        $order->save();

        $now = current_time('mysql');
        $gw_mode = property_exists($available[$gateway_id], 'testmode') && $available[$gateway_id]->testmode ? 'test' : ($gateway_id === 'bacs' ? 'manual' : 'live');
        $wpdb->insert($lg_t, [
            'agreement_id'              => $ag_id,
            'milestone_id'              => $ms_id,
            'payer_user_id'             => $uid,
            'wc_order_id'               => $order->get_id(),
            'idempotency_key'           => $idem,
            'gateway_id'                => $gateway_id,
            'currency'                  => $ag['currency'],
            'gross_cents'               => $gross_cents,
            'employer_fee_cents'        => (int) $ms['employer_fee_cents'],
            'platform_commission_cents' => (int) $ms['platform_fee_cents'],
            'net_freelancer_cents'      => (int) $ms['net_entitlement_cents'],
            'ledger_status'             => 'invoiced',
            'gateway_verified'          => 0,
            'gateway_mode'              => $gw_mode,
            'created_at'                => $now,
            'updated_at'                => $now,
        ]);
        $wpdb->update($ms_t, ['payment_state' => 'invoiced', 'updated_at' => $now], ['id' => $ms_id]);

        $res = $available[$gateway_id]->process_payment($order->get_id());
        return new WP_REST_Response([
            'ok'             => true,
            'order_id'       => $order->get_id(),
            'gateway_id'     => $gateway_id,
            'gateway_mode'   => $gw_mode,
            'redirect'       => $res['redirect'] ?? $order->get_checkout_payment_url(),
            'order_pay_url'  => $order->get_checkout_payment_url(),
            'status'         => $order->get_status(),
            'instructions'   => $gateway_id === 'bacs' ? wp_kses_post($available[$gateway_id]->get_description()) : '',
        ]);
    }

    public static function splits_read($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $ag_t = POB_Custom_Projects::table('agreements');
        $sp_t = POB_Custom_Projects::table('agreement_splits');
        $ag_id = absint($r->get_param('agreement_id'));

        $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
        if (!$ag || !self::is_participant($ag, $uid)) {
            return new WP_Error('pob_forbidden', 'Access denied.', ['status' => 403]);
        }

        $collaborators = [];
        foreach (get_posts(['post_type' => 'freelancer', 'post_status' => 'publish', 'numberposts' => 80]) as $fp) {
            $fuid = (int) $fp->post_author;
            if ($fuid && $fuid !== (int) $ag['lead_freelancer_user_id'] && $fuid !== (int) $ag['employer_user_id']) {
                $collaborators[$fuid] = [
                    'user_id' => $fuid,
                    'name'    => $fp->post_title . ' (' . POB_Custom_Projects::freelancer_tier_clean($fuid) . ')',
                ];
            }
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $sp_t WHERE agreement_id = %d ORDER BY id ASC", $ag_id), ARRAY_A);
        return new WP_REST_Response(['splits' => $rows, 'freelancers' => array_values($collaborators)]);
    }

    public static function splits_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        $action = sanitize_key((string) ($b['action'] ?? ''));
        $ag_t = POB_Custom_Projects::table('agreements');
        $ms_t = POB_Custom_Projects::table('milestones');
        $sp_t = POB_Custom_Projects::table('agreement_splits');
        $hi_t = POB_Custom_Projects::table('agreement_history');
        $now = current_time('mysql');

        $ag_id = absint($b['agreement_id'] ?? 0);
        $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
        if (!$ag) return new WP_Error('pob_not_found', 'Agreement not found.', ['status' => 404]);

        if ($action === 'invite') {
            if ((int) $ag['lead_freelancer_user_id'] !== (int) $uid && !current_user_can('manage_options')) {
                return new WP_Error('pob_forbidden', 'Only the lead freelancer can propose project collaborations.', ['status' => 403]);
            }
            $collab_uid = absint($b['collaborator_user_id'] ?? 0);
            $ms_id = absint($b['milestone_id'] ?? 0);
            $role_title = sanitize_text_field((string) ($b['role_title'] ?? 'Collaborator'));
            $resp = sanitize_textarea_field((string) ($b['responsibilities'] ?? ''));
            $share_type = ($b['share_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
            $share_val = (float) ($b['share_value'] ?? 0);

            if ($collab_uid <= 0 || $collab_uid === (int) $ag['lead_freelancer_user_id'] || $collab_uid === (int) $ag['employer_user_id']) {
                return new WP_Error('pob_collab', 'Choose another registered POBlancer freelancer.', ['status' => 422]);
            }
            $share_bps = $share_type === 'percent' ? (int) round($share_val * 100) : 0;
            $fixed_cents = $share_type === 'fixed' ? (int) round($share_val * 100) : 0;
            if ($share_bps <= 0 && $fixed_cents <= 0) {
                return new WP_Error('pob_share', 'Specify a valid percentage or NGN share allocation.', ['status' => 422]);
            }

            // Compute available net entitlement for agreement or specific milestone
            if ($ms_id > 0) {
                $ms = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ms_t WHERE id = %d AND agreement_id = %d", $ms_id, $ag_id), ARRAY_A);
                if (!$ms) return new WP_Error('pob_ms', 'Milestone not found.', ['status' => 404]);
                $cap_cents = (int) $ms['net_entitlement_cents'];
            } else {
                $cap_cents = (int) $wpdb->get_var($wpdb->prepare("SELECT SUM(net_entitlement_cents) FROM $ms_t WHERE agreement_id = %d", $ag_id));
            }

            $existing_splits = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $sp_t WHERE agreement_id = %d AND (milestone_id = 0 OR milestone_id = %d) AND status IN ('pending_acceptance','accepted','change_requested')",
                $ag_id, $ms_id
            ), ARRAY_A);

            $used_cents = 0;
            foreach ($existing_splits as $es) {
                if ((int) $es['collaborator_user_id'] === $collab_uid && (int) $es['milestone_id'] === $ms_id) {
                    if ($es['status'] === 'accepted') {
                        return new WP_Error('pob_locked', 'Accepted collaborator terms cannot be overwritten unilaterally. Propose a split change instead.', ['status' => 409]);
                    }
                    continue;
                }
                $used_cents += $es['share_type'] === 'fixed'
                    ? (int) $es['fixed_cents']
                    : (int) round(($cap_cents * (int) $es['share_bps']) / 10000);
            }
            $new_cents = $share_type === 'fixed'
                ? $fixed_cents
                : (int) round(($cap_cents * $share_bps) / 10000);
            if ($used_cents + $new_cents > $cap_cents || $share_bps > 10000) {
                return new WP_Error('pob_over_allocated', 'Total collaborator allocations exceed net freelancer entitlement.', ['status' => 422]);
            }

            $wpdb->replace($sp_t, [
                'agreement_id'         => $ag_id,
                'milestone_id'         => $ms_id,
                'lead_user_id'         => (int) $ag['lead_freelancer_user_id'],
                'collaborator_user_id' => $collab_uid,
                'role_title'           => $role_title,
                'responsibilities'     => $resp,
                'share_type'           => $share_type,
                'share_bps'            => $share_bps,
                'fixed_cents'          => $fixed_cents,
                'status'               => 'pending_acceptance',
                'note'                 => sanitize_textarea_field((string) ($b['note'] ?? '')),
                'created_at'           => $now,
                'updated_at'           => $now,
            ]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'freelancer', 'action' => 'collaboration_invited', 'note' => 'Invited ' . self::user_display($collab_uid) . ' (' . $role_title . ').', 'created_at' => $now]);
            POB_Custom_Projects::notify_user($collab_uid, 'collaboration_invited', 'Project collaboration invitation', self::user_display($uid) . ' invited you to collaborate on "' . $ag['title'] . '" as ' . $role_title . '.', '#agreements/' . $ag_id);
        } elseif ($action === 'respond') {
            $split_id = absint($b['split_id'] ?? 0);
            $sp = $wpdb->get_row($wpdb->prepare("SELECT * FROM $sp_t WHERE id = %d AND agreement_id = %d", $split_id, $ag_id), ARRAY_A);
            if (!$sp || (int) $sp['collaborator_user_id'] !== (int) $uid) {
                return new WP_Error('pob_forbidden', 'Only the invited collaborator can respond.', ['status' => 403]);
            }
            $decision = sanitize_key((string) ($b['decision'] ?? 'accept'));
            if (!in_array($decision, ['accept', 'decline', 'change_requested'], true)) {
                return new WP_Error('pob_decision', 'Invalid collaboration response.', ['status' => 422]);
            }
            $new_status = $decision === 'accept' ? 'accepted' : ($decision === 'decline' ? 'declined' : 'change_requested');
            $wpdb->update($sp_t, [
                'status'      => $new_status,
                'note'        => sanitize_textarea_field((string) ($b['note'] ?? '')),
                'accepted_at' => $decision === 'accept' ? $now : null,
                'updated_at'  => $now,
            ], ['id' => $split_id]);
            $wpdb->insert($hi_t, ['agreement_id' => $ag_id, 'revision' => (int) $ag['proposal_revision'], 'actor_user_id' => $uid, 'actor_role' => 'collaborator', 'action' => 'collaboration_' . $new_status, 'note' => self::user_display($uid) . ' marked allocation as ' . $new_status . '.', 'created_at' => $now]);
            POB_Custom_Projects::notify_user($ag['lead_freelancer_user_id'], 'collaboration_response', 'Collaboration terms updated', self::user_display($uid) . ' responded: ' . str_replace('_', ' ', $new_status) . ' on "' . $ag['title'] . '".', '#agreements/' . $ag_id);
        } else {
            return new WP_Error('pob_action', 'Unknown split action.', ['status' => 422]);
        }

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $ag_id), ARRAY_A);
        return new WP_REST_Response(['ok' => true, 'agreement' => self::hydrate_agreement($row, $uid)]);
    }

    public static function disputes_read($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $ds_t = POB_Custom_Projects::table('disputes');
        $dm_t = POB_Custom_Projects::table('dispute_messages');
        $ag_t = POB_Custom_Projects::table('agreements');
        $is_admin = current_user_can('manage_options');

        $rows = $is_admin
            ? $wpdb->get_results("SELECT * FROM $ds_t ORDER BY updated_at DESC LIMIT 100", ARRAY_A)
            : $wpdb->get_results($wpdb->prepare("SELECT * FROM $ds_t WHERE opened_by_user_id = %d OR respondent_user_id = %d ORDER BY updated_at DESC LIMIT 100", $uid, $uid), ARRAY_A);

        foreach ($rows as &$d) {
            $d['id'] = (int) $d['id'];
            $d['disputed_cents'] = (int) $d['disputed_cents'];
            $d['hold_active'] = (bool) $d['hold_active'];
            $d['opened_by_name'] = self::user_display($d['opened_by_user_id']);
            $d['respondent_name'] = self::user_display($d['respondent_user_id']);
            $where_note = $is_admin ? '' : ' AND is_internal_note = 0';
            $msgs = $wpdb->get_results($wpdb->prepare("SELECT * FROM $dm_t WHERE dispute_id = %d $where_note ORDER BY id ASC", (int) $d['id']), ARRAY_A);
            foreach ($msgs as &$m) {
                $m['sender_name'] = self::user_display($m['sender_user_id']);
                $m['attachments'] = $m['attachments_json'] ? json_decode($m['attachments_json'], true) : [];
                unset($m['attachments_json']);
            }
            $d['messages'] = $msgs;
        }

        // Gather user's own agreements, service orders, and project proposals as disputable contexts (open to ALL tiers!)
        $contexts = [];
        $ags = $wpdb->get_results($wpdb->prepare("SELECT id, ref_code, title FROM $ag_t WHERE employer_user_id = %d OR lead_freelancer_user_id = %d ORDER BY id DESC LIMIT 50", $uid, $uid), ARRAY_A);
        foreach ($ags as $a) {
            $contexts[] = ['context_type' => 'agreement', 'context_id' => (int) $a['id'], 'label' => $a['ref_code'] . ': ' . $a['title']];
        }
        $orders = get_posts(['post_type' => 'service_order', 'post_status' => ['hired', 'completed', 'cancelled'], 'numberposts' => 40]);
        foreach ($orders as $o) {
            $sa = (int) get_post_meta($o->ID, '_service_order_service_author', true);
            if ($is_admin || (int) $o->post_author === (int) $uid || $sa === (int) $uid) {
                $contexts[] = ['context_type' => 'service_order', 'context_id' => (int) $o->ID, 'label' => 'Service Order #' . $o->ID . ': ' . $o->post_title];
            }
        }
        $props = get_posts(['post_type' => 'project_proposal', 'post_status' => ['publish', 'hired', 'completed'], 'numberposts' => 40]);
        foreach ($props as $pr) {
            $eid = (int) get_post_meta($pr->ID, '_project_proposal_employer_id', true);
            if ($is_admin || (int) $pr->post_author === (int) $uid || $eid === (int) $uid) {
                $contexts[] = ['context_type' => 'project_proposal', 'context_id' => (int) $pr->ID, 'label' => 'Project Proposal #' . $pr->ID . ': ' . $pr->post_title];
            }
        }

        $out = new WP_REST_Response(['disputes' => $rows, 'contexts' => $contexts]);
        $out->header('Cache-Control', 'private, no-store');
        return $out;
    }

    public static function disputes_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        $action = sanitize_key((string) ($b['action'] ?? 'open'));
        $ds_t = POB_Custom_Projects::table('disputes');
        $dm_t = POB_Custom_Projects::table('dispute_messages');
        $ag_t = POB_Custom_Projects::table('agreements');
        $ms_t = POB_Custom_Projects::table('milestones');
        $lg_t = POB_Custom_Projects::table('payment_ledger');
        $now = current_time('mysql');

        if ($action === 'open') {
            $ctype = sanitize_key((string) ($b['context_type'] ?? ''));
            $cid = absint($b['context_id'] ?? 0);
            $ms_id = absint($b['milestone_id'] ?? 0);
            $category = sanitize_text_field((string) ($b['category'] ?? 'deliverable_quality'));
            $title = sanitize_text_field((string) ($b['title'] ?? ''));
            $desc = wp_kses_post((string) ($b['description'] ?? ''));
            $disp_cents = (int) round(max(0.0, (float) ($b['disputed_amount'] ?? 0)) * 100);
            $files = self::valid_files($b['attachment_ids'] ?? [], $uid);
            if (is_wp_error($files)) return $files;
            if (!in_array($ctype, ['agreement', 'service_order', 'project_proposal'], true) || $cid <= 0 || $title === '' || trim(wp_strip_all_tags($desc)) === '') {
                return new WP_Error('pob_fields', 'Select a project/order and enter dispute title and details.', ['status' => 422]);
            }

            $respondent = 0;
            if ($ctype === 'agreement') {
                $ag = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ag_t WHERE id = %d", $cid), ARRAY_A);
                if (!$ag || !self::is_participant($ag, $uid)) {
                    return new WP_Error('pob_forbidden', 'Cannot open dispute on this agreement.', ['status' => 403]);
                }
                $respondent = ((int) $ag['employer_user_id'] === (int) $uid) ? (int) $ag['lead_freelancer_user_id'] : (int) $ag['employer_user_id'];
            } elseif ($ctype === 'service_order') {
                $post = get_post($cid);
                $sa = (int) get_post_meta($cid, '_service_order_service_author', true);
                if (!$post || ((int) $post->post_author !== (int) $uid && $sa !== (int) $uid && !current_user_can('manage_options'))) {
                    return new WP_Error('pob_forbidden', 'Cannot dispute this service order.', ['status' => 403]);
                }
                $respondent = ((int) $post->post_author === (int) $uid) ? $sa : (int) $post->post_author;
            } else {
                $post = get_post($cid);
                $eid = (int) get_post_meta($cid, '_project_proposal_employer_id', true);
                if (!$post || ((int) $post->post_author !== (int) $uid && $eid !== (int) $uid && !current_user_can('manage_options'))) {
                    return new WP_Error('pob_forbidden', 'Cannot dispute this project proposal.', ['status' => 403]);
                }
                $respondent = ((int) $post->post_author === (int) $uid) ? $eid : (int) $post->post_author;
            }

            $ref = 'POB-DSP-' . gmdate('Y') . '-' . strtoupper(wp_generate_password(6, false, false));
            $wpdb->insert($ds_t, [
                'ref_code'           => $ref,
                'context_type'       => $ctype,
                'context_id'         => $cid,
                'milestone_id'       => $ms_id,
                'opened_by_user_id'  => $uid,
                'respondent_user_id' => $respondent,
                'category'           => $category,
                'title'              => $title,
                'description'        => $desc,
                'disputed_cents'     => $disp_cents,
                'status'             => 'open',
                'hold_active'        => 1,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
            $dispute_id = (int) $wpdb->insert_id;

            $role = (class_exists('WP_Freeio_User') && WP_Freeio_User::is_employer($uid)) ? 'employer' : 'freelancer';
            $wpdb->insert($dm_t, [
                'dispute_id'       => $dispute_id,
                'sender_user_id'   => $uid,
                'sender_role'      => $role,
                'is_internal_note' => 0,
                'message'          => $desc,
                'attachments_json' => wp_json_encode($files),
                'created_at'       => $now,
            ]);

            if ($ctype === 'agreement') {
                if ($ms_id > 0) {
                    $wpdb->update($ms_t, ['status' => 'disputed', 'updated_at' => $now], ['id' => $ms_id]);
                }
                $wpdb->update($lg_t, ['ledger_status' => 'disputed_frozen', 'updated_at' => $now], ['agreement_id' => $cid, 'ledger_status' => 'paid_held']);
            } elseif (in_array($ctype, ['service_order', 'project_proposal'], true)) {
                // Prevent linked Freeio earning from moving while disputed
                $earning_id = (int) get_post_meta($cid, $ctype === 'service_order' ? '_service_order_earning_id' : '_project_proposal_earning_id', true);
                if ($earning_id > 0) {
                    update_post_meta($earning_id, '_pob_dispute_frozen', (string) $dispute_id);
                }
            }

            POB_Custom_Projects::notify_user($respondent, 'dispute_opened', 'New project dispute opened (' . $ref . ')', self::user_display($uid) . ' opened a dispute: "' . $title . '". Funds remain held pending review.', '#disputes');
            return new WP_REST_Response(['ok' => true, 'dispute_id' => $dispute_id, 'ref_code' => $ref]);
        }

        if ($action === 'reply') {
            $did = absint($b['dispute_id'] ?? 0);
            $d = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ds_t WHERE id = %d", $did), ARRAY_A);
            if (!$d || ((int) $d['opened_by_user_id'] !== (int) $uid && (int) $d['respondent_user_id'] !== (int) $uid && !current_user_can('manage_options'))) {
                return new WP_Error('pob_forbidden', 'Cannot access this dispute.', ['status' => 403]);
            }
            if (in_array($d['status'], ['resolved', 'closed'], true)) {
                return new WP_Error('pob_closed', 'This dispute is already closed.', ['status' => 422]);
            }
            $msg = wp_kses_post((string) ($b['message'] ?? ''));
            $files = self::valid_files($b['attachment_ids'] ?? [], $uid);
            if (is_wp_error($files)) return $files;
            if (trim(wp_strip_all_tags($msg)) === '' && empty($files)) {
                return new WP_Error('pob_msg', 'Enter a response or attach evidence.', ['status' => 422]);
            }
            $role = current_user_can('manage_options') ? 'admin' : ((class_exists('WP_Freeio_User') && WP_Freeio_User::is_employer($uid)) ? 'employer' : 'freelancer');
            $wpdb->insert($dm_t, [
                'dispute_id'       => $did,
                'sender_user_id'   => $uid,
                'sender_role'      => $role,
                'is_internal_note' => 0,
                'message'          => $msg,
                'attachments_json' => wp_json_encode($files),
                'created_at'       => $now,
            ]);
            $next_status = $d['status'] === 'open' ? 'awaiting_response' : ($role === 'admin' ? 'under_review' : 'awaiting_evidence');
            $wpdb->update($ds_t, ['status' => $next_status, 'updated_at' => $now], ['id' => $did]);
            $other = ((int) $d['opened_by_user_id'] === (int) $uid) ? (int) $d['respondent_user_id'] : (int) $d['opened_by_user_id'];
            POB_Custom_Projects::notify_user($other, 'dispute_updated', 'Dispute updated (' . $d['ref_code'] . ')', self::user_display($uid) . ' added a response or evidence to "' . $d['title'] . '".', '#disputes');
            return new WP_REST_Response(['ok' => true]);
        }

        return new WP_Error('pob_action', 'Unknown dispute action.', ['status' => 422]);
    }

    public static function reports_read($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $rp_t = POB_Custom_Projects::table('reports');
        $rows = current_user_can('manage_options')
            ? $wpdb->get_results("SELECT * FROM $rp_t ORDER BY updated_at DESC LIMIT 100", ARRAY_A)
            : $wpdb->get_results($wpdb->prepare("SELECT id, ref_code, target_type, target_id, category, subject, description, status, admin_reply, created_at, updated_at FROM $rp_t WHERE reporter_user_id = %d ORDER BY updated_at DESC LIMIT 100", $uid), ARRAY_A);
        $out = new WP_REST_Response(['reports' => $rows]);
        $out->header('Cache-Control', 'private, no-store');
        return $out;
    }

    public static function reports_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        $target_type = sanitize_key((string) ($b['target_type'] ?? 'platform'));
        $target_id = absint($b['target_id'] ?? 0);
        $category = sanitize_text_field((string) ($b['category'] ?? 'misconduct'));
        $subject = sanitize_text_field((string) ($b['subject'] ?? ''));
        $desc = sanitize_textarea_field((string) ($b['description'] ?? ''));
        $files = self::valid_files($b['attachment_ids'] ?? [], $uid);
        if (is_wp_error($files)) return $files;
        if ($subject === '' || $desc === '') {
            return new WP_Error('pob_fields', 'Provide a report subject and detailed description.', ['status' => 422]);
        }

        $target_uid = 0;
        $freeio_report_id = 0;
        if ($target_id > 0 && in_array($target_type, ['freelancer', 'employer', 'service', 'project', 'job_listing'], true)) {
            $post = get_post($target_id);
            if ($post) $target_uid = (int) $post->post_author;
            $freeio_report_id = (int) wp_insert_post([
                'post_title'   => $subject,
                'post_content' => $desc,
                'post_status'  => 'pending',
                'post_author'  => $uid,
                'post_type'    => 'report',
            ]);
            if ($freeio_report_id > 0) {
                update_post_meta($freeio_report_id, '_report_post_type', $target_type);
                update_post_meta($freeio_report_id, '_report_post_id', $target_id);
            }
        }

        $rp_t = POB_Custom_Projects::table('reports');
        $now = current_time('mysql');
        $ref = 'POB-RPT-' . gmdate('Y') . '-' . strtoupper(wp_generate_password(6, false, false));
        $wpdb->insert($rp_t, [
            'ref_code'         => $ref,
            'reporter_user_id' => $uid,
            'target_type'      => $target_type,
            'target_id'        => $target_id,
            'target_user_id'   => $target_uid,
            'category'         => $category,
            'subject'          => $subject,
            'description'      => $desc,
            'attachments_json' => wp_json_encode($files),
            'status'           => 'open',
            'freeio_report_id' => $freeio_report_id,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
        return new WP_REST_Response(['ok' => true, 'ref_code' => $ref]);
    }

    public static function upgrade_read($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $up_t = POB_Custom_Projects::table('upgrade_applications');
        $uh_t = POB_Custom_Projects::table('upgrade_history');
        $fid = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($uid) : 0;
        $u = get_userdata($uid);

        $current_tier = POB_Custom_Projects::freelancer_tier_clean($uid);
        $eligible = $fid > 0 && !POB_Custom_Projects::is_pob_eligible_tier($uid);
        $apps = $wpdb->get_results($wpdb->prepare("SELECT * FROM $up_t WHERE user_id = %d ORDER BY id DESC LIMIT 10", $uid), ARRAY_A);
        foreach ($apps as &$a) {
            $a['id'] = (int) $a['id'];
            $a['signed_file_url'] = $a['signed_agreement_attachment_id'] ? wp_get_attachment_url((int) $a['signed_agreement_attachment_id']) : '';
            $a['signed_file_name'] = $a['signed_agreement_attachment_id'] ? get_the_title((int) $a['signed_agreement_attachment_id']) : '';
            $a['history'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM $uh_t WHERE application_id = %d ORDER BY id DESC", (int) $a['id']), ARRAY_A);
            unset($a['admin_review_note']);
        }

        $out = new WP_REST_Response([
            'is_freelancer'  => $fid > 0,
            'eligible'       => $eligible,
            'already_pob'    => POB_Custom_Projects::is_pob_eligible_tier($uid),
            'full_name'      => $fid ? get_the_title($fid) : ($u ? $u->display_name : ''),
            'account_email'  => $u ? $u->user_email : '',
            'current_tier'   => $current_tier,
            'target_tiers'   => [
                [
                    'value'       => 'POB Internally Trained Freelancer',
                    'label'       => 'POB Internally Trained Freelancer',
                    'pdf_url'     => '/downloads/Partnership-Agreement-POB-Freelancers.pdf',
                    'pdf_name'    => 'Partnership Agreement POB Freelancers (PDF)',
                ],
                [
                    'value'       => 'POB Experienced Freelancer',
                    'label'       => 'POB Experienced Freelancer',
                    'pdf_url'     => '/downloads/Partnership-Agreement-POB-External-Freelancer.pdf',
                    'pdf_name'    => 'Partnership Agreement POB External Freelancer (PDF)',
                ],
            ],
            'terms_url'      => '/terms',
            'ethics_url'     => '/work-ethics',
            'ethics_rules'   => POB_Custom_Projects::work_ethics_rules(),
            'applications'   => $apps,
        ]);
        $out->header('Cache-Control', 'private, no-store');
        return $out;
    }

    public static function upgrade_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        $action = sanitize_key((string) ($b['action'] ?? 'submit'));
        $up_t = POB_Custom_Projects::table('upgrade_applications');
        $uh_t = POB_Custom_Projects::table('upgrade_history');
        $now = current_time('mysql');

        $fid = class_exists('WP_Freeio_User') ? (int) WP_Freeio_User::get_freelancer_by_user_id($uid) : 0;
        if ($fid <= 0) {
            return new WP_Error('pob_role', 'Upgrade applications are for registered freelancers.', ['status' => 403]);
        }

        if ($action === 'reply_more_info') {
            $app_id = absint($b['application_id'] ?? 0);
            $app = $wpdb->get_row($wpdb->prepare("SELECT * FROM $up_t WHERE id = %d AND user_id = %d", $app_id, $uid), ARRAY_A);
            if (!$app || $app['status'] !== 'more_info_needed') {
                return new WP_Error('pob_state', 'No information request is open on this application.', ['status' => 422]);
            }
            $note = sanitize_textarea_field((string) ($b['notes'] ?? ''));
            $files = self::valid_files($b['supporting_attachment_ids'] ?? [], $uid);
            if (is_wp_error($files)) return $files;
            if ($note === '' && empty($files)) {
                return new WP_Error('pob_fields', 'Provide details or upload requested files.', ['status' => 422]);
            }
            $merged_files = array_merge((array) json_decode((string) $app['supporting_attachment_ids_json'], true), $files);
            $wpdb->update($up_t, [
                'supporting_attachment_ids_json' => wp_json_encode($merged_files),
                'notes'                          => trim($app['notes'] . "\n\n[Applicant Update]: " . $note),
                'status'                         => 'submitted',
                'updated_at'                     => $now,
            ], ['id' => $app_id]);
            $wpdb->insert($uh_t, ['application_id' => $app_id, 'actor_user_id' => $uid, 'actor_role' => 'freelancer', 'action' => 'info_submitted', 'note' => $note ?: 'Supporting files uploaded.', 'created_at' => $now]);
            return new WP_REST_Response(['ok' => true]);
        }

        if (POB_Custom_Projects::is_pob_eligible_tier($uid)) {
            return new WP_Error('pob_tier', 'Your account already holds an eligible POB Freelancer tier.', ['status' => 422]);
        }

        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $up_t WHERE user_id = %d AND status IN ('submitted','under_review')", $uid));
        if ($pending > 0) {
            return new WP_Error('pob_pending', 'You already have an upgrade application under administrator review.', ['status' => 409]);
        }

        $req_tier = sanitize_text_field((string) ($b['requested_tier'] ?? ''));
        if (!in_array($req_tier, ['POB Internally Trained Freelancer', 'POB Experienced Freelancer'], true)) {
            return new WP_Error('pob_tier', 'Choose POB Internally Trained Freelancer or POB Experienced Freelancer.', ['status' => 422]);
        }
        if (empty($b['work_ethics_agreed']) || empty($b['terms_agreed'])) {
            return new WP_Error('pob_agree', 'You must read and accept both the POB Work Ethics Rules and the Terms and Conditions.', ['status' => 422]);
        }
        $signed_id = absint($b['signed_agreement_attachment_id'] ?? 0);
        $signed_valid = self::valid_files([$signed_id], $uid);
        if (is_wp_error($signed_valid) || empty($signed_valid)) {
            return new WP_Error('pob_signed_required', 'Uploading your signed agreement letter is mandatory before submitting this free upgrade application.', ['status' => 422]);
        }
        $sup_files = self::valid_files($b['supporting_attachment_ids'] ?? [], $uid);
        if (is_wp_error($sup_files)) return $sup_files;

        $u = get_userdata($uid);
        $full_name = sanitize_text_field((string) ($b['full_name'] ?? get_the_title($fid)));
        $email = sanitize_email((string) ($b['account_email'] ?? ($u ? $u->user_email : '')));
        $current_tier = POB_Custom_Projects::freelancer_tier_clean($uid);

        $wpdb->insert($up_t, [
            'user_id'                        => $uid,
            'freelancer_post_id'             => $fid,
            'full_name'                      => $full_name,
            'account_email'                  => $email,
            'current_tier'                   => $current_tier,
            'requested_tier'                 => $req_tier,
            'work_ethics_agreed'             => 1,
            'terms_agreed'                   => 1,
            'signed_agreement_attachment_id' => $signed_id,
            'supporting_attachment_ids_json' => wp_json_encode($sup_files),
            'notes'                          => sanitize_textarea_field((string) ($b['notes'] ?? '')),
            'status'                         => 'submitted',
            'created_at'                     => $now,
            'updated_at'                     => $now,
        ]);
        $app_id = (int) $wpdb->insert_id;
        $wpdb->insert($uh_t, ['application_id' => $app_id, 'actor_user_id' => $uid, 'actor_role' => 'freelancer', 'action' => 'submitted', 'note' => 'Free upgrade application submitted for ' . $req_tier . '.', 'created_at' => $now]);

        POB_Custom_Projects::notify_user($uid, 'upgrade_submitted', 'Upgrade application submitted', 'Your free upgrade request to ' . $req_tier . ' has been submitted for administrator review.', '#upgrade');
        return new WP_REST_Response(['ok' => true, 'application_id' => $app_id]);
    }

    public static function support_messages_read($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $sm_t = POB_Custom_Projects::table('support_messages');
        $cases_t = $wpdb->prefix . 'pob_support_cases';
        $agrs_t = $wpdb->prefix . 'pob_support_agreements';
        $is_admin = current_user_can('manage_options');

        $case_id = absint($r->get_param('case_id'));
        $agr_id = absint($r->get_param('agreement_id'));

        if (!$is_admin) {
            // Verify caller participates in support cases/agreements (either primary freelancer or helper)
            $own_cases = $wpdb->get_col($wpdb->prepare("SELECT id FROM $cases_t WHERE primary_user_id = %d", $uid));
            $own_agrs  = $wpdb->get_col($wpdb->prepare("SELECT id FROM $agrs_t WHERE primary_user_id = %d OR helper_user_id = %d", $uid, $uid));
            if ($case_id > 0 && !in_array((string) $case_id, array_map('strval', $own_cases), true)) {
                return new WP_Error('pob_forbidden', 'Access denied.', ['status' => 403]);
            }
            if ($agr_id > 0 && !in_array((string) $agr_id, array_map('strval', $own_agrs), true)) {
                return new WP_Error('pob_forbidden', 'Access denied.', ['status' => 403]);
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.* FROM $sm_t m
                 LEFT JOIN $cases_t c ON c.id = m.case_id
                 LEFT JOIN $agrs_t a ON a.id = m.agreement_id
                 WHERE (c.primary_user_id = %d OR a.primary_user_id = %d OR a.helper_user_id = %d OR m.sender_user_id = %d)
                 ORDER BY m.id DESC LIMIT 100",
                $uid, $uid, $uid, $uid
            ), ARRAY_A);
        } else {
            $rows = $wpdb->get_results("SELECT * FROM $sm_t ORDER BY id DESC LIMIT 150", ARRAY_A);
        }

        foreach ($rows as &$row) {
            $row['sender_name'] = self::user_display($row['sender_user_id']);
            $row['attachments'] = $row['attachments_json'] ? json_decode($row['attachments_json'], true) : [];
            unset($row['attachments_json']);
        }
        $out = new WP_REST_Response(['messages' => $rows]);
        $out->header('Cache-Control', 'private, no-store');
        return $out;
    }

    public static function support_messages_write($r) {
        global $wpdb;
        $uid = get_current_user_id();
        $b = $r->get_json_params();
        $case_id = absint($b['case_id'] ?? 0);
        $agr_id = absint($b['agreement_id'] ?? 0);
        $entry_type = sanitize_key((string) ($b['entry_type'] ?? 'feedback'));
        if (!in_array($entry_type, ['feedback', 'complaint', 'dispute', 'evidence', 'admin_reply'], true)) {
            $entry_type = 'feedback';
        }
        $message = wp_kses_post((string) ($b['message'] ?? ''));
        $files = self::valid_files($b['attachment_ids'] ?? [], $uid);
        if (is_wp_error($files)) return $files;
        if (trim(wp_strip_all_tags($message)) === '' && empty($files)) {
            return new WP_Error('pob_msg', 'Enter feedback, complaint, or dispute evidence.', ['status' => 422]);
        }

        $cases_t = $wpdb->prefix . 'pob_support_cases';
        $agrs_t  = $wpdb->prefix . 'pob_support_agreements';
        $is_admin = current_user_can('manage_options');

        if ($agr_id > 0) {
            $agr = $wpdb->get_row($wpdb->prepare("SELECT * FROM $agrs_t WHERE id = %d", $agr_id), ARRAY_A);
            if (!$agr || (!$is_admin && (int) $agr['primary_user_id'] !== (int) $uid && (int) $agr['helper_user_id'] !== (int) $uid)) {
                return new WP_Error('pob_forbidden', 'Support agreement unavailable.', ['status' => 403]);
            }
            if ($case_id <= 0) $case_id = (int) $agr['case_id'];
        } elseif ($case_id > 0) {
            $c = $wpdb->get_row($wpdb->prepare("SELECT * FROM $cases_t WHERE id = %d", $case_id), ARRAY_A);
            if (!$c || (!$is_admin && (int) $c['primary_user_id'] !== (int) $uid)) {
                return new WP_Error('pob_forbidden', 'Support case unavailable.', ['status' => 403]);
            }
        }

        $sm_t = POB_Custom_Projects::table('support_messages');
        $now = current_time('mysql');
        $wpdb->insert($sm_t, [
            'case_id'          => $case_id,
            'agreement_id'     => $agr_id,
            'sender_user_id'   => $uid,
            'sender_role'      => $is_admin ? 'admin' : 'freelancer',
            'entry_type'       => $entry_type,
            'message'          => $message,
            'attachments_json' => wp_json_encode($files),
            'created_at'       => $now,
        ]);

        // If marked dispute on an open support agreement, transition agreement state & record audit entry cleanly
        if ($entry_type === 'dispute' && $agr_id > 0) {
            $wpdb->update($agrs_t, ['state' => 'disputed'], ['id' => $agr_id]);
            $wpdb->insert($wpdb->prefix . 'pob_support_audit', [
                'case_id'       => $case_id,
                'agreement_id'  => $agr_id,
                'actor_user_id' => $uid,
                'action'        => 'dispute_filed',
                'note'          => wp_strip_all_tags($message),
                'created_at'    => $now,
            ]);
        }

        return new WP_REST_Response(['ok' => true, 'id' => (int) $wpdb->insert_id]);
    }
}

POB_Custom_Projects_API::boot();
