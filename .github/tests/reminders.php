<?php

// Standalone reminder integration tests: php .github/tests/reminders.php
define('ABSPATH', __DIR__ . '/');
define('DB_NAME', 'sbs_test');
define('MINUTE_IN_SECONDS', 60);

$actions = [];
$options = ['sbs_version' => '1.5.0', 'date_format' => 'Y-m-d', 'time_format' => 'H:i'];
$scheduled = [];
$mail = [];
$mail_results = [];
$now = new DateTimeImmutable('2030-12-30 10:00:00', new DateTimeZone('Europe/Amsterdam'));

function add_action($hook, $callback) { $GLOBALS['actions'][$hook][] = $callback; }
function add_filter($hook, $callback) {}
function add_shortcode($tag, $callback) {}
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) { $GLOBALS['deactivate'] = $callback; }
function __($message, $domain) { return $message; }
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $interval, $hook, $args, $wp_error) {
    $GLOBALS['scheduled'][$hook] = [$time, $interval];
    return true;
}
function wp_clear_scheduled_hook($hook, $args, $wp_error) {
    unset($GLOBALS['scheduled'][$hook]);
    return 1;
}
function is_wp_error($result) { return false; }
function wp_timezone() { return $GLOBALS['now']->getTimezone(); }
function current_datetime() { return $GLOBALS['now']; }
function current_time($format, $gmt = false) {
    return $GLOBALS['now']->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function wp_date($format, $timestamp) {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone(wp_timezone())->format($format);
}
function wp_mail($to, $subject, $message, $headers) {
    $GLOBALS['mail'][] = compact('to', 'subject', 'message', 'headers');
    $result = array_shift($GLOBALS['mail_results']);
    if ($result instanceof RuntimeException) {
        throw $result;
    }
    return $result ?? true;
}
function check($condition, $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public PDO $db;
    public bool $lock_available = true;
    public bool $locked = false;
    public bool $fail_read = false;
    public bool $fail_update = false;
    public array $parameters = [];

    public function __construct() {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE wp_sbs_members (id INTEGER PRIMARY KEY, first_name TEXT, email TEXT, invite_disabled INTEGER, last_name TEXT DEFAULT \'\')');
        $this->db->exec('CREATE TABLE wp_sbs_slots (id INTEGER PRIMARY KEY, starts_at TEXT, ends_at TEXT, people_needed INTEGER)');
        $this->db->exec('CREATE TABLE wp_sbs_bookings (id INTEGER PRIMARY KEY, slot_id INTEGER, member_id INTEGER, seat_number INTEGER, reminder_sent_at TEXT DEFAULT NULL)');
    }

    public function prepare($sql, ...$args): string {
        if (strpos($sql, 'SELECT b.id') !== false) {
            $this->parameters = $args;
        }
        foreach ($args as $arg) {
            $sql = preg_replace_callback('/%[sd]/', function ($match) use ($arg) {
                return $match[0] === '%d' ? (string) (int) $arg : $this->db->quote($arg);
            }, $sql, 1);
        }
        return $sql;
    }

    public function get_var($sql) {
        $this->last_error = '';
        if (strpos($sql, 'SELECT GET_LOCK(') === 0) {
            if (!$this->lock_available || $this->locked) {
                return '0';
            }
            $this->locked = true;
            return '1';
        }
        if (strpos($sql, 'SELECT RELEASE_LOCK(') === 0) {
            $this->locked = false;
            return '1';
        }
        throw new RuntimeException('Unexpected scalar query: ' . $sql);
    }

    public function get_results($sql) {
        $this->last_error = $this->fail_read ? 'Simulated reminder read failure' : '';
        return $this->fail_read ? null : $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ);
    }

    public function update($table, $data, $where, $formats, $where_formats) {
        $this->last_error = $this->fail_update ? 'Simulated reminder write failure' : '';
        if ($this->fail_update) {
            return false;
        }
        $statement = $this->db->prepare("UPDATE {$table} SET reminder_sent_at = ? WHERE id = ?");
        $statement->execute([$data['reminder_sent_at'], $where['id']]);
        return $statement->rowCount();
    }
};

require dirname(__DIR__, 2) . '/simple-booking-system.php';
$plugin = $actions['sbs_send_booking_reminders'][0][0];
$log = tempnam(sys_get_temp_dir(), 'sbs-reminders-');
ini_set('error_log', $log);

function seed_booking(int $id, string $local_start, int $slot_id = 0, int $seat = 1): void {
    global $wpdb;
    $slot_id = $slot_id ?: $id;
    $start = new DateTimeImmutable($local_start, wp_timezone());
    $utc_start = $start->setTimezone(new DateTimeZone('UTC'));
    $statement = $wpdb->db->prepare('INSERT OR IGNORE INTO wp_sbs_slots VALUES (?, ?, ?, 2)');
    $statement->execute([$slot_id, $utc_start->format('Y-m-d H:i:s'), $utc_start->modify('+1 hour')->format('Y-m-d H:i:s')]);
    $statement = $wpdb->db->prepare('INSERT INTO wp_sbs_members (id, first_name, email, invite_disabled) VALUES (?, ?, ?, 1)');
    $statement->execute([$id, 'Member ' . $id, 'member' . $id . '@example.test']);
    $statement = $wpdb->db->prepare('INSERT INTO wp_sbs_bookings (id, slot_id, member_id, seat_number) VALUES (?, ?, ?, ?)');
    $statement->execute([$id, $slot_id, $id, $seat]);
}

