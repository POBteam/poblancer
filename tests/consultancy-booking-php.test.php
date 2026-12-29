<?php
/**
 * Isolated PHP 8.3 integration test suite for backend/pob-consultancy-booking.
 * Runs completely offline against an in-memory SQLite $wpdb shim and minimal WP/WC mocks.
 */
declare(strict_types=1);

define('ABSPATH', sys_get_temp_dir() . '/pob-cb-wp-stub/');
if (!is_dir(ABSPATH . 'wp-admin/includes')) {
    mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
}
file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', "<?php\nfunction dbDelta(\$sql) { global \$wpdb; return \$wpdb->delta(\$sql); }\n");

class WP_Error {
    public string $code;
    public string $message;
    public array $data;
    public function __construct($code = '', $message = '', $data = []) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = is_array($data) ? $data : [];
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }

class WP_REST_Response {
    public $data;
    public array $headers = [];
    public function __construct($data = null) { $this->data = $data; }
    public function header($k, $v) { $this->headers[$k] = $v; }
}

class WP_User {
    public int $ID;
    public string $display_name;
    public array $caps = [];
    public function __construct(int $id, string $name, array $caps = []) {
        $this->ID = $id;
        $this->display_name = $name;
        $this->caps = $caps;
    }
}

class WP_Post {
    public int $ID;
    public string $post_type;
    public string $post_status;
    public int $post_author;
    public string $post_title;
    public string $post_content;
    public int $post_parent;
    public function __construct(array $args) {
        $this->ID = (int) ($args['ID'] ?? 0);
        $this->post_type = (string) ($args['post_type'] ?? 'post');
        $this->post_status = (string) ($args['post_status'] ?? 'publish');
        $this->post_author = (int) ($args['post_author'] ?? 0);
        $this->post_title = (string) ($args['post_title'] ?? '');
        $this->post_content = (string) ($args['post_content'] ?? '');
        $this->post_parent = (int) ($args['post_parent'] ?? 0);
    }
}

// Global in-memory store
$GLOBALS['__pob_store'] = [
    'options'      => ['services_woocommerce_product_id' => 11257, 'freelancers_service_commission_percentage' => 10, 'employers_service_commission_percentage' => 3],
    'users'        => [],
    'user_meta'    => [],
    'posts'        => [],
    'post_meta'    => [],
    'transients'   => [],
    'actions'      => [],
    'filters'      => [],
    'fired'        => [],
    'notifications'=> [],
    'current_uid'  => 0,
    'locks'        => [],
    'next_post_id' => 5000,
];

