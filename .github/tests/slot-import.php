<?php

// Standalone slot CSV import tests: php .github/tests/slot-import.php
define('ABSPATH', __DIR__ . '/');

function add_action($hook, $callback) {}
function add_filter($hook, $callback) {}
function add_shortcode($tag, $callback) {}
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function wp_timezone() { return new DateTimeZone('Europe/Amsterdam'); }
function current_time($format, $gmt = false) { return '2030-01-01 00:00:00'; }
function check($condition, $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $slots = [];

    public function prepare($sql, $arg): string { return $arg; }
    public function get_var($starts_at) { return isset($this->slots[$starts_at]) ? 1 : null; }
    public function insert($table, $data, $format) {
        $this->slots[$data['starts_at']] = [$data['ends_at'], $data['people_needed']];
        return 1;
    }
};

require dirname(__DIR__, 2) . '/simple-booking-system.php';

function import(string $csv): ?array {
    $method = new ReflectionMethod(Simple_Booking_System::class, 'import_slot_rows');
    $method->setAccessible(true);
    $handle = fopen('php://memory', 'w+');
    fwrite($handle, $csv);
    rewind($handle);
    try {
        return $method->invoke(new Simple_Booking_System(), $handle);
    } finally {
        fclose($handle);
    }
}

$result = import("\xEF\xBB\xBFDatum;Start;Eind;Personen\r\n1-5-2030;9:00;12:00:00;2\r\n2030-05-01;09:00;10:00;1\r\n31-02-2030;09:00;10:00;1\r\n2030-05-02;12:00;09:00;1\r\n2030-05-02;09:00;10:00;0\r\n2030-05-02;09:00\r\n;;;\r\n\r\n");
check($result === ['count' => 1, 'existing' => 1, 'invalid' => 4, 'failed' => 0], 'Semicolon import counts are wrong: ' . json_encode($result));
check($wpdb->slots === ['2030-05-01 07:00:00' => ['2030-05-01 10:00:00', 2]], 'Slots must be stored in UTC without overwriting duplicates.');

$wpdb->slots = [];
$result = import("2030-12-01,13:00,14:30,3\n");
check($result === ['count' => 1, 'existing' => 0, 'invalid' => 0, 'failed' => 0], 'A comma file without header must import its first row.');

$wpdb->slots = [];
$result = import("2020-01-01,09:00,10:00,1\n");
check($result === ['count' => 0, 'existing' => 0, 'invalid' => 1, 'failed' => 0] && $wpdb->slots === [], 'Past slots must not be created.');

check(import('') === null, 'An empty file must be reported as empty.');
check(import("date,start,end,people\n") === ['count' => 0, 'existing' => 0, 'invalid' => 0, 'failed' => 0], 'A header-only file must add nothing.');

echo "PASS: slot CSV import.\n";
