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
    $files = [];
    foreach ($attachments as $attachment) {
        $files[$attachment] = file_get_contents($attachment);
    }
    $GLOBALS['mail'][] = compact('to', 'subject', 'message', 'headers', 'attachments', 'files');
    return true;
}
function check($condition, $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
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
    1
);

$sent = $mail[0] ?? [];
$attachment = $sent['attachments'][0] ?? '';
$calendar = $sent['files'][$attachment] ?? '';
check(strpos($sent['message'] ?? '', 'opening the attached calendar file') !== false, 'Confirmation must explain how to add the booking to a calendar.');
check(count($sent['attachments'] ?? []) === 1 && substr($attachment, -4) === '.ics', 'Confirmation must include one .ics calendar attachment.');
check(strpos($calendar, "DTSTART:20310330T003000Z\r\n") !== false, 'Calendar start must use the stored UTC time.');
check(strpos($calendar, "DTEND:20310330T013000Z\r\n") !== false, 'Calendar end must use the stored UTC time.');
check(strpos($calendar, "DESCRIPTION:Place 1 of 2\r\n") !== false, 'Calendar event must identify the booked place.');
check(!is_file($attachment), 'Temporary calendar attachment must be removed after sending.');

$options['sbs_email_confirmation_subject'] = 'See you [date]';
$options['sbs_email_confirmation_body'] = '[full-name]: place [place]/[capacity]';
$mail = [];
$sender->invoke(
    new Simple_Booking_System(),
    (object) ['id' => 17, 'email' => 'member@example.test', 'first_name' => 'Sam', 'last_name' => 'Jones'],
    (object) ['id' => 23, 'starts_at' => '2031-03-30 00:30:00', 'ends_at' => '2031-03-30 01:30:00', 'people_needed' => 2],
    1
);
check($mail[0]['subject'] === 'See you 2031-03-30 01:30–03:30', 'Custom subject must be used with placeholders replaced.');
check($mail[0]['message'] === 'Sam Jones: place 1/2', 'Custom message must be used with placeholders replaced.');
check(count($mail[0]['attachments']) === 1, 'Custom template must keep the calendar attachment.');

echo "PASS: confirmation email includes an importable UTC calendar event and cleans up its temporary file.\n";