class Mock_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public PDO $pdo;
    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    public function get_charset_collate() { return ''; }
    public function delta($sql) {
        // Translate MySQL schema into SQLite compatible schema
        $s = preg_replace('/BIGINT UNSIGNED NOT NULL AUTO_INCREMENT/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        $s = preg_replace('/BIGINT UNSIGNED/i', 'INTEGER', $s);
        $s = preg_replace('/SMALLINT UNSIGNED/i', 'INTEGER', $s);
        $s = preg_replace('/TINYINT\(1\)/i', 'INTEGER', $s);
        $s = preg_replace('/LONGTEXT|DATETIME|VARCHAR\(\d+\)/i', 'TEXT', $s);
        $s = preg_replace('/,\s*PRIMARY KEY\s*\([^)]+\)/i', '', $s);
        $s = preg_replace('/,\s*UNIQUE KEY\s+\w+\s*\(([^)]+)\)/i', ', UNIQUE($1)', $s);
        $s = preg_replace('/,\s*KEY\s+\w+\s*\([^)]+\)/i', '', $s);
        $s = preg_replace('/CREATE TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', $s);
        $this->pdo->exec($s);
        return true;
    }
    public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }
    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return preg_replace_callback('/%[dsf]/', function ($m) use ($args, &$i) {
            $val = $args[$i++] ?? '';
            if ($m[0] === '%d') return (string) (int) $val;
            if ($m[0] === '%f') return (string) (float) $val;
            return $this->pdo->quote((string) $val);
        }, $query);
    }
    public function get_var($sql) {
        if (preg_match("/SELECT GET_LOCK\('([^']+)',\s*\d+\)/i", $sql, $m)) {
            if (!empty($GLOBALS['__pob_store']['locks'][$m[1]])) return 0;
            $GLOBALS['__pob_store']['locks'][$m[1]] = true;
            return 1;
        }
        if (preg_match("/SELECT RELEASE_LOCK\('([^']+)'\)/i", $sql, $m)) {
            unset($GLOBALS['__pob_store']['locks'][$m[1]]);
            return 1;
        }
        $stmt = $this->pdo->query($sql);
        $val = $stmt ? $stmt->fetchColumn() : null;
        return $val === false ? null : $val;
    }
    public function get_row($sql, $output = ARRAY_A) {
        $stmt = $this->pdo->query($sql);
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        return $row ?: null;
    }
    public function get_results($sql, $output = ARRAY_A) {
        $stmt = $this->pdo->query($sql);
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }
    public function insert($table, $data) {
        $cols = array_keys($data);
        $placeholders = array_fill(0, count($cols), '?');
        $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES (" . implode(',', $placeholders) . ")";
        $stmt = $this->pdo->prepare($sql);
        $ok = $stmt->execute(array_values($data));
        $this->insert_id = (int) $this->pdo->lastInsertId();
        return $ok ? 1 : false;
    }
    public function update($table, $data, $where) {
        $sets = [];
        $vals = [];
        foreach ($data as $k => $v) {
            $sets[] = "$k = ?";
            $vals[] = $v;
        }
        $wheres = [];
        foreach ($where as $k => $v) {
            $wheres[] = "$k = ?";
            $vals[] = $v;
        }
        $sql = "UPDATE $table SET " . implode(', ', $sets) . " WHERE " . implode(' AND ', $wheres);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($vals);
        return $stmt->rowCount();
    }
}
define('ARRAY_A', 'ARRAY_A');
$GLOBALS['wpdb'] = new Mock_Wpdb();

// Core WP functions required
function add_action($hook, $cb, $prio = 10, $args = 1) { $GLOBALS['__pob_store']['actions'][$hook][] = $cb; }
function add_filter($hook, $cb, $prio = 10, $args = 1) { $GLOBALS['__pob_store']['filters'][$hook][] = $cb; }
function do_action($hook, ...$args) {
    $GLOBALS['__pob_store']['fired'][] = [$hook, $args];
    foreach ($GLOBALS['__pob_store']['actions'][$hook] ?? [] as $cb) {
        if (is_callable($cb)) call_user_func_array($cb, $args);
    }
}
function apply_filters($hook, $value, ...$args) {
    foreach ($GLOBALS['__pob_store']['filters'][$hook] ?? [] as $cb) {
        if (is_callable($cb)) $value = call_user_func_array($cb, array_merge([$value], $args));
    }
    return $value;
}
function register_activation_hook($f, $cb) {}
function register_deactivation_hook($f, $cb) {}
function plugin_dir_path($f) { return rtrim(dirname((string) $f), '/\\') . '/'; }
function plugin_dir_url($f) { return 'https://poblancer.pob.com.ng/wp-content/plugins/pob-consultancy-booking/'; }
function is_admin() { return false; }
function register_rest_route($ns, $route, $args) {}
function wp_next_scheduled($hook) { return time() + 300; }
function wp_schedule_event($ts, $rec, $hook) {}
function wp_clear_scheduled_hook($hook) {}
function get_option($k, $default = false) { return $GLOBALS['__pob_store']['options'][$k] ?? $default; }
function update_option($k, $v) { $GLOBALS['__pob_store']['options'][$k] = $v; return true; }
function absint($v) { return abs((int) $v); }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function sanitize_textarea_field($s) { return trim(strip_tags((string) $s)); }
function wp_strip_all_tags($s) { return strip_tags((string) $s); }
function wp_kses_post($s) { return strip_tags((string) $s); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s) { return (string) $s; }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function wp_json_encode($v) { return json_encode($v); }
function wp_generate_password($len = 12, $s = true, $es = false) { return substr(strtoupper(bin2hex(random_bytes(8))), 0, $len); }
function home_url($path = '') { return 'https://poblancer.pob.com.ng' . $path; }
function admin_url($path = '') { return 'https://poblancer.pob.com.ng/wp-admin/' . $path; }
function wp_unslash($v) { return $v; }
function wp_verify_nonce($n, $a) { return true; }
function wp_nonce_field($a, $n = '_wpnonce') {}
function wp_safe_redirect($u) {}
function add_menu_page(...$a) {}
function esc_url_raw($u) { return $u; }
function add_query_arg($args, $url = '') { return $url . '?' . http_build_query($args); }