try {
    seed_booking(1, '2031-01-01 23:59:59', 1, 1);
    seed_booking(2, '2031-01-01 23:59:59', 1, 2);
    seed_booking(3, '2031-01-02 00:00:00');
    seed_booking(4, '2030-12-30 09:59:59');
    seed_booking(5, '2030-12-30 10:00:00');
    seed_booking(6, '2030-12-30 10:00:01');
    seed_booking(7, '2030-12-31 12:00:00');
    seed_booking(8, '2030-12-31 12:00:00');
    seed_booking(9, '2030-12-31 12:00:00');
    seed_booking(10, '2030-12-31 12:00:00');
    $wpdb->db->exec('DELETE FROM wp_sbs_bookings WHERE id = 7');
    $wpdb->db->exec('DELETE FROM wp_sbs_slots WHERE id = 8');
    $wpdb->db->exec('DELETE FROM wp_sbs_members WHERE id = 10');
    $wpdb->db->exec("UPDATE wp_sbs_bookings SET reminder_sent_at = '2030-12-29 12:00:00' WHERE id = 9");

    $mail_results = [true, false, true];
    $plugin->send_booking_reminders();
    check(array_column($mail, 'to') === ['member6@example.test', 'member1@example.test', 'member2@example.test'], 'Only unsent, existing future bookings through local day +2 should receive reminders.');
    check(strpos($mail[1]['message'], '2031-01-01 23:59') !== false, 'Reminder must use site-local time.');
    check(strpos($mail[2]['message'], 'place 2 of 2') !== false, 'Each booked place must receive its own reminder.');
    check($mail[1]['headers'] === ['Content-Type: text/plain; charset=UTF-8'], 'Reminder must use the existing plain-text mail transport.');
    check(!$wpdb->locked, 'Successful processing must release the lock.');

    $mail = [];
    $plugin->send_booking_reminders();
    check(array_column($mail, 'to') === ['member1@example.test'], 'Only failed mail should be retried.');
    $mail = [];
    $plugin->send_booking_reminders();
    check($mail === [], 'Successful reminders must not repeat.');

    seed_booking(11, '2030-12-31 13:00:00');
    $wpdb->lock_available = false;
    $plugin->send_booking_reminders();
    check($mail === [], 'An overlapping worker must not send reminders.');
    $wpdb->lock_available = true;
    $wpdb->fail_read = true;
    $plugin->send_booking_reminders();
    check($mail === [] && !$wpdb->locked, 'Read errors must not send mail or leave the lock held.');
    $wpdb->fail_read = false;
    $mail_results = [new RuntimeException('Simulated mail hook exception')];
    try {
        $plugin->send_booking_reminders();
        throw new LogicException('Expected the mail exception to propagate.');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'Simulated mail hook exception', 'Unexpected exception.');
    }
    check(!$wpdb->locked, 'Mail exceptions must release the lock.');

    $wpdb->fail_update = true;
    $plugin->send_booking_reminders();
    $wpdb->fail_update = false;
    $mail = [];
    $plugin->send_booking_reminders();
    check(array_column($mail, 'to') === ['member11@example.test'], 'A failed state write must leave the booking retryable.');
    $errors = file_get_contents($log);
    check(strpos($errors, 'could not send reminder for booking 1') !== false, 'Mail errors must be logged.');
    check(strpos($errors, 'Simulated reminder read failure') !== false, 'Query errors must be logged.');
    check(strpos($errors, 'Simulated reminder write failure') !== false, 'State write errors must be logged.');

    $wpdb->db->exec('DELETE FROM wp_sbs_bookings');
    foreach ([
        ['2030-03-30 12:00:00', 'Europe/Amsterdam', '2030-04-01 22:00:00'],
        ['2030-10-26 12:00:00', 'Europe/Amsterdam', '2030-10-28 23:00:00'],
        ['2030-12-30 23:30:00', 'Pacific/Auckland', '2031-01-01 11:00:00'],
    ] as [$date, $timezone, $expected_before]) {
        $now = new DateTimeImmutable($date, new DateTimeZone($timezone));
        $plugin->send_booking_reminders();
        check($wpdb->parameters[0] === $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'Lower bound must be UTC now.');
        check($wpdb->parameters[1] === $expected_before, 'Calendar-day cutoff must handle DST and year boundaries.');
    }

    Simple_Booking_System::ensure_reminder_scheduled();
    $first_schedule = $scheduled;
    Simple_Booking_System::ensure_reminder_scheduled();
    check($scheduled === $first_schedule, 'Existing cron event must not be duplicated.');
    call_user_func($GLOBALS['deactivate']);
    check($scheduled === [], 'Deactivation must remove the cron event.');
    Simple_Booking_System::ensure_reminder_scheduled();
    check($scheduled['sbs_send_booking_reminders'][1] === 'sbs_every_thirty_minutes', 'Missing cron event must be restored.');
    $schedules = Simple_Booking_System::reminder_cron_schedules([]);
    check($schedules[$scheduled['sbs_send_booking_reminders'][1]]['interval'] === 1800, 'Reminder checks must run every 30 minutes.');

    echo "PASS: reminder eligibility, per-place delivery, retries, deduplication, locking, errors, timezone/DST boundaries and cron lifecycle.\n";
} finally {
    unlink($log);
}
