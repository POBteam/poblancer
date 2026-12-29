<?php
defined('ABSPATH') || exit;

final class POB_CB_WooCommerce {
    public static function boot() {
        add_action('woocommerce_before_calculate_totals', [__CLASS__, 'apply_cart_price'], 110, 1);
        add_action('woocommerce_checkout_create_order_line_item', [__CLASS__, 'attach_order_item_meta'], 25, 4);
        add_action('woocommerce_checkout_order_created', [__CLASS__, 'link_order_to_booking'], 25, 1);
        add_action('woocommerce_payment_complete', [__CLASS__, 'on_order_paid'], 30, 1);
        add_action('woocommerce_order_status_processing', [__CLASS__, 'on_order_paid'], 30, 1);
        add_action('woocommerce_order_status_completed', [__CLASS__, 'on_order_paid'], 30, 1);
        add_action('woocommerce_order_status_failed', [__CLASS__, 'on_order_failed'], 30, 1);
        add_action('woocommerce_order_status_cancelled', [__CLASS__, 'on_order_cancelled'], 30, 1);
        add_action('woocommerce_order_status_refunded', [__CLASS__, 'on_order_cancelled'], 30, 1);
    }

    public static function prepare_checkout($booking_id, $actor_uid, $replace_cart = true) {
        POB_CB_Core::expire_stale_reservations();
        if (!class_exists('WooCommerce') || !class_exists('WP_Freeio_Service')) {
            return new WP_Error('pob_cb_wc', 'Checkout services are unavailable right now.', ['status' => 503]);
        }
        if (class_exists('WP_Freeio_User') && !WP_Freeio_User::is_employer($actor_uid)) {
            return new WP_Error('pob_cb_role', 'Paid consultancy checkout requires an Employer account.', ['status' => 403]);
        }

        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $booking_id), ARRAY_A);
        if (!$row || (int) $row['customer_user_id'] !== (int) $actor_uid || $row['request_type'] !== 'consultancy') {
            return new WP_Error('pob_cb_403', 'Consultancy booking unavailable.', ['status' => 403]);
        }
        if ($row['status'] === 'expired') {
            return new WP_Error('pob_cb_expired', 'Your payment reservation expired. Request a new time slot.', ['status' => 409]);
        }
        if ($row['status'] !== 'awaiting_payment') {
            return new WP_Error('pob_cb_state', 'This booking is not awaiting payment (status: ' . $row['status'] . ').', ['status' => 422]);
        }
        if ((int) $row['amount_cents'] <= 0) {
            return new WP_Error('pob_cb_free', 'Free consultations do not require checkout.', ['status' => 422]);
        }
        if (!empty($row['reservation_expires_at_utc']) && $row['reservation_expires_at_utc'] <= POB_CB_Core::now_utc()) {
            POB_CB_Core::expire_stale_reservations();
            return new WP_Error('pob_cb_expired', 'Your reservation window expired. Request a new time slot.', ['status' => 409]);
        }

        $product_id = (int) wp_freeio_get_option('services_woocommerce_product_id');
        $product = $product_id ? wc_get_product($product_id) : null;
        if (!$product || !$product->is_purchasable()) {
            return new WP_Error('pob_cb_product', 'Service checkout product is not configured.', ['status' => 500]);
        }

        $service_id = (int) $row['service_id'];
        $cfg = POB_CB_Core::get_gig_config($service_id);
        if (!$cfg || !$cfg['booking_enabled']) {
            return new WP_Error('pob_cb_gig', 'Consultancy service configuration unavailable.', ['status' => 422]);
        }

        // Compute authoritative price server-side from booking/package record
        $price = ((float) $row['amount_cents']) / 100;
        if ($price <= 0) {
            return new WP_Error('pob_cb_price', 'Invalid consultancy fee amount.', ['status' => 422]);
        }

        $lock = POB_CB_Core::acquire_slot_lock((int) $row['freelancer_user_id']);
        if (!$lock) {
            return new WP_Error('pob_cb_busy', 'Please retry checkout preparation in a moment.', ['status' => 409]);
        }
        try {
            if (POB_CB_Core::has_slot_conflict((int) $row['freelancer_user_id'], $row['slot_start_utc'], $row['slot_end_utc'], (int) $row['id'])) {
                return new WP_Error('pob_cb_conflict', 'This appointment slot is no longer available.', ['status' => 409]);
            }

            if (!WC()->cart) {
                wc_load_cart();
            }
            if (!WC()->cart->is_empty() && !$replace_cart) {
                return new WP_Error('pob_cb_cart', 'Your cart contains other items. Confirm replacement before continuing.', ['status' => 409, 'confirm_cart' => true]);
            }

            $admin_shares = 0.0;
            $freelancer_shares = $price;
            $processing_fee = 0.0;
            if (class_exists('WP_Freeio_Mixes')) {
                $f_opts = [
                    'type'             => wp_freeio_get_option('freelancers_service_commission_fee', 'none'),
                    'fixed_amount'     => wp_freeio_get_option('freelancers_service_commission_fixed_amount', 10),
                    'percentage'       => wp_freeio_get_option('freelancers_service_commission_percentage', 20),
                    'comissions_tiers' => wp_freeio_get_option('freelancers_service_comissions_tiers'),
                ];
                $fee = WP_Freeio_Mixes::process_commission_fee($price, $f_opts);
                $admin_shares = (float) ($fee['admin_shares'] ?? 0.0);
                $freelancer_shares = (float) ($fee['freelancer_shares'] ?? $price);

                $e_opts = [
                    'type'             => wp_freeio_get_option('employers_service_commission_fee', 'none'),
                    'fixed_amount'     => wp_freeio_get_option('employers_service_commission_fixed_amount', 10),
                    'percentage'       => wp_freeio_get_option('employers_service_commission_percentage', 20),
                    'comissions_tiers' => wp_freeio_get_option('employers_service_comissions_tiers'),
                ];
                $efee = WP_Freeio_Mixes::employer_hiring_payment_setting($price, $e_opts);
                $processing_fee = (float) ($efee['commission_amount'] ?? 0.0);
            }

            $pkg_content = [];
            if ($row['package_key'] !== 'fixed' && $row['package_key'] !== '') {
                $raw_pkgs = get_post_meta($service_id, '_service_price_packages', true);
                if (is_array($raw_pkgs) && isset($raw_pkgs[$row['package_key']])) {
                    $pkg_content = $raw_pkgs[$row['package_key']];
                }
            }

            $delivery_time = (string) get_post_meta($service_id, '_service_delivery_time', true);
            $cart_meta = [
                'service_id'              => $service_id,
                'delivery_time'           => $delivery_time,
                'price'                   => $price,
                'processing_fee'          => $processing_fee,
                'service_price'           => $price,
                'addons'                  => [],
                'service_package_content' => $pkg_content,
                'consultancy_ref'         => $row['ref_code'],
            ];

            $cart_data = [
                'product_id'              => $product_id,
                'cart_data'               => $cart_meta,
                'price'                   => function_exists('WP_Freeio_Price') ? WP_Freeio_Price::format_price($price, false) : (string) $price,
                'payment_type'            => 'hiring_service',
                'admin_shares'            => number_format($admin_shares, 2, '.', ''),
                'freelancer_shares'       => number_format($freelancer_shares, 2, '.', ''),
                'employer_id'             => (int) $actor_uid,
                'freelancer_id'           => (int) $row['freelancer_user_id'],
                'current_project'         => $service_id,
                'pob_cb_booking_id'       => (int) $row['id'],
                'pob_cb_booking_ref'      => $row['ref_code'],
                'pob_cb_amount_cents'     => (int) $row['amount_cents'],
            ];

            WC()->cart->empty_cart();
            $added = WC()->cart->add_to_cart($product_id, 1, 0, [], $cart_data);
            if (!$added) {
                return new WP_Error('pob_cb_cart_add', 'Could not add consultancy booking to checkout.', ['status' => 500]);
            }
            if (WC()->session) {
                WC()->session->set_customer_session_cookie(true);
            }
            WC()->cart->calculate_totals();

            POB_CB_Core::log_audit($row['id'], $actor_uid, 'customer', 'checkout_started', $row['status'], $row['status'], 'Added to WooCommerce checkout cart.');
            return [
                'ok'           => true,
                'booking_id'   => (int) $row['id'],
                'ref_code'     => $row['ref_code'],
                'checkout_url' => wc_get_checkout_url(),
            ];
        } finally {
            POB_CB_Core::release_slot_lock($lock);
        }
    }

    public static function apply_cart_price($cart) {
        if (!$cart || (is_admin() && !defined('DOING_AJAX'))) {
            return;
        }
        foreach ($cart->get_cart() as $item) {
            if (empty($item['pob_cb_booking_id']) || empty($item['data']) || !is_object($item['data'])) {
                continue;
            }
            $cents = isset($item['pob_cb_amount_cents']) ? (int) $item['pob_cb_amount_cents'] : 0;
            if ($cents > 0) {
                $item['data']->set_price(((float) $cents) / 100);
            }
        }
    }

    public static function attach_order_item_meta($item, $cart_item_key, $values, $order) {
        if (!empty($values['pob_cb_booking_id'])) {
            $item->add_meta_data('_pob_cb_booking_id', (int) $values['pob_cb_booking_id'], true);
            $item->add_meta_data('Consultancy Booking', sanitize_text_field((string) ($values['pob_cb_booking_ref'] ?? '')), true);
            $order->update_meta_data('_pob_cb_booking_id', (int) $values['pob_cb_booking_id']);
        }
    }

    public static function link_order_to_booking($order) {
        if (!$order instanceof WC_Order) {
            $order = wc_get_order($order);
        }
        if (!$order) {
            return;
        }
        $booking_id = (int) $order->get_meta('_pob_cb_booking_id');
        if ($booking_id <= 0) {
            foreach ($order->get_items() as $item) {
                $bid = (int) $item->get_meta('_pob_cb_booking_id');
                if ($bid > 0) {
                    $booking_id = $bid;
                    $order->update_meta_data('_pob_cb_booking_id', $bid);
                    $order->save();
                    break;
                }
            }
        }
        if ($booking_id <= 0) {
            return;
        }
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $booking_id), ARRAY_A);
        if (!$row) {
            return;
        }
        $wpdb->update($t, ['wc_order_id' => $order->get_id(), 'updated_at' => POB_CB_Core::now_utc()], ['id' => $booking_id]);
        POB_CB_Core::log_audit($booking_id, (int) $order->get_customer_id(), 'customer', 'order_created', $row['status'], $row['status'], 'WooCommerce order #' . $order->get_order_number() . ' created (' . $order->get_status() . ').', ['wc_order_id' => $order->get_id()]);
    }

    private static function booking_id_for_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return [0, null];
        }
        $bid = (int) $order->get_meta('_pob_cb_booking_id');
        if ($bid <= 0) {
            foreach ($order->get_items() as $item) {
                $bid = (int) $item->get_meta('_pob_cb_booking_id');
                if ($bid > 0) {
                    break;
                }
            }
        }
        return [$bid, $order];
    }

    public static function on_order_paid($order_id) {
        [$booking_id, $order] = self::booking_id_for_order($order_id);
        if ($booking_id <= 0 || !$order) {
            return;
        }
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $booking_id), ARRAY_A);
        if (!$row) {
            return;
        }

        $lock = POB_CB_Core::acquire_slot_lock((int) $row['freelancer_user_id']);
        if (!$lock) {
            return;
        }
        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $booking_id), ARRAY_A);
            $old = (string) $row['status'];
            $service_order_id = (int) get_post_meta($order_id, '_hiring_id', true);
            $now = POB_CB_Core::now_utc();

            if ($old === 'confirmed' || $old === 'completed') {
                if ($service_order_id > 0 && (int) $row['service_order_id'] !== $service_order_id) {
                    $wpdb->update($t, ['service_order_id' => $service_order_id, 'updated_at' => $now], ['id' => $booking_id]);
                }
                return;
            }

            $expired = ($old === 'expired') || (!empty($row['reservation_expires_at_utc']) && $row['reservation_expires_at_utc'] <= $now);
            $conflict = POB_CB_Core::has_slot_conflict((int) $row['freelancer_user_id'], $row['slot_start_utc'], $row['slot_end_utc'], $booking_id);

            if ($conflict || ($expired && !in_array($old, ['awaiting_payment', 'confirmed'], true)) || $old === 'late_payment_conflict') {
                $wpdb->update($t, [
                    'status'            => 'late_payment_conflict',
                    'wc_order_id'       => $order->get_id(),
                    'service_order_id'  => $service_order_id,
                    'late_payment_flag' => 1,
                    'updated_at'        => $now,
                ], ['id' => $booking_id]);
                if ($old !== 'late_payment_conflict') {
                    POB_CB_Core::log_audit($booking_id, (int) $order->get_customer_id(), 'system', 'late_payment_conflict', $old, 'late_payment_conflict', 'Payment verified on order #' . $order->get_order_number() . ' after expiry or slot conflict; flagged for admin resolution.');
                    POB_CB_Core::notify_parties($row, 'Payment conflict flagged: ' . $row['ref_code'], 'Payment arrived after the reservation expired or conflicted with another slot. POB staff will review and reschedule or refund.');
                    do_action('pob_consultancy_after_status_change', $booking_id, $old, 'late_payment_conflict', 0);
                }
                return;
            }

            // Valid awaiting_payment (or unexpired on-hold BACS payment that just cleared with no conflict)
            if (in_array($old, ['awaiting_payment', 'payment_failed', 'expired'], true) && !$conflict) {
                $wpdb->update($t, [
                    'status'                     => 'confirmed',
                    'wc_order_id'                => $order->get_id(),
                    'service_order_id'           => $service_order_id,
                    'reservation_expires_at_utc' => null,
                    'updated_at'                 => $now,
                ], ['id' => $booking_id]);
                POB_CB_Core::log_audit($booking_id, (int) $order->get_customer_id(), 'system', 'payment_confirmed', $old, 'confirmed', 'Verified payment on order #' . $order->get_order_number() . '.', ['wc_order_id' => $order->get_id(), 'service_order_id' => $service_order_id]);
                POB_CB_Core::notify_parties($row, 'Consultancy confirmed: ' . $row['ref_code'], 'Payment verified for ' . $row['ref_code'] . '. Your appointment is now confirmed.');
                do_action('pob_consultancy_booking_confirmed', $booking_id, $row);
                do_action('pob_consultancy_after_status_change', $booking_id, $old, 'confirmed', 0);
            }
        } finally {
            POB_CB_Core::release_slot_lock($lock);
        }
    }

    public static function on_order_failed($order_id) {
        [$booking_id, $order] = self::booking_id_for_order($order_id);
        if ($booking_id <= 0 || !$order) {
            return;
        }
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $booking_id), ARRAY_A);
        if (!$row || $row['status'] !== 'awaiting_payment') {
            return;
        }
        $now = POB_CB_Core::now_utc();
        $wpdb->update($t, ['status' => 'payment_failed', 'wc_order_id' => $order->get_id(), 'updated_at' => $now], ['id' => $booking_id]);
        POB_CB_Core::log_audit($booking_id, (int) $order->get_customer_id(), 'system', 'payment_failed', 'awaiting_payment', 'payment_failed', 'Order #' . $order->get_order_number() . ' failed; reservation released.');
        POB_CB_Core::notify_user((int) $row['customer_user_id'], 'employer', $booking_id, 'Payment failed: ' . $row['ref_code'], 'Payment failed for order #' . $order->get_order_number() . '. Select a new slot to retry.');
        do_action('pob_consultancy_after_status_change', $booking_id, 'awaiting_payment', 'payment_failed', 0);
    }

    public static function on_order_cancelled($order_id) {
        [$booking_id, $order] = self::booking_id_for_order($order_id);
        if ($booking_id <= 0 || !$order) {
            return;
        }
        global $wpdb;
        $t = POB_CB_Schema::table('requests');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $booking_id), ARRAY_A);
        if (!$row || in_array($row['status'], ['cancelled', 'completed'], true)) {
            return;
        }
        $old = (string) $row['status'];
        $now = POB_CB_Core::now_utc();
        $reason = 'WooCommerce order #' . $order->get_order_number() . ' ' . $order->get_status() . '.';
        $wpdb->update($t, ['status' => 'cancelled', 'cancellation_reason' => $reason, 'updated_at' => $now], ['id' => $booking_id]);
        POB_CB_Core::log_audit($booking_id, (int) $order->get_customer_id(), 'system', 'order_cancelled', $old, 'cancelled', $reason);
        POB_CB_Core::notify_parties($row, 'Booking cancelled: ' . $row['ref_code'], $reason);
        do_action('pob_consultancy_after_status_change', $booking_id, $old, 'cancelled', 0);
    }
}