function is_user_logged_in() { return $GLOBALS['__pob_store']['current_uid'] > 0; }
function get_current_user_id() { return (int) $GLOBALS['__pob_store']['current_uid']; }
function current_user_can($cap) { return user_can(get_current_user_id(), $cap); }
function user_can($uid, $cap) {
    $u = $GLOBALS['__pob_store']['users'][(int) $uid] ?? null;
    return $u ? !empty($u->caps[$cap]) : false;
}
function get_userdata($uid) { return $GLOBALS['__pob_store']['users'][(int) $uid] ?? false; }
function get_user_meta($uid, $key, $single = false) { return $GLOBALS['__pob_store']['user_meta'][(int) $uid][$key] ?? ($single ? '' : []); }
function update_user_meta($uid, $key, $val) { $GLOBALS['__pob_store']['user_meta'][(int) $uid][$key] = $val; return true; }
function get_the_author_meta($field, $uid) { $u = get_userdata($uid); return $u ? $u->display_name : ''; }

function get_post($id) { return $GLOBALS['__pob_store']['posts'][(int) $id] ?? null; }
function get_post_type($id) { $p = get_post($id); return $p ? $p->post_type : false; }
function get_post_status($id) { $p = get_post($id); return $p ? $p->post_status : false; }
function get_post_field($f, $id) { $p = get_post($id); return $p ? ($p->$f ?? '') : ''; }
function get_the_title($p) { $post = is_object($p) ? $p : get_post($p); return $post ? $post->post_title : ''; }
function post_type_exists($pt) { return in_array($pt, ['private_message', 'service', 'freelancer', 'employer', 'service_order'], true); }
function get_post_meta($id, $k, $single = false) { return $GLOBALS['__pob_store']['post_meta'][(int) $id][$k] ?? ($single ? '' : []); }
function update_post_meta($id, $k, $v) { $GLOBALS['__pob_store']['post_meta'][(int) $id][$k] = $v; return true; }
function delete_post_meta($id, $k) { unset($GLOBALS['__pob_store']['post_meta'][(int) $id][$k]); return true; }
function wp_insert_post($args) {
    $id = ++$GLOBALS['__pob_store']['next_post_id'];
    $args['ID'] = $id;
    $GLOBALS['__pob_store']['posts'][$id] = new WP_Post($args);
    return $id;
}
function get_transient($k) {
    $t = $GLOBALS['__pob_store']['transients'][$k] ?? null;
    if (!$t || $t['exp'] < time()) { unset($GLOBALS['__pob_store']['transients'][$k]); return false; }
    return $t['val'];
}
function set_transient($k, $v, $ttl) { $GLOBALS['__pob_store']['transients'][$k] = ['val' => $v, 'exp' => time() + $ttl]; return true; }

// Freeio + WC minimal mocks
function wp_freeio_get_option($k, $default = '') { return get_option($k, $default); }
class WP_Freeio_User {
    public static function is_employer($uid) { return user_can($uid, 'wp_freeio_employer'); }
    public static function is_freelancer($uid) { return user_can($uid, 'wp_freeio_freelancer'); }
    public static function get_employer_by_user_id($uid) { return (int) $uid + 1000; }
    public static function get_freelancer_by_user_id($uid) { return (int) $uid + 2000; }
}
class WP_Freeio_Mixes {
    public static function process_commission_fee($price, $opts) {
        $pct = (float) ($opts['percentage'] ?? 10);
        $admin = round($price * ($pct / 100), 2);
        return ['admin_shares' => $admin, 'freelancer_shares' => round($price - $admin, 2)];
    }
    public static function employer_hiring_payment_setting($price, $opts) {
        $pct = (float) ($opts['percentage'] ?? 3);
        return ['commission_amount' => round($price * ($pct / 100), 2)];
    }
}
class WP_Freeio_User_Notification {
    public static function add_notification($args) { $GLOBALS['__pob_store']['notifications'][] = $args; return true; }
}
class WP_Freeio_Service {}

