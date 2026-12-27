<?php

// Standalone confirmation email test: php .github/tests/confirmation-email.php
define('ABSPATH', __DIR__ . '/');
$mail = [];
$timezone = new DateTimeZone('Europe/Amsterdam');

function add_action($hook, $callback) {}
function add_filter($hook, $callback) {}
function add_shortcode($tag, $callback) {}
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function __($message, $domain) { return $message; }
$options = ['date_format' => 'Y-m-d', 'time_format' => 'H:i'];
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function wp_date($format, $timestamp) {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($GLOBALS['timezone'])->format($format);
}
function wp_mail($to, $subject, $message, $headers, $attachments = []) {
    $GLOBALS['mail'][] = compact('to', 'subject', 'message', 'headers', 'attachments');
    return true;
}
function wp_hash($data) { return hash_hmac('md5', $data, 'test-salt'); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg(array $args, $url) { return $url . '?' . http_build_query($args); }
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim($value); }
function esc_html__($message, $domain) { return $message; }
function wp_die($message, $title, $args) { throw new RuntimeException('wp_die ' . $args['response']); }
function nocache_headers() {}
function check($condition, $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public function prepare($query, ...$args) { return $query; }
    public function get_row($query) {
        return (object) ['member_id' => 17, 'slot_id' => 23, 'seat_number' => 1, 'starts_at' => '2031-03-30 00:30:00', 'ends_at' => '2031-03-30 01:30:00', 'people_needed' => 2];
    }
};
require dirname(__DIR__, 2) . '/simple-booking-system.php';

$sender = new ReflectionMethod(Simple_Booking_System::class, 'send_booking_confirmation_email');
$sender->setAccessible(true);
$sender->invoke(
    new Simple_Booking_System(),
    (object) ['id' => 17, 'email' => 'member@example.test', 'first_name' => 'Sam'],
    (object) [
        'id' => 23,
        'starts_at' => '2031-03-30 00:30:00',
        'ends_at' => '2031-03-30 01:30:00',
        'people_needed' => 2,
    ],
    1,
    41
);

$sent = $mail[0] ?? [];
check(preg_match('~https://\S+~', $sent['message'] ?? '', $match) === 1, 'Confirmation must include a calendar download link.');
check(($sent['attachments'] ?? null) === [], 'Confirmation must not depend on attachments.');
parse_str((string) parse_url($match[0], PHP_URL_QUERY), $query);
check($query['action'] === 'sbs_calendar' && $query['booking'] === '41', 'Calendar link must identify the booking.');

$options['sbs_email_confirmation_subject'] = 'See you [date]';
$options['sbs_email_confirmation_body'] = '[full-name]: place [place]/[capacity]';
$mail = [];
$member = (object) ['id' => 17, 'email' => 'member@example.test', 'first_name' => 'Sam', 'last_name' => 'Jones'];
$slot = (object) ['id' => 23, 'starts_at' => '2031-03-30 00:30:00', 'ends_at' => '2031-03-30 01:30:00', 'people_needed' => 2];
$sender->invoke(new Simple_Booking_System(), $member, $slot, 1, 41);
check($mail[0]['subject'] === 'See you 2031-03-30 01:30–03:30', 'Custom subject must be used with placeholders replaced.');
check($mail[0]['message'] === "Sam Jones: place 1/2\n\n" . $match[0], 'Custom message without the placeholder must still get the link.');

$options['sbs_email_confirmation_body'] = 'Add: [calendar-link] Bye';
$mail = [];
$sender->invoke(new Simple_Booking_System(), $member, $slot, 1, 41);
check($mail[0]['message'] === 'Add: ' . $match[0] . ' Bye', 'The link placeholder must be replaced only where it is used.');

$_GET = ['booking' => '41', 'key' => 'wrong'];
try {
    (new Simple_Booking_System())->download_calendar();
    check(false, 'A wrong key must be rejected.');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'wp_die 404', 'A wrong key must return 404.');
}

// The download ends the request, so its output is checked during shutdown.
ob_start();
register_shutdown_function(static function () {
    $calendar = (string) ob_get_clean();
    foreach (['DTSTART:20310330T003000Z', 'DTEND:20310330T013000Z', 'DESCRIPTION:Place 1 of 2'] as $line) {
        if (strpos($calendar, $line . "\r\n") === false) {
            echo "FAIL: downloaded calendar is missing {$line}\n";
            exit(1);
        }
    }
    echo "PASS: confirmation email links to a signed, importable UTC calendar download.\n";
});
$_GET['key'] = $query['key'];
(new Simple_Booking_System())->download_calendar();
