<?php
/**
 * Plugin Name: POBlancer Next Auth & Session Bridge
 * Description: Production session bootstrap, sign-in, and registration form endpoints for Next.js frontend.
 */
defined('ABSPATH') || exit;

if (!defined('POB_WORKSPACE_ENABLED')) {
    define('POB_WORKSPACE_ENABLED', true);
}

function pob_next_frontend_url() {
    $is_local = wp_get_environment_type() === 'local' || strpos(home_url('/'), 'poblancer.local') !== false;
    $configured = trim((string) get_option('pob_frontend_origin', ''));
    if ($is_local) {
        if ($configured) {
            $parsed = wp_parse_url($configured);
            if (!empty($parsed['scheme']) && !empty($parsed['host'])) {
                return rtrim($parsed['scheme'] . '://' . $parsed['host'] . (!empty($parsed['port']) ? ':' . $parsed['port'] : ''), '/');
            }
        }
        return 'http://localhost:3101';
    }
    if ($configured) {
        $parsed = wp_parse_url($configured);
        $host = strtolower($parsed['host'] ?? '');
        if ($host && in_array($host, ['pob.com.ng', 'www.pob.com.ng'], true) && empty($parsed['port'])) {
            return 'https://' . $host;
        }
    }
    return 'https://pob.com.ng';
}

function pob_next_allowed_origins() {
    $configured = get_option('pob_frontend_origin', '');
    $origins = [
        'https://pob.com.ng',
        'https://poblancer.pobacademycustomer6.workers.dev',
        'https://poblancer.workers.dev',
        'http://poblancer.local:3101',
        'http://poblancer.local:3102',
        'http://poblancer.local:3103',
        'http://localhost:3101',
        'http://localhost:3102',
        'http://localhost:3103',
        'http://localhost:3105',
    ];
    if (!empty($configured)) {
        $parts = array_map('trim', explode(',', $configured));
        $origins = array_merge($origins, $parts);
    }
    return array_unique(array_filter($origins));
}

// Rewrite WP Freeio email verification & onboarding links to the decoupled frontend domain (https://pob.com.ng)
add_filter('wp-freeio-render-emails-vars', function($output, $args, $key, $type) {
    if ($type !== 'content' || !is_string($output) || $output === '') {
        return $output;
    }
    $frontend = pob_next_frontend_url();

    if ($key === 'user_register_need_approve' && !empty($args['user_obj']->ID)) {
        $user_id = (int) $args['user_obj']->ID;
        $code = (string) get_user_meta($user_id, 'account_approve_key', true);
        if ($code !== '') {
            $verify_url = add_query_arg([
                'user_id'     => $user_id,
                'approve-key' => $code,
            ], $frontend . '/verify-email');
            if (class_exists('WP_Freeio_Email')) {
                $wp_approve_url = WP_Freeio_Email::approve_url($args);
                if ($wp_approve_url) {
                    $output = str_replace(
                        [esc_url($wp_approve_url), str_replace('&', '&amp;', $wp_approve_url), $wp_approve_url],
                        $verify_url,
                        $output
                    );
                }
            }
            $wp_host = preg_quote((string) wp_parse_url(home_url('/'), PHP_URL_HOST), '#');
            if ($wp_host) {
                $output = preg_replace(
                    '#https?://' . $wp_host . '/[^"\'\s<]*\?action=wp_freeio_approve_user[^"\'\s<]*#i',
                    $verify_url,
                    $output
                );
            }
        }
    }

    if (in_array($key, ['user_register_approved', 'user_register_auto_approve', 'user_register_need_approve'], true)) {
        $home_no_slash = untrailingslashit(home_url('/'));
        $home_slash = trailingslashit(home_url('/'));
        $replacements = [
            $home_slash . 'profile/' => $frontend . '/workspace#profile',
            $home_slash . 'profile'  => $frontend . '/workspace#profile',
            $home_slash . 'terms/'   => $frontend . '/terms/',
            $home_slash . 'terms'    => $frontend . '/terms/',
            $home_slash . 'login/'   => $frontend . '/login',
            $home_slash . 'login'    => $frontend . '/login',
            $home_slash . 'freelancer-dashboard/' => $frontend . '/workspace',
            $home_slash . 'employer-dashboard/'   => $frontend . '/workspace',
            $home_slash . 'pob-workspace/'        => $frontend . '/workspace',
        ];
        if (class_exists('WP_Freeio_Email') && !empty($args['user_obj'])) {
            $dash = WP_Freeio_Email::dashboard_url($args);
            if ($dash) {
                $replacements[$dash] = $frontend . '/workspace';
            }
        }
        $output = str_replace(array_keys($replacements), array_values($replacements), $output);
        $output = str_replace(
            ['href="' . $home_slash . '"', 'href="' . $home_no_slash . '"'],
            ['href="' . esc_url($frontend . '/') . '"', 'href="' . esc_url($frontend) . '"'],
            $output
        );
    }

    return $output;
}, 20, 4);

