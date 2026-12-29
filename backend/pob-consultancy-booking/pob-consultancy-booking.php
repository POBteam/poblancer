<?php
/**
 * Plugin Name: POB Consultancy & Call Booking
 * Description: Modular Request a Call, Consultancy Gig Scheduling, Slot Locking, Checkout Bridge, and Admin Audit System for POBlancer.
 * Version: 1.0.0
 * Author: POB.NG Ltd
 * Requires PHP: 8.1
 */

defined('ABSPATH') || exit;

define('POB_CB_VERSION', '1.0.0');
define('POB_CB_DIR', plugin_dir_path(__FILE__));
define('POB_CB_URL', plugin_dir_url(__FILE__));

require_once POB_CB_DIR . 'includes/class-pob-cb-schema.php';
require_once POB_CB_DIR . 'includes/class-pob-cb-core.php';
require_once POB_CB_DIR . 'includes/class-pob-cb-woocommerce.php';
require_once POB_CB_DIR . 'includes/class-pob-cb-rest.php';
require_once POB_CB_DIR . 'includes/class-pob-cb-admin.php';

final class POB_Consultancy_Booking {
    public static function boot() {
        register_activation_hook(__FILE__, [POB_CB_Schema::class, 'activate']);
        register_deactivation_hook(__FILE__, [POB_CB_Schema::class, 'deactivate']);

        add_action('init', [POB_CB_Schema::class, 'maybe_install'], 15);
        add_action(POB_CB_Core::CRON_HOOK, [POB_CB_Core::class, 'expire_stale_reservations']);

        POB_CB_Core::boot();
        POB_CB_WooCommerce::boot();
        POB_CB_REST::boot();
        if (is_admin()) {
            POB_CB_Admin::boot();
        }
    }

    /**
     * Public read helper for future Community Partner & AI QA plugins.
     * Returns authorized aggregate consultancy performance metrics without exposing private contact data.
     */
    public static function get_freelancer_metrics($freelancer_user_id) {
        return POB_CB_Core::get_freelancer_metrics((int) $freelancer_user_id);
    }
}

POB_Consultancy_Booking::boot();
