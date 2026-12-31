<?php

// Standalone dashboard integration tests: php .github/tests/dashboard.php
define('ABSPATH', __DIR__ . '/');

$actions = [];
$menus = [];
$allowed = true;
$now = new DateTimeImmutable('2030-03-30 10:00:00', new DateTimeZone('Europe/Amsterdam'));

function add_action($hook, $callback) { $GLOBALS['actions'][$hook][] = $callback; }
function add_filter($hook, $callback) {}
function add_shortcode($tag, $callback) {}
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function add_menu_page(...$args) {}
function add_submenu_page(...$args) {
    $menus = $GLOBALS['menus'];
    $position = $args[6] ?? count($menus);
    $GLOBALS['menus'] = array_slice($menus, 0, $position, true)
        + [$args[4] => $args]
        + array_slice($menus, $position, null, true);
}
function __($message, $domain) { return $message; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html__($message, $domain) { return esc_html($message); }
function esc_html_e($message, $domain) { echo esc_html($message); }
function esc_attr($value) { return esc_html($value); }
function esc_url($url) { return esc_html($url); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($key, $value, $url) { return $url . '&' . rawurlencode($key) . '=' . rawurlencode($value); }
function wp_unslash($value) { return $value; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)); }
function wp_timezone() { return $GLOBALS['now']->getTimezone(); }
function current_datetime() { return $GLOBALS['now']; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="test">'; }
function wp_json_encode($value) { return json_encode($value); }
function submit_button($label, $type = 'primary', $name = 'submit', $wrap = true) { echo '<button type="submit">' . esc_html($label) . '</button>'; }
function current_user_can($capability) { return $GLOBALS['allowed'] && $capability === 'manage_simple_bookings'; }
function wp_die($message) { throw new RuntimeException($message); }
$options = ['date_format' => 'Y-m-d', 'time_format' => 'H:i'];
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function current_time($format, $gmt = false) {
    return $GLOBALS['now']->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function wp_date($format, $timestamp) {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($GLOBALS['now']->getTimezone())->format($format);
}
function esc_attr_e($message, $domain) { echo esc_attr($message); }
function esc_attr__($message, $domain) { return esc_attr($message); }
function selected($value, $expected) { if ($value === $expected) { echo 'selected="selected"'; } }
function plugins_url($path, $file) { return 'https://example.test/plugins/' . $path; }
function absint($value) { return abs((int) $value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function number_format_i18n($number, $decimals) { return number_format($number, $decimals, ',', '.'); }
function check($condition, $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public PDO $db;
    public array $queries = [];
    public int $fail_at = 0;

    public function __construct() {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->sqliteCreateFunction('sbs_timestampdiff', function ($start, $end) {
            return strtotime($end . ' UTC') - strtotime($start . ' UTC');
        }, 2);
        $this->db->sqliteCreateFunction('CONCAT', function (...$parts) { return implode('', $parts); }, -1);
        $this->db->exec('CREATE TABLE wp_sbs_members (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, invite_disabled INTEGER, email TEXT, invite_token_hash TEXT, invite_token_encrypted TEXT)');
        $this->db->exec('CREATE TABLE wp_sbs_slots (id INTEGER PRIMARY KEY, starts_at TEXT, ends_at TEXT, people_needed INTEGER)');
        $this->db->exec('CREATE TABLE wp_sbs_bookings (id INTEGER PRIMARY KEY, slot_id INTEGER, member_id INTEGER, seat_number INTEGER)');
        $this->db->exec('CREATE TABLE wp_sbs_seasons (id INTEGER PRIMARY KEY, title TEXT, start_date TEXT, end_date TEXT)');
    }

    public function prepare($sql, ...$args): string {
        foreach ($args as $arg) {
            $sql = preg_replace_callback('/%[sd]/', function ($match) use ($arg) {
                return $match[0] === '%d' ? (string) (int) $arg : $this->db->quote($arg);
            }, $sql, 1);
        }
        return $sql;
    }

    public function esc_like($value): string {
        return addcslashes($value, '_%\\');
    }

    public function get_row($sql) {
        return $this->db->query($sql)->fetch(PDO::FETCH_OBJ) ?: null;
    }

    public function get_results($sql) {
        $this->queries[] = $sql;
        $this->last_error = count($this->queries) === $this->fail_at ? 'Simulated dashboard read failure' : '';
        if ($this->last_error !== '') {
            return null;
        }
        // SQLite equivalent of MySQL's elapsed-seconds function; joins and aggregation run unchanged.
        $sql = str_replace('TIMESTAMPDIFF(SECOND, ', 'sbs_timestampdiff(', $sql);
        return $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ);
    }
};

require dirname(__DIR__, 2) . '/simple-booking-system.php';
$plugin = $actions['admin_menu'][0][0];
$log = tempnam(sys_get_temp_dir(), 'sbs-dashboard-');
ini_set('error_log', $log);

function dashboard(array $parameters = []): DOMXPath {
    global $plugin, $wpdb;
    $_GET = $parameters;
    $wpdb->queries = [];
    ob_start();
    try {
        $plugin->render_dashboard_page();
        $html = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $document = new DOMDocument();
    // DOMDocument's HTML4 parser does not recognize HTML5 section elements.
    $html = str_replace(['<section ', '</section>'], ['<div ', '</div>'], $html);
    $document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
    return new DOMXPath($document);
}

function schedule(array $parameters = []): DOMXPath {
    global $plugin;
    $_GET = $parameters;
    ob_start();
    try {
        $plugin->render_schedule_page();
        $html = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $document = new DOMDocument();
    $html = str_replace(['<section ', '</section>'], ['<div ', '</div>'], $html);
    $document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
    return new DOMXPath($document);
}

function members_page(array $parameters = []): DOMXPath {
    global $plugin;
    $_GET = $parameters;
    ob_start();
    try {
        $plugin->render_members_page();
        $html = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $document = new DOMDocument();
    $html = str_replace(['<section ', '</section>'], ['<div ', '</div>'], $html);
    $document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
    return new DOMXPath($document);
}

function column(DOMXPath $page, int $table, int $column): array {
    $values = [];
    foreach ($page->query('(//table)[' . $table . ']/tbody/tr/td[' . $column . ']') as $cell) {
        $values[] = trim($cell->textContent);
    }
    return $values;
}

try {
    $plugin->register_admin_menu();
    check(array_keys($menus) === ['sbs-dashboard', 'simple-booking-system', 'sbs-seasons', 'sbs-schedule', 'sbs-email', 'sbs-email-templates'], 'Dashboard must be the first submenu item, followed by Members, Seasons, Schedule, Email members and Email templates.');
    check($menus['sbs-dashboard'][3] === 'manage_simple_bookings', 'Dashboard menu must use the existing booking capability.');
    check($menus['simple-booking-system'][5][1] === 'render_members_page', 'Existing members route must be preserved.');

    $wpdb->db->exec("INSERT INTO wp_sbs_members (id, first_name, last_name, invite_disabled, email) VALUES
        (1, 'Alex', 'Runner', 0, 'alex@example.test'), (2, 'Bea', '<script>alert(1)</script>', 0, 'bea@example.test'),
        (3, 'Chris', 'Nobody', 1, 'chris@example.test'), (4, 'Dana', 'Cancelled', 0, 'dana@example.test'),
        (5, 'Erin', 'Gone', 0, 'erin@example.test'), (6, 'Alex', 'Runner', 0, 'alex2@example.test'), (7, 'Zero', 'Start', 0, 'zero@example.test')");
    $wpdb->db->exec("UPDATE wp_sbs_members SET invite_token_hash = 'test', invite_token_encrypted = ''");
    $page = members_page();
    check(count(column($page, 1, 1)) === 7, 'All members must be shown by default.');
    check($page->query('//select[@name="sbs_member_status"]/option[@value="all" and @selected]')->length === 1, 'The all-members filter must be selected by default.');
    $page = members_page(['sbs_member_status' => 'inactive']);
    check(column($page, 1, 1) === ['Chris Nobody'], 'The inactive filter must show only members with disabled invitations.');
    check($page->query('//option[@value="inactive" and @selected]')->length === 1, 'The selected status must persist.');
    $page = members_page(['sbs_member_status' => 'active']);
    check(count(column($page, 1, 1)) === 6 && !in_array('Chris Nobody', column($page, 1, 1), true), 'The active filter must exclude members with disabled invitations.');
    $page = members_page(['sbs_member_status' => 'active', 'sbs_member_search' => 'Runner']);
    check(column($page, 1, 1) === ['Alex Runner', 'Alex Runner'], 'Name search must combine with the active filter.');
    check($page->query('//a[contains(@href, "sbs_member_status=active") and text()="Clear search"]')->length === 1, 'Clearing search must preserve the status filter.');
    $page = members_page(['sbs_member_status' => 'active', 'sbs_member_search' => 'Chris']);
    check(column($page, 1, 1) === ['No members match the selected filters.'], 'A first-name match must not bypass the status filter.');
    $page = members_page(['sbs_member_status' => 'inactive', 'sbs_member_search' => 'Runner']);
    check(column($page, 1, 1) === ['No members match the selected filters.'], 'An empty filtered list must explain the result.');
    $page = members_page(['sbs_member_status' => 'invalid']);
    check(count(column($page, 1, 1)) === 7, 'Unknown status values must leave the list unfiltered.');
    $page = members_page(['sbs_member_status' => ['active']]);
    check(count(column($page, 1, 1)) === 7, 'Non-string status values must leave the list unfiltered.');
    $wpdb->db->exec("INSERT INTO wp_sbs_slots VALUES
        (1, '2030-03-30 12:00:00', '2030-03-30 13:30:00', 3),
        (2, '2030-03-31 00:30:00', '2030-03-31 02:30:00', 2),
        (3, '2030-03-30 14:00:00', '2030-03-30 14:45:00', 2),
        (4, '2030-03-29 12:00:00', '2030-03-29 12:30:00', 2),
        (5, '2030-03-30 09:00:00', '2030-03-30 11:00:00', 2),
        (6, '2030-04-01 10:00:00', '2030-04-01 11:00:00', 4),
        (7, '2030-04-02 10:00:00', '2030-04-02 11:00:00', 1)");
    $wpdb->db->exec('INSERT INTO wp_sbs_bookings VALUES
        (1, 1, 1, 1), (2, 1, 1, 2), (3, 4, 1, 1), (4, 2, 2, 1),
        (5, 3, 2, 1), (6, 3, 6, 2), (7, 5, 7, 1), (8, 6, 4, 1), (9, 7, 5, 1)');
    $wpdb->db->exec('DELETE FROM wp_sbs_bookings WHERE id = 8');
    $wpdb->db->exec('DELETE FROM wp_sbs_slots WHERE id = 7');

    $wpdb->db->exec("INSERT INTO wp_sbs_seasons VALUES (1, 'Spring', '2030-03-30', '2030-04-01'), (2, 'One day', '2030-03-31', '2030-03-31')");
    $events = '//div[contains(concat(" ", normalize-space(@class), " "), " sbs-calendar-event ")]';
    $months = '//div[@class="sbs-admin-month"]';
    $page = schedule();
    check($page->query($events)->length === 0 && $page->query($months)->length === 0, 'No calendar or bookings may show before a season is selected.');
    check($page->query('//select[@name="sbs_season"]/option')->length === 3, 'Every season must be selectable.');

    $page = schedule(['sbs_season' => '2']);
    check($page->query($events)->length === 1 && $page->query($months)->length === 1, 'Only slots on the season days (site timezone) may show.');
    check($page->query('//div[@class="sbs-calendar-day is-outside-season"]')->length === 30, 'Days outside the season must be marked.');

    $parse_season = new ReflectionMethod($plugin, 'parse_season');
    $parse_season->setAccessible(true);
    check($parse_season->invoke($plugin, 'Summer', '2030-06-01', '2030-06-01') !== null, 'A one-day season is valid.');
    foreach ([['', '2030-06-01', '2030-06-02'], ['x', '2030-06-02', '2030-06-01'], ['x', '2030-02-30', '2030-06-01'], ['x', '2030-01-01', '2230-01-01']] as $invalid) {
        check($parse_season->invoke($plugin, ...$invalid) === null, 'Invalid season must be rejected: ' . implode(',', $invalid));
    }

    $page = schedule(['sbs_season' => '1']);
    check($page->query($months)->length === 2, 'The calendar must span every month of the season.');
    foreach (['is-empty' => 'No bookings', 'is-partial' => 'Partially booked', 'is-full' => 'Fully booked'] as $class => $label) {
        check($page->query('//span[@class="sbs-status ' . $class . '" and text()="' . $label . '"]')->length === 1, 'Admin legend must explain the ' . $label . ' colour.');
    }
    $empty_event = $page->query('//div[contains(concat(" ", normalize-space(@class), " "), " sbs-calendar-event ") and .//span[contains(text(), "0 of 4 places booked")]]')->item(0);
    $partial_event = $page->query('//div[contains(concat(" ", normalize-space(@class), " "), " sbs-calendar-event ") and .//span[contains(text(), "1 of 2 places booked")]]')->item(0);
    $full_event = $page->query('//div[contains(concat(" ", normalize-space(@class), " "), " sbs-calendar-event ") and .//span[contains(text(), "2 of 2 places booked")]]')->item(0);
    check($empty_event !== null && strpos($empty_event->getAttribute('class'), 'is-empty') !== false, 'Admin slots with no bookings must have the empty status.');
    check($partial_event !== null && strpos($partial_event->getAttribute('class'), 'is-partial') !== false, 'Partially booked admin slots must have the partial status.');
    check($full_event !== null && strpos($full_event->getAttribute('class'), 'is-full') !== false, 'Fully booked admin slots must have the full status.');

    $page = dashboard();
    check(count($wpdb->queries) === 3, 'Hidden no-bookings list must not be queried.');
    check(column($page, 1, 2) === ['1 of 3', '1 of 2', '4 of 4'], 'Open slots must be future-only, chronological, and exclude full slots.');
    check(column($page, 1, 1) === ['2030-03-30 13:00–14:30', '2030-03-31 01:30–04:30', '2030-04-01 12:00–13:00'], 'Open slot intervals must use the site timezone, including DST.');
    check(column($page, 2, 1) === ['Alex Runner', 'Bea <script>alert(1)</script>', 'Zero Start', 'Alex Runner'], 'Members must be ranked by duration and members sharing a name must stay separate.');
    check(column($page, 2, 2) === ['3,50', '2,75', '2,00', '0,75'], 'Hours must include past and future bookings, fractional durations, each place, and elapsed DST time.');
    check($page->query('//script')->length === 0, 'Member names must be HTML-escaped.');
    check($page->query('//table')->length === 2, 'No-bookings list must not be rendered by default.');
    $show_link = $page->query('//a[contains(@href, "sbs_show_unbooked=1")]')->item(0);
    check($show_link !== null && strpos($show_link->getAttribute('href'), '#sbs-unbooked-members') !== false, 'Show link must load and target the no-bookings list.');

    $page = dashboard(['sbs_show_unbooked' => '1']);
    check(count($wpdb->queries) === 4, 'Expanded list must be loaded on request.');
    check(column($page, 3, 1) === ['Chris Nobody', 'Dana Cancelled', 'Erin Gone'], 'Unbooked members must include disabled invites, cancellations and deleted slots, alphabetically.');
    check($page->query('//a[text()="Hide members without bookings" and not(contains(@href, "sbs_show_unbooked"))]')->length === 1, 'Hide link must return to the collapsed dashboard.');

    $allowed = false;
    try {
        dashboard(['sbs_show_unbooked' => '1']);
        throw new LogicException('Expected permission denial.');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'You do not have permission to manage bookings.', 'Unexpected permission error.');
    }
    check($wpdb->queries === [], 'Unauthorized requests must not query dashboard data.');
    $allowed = true;

    foreach ([1, 2, 3, 4] as $fail_at) {
        $wpdb->fail_at = $fail_at;
        $page = dashboard(['sbs_show_unbooked' => '1']);
        check($page->query('//div[contains(@class, "notice-error")]')->length === 1, 'Every query error must show a failure notice.');
        check($page->query('//table')->length === 0, 'Query errors must not show empty or partial success-shaped data.');
    }
    check(substr_count(file_get_contents($log), 'Simulated dashboard read failure') === 4, 'Every query failure must be logged.');
    $wpdb->fail_at = 0;

    $wpdb->db->exec('DELETE FROM wp_sbs_bookings');
    $page = dashboard(['sbs_show_unbooked' => '1']);
    check(column($page, 2, 1) === ['No members have bookings yet.'], 'Empty booking rankings need an explicit empty state.');
    $wpdb->db->exec('DELETE FROM wp_sbs_slots; DELETE FROM wp_sbs_members');
    $page = dashboard(['sbs_show_unbooked' => '1']);
    check(column($page, 1, 1) === ['No upcoming time slots with open places.'], 'Empty schedules need an explicit empty state.');
    check(column($page, 3, 1) === ['All members have bookings.'], 'Empty no-bookings list needs an explicit empty state.');

    $token = str_repeat('a', 64);
    $wpdb->db->exec("INSERT INTO wp_sbs_members (id, first_name, last_name, invite_disabled, invite_token_hash) VALUES (1, 'Alice', 'Adams', 1, '" . hash('sha256', $token) . "')");
    $find_member = new ReflectionMethod($plugin, 'find_member_by_token');
    $find_member->setAccessible(true);
    check($find_member->invoke($plugin, $token) === null, 'A booking link must not work while invitations are disabled.');
    $wpdb->db->exec('UPDATE wp_sbs_members SET invite_disabled = 0');
    check($find_member->invoke($plugin, $token) !== null, 'The same booking link must work once invitations are enabled.');

    $wpdb->db->sqliteCreateFunction('UTC_TIMESTAMP', function () { return current_time('mysql', true); }, 0);
    $wpdb->db->exec("INSERT INTO wp_sbs_slots VALUES
        (1, '2030-04-10 10:00:00', '2030-04-10 11:00:00', 1), (2, '2030-05-10 10:00:00', '2030-05-10 11:00:00', 1)");
    $wpdb->db->exec("INSERT INTO wp_sbs_seasons VALUES (3, 'May season', '2030-05-01', '2030-05-31')");
    $bookable = new ReflectionMethod($plugin, 'is_bookable_in_active_season');
    $bookable->setAccessible(true);
    $member_page = function () use ($plugin, $token) {
        $_GET = ['invite' => $token];
        return $plugin->booking_calendar_shortcode();
    };

    $html = $member_page();
    check(substr_count($html, '<article') === 2 && $bookable->invoke($plugin, '2030-04-10 10:00:00'), 'Without an active season every upcoming slot is bookable.');
    $options['sbs_active_season'] = 3;
    $html = $member_page();
    check(substr_count($html, '<article') === 1 && strpos($html, 'May season') !== false, 'Members must only see the active season.');
    check(!$bookable->invoke($plugin, '2030-04-10 10:00:00') && $bookable->invoke($plugin, '2030-05-10 10:00:00'), 'Booking must be limited to the active season.');
    check(schedule()->query('//div[@class="sbs-admin-month"]')->length === 1, 'The schedule must open on the active season.');

    $wpdb->db->exec('INSERT INTO wp_sbs_bookings VALUES (20, 1, 1, 1), (21, 2, 1, 1), (22, 2, 1, 2)');
    $wpdb->db->exec('UPDATE wp_sbs_slots SET people_needed = 3');
    $wpdb->db->exec("INSERT INTO wp_sbs_members (id, first_name, last_name, invite_disabled) VALUES
        (2, 'alice', 'Brown', 1), (3, 'Eve <script>', 'Example', 0)");
    $wpdb->db->exec('UPDATE wp_sbs_bookings SET member_id = 3 WHERE id = 22');
    $html = $member_page();
    preg_match_all('/<article\b.*?<\/article>/s', $html, $cards);
    check(strpos($cards[0][0], 'Place 1 of 3') !== false && strpos($cards[0][0], 'Booked: Alice A') !== false, 'The first place must show the correct name and disambiguate against disabled members.');
    check(strpos($cards[0][1], 'Place 2 of 3') !== false && strpos($cards[0][1], 'Booked: Eve &lt;script&gt;') !== false && strpos($html, 'Eve <script>') === false, 'The second place must show the correct escaped name.');
    check(substr_count($html, 'sbs-book-button') === 1, 'Available places must remain bookable.');
    $booked_html = $plugin->booked_dates_shortcode();
    check(strpos($booked_html, 'Alice A') !== false && strpos($booked_html, 'Eve &lt;script&gt;') !== false, 'The booked-dates list must retain its name formatting and escaping.');
    $wpdb->db->exec('DELETE FROM wp_sbs_bookings WHERE id = 22');
    $html = $member_page();
    check(strpos($html, 'Eve &lt;script&gt;') === false && substr_count($html, 'sbs-book-button') === 2, 'Cancelling a booking must remove its name and free its place.');
    $wpdb->db->exec('INSERT INTO wp_sbs_bookings VALUES (22, 2, 1, 2)');
    foreach ([2, 3] as $failed_query) {
        $wpdb->queries = [];
        $wpdb->fail_at = $failed_query;
        $html = $member_page();
        check(strpos($html, 'The booking calendar could not be loaded.') !== false && strpos($html, '<article') === false, 'Calendar query failures must show an error instead of partial data.');
    }
    $wpdb->fail_at = 0;
    $wpdb->queries = [];
    $page = dashboard();
    check(column($page, 1, 2) === ['1 of 3'] && column($page, 2, 2) === ['2,00'], 'The dashboard must default to the active season.');
    $page = dashboard(['sbs_season' => '0']);
    check(column($page, 1, 2) === ['2 of 3', '1 of 3'] && column($page, 2, 2) === ['3,00'], 'All seasons must remain selectable.');
    $wpdb->db->exec("INSERT INTO wp_sbs_seasons VALUES (4, 'April season', '2030-04-01', '2030-04-30')");
    $page = dashboard(['sbs_season' => '4']);
    check(column($page, 1, 2) === ['2 of 3'] && column($page, 2, 2) === ['1,00'], 'The selected season must filter both dashboard tables.');
    check($page->query('//a[contains(@href, "sbs_season=4") and contains(@href, "sbs_show_unbooked=1")]')->length === 1, 'Dashboard links must keep the selected season.');

    echo "PASS: dashboard availability, ranked hours, timezone/DST, lazy member list, escaping, capability checks, errors, empty states and disabled booking links.\n";
} finally {
    unlink($log);
}