class Mock_WC_Product {
    public float $price = 0;
    public function is_purchasable() { return true; }
    public function set_price($p) { $this->price = (float) $p; }
}
class Mock_WC_Cart {
    public array $items = [];
    public bool $calculated = false;
    public function is_empty() { return count($this->items) === 0; }
    public function empty_cart() { $this->items = []; }
    public function add_to_cart($product_id, $qty = 1, $var = 0, $v = [], $cart_data = []) {
        $cart_data['data'] = new Mock_WC_Product();
        $this->items[] = $cart_data;
        return 'cart_key_' . count($this->items);
    }
    public function get_cart() { return $this->items; }
    public function calculate_totals() {
        POB_CB_WooCommerce::apply_cart_price($this);
        $this->calculated = true;
    }
}
class Mock_WC_Order_Item {
    public array $meta = [];
    public function add_meta_data($k, $v, $u = true) { $this->meta[$k] = $v; }
    public function get_meta($k) { return $this->meta[$k] ?? ''; }
}
class WC_Order {
    public int $id;
    public int $customer_id;
    public string $status = 'pending';
    public array $meta = [];
    public array $items = [];
    public function __construct($id, $cust_id) { $this->id = $id; $this->customer_id = $cust_id; }
    public function get_id() { return $this->id; }
    public function get_order_number() { return (string) $this->id; }
    public function get_customer_id() { return $this->customer_id; }
    public function get_status() { return $this->status; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function get_meta($k) { return $this->meta[$k] ?? ''; }
    public function get_items() { return $this->items; }
    public function save() {}
}
class Mock_WC_Session {
    public bool $cookie_set = false;
    public function set_customer_session_cookie($v) { $this->cookie_set = $v; }
}
class WooCommerce {
    public Mock_WC_Cart $cart;
    public Mock_WC_Session $session;
    public function __construct() { $this->cart = new Mock_WC_Cart(); $this->session = new Mock_WC_Session(); }
}
$GLOBALS['__mock_wc'] = new WooCommerce();
$GLOBALS['__mock_orders'] = [];
function WC() { return $GLOBALS['__mock_wc']; }
function wc_load_cart() {}
function wc_get_checkout_url() { return 'https://poblancer.pob.com.ng/checkout/'; }
function wc_get_product($id) { return $id == 11257 ? new Mock_WC_Product() : null; }
function wc_get_order($id) { return $id instanceof WC_Order ? $id : ($GLOBALS['__mock_orders'][(int) $id] ?? null); }
function get_woocommerce_currency() { return 'NGN'; }

// Load plugin under test
require_once __DIR__ . '/../backend/pob-consultancy-booking/pob-consultancy-booking.php';
POB_CB_Schema::install();
POB_CB_Core::boot();
POB_CB_WooCommerce::boot();

function assert_true($cond, $msg) {
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    echo "PASS: $msg\n";
}

// Seed users & gigs
$GLOBALS['__pob_store']['users'][10] = new WP_User(10, 'Admin Staff', ['manage_options' => true]);
$GLOBALS['__pob_store']['users'][20] = new WP_User(20, 'Adebayo Consultant', ['wp_freeio_freelancer' => true]);
$GLOBALS['__pob_store']['users'][30] = new WP_User(30, 'Acme Employer', ['wp_freeio_employer' => true]);
$GLOBALS['__pob_store']['users'][40] = new WP_User(40, 'Rising Star Dev', ['wp_freeio_freelancer' => true]);

// Non-consultancy ordinary service (#101)
$GLOBALS['__pob_store']['posts'][101] = new WP_Post(['ID' => 101, 'post_type' => 'service', 'post_status' => 'publish', 'post_author' => 20, 'post_title' => 'Logo Design']);
// Paid consultancy service (#102) with packages
$GLOBALS['__pob_store']['posts'][102] = new WP_Post(['ID' => 102, 'post_type' => 'service', 'post_status' => 'publish', 'post_author' => 20, 'post_title' => 'AI Growth Strategy Session']);
update_post_meta(102, '_service_price_type', 'package');
update_post_meta(102, '_service_price_packages', [
    ['name' => 'Basic 30m', 'price' => 25000, 'description' => 'Quick audit'],
    ['name' => 'Deep Dive 60m', 'price' => 60000, 'description' => 'Full roadmap'],
]);
// Free discovery consultancy service (#103)
$GLOBALS['__pob_store']['posts'][103] = new WP_Post(['ID' => 103, 'post_type' => 'service', 'post_status' => 'publish', 'post_author' => 20, 'post_title' => 'Discovery Call']);

// 1. Default opt-in guard (non-consultancy service remains ordinary)
$cfg101 = POB_CB_Core::get_gig_config(101);
assert_true($cfg101 && $cfg101['booking_enabled'] === false, 'Ordinary service does not become consultancy automatically');

// 2. Freelancer enables consultancy on #102 and free discovery on #103
$saved102 = POB_CB_Core::save_gig_config(102, 20, [
    'booking_enabled'  => true,
    'is_free'          => false,
    'duration_mins'    => 60,
    'meeting_method'   => 'google_meet',
    'min_notice_hours' => 1,
    'timezone'         => 'Africa/Lagos',
    'requirements'     => 'Share website URL',
    'weekly'           => ['mon' => [['start' => '09:00', 'end' => '17:00']], 'tue' => [['start' => '09:00', 'end' => '17:00']], 'wed' => [['start' => '09:00', 'end' => '17:00']], 'thu' => [['start' => '09:00', 'end' => '17:00']], 'fri' => [['start' => '09:00', 'end' => '17:00']], 'sat' => [['start' => '09:00', 'end' => '17:00']], 'sun' => [['start' => '09:00', 'end' => '17:00']]],
]);
assert_true(!is_wp_error($saved102) && $saved102['booking_enabled'] === true && $saved102['currency'] === 'NGN', 'Consultancy config saved on service 102');

POB_CB_Core::save_gig_config(103, 20, [
    'booking_enabled'  => true,
    'is_free'          => true,
    'duration_mins'    => 30,
    'meeting_method'   => 'video_call',
    'min_notice_hours' => 1,
    'timezone'         => 'Africa/Lagos',
    'weekly'           => ['mon' => [['start' => '09:00', 'end' => '17:00']], 'tue' => [['start' => '09:00', 'end' => '17:00']], 'wed' => [['start' => '09:00', 'end' => '17:00']], 'thu' => [['start' => '09:00', 'end' => '17:00']], 'fri' => [['start' => '09:00', 'end' => '17:00']], 'sat' => [['start' => '09:00', 'end' => '17:00']], 'sun' => [['start' => '09:00', 'end' => '17:00']]],
]);

// Unauthorized freelancer cannot configure #102
$unauthGig = POB_CB_Core::save_gig_config(102, 40, ['booking_enabled' => false]);
assert_true(is_wp_error($unauthGig) && $unauthGig->get_error_code() === 'pob_cb_owner', 'Unauthorized user blocked from modifying another gig config');

// 3. Request a Call: self-call blocked, freelancer->freelancer allowed, honeypot blocked, accept + thread created, NO WC orders
$selfCall = POB_CB_Core::create_call_request(20, [
    'freelancer_user_id' => 20,
    'purpose' => 'Test self call',
    'requirements' => 'Should fail cleanly.',
    'preferred_date' => gmdate('Y-m-d', time() + 86400 * 3),
    'preferred_time' => '11:00',
]);
assert_true(is_wp_error($selfCall) && $selfCall->get_error_code() === 'pob_cb_self', 'Self call request rejected cleanly');

$spamCall = POB_CB_Core::create_call_request(40, [
    'freelancer_user_id' => 20,
    'website' => 'https://spam.invalid',
    'purpose' => 'Spam test',
    'requirements' => 'Honeypot should reject this.',
    'preferred_date' => gmdate('Y-m-d', time() + 86400 * 3),
    'preferred_time' => '11:00',
]);
assert_true(is_wp_error($spamCall) && $spamCall->get_error_code() === 'pob_cb_spam', 'Honeypot call request blocked');

$call = POB_CB_Core::create_call_request(40, [
    'freelancer_user_id' => 20,
    'purpose' => 'Collaboration inquiry for Q2',
    'requirements' => 'Want to align on a 3-week AI video project.',
    'comm_method' => 'whatsapp',
    'contact_note' => 'WhatsApp +2348000000001 (private)',
    'preferred_date' => gmdate('Y-m-d', time() + 86400 * 5),
    'preferred_time' => '14:00',
]);
assert_true(!is_wp_error($call) && $call['status'] === 'pending' && $call['message_thread_id'] > 0, 'Freelancer-to-freelancer call request created with private_message thread');

// Cooldown rate limit test
$tooFast = POB_CB_Core::create_call_request(40, [
    'freelancer_user_id' => 20,
    'purpose' => 'Immediate duplicate',
    'requirements' => 'Testing 30s cooldown protection.',
    'preferred_date' => gmdate('Y-m-d', time() + 86400 * 5),
    'preferred_time' => '15:00',
]);
assert_true(is_wp_error($tooFast) && $tooFast->get_error_code() === 'pob_cb_rate', '30s call request spam cooldown enforced');

$acceptedCall = POB_CB_Core::transition_request($call['id'], 20, 'accept', ['contact_note' => 'Meet at +2348000000002']);
assert_true(!is_wp_error($acceptedCall) && $acceptedCall['status'] === 'accepted', 'Freelancer accepted call request without WC checkout or Make order webhook');

// Verify private contact notes are hidden from unrelated viewer #99
$unauthView = POB_CB_Core::format_request($call['id'], 99);
assert_true($unauthView['customer_contact_note'] === '' && $unauthView['freelancer_contact_note'] === '', 'Private contact notes redacted from non-participants');

// 4. Free discovery call allowed for non-employer (#40) & confirms directly on accept
$slotsFree = POB_CB_Core::get_available_slots(20, 103, 'Africa/Lagos', 7);
assert_true(!is_wp_error($slotsFree) && !empty($slotsFree['days'][0]['slots']), 'Available slots generated in Africa/Lagos timezone');
$freeSlot = $slotsFree['days'][0]['slots'][0];

$freeBook = POB_CB_Core::create_consultancy_booking(40, [
    'service_id' => 103,
    'requirements' => 'Looking for a 30-min AI roadmap discovery call.',
    'utc_start' => $freeSlot['utc_start'],
]);
assert_true(!is_wp_error($freeBook) && $freeBook['amount_cents'] === 0 && $freeBook['status'] === 'pending_consultant', 'Free discovery consultation created without requiring Employer role');

$freeConfirmed = POB_CB_Core::transition_request($freeBook['id'], 20, 'accept', []);
assert_true(!is_wp_error($freeConfirmed) && $freeConfirmed['status'] === 'confirmed', 'Free discovery consultation confirmed immediately on acceptance without WC order');

// 5. Paid consultancy requires Employer role, reserves slot for 60m, blocks double booking, confirms only via verified WC payment
$slotsPaid = POB_CB_Core::get_available_slots(20, 102, 'Africa/Lagos', 7);
// Pick first slot from day 2 so it never overlaps the free discovery slot
$paidSlot = $slotsPaid['days'][1]['slots'][0];

$paidAsFreelancer = POB_CB_Core::create_consultancy_booking(40, [
    'service_id' => 102,
    'package_key' => '1',
    'requirements' => 'Trying paid consultancy checkout from freelancer account.',
    'utc_start' => $paidSlot['utc_start'],
]);
assert_true(is_wp_error($paidAsFreelancer) && $paidAsFreelancer->get_error_code() === 'pob_cb_employer_required', 'Paid consultancy enforces existing Employer account requirement');

$paidBook = POB_CB_Core::create_consultancy_booking(30, [
    'service_id' => 102,
    'package_key' => '1',
    'requirements' => 'Need full AI funnel audit for our e-commerce brand.',
    'utc_start' => $paidSlot['utc_start'],
]);
assert_true(!is_wp_error($paidBook) && $paidBook['amount_cents'] === 6000000 && $paidBook['status'] === 'pending_consultant', 'Paid package Deep Dive 60m booked cleanly at 60,000 NGN');

$paidHold = POB_CB_Core::transition_request($paidBook['id'], 20, 'accept', []);
assert_true(!is_wp_error($paidHold) && $paidHold['status'] === 'awaiting_payment' && !empty($paidHold['reservation_expires_at']), 'Accepting paid consultation sets 60-min awaiting_payment reservation');

// Slot must now be excluded / cause conflict if another booking attempts the exact same slot
$conflictCheck = POB_CB_Core::has_slot_conflict(20, $paidSlot['utc_start'], $paidSlot['utc_end'], 0);
assert_true($conflictCheck === true, 'Active awaiting_payment reservation blocks overlapping slot');

// Prepare WC checkout & confirm commission metadata
$chk = POB_CB_WooCommerce::prepare_checkout($paidBook['id'], 30, true);
assert_true(!is_wp_error($chk) && $chk['ok'] === true && count(WC()->cart->get_cart()) === 1, 'WC checkout cart prepared cleanly');
$cartItem = WC()->cart->get_cart()[0];
assert_true($cartItem['payment_type'] === 'hiring_service' && $cartItem['admin_shares'] === '6000.00' && $cartItem['freelancer_shares'] === '54000.00' && $cartItem['data']->price === 60000.0, 'WC cart preserves 10% Freeio commission (6,000 admin / 54,000 freelancer) and authoritative 60,000 NGN price');

// Create WC order & simulate payment complete (and idempotent duplicate webhook!)
$order = new WC_Order(9001, 30);
$order->update_meta_data('_pob_cb_booking_id', $paidBook['id']);
$GLOBALS['__mock_orders'][9001] = $order;
POB_CB_WooCommerce::link_order_to_booking($order);
update_post_meta(9001, '_hiring_id', 7777);
$order->status = 'processing';
POB_CB_WooCommerce::on_order_paid(9001);
// Duplicate callback check
$order->status = 'completed';
POB_CB_WooCommerce::on_order_paid(9001);

$paidAfter = POB_CB_Core::format_request($paidBook['id'], 30);
assert_true($paidAfter['status'] === 'confirmed' && $paidAfter['wc_order_id'] === 9001 && $paidAfter['service_order_id'] === 7777, 'Paid consultation confirmed via verified WC lifecycle & linked to Freeio service_order without duplicate side effects');

// 6. Expiry + Delayed Bank Transfer Late-Payment Conflict Test
$lateSlot = $slotsPaid['days'][2]['slots'][0];
$lateBook = POB_CB_Core::create_consultancy_booking(30, [
    'service_id' => 102,
    'package_key' => '0',
    'requirements' => 'Bank transfer test for reservation expiry conflict handling.',
    'utc_start' => $lateSlot['utc_start'],
]);
POB_CB_Core::transition_request($lateBook['id'], 20, 'accept', []);

// Expire it manually in DB by moving expiry to past
global $wpdb;
$wpdb->update(POB_CB_Schema::table('requests'), ['reservation_expires_at_utc' => gmdate('Y-m-d H:i:s', time() - 120)], ['id' => $lateBook['id']]);
$expiredCount = POB_CB_Core::expire_stale_reservations();
assert_true($expiredCount === 1, 'Stale awaiting_payment reservation expired cleanly');

// Someone else books and confirms that freed slot!
$competing = POB_CB_Core::create_consultancy_booking(30, [
    'service_id' => 102,
    'package_key' => '0',
    'requirements' => 'Competing booking takes the released slot cleanly.',
    'utc_start' => $lateSlot['utc_start'],
]);
assert_true(!is_wp_error($competing), 'Released slot became bookable after expiration');
POB_CB_Core::transition_request($competing['id'], 20, 'accept', []);
$compOrder = new WC_Order(9002, 30);
$compOrder->update_meta_data('_pob_cb_booking_id', $competing['id']);
$GLOBALS['__mock_orders'][9002] = $compOrder;
POB_CB_WooCommerce::on_order_paid(9002);

// Now delayed BACS bank transfer clears on the old expired booking -> MUST NOT double-book!
$lateOrder = new WC_Order(9003, 30);
$lateOrder->update_meta_data('_pob_cb_booking_id', $lateBook['id']);
$GLOBALS['__mock_orders'][9003] = $lateOrder;
POB_CB_WooCommerce::on_order_paid(9003);

$lateRow = POB_CB_Core::format_request($lateBook['id'], 10);
assert_true($lateRow['status'] === 'late_payment_conflict' && $lateRow['late_payment_flag'] === true, 'Delayed payment after expiry/conflict flags late_payment_conflict instead of double-booking');

// Admin accidentally trying to force-confirm a conflicting slot MUST fail (409)
$badForce = POB_CB_REST::admin_resolve_conflict($lateBook['id'], 'force_confirm', 'Should fail conflict guard.');
assert_true(is_wp_error($badForce) && $badForce->get_error_code() === 'pob_cb_conflict', 'Admin force_confirm blocked when another booking holds the slot');

// Admin resolves conflict for refund cleanly with audit record
$resolved = POB_CB_REST::admin_resolve_conflict($lateBook['id'], 'mark_for_refund', 'Refund initiated on WC #9003 due to expired slot collision.');
assert_true(!is_wp_error($resolved) && $resolved['item']['status'] === 'cancelled' && $resolved['item']['late_payment_flag'] === false, 'Admin resolved late payment conflict cleanly');

$auditRows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . POB_CB_Schema::table('audit') . ' WHERE request_id = %d ORDER BY id ASC', $lateBook['id']));
assert_true(count($auditRows) >= 4, 'Complete audit trail persisted for expiry, conflict, and admin resolution');