// 1. Capture authenticated user ID from valid WordPress auth cookie before REST core resets it for non-nonce requests
add_filter('determine_current_user', function($user_id) {
    if (!empty($user_id)) {
        $GLOBALS['pob_authenticated_user_id'] = (int) $user_id;
    }
    return $user_id;
}, 25);

// 2. Prevent rest_cookie_check_errors from rejecting login, logout, register, and session bootstrap with rest_cookie_invalid_nonce
add_filter('rest_authentication_errors', function($result) {
    $rest_route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
    if (strpos($rest_route, '/poblancer/v1/login') !== false ||
        strpos($rest_route, '/poblancer/v1/logout') !== false ||
        strpos($rest_route, '/poblancer/v1/register') !== false ||
        strpos($rest_route, '/poblancer/v1/verify-email') !== false ||
        strpos($rest_route, '/poblancer/v1/resend-verification') !== false ||
        strpos($rest_route, '/poblancer/v1/session') !== false ||
        strpos($rest_route, '/poblancer/v1/workspace') !== false ||
        strpos($rest_route, '/poblancer/v1/registration-form') !== false) {
        
        if (is_wp_error($result) && $result->get_error_code() === 'rest_cookie_invalid_nonce') {
            return true;
        }
    }
    return $result;
}, 101);

function pob_next_guard() {
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method !== 'POST' && $method !== 'GET') {
        wp_send_json(['message' => 'This action is not supported.'], 405);
    }
    if (($_SERVER['HTTP_X_POB_FRONTEND'] ?? '') !== '1') {
        wp_send_json(['message' => "You don't have permission to perform this action from your current browser session."], 403);
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (empty($origin) && !empty($_SERVER['HTTP_REFERER'])) {
        $ref_parts = parse_url($_SERVER['HTTP_REFERER']);
        if (!empty($ref_parts['scheme']) && !empty($ref_parts['host'])) {
            $origin = $ref_parts['scheme'] . '://' . $ref_parts['host'] . (!empty($ref_parts['port']) ? ':' . $ref_parts['port'] : '');
        }
    }
    $allowed = pob_next_allowed_origins();
    if (!in_array($origin, $allowed, true)) {
        wp_send_json(['message' => "You don't have permission to perform this action from your current browser session."], 403);
    }
}

function pob_next_session($request = null) {
    pob_next_guard();
    
    // If a valid WordPress auth cookie exists but was unset by REST core due to missing nonce, restore it
    if (empty(get_current_user_id()) && !empty($GLOBALS['pob_authenticated_user_id'])) {
        wp_set_current_user($GLOBALS['pob_authenticated_user_id']);
    }
    
    $authenticated = is_user_logged_in();
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (empty($origin) && !empty($_SERVER['HTTP_REFERER'])) {
        $ref_parts = parse_url($_SERVER['HTTP_REFERER']);
        if (!empty($ref_parts['scheme']) && !empty($ref_parts['host'])) {
            $origin = $ref_parts['scheme'] . '://' . $ref_parts['host'] . (!empty($ref_parts['port']) ? ':' . $ref_parts['port'] : '');
        }
    }
    $data = [
        'authenticated'  => $authenticated,
        'home'           => home_url('/'),
        'original_login' => home_url('/login/'),
        'register'       => home_url('/pob-register/'),
        'captcha'        => class_exists('WP_Freeio_Recaptcha') && WP_Freeio_Recaptcha::is_recaptcha_enabled(),
    ];
    if ($authenticated) {
        $user = wp_get_current_user();
        $data['user']   = ['id' => $user->ID, 'name' => $user->display_name];
        $data['nonce']  = wp_create_nonce('wp_rest');
        $data['logout'] = '/api/logout';

        // Single-trip workspace snapshot to eliminate serial waterfalls
        $include_workspace = false;
        $view = '';
        if ($request instanceof WP_REST_Request) {
            $include_workspace = (bool) $request->get_param('workspace');
            $view = (string) ($request->get_param('view') ?: '');
        } elseif (!empty($_GET['workspace']) || !empty($_POST['workspace'])) {
            $include_workspace = true;
            $view = (string) ($_GET['view'] ?? $_POST['view'] ?? '');
        }

        if ($include_workspace && class_exists('POB_Workspace')) {
            $snapshot = POB_Workspace::snapshot($view);
            if (!is_wp_error($snapshot)) {
                $snapshot['logout'] = '/api/logout';
                $data['workspace'] = $snapshot;
            }
        }
    } else {
        $data['login_nonce'] = wp_create_nonce('pob_next_login');
    }
    wp_send_json($data);
}

