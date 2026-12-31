<?php

// Standalone email recipient tests: php .github/tests/email-recipients.php
define('ABSPATH', __DIR__ . '/');
$options = [];
$mail = [];

function add_action($hook, $callback) {}
function add_filter($hook, $callback) {}
function add_shortcode($tag, $callback) {}
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function __($message, $domain) { return $message; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html__($message, $domain) { return esc_html($message); }
function esc_html_e($message, $domain) { echo esc_html($message); }
function esc_attr($value) { return esc_html($value); }
function esc_textarea($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function current_user_can($capability) { return true; }
function check_admin_referer($action) {}
function wp_nonce_field($action) {}
function wp_unslash($value) { return $value; }
function sanitize_key($value) { return $value; }
function sanitize_text_field($value) { return trim($value); }
function sanitize_textarea_field($value) { return trim($value); }
function absint($value) { return abs((int) $value); }
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function update_option($key, $value) { $GLOBALS['options'][$key] = $value; }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function home_url($path) { return 'https://example.test' . $path; }
function add_query_arg(...$args) {
    if (is_array($args[0])) {
        return $args[1] . '?' . http_build_query($args[0]);
    }
    return $args[2] . '?' . http_build_query([$args[0] => $args[1]]);
}
function wp_safe_redirect($url) { throw new RuntimeException($url); }
function wp_salt($scheme) { return 'test-salt'; }
function wp_mail($to, $subject, $message, $headers) {
    $GLOBALS['mail'][] = compact('to', 'subject', 'message');
    return true;
}
function submit_button($label) { echo '<button>' . esc_html($label) . '</button>'; }
function selected($value, $expected) { if ($value === $expected) { echo 'selected="selected"'; } }
function check($condition, $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $fail = false;
    public PDO $db;

    public function __construct() {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE wp_sbs_members (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, invite_disabled INTEGER, invite_token_hash TEXT, invite_token_encrypted TEXT)');
        $this->db->exec("INSERT INTO wp_sbs_members (id, first_name, last_name, email, invite_disabled) VALUES (1, 'Amy', 'Able', 'amy@example.test', 0), (2, 'Ben', 'Baker', 'ben@example.test', 0), (3, 'Cara', 'Closed', 'cara@example.test', 1)");
    }
    public function prepare($sql, ...$args) { return str_replace('%d', (string) (int) $args[0], $sql); }
    public function get_results($sql) {
        $this->last_error = $this->fail ? 'Simulated read failure' : '';
        return $this->fail ? null : $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ);
    }
    public function update($table, $values, $where, $formats, $where_formats) {
        $statement = $this->db->prepare("UPDATE {$table} SET invite_token_hash = ?, invite_token_encrypted = ? WHERE id = ? AND invite_token_hash IS NULL");
        $statement->execute([$values['invite_token_hash'], $values['invite_token_encrypted'], $where['id']]);
        return $statement->rowCount();
    }
};

require dirname(__DIR__, 2) . '/simple-booking-system.php';
$plugin = new Simple_Booking_System();
$_GET = [];
ob_start();
$plugin->render_email_page();
$html = ob_get_clean();
$document = new DOMDocument();
$document->loadHTML('<html><head><meta charset="UTF-8"></head><body>' . str_replace(['<section ', '</section>'], ['<div ', '</div>'], $html) . '</body></html>');
$xpath = new DOMXPath($document);
$choices = $xpath->query('//select[@name="recipient"]/option');
check($choices->length === 3 && $choices->item(0)->getAttribute('value') === 'all', 'All active members must be the default option.');
check($choices->item(1)->getAttribute('value') === '1' && strpos($choices->item(1)->textContent, 'amy@example.test') !== false, 'Active member options must identify the member.');
check($choices->item(2)->getAttribute('value') === '2', 'Only active members must be listed.');
$_GET = ['sbs_notice' => 'email_needs_invite', 'recipient' => '2'];
ob_start();
$plugin->render_email_page();
$html = ob_get_clean();
check(strpos($html, 'value="2" selected="selected"') !== false, 'A selected member must remain selected after message validation fails.');
$_GET['recipient'] = '3';
ob_start();
$plugin->render_email_page();
$html = ob_get_clean();
check(strpos($html, 'value="" selected disabled') !== false, 'An unavailable selection must require a new choice rather than defaulting to all.');
$_GET = [];

function send_to($recipient): array {
    global $plugin;
    $GLOBALS['mail'] = [];
    $_POST = ['recipient' => $recipient, 'subject' => 'Invitation', 'body' => 'Hello [first-name]: [invite-link]'];
    try {
        $plugin->send_member_mail();
        throw new RuntimeException('Expected redirect.');
    } catch (RuntimeException $error) {
        parse_str((string) parse_url($error->getMessage(), PHP_URL_QUERY), $query);
        return $query;
    }
}

$result = send_to('all');
check(($result['sent'] ?? '') === '2' && array_column($mail, 'to') === ['amy@example.test', 'ben@example.test'], 'All must email only active members.');
check(strpos($mail[0]['message'], 'Hello Amy: https://example.test/?invite=') === 0 && $mail[0]['message'] !== $mail[1]['message'], 'Each recipient must receive a personalized link.');
$result = send_to('2');
check(($result['sent'] ?? '') === '1' && array_column($mail, 'to') === ['ben@example.test'], 'Selecting a member must email only that member.');
$_POST = ['recipient' => '2', 'subject' => 'Invitation', 'body' => 'Missing link'];
try {
    $plugin->send_member_mail();
    check(false, 'Invalid message must redirect.');
} catch (RuntimeException $error) {
    parse_str((string) parse_url($error->getMessage(), PHP_URL_QUERY), $result);
    check(($result['sbs_notice'] ?? '') === 'email_needs_invite' && ($result['recipient'] ?? '') === '2', 'Message validation must preserve the recipient.');
}
foreach (['3', '999', '0', '', 'all ', '-1', '99999999999999999999999999', ['all']] as $invalid) {
    $result = send_to($invalid);
    check(($result['sbs_notice'] ?? '') === 'invalid_recipient' && !$mail, 'Invalid or inactive recipients must never send email.');
}
$wpdb->db->exec('UPDATE wp_sbs_members SET invite_disabled = 1 WHERE id = 2');
$result = send_to('2');
check(($result['sbs_notice'] ?? '') === 'invalid_recipient' && !$mail, 'A member disabled after rendering must not receive an email.');
$wpdb->fail = true;
$result = send_to('all');
check(($result['sbs_notice'] ?? '') === 'action_failed' && !$mail, 'A database error must not report a successful send.');
ob_start();
$plugin->render_email_page();
$error_html = ob_get_clean();
check(strpos($error_html, 'could not be loaded') !== false && strpos($error_html, '<form') === false, 'A recipient list error must prevent sending.');
echo "PASS: email recipient selection and sending.\n";