// 7. Complete, Reschedule & Failed WC Order Release + Freelancer Metrics API
POB_CB_Core::transition_request($paidBook['id'], 20, 'complete', []);
$metrics = POB_Consultancy_Booking::get_freelancer_metrics(20);
assert_true(
    $metrics['accepted_calls'] === 1
    && $metrics['total_consultations'] === 4
    && $metrics['confirmed_consultations'] === 2
    && $metrics['completed_consultations'] === 1,
    'POB_Consultancy_Booking::get_freelancer_metrics accurately aggregates calls and consultations for future Community/QA plugins'
);

// Reschedule propose & mutually accept + failed WC payment release
$reschedSlot = $slotsPaid['days'][3]['slots'][0];
$reschedTarget = $slotsPaid['days'][3]['slots'][1] ?? $slotsPaid['days'][4]['slots'][0];
$rsBook = POB_CB_Core::create_consultancy_booking(30, [
    'service_id' => 102,
    'package_key' => '0',
    'requirements' => 'Reschedule and failed WC order test.',
    'utc_start' => $reschedSlot['utc_start'],
]);
assert_true(!is_wp_error($rsBook), 'Reschedule booking created');
$rsProp = POB_CB_Core::transition_request($rsBook['id'], 20, 'propose_reschedule', ['utc_start' => $reschedTarget['utc_start'], 'note' => 'Shift by one slot']);
assert_true(!is_wp_error($rsProp) && $rsProp['status'] === 'reschedule_proposed', 'Consultant proposed alternative slot cleanly');
$rsSelf = POB_CB_Core::transition_request($rsBook['id'], 20, 'accept_reschedule', []);
assert_true(is_wp_error($rsSelf) && $rsSelf->get_error_code() === 'pob_cb_403', 'Proposer cannot unilaterally accept their own reschedule');
$rsAccept = POB_CB_Core::transition_request($rsBook['id'], 30, 'accept_reschedule', []);
assert_true(!is_wp_error($rsAccept) && $rsAccept['status'] === 'awaiting_payment' && $rsAccept['slot']['utc'] === $reschedTarget['utc_start'], 'Employer accepted reschedule cleanly');

$failOrder = new WC_Order(9004, 30);
$failOrder->update_meta_data('_pob_cb_booking_id', $rsBook['id']);
$GLOBALS['__mock_orders'][9004] = $failOrder;
$failOrder->status = 'failed';
POB_CB_WooCommerce::on_order_failed(9004);
$failedRow = POB_CB_Core::format_request($rsBook['id'], 30);
assert_true($failedRow['status'] === 'payment_failed' && !POB_CB_Core::has_slot_conflict(20, $reschedTarget['utc_start'], $reschedTarget['utc_end'], 0), 'Failed WC payment marks payment_failed and frees slot cleanly');

echo "ALL PHP INTEGRATION CHECKS PASSED (" . count($GLOBALS['__pob_store']['notifications']) . " notifications generated cleanly)\n";