function pob_next_logout($request = null) {
    pob_next_guard();
    if (empty(get_current_user_id()) && !empty($GLOBALS['pob_authenticated_user_id'])) {
        wp_set_current_user($GLOBALS['pob_authenticated_user_id']);
    }
    wp_destroy_current_session();
    wp_clear_auth_cookie();
    wp_set_current_user(0);
    wp_send_json(['authenticated' => false, 'logged_out' => true]);
}

function pob_next_login($request = null) {
    pob_next_guard();
    $nonce = $_POST['_wpnonce'] ?? '';
    $log = $_POST['log'] ?? '';
    $pwd = $_POST['pwd'] ?? '';
    $remember = !empty($_POST['rememberme']);
    if ($request instanceof WP_REST_Request) {
        $n = $request->get_param('_wpnonce');
        if ($n !== null) $nonce = $n;
        $l = $request->get_param('log');
        if ($l !== null) $log = $l;
        $p = $request->get_param('pwd');
        if ($p !== null) $pwd = $p;
        $r = $request->get_param('rememberme');
        if ($r !== null) $remember = (bool)$r;
    }
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($nonce)), 'pob_next_login')) {
        wp_send_json(['message' => 'Your sign-in session has expired. Please refresh the page and sign in again.'], 403);
    }
    if (class_exists('WP_Freeio_Recaptcha') && WP_Freeio_Recaptcha::is_recaptcha_enabled()) {
        wp_send_json(['message' => 'Please complete sign-in using our standard login verification form.'], 409);
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $key = 'pob_login_' . hash_hmac('sha256', $ip, wp_salt('auth'));
    $attempts = (int) get_transient($key);
    if ($attempts >= 8) {
        wp_send_json(['message' => 'Too many sign-in attempts. Please wait 15 minutes before trying again.'], 429);
    }
    set_transient($key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
    
    $user = wp_signon([
        'user_login'    => sanitize_text_field(wp_unslash($log)),
        'user_password' => wp_unslash($pwd),
        'remember'      => $remember,
    ], is_ssl());
    
    if (is_wp_error($user)) {
        $code = $user->get_error_code();
        if (in_array($code, ['invalid_username', 'invalid_email'], true)) {
            $error_message = "We couldn't find an account matching those details. Please check your email or username and try again.";
        } elseif ($code === 'incorrect_password') {
            $error_message = "The password you entered is incorrect. Please check your password or use 'Forgotten password' to reset it.";
        } elseif ($code === 'pending_approval') {
            $error_message = "Your email address is not verified yet. Please check your inbox and spam folder for the verification link, or request a new verification email below.";
            wp_send_json([
                'authenticated' => false,
                'pending_verification' => true,
                'message' => $error_message,
            ], 403);
        } elseif (in_array($code, ['empty_username', 'empty_password'], true)) {
            $error_message = "Please enter both your email or username and your password.";
        } else {
            $raw = wp_strip_all_tags($user->get_error_message());
            if (empty($raw) || preg_match('/wordpress|php|database|wp_|sql|table/i', $raw)) {
                $error_message = "The email, username, or password you entered is incorrect. Please try again.";
            } else {
                $error_message = $raw;
            }
        }
        wp_send_json(['authenticated' => false, 'message' => $error_message], 401);
    }
    
    delete_transient($key);
    wp_set_current_user($user->ID);
    wp_set_auth_cookie($user->ID, $remember, is_ssl());
    wp_send_json(['authenticated' => true]);
}

function pob_next_registration($request = null) {
    pob_next_guard();
    $role = 'freelancer';
    if ($request instanceof WP_REST_Request) {
        $r = $request->get_param('role');
        if ($r === 'employer') $role = 'employer';
    } elseif (isset($_POST['role']) && $_POST['role'] === 'employer') {
        $role = 'employer';
    }
    $data = [
        'role'       => $role,
        'home'       => home_url('/'),
        'native_url' => home_url('/pob-register/?role=' . $role),
    ];
    if (is_user_logged_in()) {
        wp_send_json(array_merge($data, ['state' => 'authenticated']));
    }
    if (!get_option('users_can_register')) {
        wp_send_json(array_merge($data, ['state' => 'closed']));
    }
    if (!class_exists('WP_Freeio_User')) {
        wp_send_json(['message' => 'Registration is temporarily unavailable. Please try again in a moment.'], 503);
    }
    if (class_exists('WP_Freeio_Recaptcha') && WP_Freeio_Recaptcha::is_recaptcha_enabled()) {
        wp_send_json(array_merge($data, ['state' => 'verification']));
    }
    
    $cache_key = 'pob_reg_tpl_v2_' . $role;
    $tpl = get_transient($cache_key);
    $nonce_name = 'nonce_CMB2php_' . $role . '_register_fields';
    if (!$tpl || !is_array($tpl) || empty($tpl['html'])) {
        $html = do_shortcode('[wp_freeio_register_' . $role . ']');
        ob_start();
        do_action('register_form_after');
        $providers = ob_get_clean();
        $html = preg_replace('/(<input[^>]+name=["\']' . preg_quote($nonce_name, '/') . '["\'][^>]+value=["\'])[^"\']*(["\'])/i', '${1}{{POB_CMB2_NONCE}}${2}', $html);
        $tpl = [
            'html'             => $html,
            'providers_html'   => $providers,
            'provider_handoff' => (bool) preg_match('/<script\b|\son[a-z]+\s*=/i', $providers),
        ];
        if (!empty($html)) {
            set_transient($cache_key, $tpl, 600);
        }
    }
    $fresh_nonce = wp_create_nonce($nonce_name);
    $response_data = array_merge($data, [
        'state'            => 'form',
        'html'             => str_replace('{{POB_CMB2_NONCE}}', esc_attr($fresh_nonce), $tpl['html']),
        'providers_html'   => $tpl['providers_html'],
        'provider_handoff' => $tpl['provider_handoff'],
    ]);
    wp_send_json($response_data);
}

function pob_next_register($request = null) {
    pob_next_guard();
    if ($request instanceof WP_REST_Request) {
        $params = $request->get_params();
        foreach ($params as $k => $v) {
            $_POST[$k] = $v;
            $_REQUEST[$k] = $v;
        }
    }
    // Ensure WP_Freeio_User::registration_save() runs the email_approve verification flow
    $_POST['action'] = 'wp_freeio_ajax_registernew';
    $_REQUEST['action'] = 'wp_freeio_ajax_registernew';
    try {
        if (class_exists('WP_Freeio_User')) {
            WP_Freeio_User::process_register_new();
        } else {
            wp_send_json(['status' => false, 'msg' => 'Registration is temporarily unavailable. Please try again in a moment.'], 503);
        }
    } catch (Throwable $e) {
        wp_send_json([
            'status' => false,
            'message' => 'Registration could not be completed at this time.',
        ], 500);
    }
}

function pob_next_verify_email($request = null) {
    pob_next_guard();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_send_json(['verified' => false, 'message' => 'Method not allowed.'], 405);
    }
    $params = [];
    if ($request instanceof WP_REST_Request) {
        $params = $request->get_params();
    } else {
        $raw = file_get_contents('php://input');
        $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $params = is_array($json) ? $json : $_POST;
    }

    $user_id = absint($params['user_id'] ?? 0);
    $approve_key = sanitize_text_field(wp_unslash((string) ($params['approve_key'] ?? $params['approve-key'] ?? '')));

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $rate_key = 'pob_verify_' . hash_hmac('sha256', $ip . ':' . $user_id, wp_salt('auth'));
    $attempts = (int) get_transient($rate_key);
    if ($attempts >= 10) {
        wp_send_json([
            'verified' => false,
            'authenticated' => false,
            'message' => 'Too many verification attempts. Please wait 15 minutes before trying again.',
        ], 429);
    }

    if (!$user_id || $approve_key === '') {
        set_transient($rate_key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
        wp_send_json([
            'verified' => false,
            'authenticated' => false,
            'message' => 'This verification link is incomplete or invalid. Please open the full link from your email.',
        ], 400);
    }

    $user = get_user_by('ID', $user_id);
    if (!$user || !class_exists('WP_Freeio_User')) {
        set_transient($rate_key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
        wp_send_json([
            'verified' => false,
            'authenticated' => false,
            'message' => 'We could not find an account for this verification link.',
        ], 404);
    }

    if (empty(get_current_user_id()) && !empty($GLOBALS['pob_authenticated_user_id'])) {
        wp_set_current_user($GLOBALS['pob_authenticated_user_id']);
    }

    $status = WP_Freeio_User::get_user_status($user_id);
    $role = WP_Freeio_User::is_employer($user_id) ? 'employer' : 'freelancer';

    if ($status === 'approved') {
        $current_id = (int) get_current_user_id();
        if ($current_id === $user_id) {
            wp_send_json([
                'verified'         => true,
                'already_verified' => true,
                'authenticated'    => true,
                'role'             => $role,
                'user'             => ['id' => $user->ID, 'name' => $user->display_name],
                'redirect'         => '/workspace',
                'message'          => 'Your email is already verified. Taking you to your dashboard…',
            ]);
        }
        wp_send_json([
            'verified'         => true,
            'already_verified' => true,
            'authenticated'    => false,
            'role'             => $role,
            'message'          => 'Your email address has already been verified. Please sign in to access your dashboard.',
        ]);
    }

    if ($status === 'denied') {
        wp_send_json([
            'verified'      => false,
            'authenticated' => false,
            'message'       => 'This account cannot be activated. Please contact our support team.',
        ], 403);
    }

    $stored_key = (string) get_user_meta($user_id, 'account_approve_key', true);
    if ($stored_key === '' || !hash_equals($stored_key, $approve_key)) {
        set_transient($rate_key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
        wp_send_json([
            'verified'      => false,
            'authenticated' => false,
            'message'       => 'This verification link is invalid or has expired. Please request a new verification email.',
        ], 400);
    }

    delete_transient($rate_key);

    // Approve account via WP Freeio (activates user, publishes listing, clears key, sends approved email)
    WP_Freeio_User::update_user_status($user_id, 'approve');

    if (!get_user_meta($user_id, '_pob_onboarding_completed', true)) {
        update_user_meta($user_id, '_pob_onboarding_pending', '1');
    }

    // Clear workspace snapshot transient so first dashboard load sees live approved state
    if (class_exists('POB_Workspace')) {
        delete_transient('pobws_' . POB_Workspace::VERSION . '_' . $user_id . '_' . $user_id . '_' . $role);
    }

    // Log the user directly into their verified account
    wp_set_current_user($user_id);
    wp_set_auth_cookie($user_id, true, is_ssl());

    wp_send_json([
        'verified'      => true,
        'authenticated' => true,
        'role'          => $role,
        'user'          => ['id' => $user->ID, 'name' => $user->display_name],
        'nonce'         => wp_create_nonce('wp_rest'),
        'redirect'      => '/workspace?verified=1',
        'message'       => 'Your email is verified! Signing you in to complete your profile…',
    ]);
}

function pob_next_resend_verification($request = null) {
    pob_next_guard();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_send_json(['sent' => false, 'message' => 'Method not allowed.'], 405);
    }
    $params = [];
    if ($request instanceof WP_REST_Request) {
        $params = $request->get_params();
    } else {
        $raw = file_get_contents('php://input');
        $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $params = is_array($json) ? $json : $_POST;
    }

    $log = sanitize_text_field(wp_unslash((string) ($params['log'] ?? '')));
    if ($log === '') {
        wp_send_json(['sent' => false, 'message' => 'Enter your email address or username first.'], 422);
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $rate_key = 'pob_resend_' . hash_hmac('sha256', $ip . ':' . strtolower($log), wp_salt('auth'));
    if (get_transient($rate_key)) {
        wp_send_json([
            'sent'    => false,
            'message' => 'Please wait a minute before requesting another verification email.',
        ], 429);
    }
    set_transient($rate_key, 1, 60);

    $user = is_email($log) ? get_user_by('email', $log) : get_user_by('login', $log);
    if ($user && class_exists('WP_Freeio_User') && class_exists('WP_Freeio_Email') && WP_Freeio_User::get_user_status($user->ID) === 'pending') {
        $code = (string) get_user_meta($user->ID, 'account_approve_key', true);
        if ($code === '' && class_exists('WP_Freeio_Mixes')) {
            $code = WP_Freeio_Mixes::random_key();
            update_user_meta($user->ID, 'account_approve_key', $code);
        }
        $subject = WP_Freeio_Email::render_email_vars(['user_obj' => $user], 'user_register_need_approve', 'subject');
        $content = WP_Freeio_Email::render_email_vars(['user_obj' => $user], 'user_register_need_approve', 'content');
        $email_from = get_option('admin_email', false);
        $headers = sprintf("From: %s <%s>\r\n Content-type: text/html", get_bloginfo('name'), $email_from);
        WP_Freeio_Email::wp_mail(stripslashes($user->user_email), $subject, $content, $headers);
    }

    wp_send_json([
        'sent'    => true,
        'message' => 'If an unverified account matches those details, a new verification link has been sent to your email address.',
    ]);
}

foreach (['pob_next_session', 'pob_next_login', 'pob_next_logout', 'pob_next_registration', 'pob_next_register', 'pob_next_verify_email', 'pob_next_resend_verification'] as $action) {
    add_action('wp_ajax_' . $action, $action);
    add_action('wp_ajax_nopriv_' . $action, $action);
}

// Support direct frontend endpoints outside /wp-admin/
add_action('wp_loaded', function() {
    $action = $_GET['pob_ajax'] ?? $_POST['pob_ajax'] ?? '';
    if (in_array($action, ['pob_next_session', 'pob_next_login', 'pob_next_logout', 'pob_next_registration', 'pob_next_register', 'pob_next_verify_email', 'pob_next_resend_verification'], true)) {
        call_user_func($action);
        exit;
    }
});

// Fast cache for new service submission schema to eliminate blocking wait on CMB2 & taxonomies
add_filter('rest_pre_dispatch', function($result, $server, $request) {
    if ($result !== null) return $result;
    $route = $request->get_route();
    if ($request->get_method() === 'GET' && strpos($route, '/poblancer/v1/service-editor') !== false) {
        $id = absint($request->get_param('id'));
        $kind = sanitize_key($request->get_param('kind') ?: 'service');
        if ($id === 0 && $kind === 'service') {
            $user_id = get_current_user_id() ?: ($GLOBALS['pob_authenticated_user_id'] ?? 0);
            if ($user_id > 0) {
                $cached = get_transient('pob_se0_' . $user_id);
                if ($cached && is_array($cached)) {
                    $response = new WP_REST_Response($cached);
                    $response->header('Cache-Control', 'private, no-store');
                    $response->header('X-POB-Cache', 'HIT');
                    return $response;
                }
            }
        }
    }
    return $result;
}, 10, 3);

add_filter('rest_post_dispatch', function($response, $server, $request) {
    if ($response instanceof WP_REST_Response) {
        $data = $response->get_data();
        if (is_array($data) && isset($data['logout'])) {
            $data['logout'] = '/api/logout';
            $response->set_data($data);
        }
        $route = $request->get_route();
        if (strpos($route, '/poblancer/v1/service-editor') !== false) {
            if ($request->get_method() === 'GET' && $response->get_status() === 200) {
                $id = absint($request->get_param('id'));
                $kind = sanitize_key($request->get_param('kind') ?: 'service');
                if ($id === 0 && $kind === 'service') {
                    $user_id = get_current_user_id() ?: ($GLOBALS['pob_authenticated_user_id'] ?? 0);
                    if ($user_id > 0 && is_array($data) && !empty($data['fields'])) {
                        set_transient('pob_se0_' . $user_id, $data, 180);
                    }
                }
            } elseif ($request->get_method() === 'POST') {
                $user_id = get_current_user_id() ?: ($GLOBALS['pob_authenticated_user_id'] ?? 0);
                if ($user_id > 0) {
                    delete_transient('pob_se0_' . $user_id);
                }
            }
        }
    }
    return $response;
}, 10, 3);

add_action('rest_api_init', function() {
    register_rest_route('poblancer/v1', '/session', [
        'methods'             => ['GET', 'POST'],
        'callback'            => 'pob_next_session',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('poblancer/v1', '/login', [
        'methods'             => 'POST',
        'callback'            => 'pob_next_login',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('poblancer/v1', '/logout', [
        'methods'             => ['GET', 'POST'],
        'callback'            => 'pob_next_logout',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('poblancer/v1', '/registration-form', [
        'methods'             => 'POST',
        'callback'            => 'pob_next_registration',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('poblancer/v1', '/register', [
        'methods'             => 'POST',
        'callback'            => 'pob_next_register',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('poblancer/v1', '/verify-email', [
        'methods'             => 'POST',
        'callback'            => 'pob_next_verify_email',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('poblancer/v1', '/resend-verification', [
        'methods'             => 'POST',
        'callback'            => 'pob_next_resend_verification',
        'permission_callback' => '__return_true',
    ]);
});
