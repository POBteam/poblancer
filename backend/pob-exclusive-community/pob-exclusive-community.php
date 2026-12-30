<?php
/**
 * Plugin Name: POB Exclusive Freelancer & Community Management
 * Description: Exclusive Freelancer Status, Community Badges, Student & Member Onboarding, Private Quality Assurance, Category Governance, and POB AI Workforce Endpoints.
 * Version: 1.0.0
 * Author: POB.NG Ltd
 * Requires PHP: 8.1
 */

defined('ABSPATH') || exit;

define('POB_EC_VERSION', '1.0.0');
define('POB_EC_DIR', plugin_dir_path(__FILE__));
define('POB_EC_URL', plugin_dir_url(__FILE__));

require_once POB_EC_DIR . 'includes/class-pob-ec-schema.php';
require_once POB_EC_DIR . 'includes/class-pob-ec-core.php';
require_once POB_EC_DIR . 'includes/class-pob-ec-rest.php';
require_once POB_EC_DIR . 'includes/class-pob-ec-admin.php';

final class POB_Exclusive_Community {
    public static function boot() {
        register_activation_hook(__FILE__, [POB_EC_Schema::class, 'activate']);
        register_deactivation_hook(__FILE__, [POB_EC_Schema::class, 'deactivate']);

        add_action('init', [POB_EC_Schema::class, 'maybe_install'], 16);
        POB_EC_Core::boot();
        POB_EC_REST::boot();
        if (is_admin()) {
            POB_EC_Admin::boot();
        }
    }
}

POB_Exclusive_Community::boot();
