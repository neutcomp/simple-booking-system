<?php
/**
 * Plugin Name: Simple Booking System
 * Description: Invite members to book exclusive time slots.
 * Version: 1.5.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Simple Booking System
 * Text Domain: simple-booking-system
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Simple_Booking_System
{
    private const CAPABILITY = 'manage_simple_bookings';
    private const VERSION = '1.5.0';
    private const REMINDER_HOOK = 'sbs_send_booking_reminders';
    // Keeps a mistyped year from rendering an enormous calendar.
    private const MAX_SEASON_DAYS = 731;
    private const INVITATION_SUBJECT = 'Book your preferred time';
    private const INVITATION_BODY = "Hello [first-name],\n\nPlease choose one or more available times using your personal booking link:\n\n[invite-link]\n\nWe look forward to seeing you.";

    private string $members_table;
    private string $seasons_table;
    private string $slots_table;
    private string $bookings_table;

    public function __construct()
    {
        global $wpdb;

        $this->members_table = $wpdb->prefix . 'sbs_members';
        $this->slots_table = $wpdb->prefix . 'sbs_slots';
        $this->bookings_table = $wpdb->prefix . 'sbs_bookings';
        $this->seasons_table = $wpdb->prefix . 'sbs_seasons';

        add_action('plugins_loaded', [$this, 'load_textdomain']);
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('init', [$this, 'maybe_upgrade']);
        add_filter('cron_schedules', [self::class, 'reminder_cron_schedules']);
        add_action('init', [self::class, 'ensure_reminder_scheduled']);
        add_action(self::REMINDER_HOOK, [$this, 'send_booking_reminders']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets']);
        add_action('template_redirect', [$this, 'prevent_invite_page_caching']);
        add_shortcode('sbs_booking_calendar', [$this, 'booking_calendar_shortcode']);
        add_shortcode('sbs_booked_dates', [$this, 'booked_dates_shortcode']);

        add_action('admin_post_sbs_save_member', [$this, 'save_member']);
        add_action('admin_post_sbs_import_csv', [$this, 'import_csv']);
        add_action('admin_post_sbs_delete_member', [$this, 'delete_member']);
        add_action('admin_post_sbs_toggle_member', [$this, 'toggle_member']);
        add_action('admin_post_sbs_bulk_member_invites', [$this, 'bulk_member_invites']);
        add_action('admin_post_sbs_save_season', [$this, 'save_season']);
        add_action('admin_post_sbs_delete_season', [$this, 'delete_season']);
        add_action('admin_post_sbs_activate_season', [$this, 'activate_season']);
        add_action('admin_post_sbs_deactivate_season', [$this, 'deactivate_season']);
        add_action('admin_post_sbs_add_slot', [$this, 'add_slot']);
        add_action('admin_post_sbs_import_slots_csv', [$this, 'import_slots_csv']);
        add_action('admin_post_sbs_admin_book', [$this, 'admin_book_slot']);
        add_action('admin_post_sbs_update_slot_capacity', [$this, 'update_slot_capacity']);
        add_action('admin_post_sbs_cancel_booking', [$this, 'cancel_booking']);
        add_action('admin_post_sbs_delete_slot', [$this, 'delete_slot']);
        add_action('admin_post_sbs_send_mail', [$this, 'send_member_mail']);
        add_action('admin_post_sbs_save_email_templates', [$this, 'save_email_templates']);
        add_action('admin_post_sbs_book', [$this, 'book_slot']);
        add_action('admin_post_nopriv_sbs_book', [$this, 'book_slot']);
        add_action('admin_post_sbs_calendar', [$this, 'download_calendar']);
        add_action('admin_post_nopriv_sbs_calendar', [$this, 'download_calendar']);
    }

    public function load_textdomain(): void
    {
        load_plugin_textdomain(
            'simple-booking-system',
            false,
            dirname(plugin_basename(__FILE__)) . '/languages'
        );
    }

    public static function activate(): void
    {
        self::create_tables();

        foreach (['administrator', 'editor'] as $role_name) {
            $role = get_role($role_name);
            if ($role) {
                $role->add_cap(self::CAPABILITY);
            }
        }

        if (!get_option('sbs_invite_page_id')) {
            $page_id = wp_insert_post([
                'post_title' => __('Member booking', 'simple-booking-system'),
                'post_name' => 'member-booking',
                'post_status' => 'publish',
                'post_type' => 'page',
                'post_content' => '[sbs_booking_calendar]',
            ]);

            if (!is_wp_error($page_id)) {
                update_option('sbs_invite_page_id', (int) $page_id);
            }
        }

        if (self::migrate_schema()) {
            update_option('sbs_version', self::VERSION);
            self::ensure_reminder_scheduled();
        }
    }

    public static function reminder_cron_schedules(array $schedules): array
    {
        $schedules['sbs_every_thirty_minutes'] = [
            'interval' => 30 * MINUTE_IN_SECONDS,
            'display' => __('Every 30 minutes', 'simple-booking-system'),
        ];
        return $schedules;
    }

    public static function ensure_reminder_scheduled(): void
    {
        if (get_option('sbs_version') !== self::VERSION || wp_next_scheduled(self::REMINDER_HOOK)) {
            return;
        }

        $result = wp_schedule_event(time(), 'sbs_every_thirty_minutes', self::REMINDER_HOOK, [], true);
        if (is_wp_error($result)) {
            error_log('Simple Booking System could not schedule booking reminders: ' . $result->get_error_message());
        }
    }

    public static function deactivate(): void
    {
        $result = wp_clear_scheduled_hook(self::REMINDER_HOOK, [], true);
        if (is_wp_error($result)) {
            error_log('Simple Booking System could not clear booking reminders: ' . $result->get_error_message());
        }
    }

    public function send_booking_reminders(): void
    {
        global $wpdb;

        // A connection-scoped lock prevents overlapping workers from mailing the same bookings.
        $lock_name = 'sbs_reminders_' . md5(DB_NAME . '.' . $this->bookings_table);
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
        if ((string) $locked !== '1') {
            if ($locked === null) {
                error_log('Simple Booking System could not lock booking reminders: ' . $wpdb->last_error);
            }
            return;
        }

        try {
            $now = current_datetime();
            $utc = new DateTimeZone('UTC');
            $before = $now->setTime(0, 0)->modify('+3 days')->setTimezone($utc)->format('Y-m-d H:i:s');
            $bookings = $wpdb->get_results($wpdb->prepare(
                "SELECT b.id, b.seat_number, m.first_name, m.last_name, m.email, s.starts_at, s.ends_at, s.people_needed
                FROM {$this->bookings_table} b
                INNER JOIN {$this->members_table} m ON m.id = b.member_id
                INNER JOIN {$this->slots_table} s ON s.id = b.slot_id
                WHERE b.reminder_sent_at IS NULL AND s.starts_at > %s AND s.starts_at < %s
                ORDER BY s.starts_at ASC, b.id ASC",
                $now->setTimezone($utc)->format('Y-m-d H:i:s'),
                $before
            ));
            if ($bookings === null || $wpdb->last_error !== '') {
                error_log('Simple Booking System could not load booking reminders: ' . $wpdb->last_error);
                return;
            }

            foreach ($bookings as $booking) {
                // Recheck the start time in case processing a large queue takes a while.
                if (strtotime($booking->starts_at . ' UTC') <= time()) {
                    continue;
                }
                if (!$this->send_booking_reminder_email($booking)) {
                    error_log('Simple Booking System could not send reminder for booking ' . (int) $booking->id);
                    continue;
                }

                $updated = $wpdb->update($this->bookings_table, [
                    'reminder_sent_at' => current_time('mysql', true),
                ], ['id' => (int) $booking->id], ['%s'], ['%d']);
                if ($updated === false) {
                    error_log('Simple Booking System could not record reminder for booking ' . (int) $booking->id . ': ' . $wpdb->last_error);
                }
            }
        } finally {
            if ((string) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)) !== '1') {
                error_log('Simple Booking System could not release the booking reminder lock: ' . $wpdb->last_error);
            }
        }
    }

    public function maybe_upgrade(): void
    {
        if (get_option('sbs_version') === self::VERSION) {
            return;
        }

        self::create_tables();

        if (!self::migrate_schema()) {
            return;
        }

        update_option('sbs_version', self::VERSION);
    }

    private static function migrate_schema(): bool
    {
        return self::migrate_slot_end_times() && self::migrate_booking_capacity();
    }

    private static function migrate_slot_end_times(): bool
    {
        global $wpdb;
        $slots = $wpdb->prefix . 'sbs_slots';
        $migrated = $wpdb->query("UPDATE {$slots} SET ends_at = DATE_ADD(starts_at, INTERVAL 1 HOUR) WHERE ends_at IS NULL");
        if ($migrated === false) {
            error_log('Simple Booking System could not migrate existing slot end times: ' . $wpdb->last_error);
            return false;
        }
        return true;
    }

    private static function migrate_booking_capacity(): bool
    {
        global $wpdb;
        $bookings = $wpdb->prefix . 'sbs_bookings';
        $indexes = $wpdb->get_results("SHOW INDEX FROM {$bookings}");
        if ($indexes === null) {
            error_log('Simple Booking System could not inspect booking indexes: ' . $wpdb->last_error);
            return false;
        }

        $slot_id_exists = false;
        $slot_id_unique = false;
        $slot_seat_exists = false;
        foreach ($indexes as $index) {
            if ($index->Key_name === 'slot_id') {
                $slot_id_exists = true;
                $slot_id_unique = (int) $index->Non_unique === 0;
            } elseif ($index->Key_name === 'slot_seat') {
                $slot_seat_exists = true;
            }
        }

        if ($slot_id_unique) {
            if ($wpdb->query("ALTER TABLE {$bookings} DROP INDEX slot_id") === false) {
                error_log('Simple Booking System could not remove the single-booking index: ' . $wpdb->last_error);
                return false;
            }
            $slot_id_exists = false;
        }
        if (!$slot_id_exists && $wpdb->query("ALTER TABLE {$bookings} ADD KEY slot_id (slot_id)") === false) {
            error_log('Simple Booking System could not add the booking lookup index: ' . $wpdb->last_error);
            return false;
        }
        if (!$slot_seat_exists && $wpdb->query("ALTER TABLE {$bookings} ADD UNIQUE KEY slot_seat (slot_id, seat_number)") === false) {
            error_log('Simple Booking System could not add the unique seat index: ' . $wpdb->last_error);
            return false;
        }

        return true;
    }

    private static function create_tables(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $members = $wpdb->prefix . 'sbs_members';
        $slots = $wpdb->prefix . 'sbs_slots';
        $bookings = $wpdb->prefix . 'sbs_bookings';
        $seasons = $wpdb->prefix . 'sbs_seasons';

        dbDelta("CREATE TABLE {$seasons} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            title varchar(190) NOT NULL,
            start_date date NOT NULL,
            end_date date NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id)
        ) {$charset_collate};");

        dbDelta("CREATE TABLE {$members} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            first_name varchar(100) NOT NULL,
            last_name varchar(100) NOT NULL,
            email varchar(190) NOT NULL,
            invite_token_hash char(64) DEFAULT NULL,
            invite_token_encrypted text DEFAULT NULL,
            invite_disabled tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY email (email),
            UNIQUE KEY invite_token_hash (invite_token_hash)
        ) {$charset_collate};");

        dbDelta("CREATE TABLE {$slots} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            starts_at datetime NOT NULL,
            ends_at datetime DEFAULT NULL,
            people_needed smallint(5) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY starts_at (starts_at)
        ) {$charset_collate};");

        dbDelta("CREATE TABLE {$bookings} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slot_id bigint(20) unsigned NOT NULL,
            seat_number smallint(5) unsigned NOT NULL DEFAULT 1,
            member_id bigint(20) unsigned NOT NULL,
            booked_at datetime NOT NULL,
            reminder_sent_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY slot_id (slot_id),
            UNIQUE KEY slot_seat (slot_id, seat_number),
            KEY member_id (member_id)
        ) {$charset_collate};");
    }

    public function register_admin_menu(): void
    {
        add_menu_page(
            __('Bookings', 'simple-booking-system'),
            __('Bookings', 'simple-booking-system'),
            self::CAPABILITY,
            'simple-booking-system',
            [$this, 'render_members_page'],
            'dashicons-calendar-alt'
        );

        add_submenu_page('simple-booking-system', __('Members', 'simple-booking-system'), __('Members', 'simple-booking-system'), self::CAPABILITY, 'simple-booking-system', [$this, 'render_members_page']);
        add_submenu_page('simple-booking-system', __('Dashboard', 'simple-booking-system'), __('Dashboard', 'simple-booking-system'), self::CAPABILITY, 'sbs-dashboard', [$this, 'render_dashboard_page'], 0);
        add_submenu_page('simple-booking-system', __('Seasons', 'simple-booking-system'), __('Seasons', 'simple-booking-system'), self::CAPABILITY, 'sbs-seasons', [$this, 'render_seasons_page']);
        add_submenu_page('simple-booking-system', __('Schedule', 'simple-booking-system'), __('Schedule', 'simple-booking-system'), self::CAPABILITY, 'sbs-schedule', [$this, 'render_schedule_page']);
        add_submenu_page('simple-booking-system', __('Email members', 'simple-booking-system'), __('Email members', 'simple-booking-system'), self::CAPABILITY, 'sbs-email', [$this, 'render_email_page']);
                add_submenu_page('simple-booking-system', __('Email templates', 'simple-booking-system'), __('Email templates', 'simple-booking-system'), self::CAPABILITY, 'sbs-email-templates', [$this, 'render_email_templates_page']);
    }

    public function enqueue_admin_assets(string $hook): void
    {
        if (strpos($hook, 'simple-booking-system') === false && strpos($hook, 'sbs-dashboard') === false && strpos($hook, 'sbs-schedule') === false && strpos($hook, 'sbs-seasons') === false && strpos($hook, 'sbs-email') === false) {
            return;
        }
        wp_enqueue_style('sbs-booking', plugin_dir_url(__FILE__) . 'assets/booking.css', [], filemtime(__DIR__ . '/assets/booking.css'));
        if (strpos($hook, 'sbs-schedule') !== false) {
            wp_enqueue_script('sbs-booking', plugin_dir_url(__FILE__) . 'assets/booking.js', [], self::VERSION, true);
        }
    }

    public function enqueue_frontend_assets(): void
    {
        global $post;

        if (!$post instanceof WP_Post || (!has_shortcode($post->post_content, 'sbs_booking_calendar') && !has_shortcode($post->post_content, 'sbs_booked_dates'))) {
            return;
        }

        wp_enqueue_style('sbs-booking', plugin_dir_url(__FILE__) . 'assets/booking.css', [], filemtime(__DIR__ . '/assets/booking.css'));
        wp_enqueue_script('sbs-booking', plugin_dir_url(__FILE__) . 'assets/booking.js', [], self::VERSION, true);
    }

    public function prevent_invite_page_caching(): void
    {
        $token = sanitize_text_field(wp_unslash($_GET['invite'] ?? ''));
        if ($this->find_member_by_token($token)) {
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
            header('Referrer-Policy: no-referrer');
        }
    }

    public function render_dashboard_page(): void
    {
        $this->require_capability();
        $show_unbooked = isset($_GET['sbs_show_unbooked']) && $_GET['sbs_show_unbooked'] === '1';
        global $wpdb;
        $seasons = $this->get_seasons();
        $seasons_failed = $wpdb->last_error !== '';
        if ($seasons_failed) {
            error_log('Simple Booking System could not load dashboard seasons: ' . $wpdb->last_error);
        }
        $active_id = (int) get_option('sbs_active_season');
        $season = $this->find_season($seasons, absint($_GET['sbs_season'] ?? $active_id));
        $data = $seasons_failed ? null : $this->get_dashboard_data($show_unbooked, $season);
        $dashboard_url = admin_url('admin.php?page=sbs-dashboard');
        if (isset($_GET['sbs_season'])) {
            $dashboard_url = add_query_arg('sbs_season', absint($_GET['sbs_season']), $dashboard_url);
        }
        ?>
        <div class="wrap sbs-admin">
            <h1><?php esc_html_e('Booking dashboard', 'simple-booking-system'); ?></h1>
            <?php if ($data === null) : ?>
                <div class="notice notice-error"><p><?php esc_html_e('The dashboard could not be loaded. Please try again.', 'simple-booking-system'); ?></p></div>
            <?php else : ?>
                <p><a href="<?php echo esc_url(admin_url('admin.php?page=sbs-schedule')); ?>"><?php esc_html_e('Manage schedule', 'simple-booking-system'); ?></a></p>
                <?php if ($seasons) : ?>
                    <form class="sbs-inline-form" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                        <input type="hidden" name="page" value="sbs-dashboard">
                        <?php if ($show_unbooked) : ?>
                            <input type="hidden" name="sbs_show_unbooked" value="1">
                        <?php endif; ?>
                        <label><?php esc_html_e('Season', 'simple-booking-system'); ?>
                            <select name="sbs_season" onchange="this.form.submit()">
                                <option value="0"><?php esc_html_e('All seasons', 'simple-booking-system'); ?></option>
                                <?php foreach ($seasons as $option) : ?>
                                    <option value="<?php echo esc_attr($option->id); ?>"<?php echo $season !== null && $season->id === $option->id ? ' selected' : ''; ?>><?php echo esc_html($this->season_option_label($option, $active_id)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <noscript><button type="submit" class="button"><?php esc_html_e('Filter', 'simple-booking-system'); ?></button></noscript>
                    </form>
                <?php endif; ?>
                <div class="sbs-admin-columns">
                    <section class="sbs-panel">
                        <h2><?php esc_html_e('Open bookings', 'simple-booking-system'); ?></h2>
                        <p><?php esc_html_e('Upcoming time slots with unfilled places, shown in the site timezone.', 'simple-booking-system'); ?></p>
                        <table class="widefat striped">
                            <thead><tr><th scope="col"><?php esc_html_e('Date and time', 'simple-booking-system'); ?></th><th scope="col"><?php esc_html_e('Open places', 'simple-booking-system'); ?></th></tr></thead>
                            <tbody>
                            <?php if (!$data['open_slots']) : ?>
                                <tr><td colspan="2"><?php esc_html_e('No upcoming time slots with open places.', 'simple-booking-system'); ?></td></tr>
                            <?php else : foreach ($data['open_slots'] as $slot) : ?>
                                <tr>
                                    <td><?php echo esc_html($this->format_slot_interval($slot->starts_at, $slot->ends_at)); ?></td>
                                    <td><?php echo esc_html(sprintf(__('%1$d of %2$d', 'simple-booking-system'), $slot->open_places, $slot->people_needed)); ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </section>
                    <section class="sbs-panel">
                        <h2><?php esc_html_e('Members by booked hours', 'simple-booking-system'); ?></h2>
                        <p><?php echo $season === null
                            ? esc_html__('All past and future bookings, highest total first. Cancelled bookings are excluded.', 'simple-booking-system')
                            : esc_html__('Bookings in the selected season, highest total first. Cancelled bookings are excluded.', 'simple-booking-system'); ?></p>
                        <table class="widefat striped">
                            <thead><tr><th scope="col"><?php esc_html_e('Name', 'simple-booking-system'); ?></th><th scope="col"><?php esc_html_e('Booked hours', 'simple-booking-system'); ?></th></tr></thead>
                            <tbody>
                            <?php if (!$data['booked_members']) : ?>
                                <tr><td colspan="2"><?php echo $season === null
                                    ? esc_html__('No members have bookings yet.', 'simple-booking-system')
                                    : esc_html__('No members have bookings in this season.', 'simple-booking-system'); ?></td></tr>
                            <?php else : foreach ($data['booked_members'] as $member) : ?>
                                <tr>
                                    <td><?php echo esc_html(trim($member->first_name . ' ' . $member->last_name)); ?></td>
                                    <td><?php echo esc_html(number_format_i18n((float) $member->booked_seconds / 3600, 2)); ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </section>
                </div>
                <h2 id="sbs-unbooked-members"><?php esc_html_e('Members without bookings', 'simple-booking-system'); ?></h2>
                <?php if (!$show_unbooked) : ?>
                    <p><a href="<?php echo esc_url(add_query_arg('sbs_show_unbooked', '1', $dashboard_url) . '#sbs-unbooked-members'); ?>"><?php esc_html_e('Show members without bookings', 'simple-booking-system'); ?></a></p>
                <?php else : ?>
                    <p><a href="<?php echo esc_url($dashboard_url . '#sbs-unbooked-members'); ?>"><?php esc_html_e('Hide members without bookings', 'simple-booking-system'); ?></a></p>
                    <table class="widefat striped">
                        <thead><tr><th scope="col"><?php esc_html_e('Name', 'simple-booking-system'); ?></th></tr></thead>
                        <tbody>
                        <?php if (!$data['unbooked_members']) : ?>
                            <tr><td><?php esc_html_e('All members have bookings.', 'simple-booking-system'); ?></td></tr>
                        <?php else : foreach ($data['unbooked_members'] as $member) : ?>
                            <tr><td><?php echo esc_html(trim($member->first_name . ' ' . $member->last_name)); ?></td></tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function get_dashboard_data(bool $show_unbooked, ?object $season): ?array
    {
        global $wpdb;

        $open_filter = '';
        $booked_filter = '';
        if ($season !== null) {
            [$from, $until] = $this->season_utc_range($season);
            $open_filter = $wpdb->prepare('AND s.starts_at >= %s AND s.starts_at < %s', $from, $until);
            $booked_filter = $wpdb->prepare('WHERE s.starts_at >= %s AND s.starts_at < %s', $from, $until);
        }

        $queries = [
            'open_slots' => $wpdb->prepare(
                "SELECT s.id, s.starts_at, s.ends_at, s.people_needed,
                    s.people_needed - COUNT(b.id) AS open_places
                FROM {$this->slots_table} s
                LEFT JOIN {$this->bookings_table} b ON b.slot_id = s.id
                WHERE s.starts_at > %s {$open_filter}
                GROUP BY s.id, s.starts_at, s.ends_at, s.people_needed
                HAVING COUNT(b.id) < s.people_needed
                ORDER BY s.starts_at ASC, s.id ASC",
                current_time('mysql', true)
            ),
            'booked_members' => "SELECT m.id, m.first_name, m.last_name,
                    SUM(TIMESTAMPDIFF(SECOND, s.starts_at, s.ends_at)) AS booked_seconds
                FROM {$this->members_table} m
                INNER JOIN {$this->bookings_table} b ON b.member_id = m.id
                INNER JOIN {$this->slots_table} s ON s.id = b.slot_id
                {$booked_filter}
                GROUP BY m.id, m.first_name, m.last_name
                ORDER BY booked_seconds DESC, m.first_name ASC, m.last_name ASC, m.id ASC",
        ];
        if ($show_unbooked) {
            $queries['unbooked_members'] = "SELECT m.id, m.first_name, m.last_name
                FROM {$this->members_table} m
                WHERE NOT EXISTS (
                    SELECT 1 FROM {$this->bookings_table} b
                    INNER JOIN {$this->slots_table} s ON s.id = b.slot_id
                    WHERE b.member_id = m.id
                )
                ORDER BY m.first_name ASC, m.last_name ASC, m.id ASC";
        }

        $data = [];
        foreach ($queries as $key => $query) {
            $rows = $wpdb->get_results($query);
            if ($rows === null || $wpdb->last_error !== '') {
                error_log('Simple Booking System could not load dashboard ' . $key . ': ' . $wpdb->last_error);
                return null;
            }
            $data[$key] = $rows;
        }
        return $data;
    }

    public function render_members_page(): void
    {
        $this->require_capability();
        global $wpdb;
        $search = sanitize_text_field(wp_unslash($_GET['sbs_member_search'] ?? ''));
        $status = isset($_GET['sbs_member_status']) && is_string($_GET['sbs_member_status'])
            ? sanitize_key(wp_unslash($_GET['sbs_member_status']))
            : 'all';
        if (!in_array($status, ['all', 'active', 'inactive'], true)) {
            $status = 'all';
        }
        $conditions = [];
        $parameters = [];
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $conditions[] = "(first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name, ' ', last_name) LIKE %s)";
            array_push($parameters, $like, $like, $like);
        }
        if ($status !== 'all') {
            $conditions[] = 'invite_disabled = %d';
            $parameters[] = $status === 'active' ? 0 : 1;
        }
        $query = "SELECT * FROM {$this->members_table}";
        if ($conditions) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
            $query = $wpdb->prepare($query, ...$parameters);
        }
        $members = $wpdb->get_results($query . ' ORDER BY first_name, last_name');
        ?>
        <div class="wrap sbs-admin">
            <h1><?php esc_html_e('Members', 'simple-booking-system'); ?></h1>
            <?php $this->render_notice(); ?>
            <div class="sbs-admin-columns">
                <section class="sbs-panel">
                    <h2><?php esc_html_e('Add a member', 'simple-booking-system'); ?></h2>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="sbs_save_member">
                        <?php wp_nonce_field('sbs_save_member'); ?>
                        <p><label><?php esc_html_e('First name', 'simple-booking-system'); ?><br><input required name="first_name" type="text" class="regular-text" maxlength="100"></label></p>
                        <p><label><?php esc_html_e('Last name', 'simple-booking-system'); ?><br><input required name="last_name" type="text" class="regular-text" maxlength="100"></label></p>
                        <p><label><?php esc_html_e('Email', 'simple-booking-system'); ?><br><input required name="email" type="email" class="regular-text" maxlength="190"></label></p>
                        <?php submit_button(__('Add member', 'simple-booking-system')); ?>
                    </form>
                </section>
                <section class="sbs-panel">
                    <h2><?php esc_html_e('Import members from CSV', 'simple-booking-system'); ?></h2>
                    <p><?php esc_html_e('Use columns firstname, lastname, email. A header row is optional.', 'simple-booking-system'); ?></p>
                    <p><a class="button button-secondary" href="<?php echo esc_url(plugins_url('examples/example-members-import.csv', __FILE__)); ?>" download><?php esc_html_e('Download example CSV', 'simple-booking-system'); ?></a></p>
                    <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="sbs_import_csv">
                        <?php wp_nonce_field('sbs_import_csv'); ?>
                        <p><input required type="file" name="members_csv" accept=".csv,text/csv"></p>
                        <?php submit_button(__('Import CSV', 'simple-booking-system')); ?>
                    </form>
                </section>
                <section class="sbs-panel">
                    <h2><?php esc_html_e('Bulk invitation settings', 'simple-booking-system'); ?></h2>
                    <p><?php esc_html_e('Members with disabled invitations receive no invitation emails and their booking links do not work until invitations are enabled again.', 'simple-booking-system'); ?></p>
                    <?php foreach ([
                        'disable' => __('Disable invitations for all members', 'simple-booking-system'),
                        'enable' => __('Enable invitations for all members', 'simple-booking-system'),
                    ] as $mode => $label) : ?>
                        <form class="sbs-action-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="sbs_bulk_member_invites">
                            <input type="hidden" name="bulk_mode" value="<?php echo esc_attr($mode); ?>">
                            <?php wp_nonce_field('sbs_bulk_member_invites'); ?>
                            <button type="submit" class="button <?php echo $mode === 'disable' ? 'button-secondary' : 'button-primary'; ?>" <?php echo $mode === 'disable' ? 'onclick="return confirm(\'' . esc_attr__('Disable invitations for every member?', 'simple-booking-system') . '\')"' : ''; ?>><?php echo esc_html($label); ?></button>
                        </form>
                    <?php endforeach; ?>
                </section>
            </div>
            <h2><?php esc_html_e('Member list', 'simple-booking-system'); ?></h2>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="sbs-member-search">
                <input type="hidden" name="page" value="simple-booking-system">
                <label class="screen-reader-text" for="sbs-member-search"><?php esc_html_e('Search members by name', 'simple-booking-system'); ?></label>
                <input type="search" id="sbs-member-search" name="sbs_member_search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search by name', 'simple-booking-system'); ?>">
                <label for="sbs-member-status"><?php esc_html_e('Invitation status', 'simple-booking-system'); ?></label>
                <select id="sbs-member-status" name="sbs_member_status" onchange="this.form.submit()">
                    <option value="all" <?php selected($status, 'all'); ?>><?php esc_html_e('All members', 'simple-booking-system'); ?></option>
                    <option value="active" <?php selected($status, 'active'); ?>><?php esc_html_e('Active (invitations enabled)', 'simple-booking-system'); ?></option>
                    <option value="inactive" <?php selected($status, 'inactive'); ?>><?php esc_html_e('Inactive (invitations disabled)', 'simple-booking-system'); ?></option>
                </select>
                <button type="submit" class="button"><?php esc_html_e('Search', 'simple-booking-system'); ?></button>
                <?php if ($search !== '') : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg('sbs_member_status', $status, admin_url('admin.php?page=simple-booking-system'))); ?>"><?php esc_html_e('Clear search', 'simple-booking-system'); ?></a>
                <?php endif; ?>
            </form>
            <table class="widefat striped">
                <thead><tr><th><?php esc_html_e('Name', 'simple-booking-system'); ?></th><th><?php esc_html_e('Email', 'simple-booking-system'); ?></th><th><?php esc_html_e('Invitations', 'simple-booking-system'); ?></th><th><?php esc_html_e('Actions', 'simple-booking-system'); ?></th></tr></thead>
                <tbody>
                <?php if (!$members) : ?>
                    <tr><td colspan="4"><?php echo $status !== 'all' ? esc_html__('No members match the selected filters.', 'simple-booking-system') : ($search !== '' ? esc_html__('No members match that name.', 'simple-booking-system') : esc_html__('No members yet.', 'simple-booking-system')); ?></td></tr>
                <?php else : foreach ($members as $member) : ?>
                    <tr>
                        <td><?php echo esc_html($member->first_name . ' ' . $member->last_name); ?></td>
                        <td><?php echo esc_html($member->email); ?></td>
                        <td><?php echo $member->invite_disabled ? esc_html__('Disabled', 'simple-booking-system') : esc_html__('Enabled', 'simple-booking-system'); ?></td>
                        <td class="sbs-actions">
                            <?php $invite_token = $member->invite_disabled ? null : $this->get_or_create_invite_token($member); ?>
                            <?php if ($invite_token !== null) : ?>
                                <a class="button" href="<?php echo esc_url($this->get_invite_url($invite_token)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open booking link', 'simple-booking-system'); ?></a>
                            <?php else : ?>
                                <span class="description"><?php esc_html_e('Booking link unavailable', 'simple-booking-system'); ?></span>
                            <?php endif; ?>
                            <?php $this->admin_action_form('sbs_toggle_member', $member->id, $member->invite_disabled ? __('Enable invites', 'simple-booking-system') : __('Disable invites', 'simple-booking-system')); ?>
                            <?php $this->admin_action_form('sbs_delete_member', $member->id, __('Remove', 'simple-booking-system'), 'delete'); ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function get_seasons(): array
    {
        global $wpdb;
        return (array) $wpdb->get_results("SELECT id, title, start_date, end_date FROM {$this->seasons_table} ORDER BY start_date DESC, title ASC");
    }

    private function find_season(array $seasons, int $id): ?object
    {
        foreach ($seasons as $season) {
            if ((int) $season->id === $id) {
                return $season;
            }
        }
        return null;
    }

    private function season_option_label(object $season, int $active_id): string
    {
        $label = $season->title . ' (' . $this->format_date($season->start_date) . ' – ' . $this->format_date($season->end_date) . ')';
        return (int) $season->id === $active_id ? $label . ' — ' . __('Active', 'simple-booking-system') : $label;
    }

    // A single stored id guarantees that at most one season is active.
    private function get_active_season(): ?object
    {
        $active_id = (int) get_option('sbs_active_season');
        return $active_id ? $this->find_season($this->get_seasons(), $active_id) : null;
    }

    /** Returns the season's UTC start (inclusive) and end (exclusive). */
    private function season_utc_range(object $season): array
    {
        $utc = new DateTimeZone('UTC');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $season->start_date, wp_timezone());
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $season->end_date, wp_timezone())->modify('+1 day');
        return [
            $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            $end->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    private function is_bookable_in_active_season(string $utc_start): bool
    {
        $season = $this->get_active_season();
        if ($season === null) {
            return true;
        }
        [$from, $until] = $this->season_utc_range($season);
        return $utc_start >= $from && $utc_start < $until;
    }

    private function format_date(string $date): string
    {
        return wp_date(get_option('date_format'), DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone())->getTimestamp());
    }

    public function render_seasons_page(): void
    {
        $this->require_capability();
        $seasons = $this->get_seasons();
        $active_id = (int) get_option('sbs_active_season');
        ?>
        <div class="wrap sbs-admin">
            <h1><?php esc_html_e('Seasons', 'simple-booking-system'); ?></h1>
            <?php $this->render_notice(); ?>
            <p><?php esc_html_e('Members can only see and book time slots in the active season. Without an active season, they see all upcoming time slots.', 'simple-booking-system'); ?></p>
            <section class="sbs-panel">
                <h2><?php esc_html_e('Add a season', 'simple-booking-system'); ?></h2>
                <form class="sbs-inline-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="sbs_save_season">
                    <?php wp_nonce_field('sbs_save_season'); ?>
                    <label><?php esc_html_e('Title', 'simple-booking-system'); ?> <input required type="text" name="title" maxlength="190"></label>
                    <label><?php esc_html_e('Start date', 'simple-booking-system'); ?> <input required type="date" name="start_date"></label>
                    <label><?php esc_html_e('End date', 'simple-booking-system'); ?> <input required type="date" name="end_date"></label>
                    <?php submit_button(__('Add season', 'simple-booking-system'), 'primary', 'submit', false); ?>
                </form>
            </section>
            <h2><?php esc_html_e('Season list', 'simple-booking-system'); ?></h2>
            <table class="widefat striped">
                <thead><tr><th scope="col"><?php esc_html_e('Title', 'simple-booking-system'); ?></th><th scope="col"><?php esc_html_e('Start date', 'simple-booking-system'); ?></th>                <th scope="col"><?php esc_html_e('End date', 'simple-booking-system'); ?></th><th scope="col"><?php esc_html_e('Status', 'simple-booking-system'); ?></th><th scope="col"><?php esc_html_e('Actions', 'simple-booking-system'); ?></th></tr></thead>
                <tbody>
                <?php if (!$seasons) : ?>
                                    <tr><td colspan="5"><?php esc_html_e('No seasons yet.', 'simple-booking-system'); ?></td></tr>
                <?php else : foreach ($seasons as $season) :
                    $form_id = 'sbs-season-' . (int) $season->id;
                    ?>
                    <tr>
                        <td><input form="<?php echo esc_attr($form_id); ?>" required type="text" name="title" maxlength="190" value="<?php echo esc_attr($season->title); ?>" aria-label="<?php esc_attr_e('Title', 'simple-booking-system'); ?>"></td>
                        <td><input form="<?php echo esc_attr($form_id); ?>" required type="date" name="start_date" value="<?php echo esc_attr($season->start_date); ?>" aria-label="<?php esc_attr_e('Start date', 'simple-booking-system'); ?>"></td>
                        <td><input form="<?php echo esc_attr($form_id); ?>" required type="date" name="end_date" value="<?php echo esc_attr($season->end_date); ?>" aria-label="<?php esc_attr_e('End date', 'simple-booking-system'); ?>"></td>
                                                <td>
                                                    <?php if ((int) $season->id === $active_id) : ?>
                                                        <span class="sbs-status sbs-available"><?php esc_html_e('Active', 'simple-booking-system'); ?></span>
                                                        <?php $this->admin_action_form('sbs_deactivate_season', (int) $season->id, __('Deactivate', 'simple-booking-system')); ?>
                                                    <?php else : ?>
                                                        <?php $this->admin_action_form('sbs_activate_season', (int) $season->id, __('Set active', 'simple-booking-system')); ?>
                                                    <?php endif; ?>
                                                </td>
                        <td class="sbs-actions">
                            <form id="<?php echo esc_attr($form_id); ?>" class="sbs-action-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="sbs_save_season">
                                <input type="hidden" name="id" value="<?php echo esc_attr($season->id); ?>">
                                <?php wp_nonce_field('sbs_save_season'); ?>
                                <button type="submit" class="button"><?php esc_html_e('Save', 'simple-booking-system'); ?></button>
                            </form>
                            <a class="button" href="<?php echo esc_url(add_query_arg('sbs_season', (int) $season->id, admin_url('admin.php?page=sbs-schedule'))); ?>"><?php esc_html_e('View schedule', 'simple-booking-system'); ?></a>
                            <?php $this->admin_action_form(
                                'sbs_delete_season',
                                (int) $season->id,
                                __('Remove', 'simple-booking-system'),
                                'delete',
                                __('Remove this season? Its time slots and bookings are kept.', 'simple-booking-system')
                            ); ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function save_season(): void
    {
        $id = $this->verify_admin_action('sbs_save_season');
        $season = $this->parse_season(
            sanitize_text_field(wp_unslash($_POST['title'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['start_date'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['end_date'] ?? ''))
        );
        if ($season === null) {
            $this->redirect_admin('sbs-seasons', 'invalid_season');
        }

        global $wpdb;
        $saved = $id
            ? $wpdb->update($this->seasons_table, $season, ['id' => $id], ['%s', '%s', '%s'], ['%d'])
            : $wpdb->insert($this->seasons_table, $season + ['created_at' => current_time('mysql', true)], ['%s', '%s', '%s', '%s']);
        $this->redirect_admin('sbs-seasons', $saved === false ? 'action_failed' : 'season_saved');
    }

    public function delete_season(): void
    {
        $id = $this->verify_admin_action('sbs_delete_season');
        global $wpdb;
        $deleted = $wpdb->delete($this->seasons_table, ['id' => $id], ['%d']);
        if ($deleted && (int) get_option('sbs_active_season') === $id) {
            delete_option('sbs_active_season');
        }
        $this->redirect_admin('sbs-seasons', $deleted ? 'season_removed' : 'action_failed');
    }

    public function activate_season(): void
    {
        $id = $this->verify_admin_action('sbs_activate_season');
        global $wpdb;
        if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->seasons_table} WHERE id = %d", $id))) {
            $this->redirect_admin('sbs-seasons', 'action_failed');
        }
        update_option('sbs_active_season', $id);
        $this->redirect_admin('sbs-seasons', 'season_activated');
    }

    public function deactivate_season(): void
    {
        $id = $this->verify_admin_action('sbs_deactivate_season');
        if ((int) get_option('sbs_active_season') === $id) {
            delete_option('sbs_active_season');
        }
        $this->redirect_admin('sbs-seasons', 'season_deactivated');
    }

    private function parse_season(string $title, string $start_date, string $end_date): ?array
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $start_date, wp_timezone());
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $end_date, wp_timezone());
        if (
            $title === ''
            || !$start
            || !$end
            || $start->format('Y-m-d') !== $start_date
            || $end->format('Y-m-d') !== $end_date
            || $end < $start
            || $start->diff($end)->days >= self::MAX_SEASON_DAYS
        ) {
            return null;
        }

        return ['title' => $title, 'start_date' => $start_date, 'end_date' => $end_date];
    }

    public function render_schedule_page(): void
    {
        $this->require_capability();
        global $wpdb;
        $seasons = $this->get_seasons();
        $active_id = (int) get_option('sbs_active_season');
        $season_id = absint($_GET['sbs_season'] ?? $active_id);
        $season = $this->find_season($seasons, $season_id);

        $rows = [];
        $calendar = [];
        if ($season !== null) {
            $first_day = DateTimeImmutable::createFromFormat('!Y-m-d', $season->start_date, wp_timezone());
            $last_day = DateTimeImmutable::createFromFormat('!Y-m-d', $season->end_date, wp_timezone());
            [$from, $until] = $this->season_utc_range($season);
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT s.id AS slot_id, s.starts_at, s.ends_at, s.people_needed,
                    b.id AS booking_id, b.seat_number, b.member_id, m.first_name, m.last_name, m.email
                FROM {$this->slots_table} s
                LEFT JOIN {$this->bookings_table} b ON b.slot_id = s.id
                LEFT JOIN {$this->members_table} m ON m.id = b.member_id
                WHERE s.starts_at >= %s AND s.starts_at < %s
                ORDER BY s.starts_at ASC",
                $from,
                $until
            ));
            for ($month = $first_day->modify('first day of this month'); $month <= $last_day; $month = $month->modify('+1 month')) {
                $calendar[$month->format('Y-m')] = ['label' => wp_date('F Y', $month->getTimestamp()), 'days' => []];
            }
        }
        $members = $wpdb->get_results("SELECT id, first_name, last_name, email FROM {$this->members_table} ORDER BY first_name, last_name");
        foreach ($rows as $row) {
            $timestamp = strtotime($row->starts_at . ' UTC');
            $date = wp_date('Y-m-d', $timestamp);
            $month_key = substr($date, 0, 7);
            if (!isset($calendar[$month_key]['days'][$date][$row->slot_id])) {
                $calendar[$month_key]['days'][$date][$row->slot_id] = [
                    'slot' => $row,
                    'bookings' => [],
                ];
            }
            if ($row->booking_id) {
                $calendar[$month_key]['days'][$date][$row->slot_id]['bookings'][(int) $row->seat_number] = $row;
            }
        }
        ?>
        <div class="wrap sbs-admin">
            <h1><?php esc_html_e('Schedule', 'simple-booking-system'); ?></h1>
            <?php $this->render_notice(); ?>
            <div class="sbs-admin-columns">
                <section class="sbs-panel">
                    <h2><?php esc_html_e('Add a time slot', 'simple-booking-system'); ?></h2>
                    <form class="sbs-inline-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="sbs_add_slot">
                        <?php wp_nonce_field('sbs_add_slot'); ?>
                        <label><?php esc_html_e('Date', 'simple-booking-system'); ?> <input required type="date" name="slot_date" min="<?php echo esc_attr(wp_date('Y-m-d', time())); ?>"></label>
                        <label><?php esc_html_e('Start time', 'simple-booking-system'); ?> <input required type="time" name="start_time" step="60"></label>
                        <label><?php esc_html_e('End time', 'simple-booking-system'); ?> <input required type="time" name="end_time" step="60"></label>
                        <label><?php esc_html_e('People needed', 'simple-booking-system'); ?> <input required type="number" name="people_needed" min="1" max="100" step="1" value="1"></label>
                        <?php submit_button(__('Add slot', 'simple-booking-system'), 'primary', 'submit', false); ?>
                    </form>
                </section>
                <section class="sbs-panel">
                    <h2><?php esc_html_e('Import time slots from CSV', 'simple-booking-system'); ?></h2>
                    <p><?php esc_html_e('Use columns date, start time, end time, number of people, for example 2030-05-01,09:00,12:00,2. Dates may also be written as day-month-year. A header row starting with "date" is optional.', 'simple-booking-system'); ?></p>
                    <p><a class="button button-secondary" href="<?php echo esc_url(plugins_url('examples/example-planning-import.csv', __FILE__)); ?>" download><?php esc_html_e('Download example CSV', 'simple-booking-system'); ?></a></p>
                    <form class="sbs-inline-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="sbs_import_slots_csv">
                        <?php wp_nonce_field('sbs_import_slots_csv'); ?>
                        <input required type="file" name="slots_csv" accept=".csv,text/csv">
                        <?php submit_button(__('Import CSV', 'simple-booking-system'), 'secondary', 'submit', false); ?>
                    </form>
                </section>
            </div>
            <h2><?php esc_html_e('Calendar and bookings', 'simple-booking-system'); ?></h2>
            <?php if (!$seasons) : ?>
                <p><a href="<?php echo esc_url(admin_url('admin.php?page=sbs-seasons')); ?>"><?php esc_html_e('Add a season to view its calendar and bookings.', 'simple-booking-system'); ?></a></p>
            <?php else : ?>
                <form class="sbs-inline-form" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                    <input type="hidden" name="page" value="sbs-schedule">
                    <label><?php esc_html_e('Season', 'simple-booking-system'); ?>
                        <select required name="sbs_season">
                            <option value=""><?php esc_html_e('Select a season', 'simple-booking-system'); ?></option>
                            <?php foreach ($seasons as $option) : ?>
                                <option value="<?php echo esc_attr($option->id); ?>"<?php echo $season !== null && $season->id === $option->id ? ' selected' : ''; ?>                                ><?php echo esc_html($this->season_option_label($option, $active_id)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="button"><?php esc_html_e('Show bookings', 'simple-booking-system'); ?></button>
                </form>
            <?php endif; ?>
            <?php if ($season !== null) : ?>
            <p><span class="sbs-status is-empty"><?php esc_html_e('No bookings', 'simple-booking-system'); ?></span> <span class="sbs-status is-partial"><?php esc_html_e('Partially booked', 'simple-booking-system'); ?></span> <span class="sbs-status is-full"><?php esc_html_e('Fully booked', 'simple-booking-system'); ?></span></p>
            <?php if (!$rows) : ?>
                <p><?php esc_html_e('No time slots in this season yet. Click a date below to add one.', 'simple-booking-system'); ?></p>
            <?php endif; ?>
            <?php foreach ($calendar as $month_key => $month) :
                    $month_start = DateTimeImmutable::createFromFormat('!Y-m-d', $month_key . '-01', wp_timezone());
                    $days_in_month = (int) $month_start->format('t');
                    $first_weekday = (int) $month_start->format('N');
                    ?>
                    <section class="sbs-admin-month">
                        <h3><?php echo esc_html($month['label']); ?></h3>
                        <div class="sbs-admin-calendar-grid">
                            <?php foreach ([
                                __('Mon', 'simple-booking-system'), __('Tue', 'simple-booking-system'),
                                __('Wed', 'simple-booking-system'), __('Thu', 'simple-booking-system'),
                                __('Fri', 'simple-booking-system'), __('Sat', 'simple-booking-system'),
                                __('Sun', 'simple-booking-system'),
                            ] as $weekday) : ?>
                                <div class="sbs-calendar-weekday"><?php echo esc_html($weekday); ?></div>
                            <?php endforeach; ?>
                            <?php for ($blank = 1; $blank < $first_weekday; $blank++) : ?>
                                <div class="sbs-calendar-day is-empty" aria-hidden="true"></div>
                            <?php endfor; ?>
                            <?php for ($day_number = 1; $day_number <= $days_in_month; $day_number++) :
                                $date = sprintf('%s-%02d', $month_key, $day_number);
                                $form_id = 'sbs-add-slot-' . str_replace('-', '', $date);
                                $outside_season = $date < $season->start_date || $date > $season->end_date;
                                ?>
                                <div class="sbs-calendar-day<?php echo $outside_season ? ' is-outside-season' : ''; ?>">
                                    <?php if ($outside_season || $date < wp_date('Y-m-d', time())) : ?>
                                        <strong><?php echo esc_html((string) $day_number); ?></strong>
                                    <?php else : ?>
                                    <button
                                        type="button"
                                        class="sbs-date-add-toggle"
                                        aria-controls="<?php echo esc_attr($form_id); ?>"
                                        aria-expanded="false"
                                        aria-label="<?php echo esc_attr(sprintf(__('Add a time slot on %s', 'simple-booking-system'), $date)); ?>"
                                    ><?php echo esc_html((string) $day_number); ?> <span aria-hidden="true">+</span></button>
                                    <form id="<?php echo esc_attr($form_id); ?>" class="sbs-calendar-add-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" hidden>
                                        <input type="hidden" name="action" value="sbs_add_slot">
                                        <input type="hidden" name="slot_date" value="<?php echo esc_attr($date); ?>">
                                        <?php wp_nonce_field('sbs_add_slot'); ?>
                                        <label><?php esc_html_e('Start time', 'simple-booking-system'); ?><input required type="time" name="start_time" step="60"></label>
                                        <label><?php esc_html_e('End time', 'simple-booking-system'); ?><input required type="time" name="end_time" step="60"></label>
                                        <label><?php esc_html_e('People needed', 'simple-booking-system'); ?><input required type="number" name="people_needed" min="1" max="100" step="1" value="1"></label>
                                        <button type="submit" class="button button-primary"><?php esc_html_e('Add slot', 'simple-booking-system'); ?></button>
                                    </form>
                                    <?php endif; ?>
                                    <?php foreach ($month['days'][$date] ?? [] as $slot_data) :
                                        $slot = $slot_data['slot'];
                                        $bookings = $slot_data['bookings'];
                                        $booked_count = count($bookings);
                                        $is_full = $booked_count >= (int) $slot->people_needed;
                                        $booking_status = $booked_count === 0
                                            ? 'is-empty'
                                            : ($is_full ? 'is-full' : 'is-partial');
                                        ?>
                                        <div class="sbs-calendar-event <?php echo esc_attr($booking_status); ?>">
                                            <strong><?php echo esc_html($this->format_time_interval($slot->starts_at, $slot->ends_at)); ?></strong>
                                            <span><?php echo esc_html(sprintf(__('%1$d of %2$d places booked', 'simple-booking-system'), $booked_count, $slot->people_needed)); ?></span>
                                            <?php for ($seat = 1; $seat <= (int) $slot->people_needed; $seat++) :
                                                $booking = $bookings[$seat] ?? null;
                                                ?>
                                                <div class="sbs-seat-status <?php echo $booking ? 'is-booked' : 'is-available'; ?>">
                                                    <?php if ($booking) : ?>
                                                        <?php echo esc_html(sprintf(__('Place %1$d: booked by %2$s', 'simple-booking-system'), $seat, trim($booking->first_name . ' ' . $booking->last_name))); ?>
                                                        <span class="sbs-calendar-email"><?php echo esc_html($booking->email); ?></span>
                                                        <?php $this->admin_action_form(
                                                            'sbs_cancel_booking',
                                                            (int) $booking->booking_id,
                                                            __('Cancel booking', 'simple-booking-system'),
                                                            'delete',
                                                            __('Cancel this booking? The member will be emailed.', 'simple-booking-system')
                                                        ); ?>
                                                    <?php else : ?>
                                                        <?php echo esc_html(sprintf(__('Place %d: available', 'simple-booking-system'), $seat)); ?>
                                                        <?php if ($members && strtotime($slot->starts_at . ' UTC') > time()) : ?>
                                                            <form class="sbs-assign-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                                                <input type="hidden" name="action" value="sbs_admin_book">
                                                                <input type="hidden" name="slot_id" value="<?php echo esc_attr($slot->slot_id); ?>">
                                                                <input type="hidden" name="seat_number" value="<?php echo esc_attr($seat); ?>">
                                                                <?php wp_nonce_field('sbs_admin_book_' . $slot->slot_id . '_' . $seat); ?>
                                                                <label>
                                                                    <?php esc_html_e('Assign member', 'simple-booking-system'); ?>
                                                                    <select required name="member_id">
                                                                        <option value=""><?php esc_html_e('Select a member', 'simple-booking-system'); ?></option>
                                                                        <?php foreach ($members as $member) : ?>
                                                                            <option value="<?php echo esc_attr($member->id); ?>"><?php echo esc_html(trim($member->first_name . ' ' . $member->last_name) . ' (' . $member->email . ')'); ?></option>
                                                                        <?php endforeach; ?>
                                                                    </select>
                                                                </label>
                                                                <button type="submit" class="button"><?php esc_html_e('Assign', 'simple-booking-system'); ?></button>
                                                            </form>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endfor; ?>
                                            <form class="sbs-capacity-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                                <input type="hidden" name="action" value="sbs_update_slot_capacity">
                                                <input type="hidden" name="slot_id" value="<?php echo esc_attr($slot->slot_id); ?>">
                                                <?php wp_nonce_field('sbs_update_slot_capacity_' . $slot->slot_id); ?>
                                                <label><?php esc_html_e('People needed', 'simple-booking-system'); ?>
                                                    <input required type="number" name="people_needed" min="1" max="100" step="1" value="<?php echo esc_attr($slot->people_needed); ?>">
                                                </label>
                                                <button type="submit" class="button"><?php esc_html_e('Save places', 'simple-booking-system'); ?></button>
                                            </form>
                                            <?php $this->admin_action_form(
                                                'sbs_delete_slot',
                                                (int) $slot->slot_id,
                                                __('Remove time slot', 'simple-booking-system'),
                                                'delete',
                                                $booked_count
                                                    ? __('Remove this time slot and cancel all its bookings? Each affected member will be emailed.', 'simple-booking-system')
                                                    : __('Remove this time slot?', 'simple-booking-system')
                                            ); ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endfor; ?>
                        </div>
                    </section>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_email_page(): void
    {
        $this->require_capability();
        global $wpdb;
        $members = $wpdb->get_results("SELECT id, first_name, last_name, email FROM {$this->members_table} WHERE invite_disabled = 0 ORDER BY first_name, last_name, id");
        if ($members === null || $wpdb->last_error !== '') {
            error_log('Simple Booking System could not load email recipients: ' . $wpdb->last_error);
            echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__('The email recipients could not be loaded. Please try again.', 'simple-booking-system') . '</p></div></div>';
            return;
        }
        $selected_recipient = isset($_GET['sbs_notice'], $_GET['recipient']) && $_GET['sbs_notice'] === 'email_needs_invite' && is_string($_GET['recipient'])
            ? wp_unslash($_GET['recipient'])
            : 'all';
        $member_ids = array_map(static function ($member) { return (string) $member->id; }, $members);
        ['subject' => $subject, 'body' => $body] = $this->get_email_template('invitation');
        ?>
        <div class="wrap sbs-admin">
            <h1><?php esc_html_e('Email members', 'simple-booking-system'); ?></h1>
            <?php $this->render_notice(); ?>
            <p><?php esc_html_e('Send to all members whose invitations are enabled or select one active member. The invite link is unique to each member and can be reused to book more than one slot.', 'simple-booking-system'); ?></p>
            <section class="sbs-panel sbs-mail-panel">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="sbs_send_mail">
                    <?php wp_nonce_field('sbs_send_mail'); ?>
                    <p><label for="sbs-recipient"><strong><?php esc_html_e('Recipient', 'simple-booking-system'); ?></strong></label><br>
                        <select id="sbs-recipient" name="recipient" required>
                            <option value="all"><?php esc_html_e('All active members', 'simple-booking-system'); ?></option>
                            <?php if ($selected_recipient !== 'all' && !in_array($selected_recipient, $member_ids, true)) : ?>
                                <option value="" selected disabled><?php esc_html_e('Select an active member or all active members.', 'simple-booking-system'); ?></option>
                            <?php endif; ?>
                            <?php foreach ($members as $member) : ?>
                                <option value="<?php echo esc_attr($member->id); ?>" <?php selected($selected_recipient, (string) $member->id); ?>><?php echo esc_html(trim($member->first_name . ' ' . $member->last_name) . ' (' . $member->email . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </p>
                    <p><label for="sbs-subject"><strong><?php esc_html_e('Subject', 'simple-booking-system'); ?></strong></label><br><input id="sbs-subject" class="large-text" required maxlength="200" name="subject" value="<?php echo esc_attr($subject); ?>"></p>
                    <p><label for="sbs-body"><strong><?php esc_html_e('Message', 'simple-booking-system'); ?></strong></label><br><textarea id="sbs-body" class="large-text" rows="12" required name="body"><?php echo esc_textarea($body); ?></textarea></p>
                    <p><?php esc_html_e('Available placeholders: [invite-link], [first-name], [last-name], [full-name].', 'simple-booking-system'); ?></p>
                    <?php submit_button(__('Save message and send', 'simple-booking-system')); ?>
                </form>
            </section>
        </div>
        <?php
    }

    public function render_email_templates_page(): void
    {
        $this->require_capability();
        $booking_placeholders = '[first-name], [last-name], [full-name], [date], [place], [capacity]';
        $templates = [
            'invitation' => [__('Invitation', 'simple-booking-system'), __('Sent from the Email members page.', 'simple-booking-system'), '[invite-link], [first-name], [last-name], [full-name]'],
            'confirmation' => [__('Booking confirmation', 'simple-booking-system'), __('Sent after a booking is made. A calendar download link is added at the end if the message does not include [calendar-link].', 'simple-booking-system'), $booking_placeholders . ', [calendar-link]'],
            'cancellation' => [__('Booking cancellation', 'simple-booking-system'), __('Sent when an admin cancels a booking or removes a booked time slot.', 'simple-booking-system'), $booking_placeholders],
            'reminder' => [__('Booking reminder', 'simple-booking-system'), __('Sent automatically starting two days before a booking.', 'simple-booking-system'), $booking_placeholders],
        ];
        ?>
        <div class="wrap sbs-admin">
            <h1><?php esc_html_e('Email templates', 'simple-booking-system'); ?></h1>
            <?php $this->render_notice(); ?>
            <p><?php esc_html_e('Change the emails sent by the booking system. Leave a field empty to restore its default text.', 'simple-booking-system'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sbs_save_email_templates">
                <?php wp_nonce_field('sbs_save_email_templates'); ?>
                <?php foreach ($templates as $type => [$title, $description, $placeholders]) : ?>
                    <?php $template = $this->get_email_template($type); ?>
                    <section class="sbs-panel sbs-mail-panel">
                        <h2><?php echo esc_html($title); ?></h2>
                        <p><?php echo esc_html($description); ?></p>
                        <p><label for="sbs-<?php echo esc_attr($type); ?>-subject"><strong><?php esc_html_e('Subject', 'simple-booking-system'); ?></strong></label><br><input id="sbs-<?php echo esc_attr($type); ?>-subject" class="large-text" maxlength="200" name="templates[<?php echo esc_attr($type); ?>][subject]" value="<?php echo esc_attr($template['subject']); ?>"></p>
                        <p><label for="sbs-<?php echo esc_attr($type); ?>-body"><strong><?php esc_html_e('Message', 'simple-booking-system'); ?></strong></label><br><textarea id="sbs-<?php echo esc_attr($type); ?>-body" class="large-text" rows="10" name="templates[<?php echo esc_attr($type); ?>][body]"><?php echo esc_textarea($template['body']); ?></textarea></p>
                        <p><?php esc_html_e('Available placeholders:', 'simple-booking-system'); ?> <code><?php echo esc_html($placeholders); ?></code></p>
                    </section>
                <?php endforeach; ?>
                <?php submit_button(__('Save templates', 'simple-booking-system')); ?>
            </form>
        </div>
        <?php
    }

    public function save_email_templates(): void
    {
        $this->verify_admin_action('sbs_save_email_templates');

        foreach ($this->get_default_email_templates() as $type => $defaults) {
            foreach ($defaults as $field => $default) {
                $value = wp_unslash($_POST['templates'][$type][$field] ?? '');
                $value = $field === 'body' ? sanitize_textarea_field($value) : sanitize_text_field($value);
                // Unchanged text is not stored, so it keeps following the site language.
                if ($value === '' || str_replace(["\r\n", "\r"], "\n", $value) === $default) {
                    delete_option($this->email_option_name($type, $field));
                } else {
                    update_option($this->email_option_name($type, $field), $value);
                }
            }
        }

        $has_link = strpos($this->get_email_template('invitation')['body'], '[invite-link]') !== false;
        $this->redirect_admin('sbs-email-templates', $has_link ? 'templates_saved' : 'templates_need_invite');
    }

    private function get_default_email_templates(): array
    {
        // Reuses the translated format strings, with their arguments shown as editable placeholders.
        $tokens = ['%1$s' => '[first-name]', '%2$s' => '[date]', '%3$d' => '[place]', '%4$d' => '[capacity]', '%5$s' => '[calendar-link]'];

        return [
            'invitation' => [
                'subject' => __(self::INVITATION_SUBJECT, 'simple-booking-system'),
                'body' => __(self::INVITATION_BODY, 'simple-booking-system'),
            ],
            'confirmation' => [
                'subject' => strtr(__('Booking confirmed: %s', 'simple-booking-system'), ['%s' => '[date]']),
                'body' => strtr(__("Hello %1\$s,\n\nYour booking for %2\$s (place %3\$d of %4\$d) is confirmed.\n\nAdd this booking to your calendar:\n%5\$s\n\nThank you.", 'simple-booking-system'), $tokens),
            ],
            'cancellation' => [
                'subject' => strtr(__('Booking cancelled: %s', 'simple-booking-system'), ['%s' => '[date]']),
                'body' => strtr(__("Hello %1\$s,\n\nYour booking for %2\$s (place %3\$d of %4\$d) has been cancelled by the organizer.\n\nPlease contact us if you have any questions.", 'simple-booking-system'), $tokens),
            ],
            'reminder' => [
                'subject' => strtr(__('Booking reminder: %s', 'simple-booking-system'), ['%s' => '[date]']),
                'body' => strtr(__("Hello %1\$s,\n\nThis is a reminder of your booking for %2\$s (place %3\$d of %4\$d).\n\nThank you.", 'simple-booking-system'), $tokens),
            ],
        ];
    }

    private function email_option_name(string $type, string $field): string
    {
        // The invitation keeps the option names used since before the other templates were editable.
        return $type === 'invitation' ? 'sbs_email_' . $field : 'sbs_email_' . $type . '_' . $field;
    }

    private function get_email_template(string $type): array
    {
        $template = $this->get_default_email_templates()[$type];
        $english_invitation = ['subject' => self::INVITATION_SUBJECT, 'body' => self::INVITATION_BODY];
        foreach (array_keys($template) as $field) {
            $stored = (string) get_option($this->email_option_name($type, $field));
            $untranslated = $type === 'invitation' && str_replace(["\r\n", "\r"], "\n", trim($stored)) === $english_invitation[$field];
            if ($stored !== '' && !$untranslated) {
                $template[$field] = $stored;
            }
        }
        return $template;
    }

    public function save_member(): void
    {
        $this->verify_admin_action('sbs_save_member');
        global $wpdb;

        $first_name = sanitize_text_field(wp_unslash($_POST['first_name'] ?? ''));
        $last_name = sanitize_text_field(wp_unslash($_POST['last_name'] ?? ''));
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if ($first_name === '' || $last_name === '' || !is_email($email)) {
            $this->redirect_admin('simple-booking-system', 'invalid_member');
        }

        $result = $wpdb->insert($this->members_table, [
            'first_name' => $first_name,
            'last_name' => $last_name,
            'email' => $email,
            'created_at' => current_time('mysql', true),
        ], ['%s', '%s', '%s', '%s']);

        $this->redirect_admin('simple-booking-system', $result ? 'member_added' : 'member_exists');
    }

    public function import_csv(): void
    {
        $this->verify_admin_action('sbs_import_csv');
        if (empty($_FILES['members_csv']['tmp_name']) || !is_uploaded_file($_FILES['members_csv']['tmp_name'])) {
            $this->redirect_admin('simple-booking-system', 'csv_upload_failed');
        }

        $handle = fopen($_FILES['members_csv']['tmp_name'], 'r');
        if (!$handle) {
            $this->redirect_admin('simple-booking-system', 'csv_read_failed');
        }

        $comma_row = fgetcsv($handle, 0, ',', '"', '');
        rewind($handle);
        $semicolon_row = fgetcsv($handle, 0, ';', '"', '');
        rewind($handle);

        $delimiter = $this->csv_row_score($semicolon_row) > $this->csv_row_score($comma_row) ? ';' : ',';
        $first_row = fgetcsv($handle, 0, $delimiter, '"', '');
        if ($first_row === false) {
            fclose($handle);
            $this->redirect_admin('simple-booking-system', 'csv_empty');
        }

        $normalized = array_map(static fn($value) => strtolower(trim((string) $value)), $first_row);
        $normalized[0] = preg_replace('/^\xEF\xBB\xBF/', '', $normalized[0]);
        $has_header = in_array('email', $normalized, true)
            && (in_array('firstname', $normalized, true) || in_array('first_name', $normalized, true));

        if ($has_header) {
            $first_index = $this->header_index($normalized, ['firstname', 'first_name']);
            $last_index = $this->header_index($normalized, ['lastname', 'last_name']);
            $email_index = $this->header_index($normalized, ['email']);
        } else {
            $first_index = 0;
            $last_index = 1;
            $email_index = 2;
        }

        global $wpdb;
        $imported = 0;
        $skipped = 0;
        $pending_row = $has_header ? null : $first_row;
        while (true) {
            if ($pending_row !== null) {
                $row = $pending_row;
                $pending_row = null;
            } else {
                $row = fgetcsv($handle, 0, $delimiter, '"', '');
            }
            if ($row === false) {
                break;
            }
            if (!is_array($row) || !isset($row[$first_index], $row[$last_index], $row[$email_index])) {
                $skipped++;
                continue;
            }

            $first_name = sanitize_text_field(trim((string) $row[$first_index]));
            $last_name = sanitize_text_field(trim((string) $row[$last_index]));
            $email = sanitize_email(trim((string) $row[$email_index]));
            if ($first_name === '' || !is_email($email)) {
                $skipped++;
                continue;
            }

            $existing_id = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->members_table} WHERE email = %s", $email));
            if ($existing_id) {
                $skipped++;
                continue;
            }

            $inserted = $wpdb->insert($this->members_table, [
                'first_name' => $first_name,
                'last_name' => $last_name,
                'email' => $email,
                'created_at' => current_time('mysql', true),
            ], ['%s', '%s', '%s', '%s']);
            $inserted ? $imported++ : $skipped++;
        }
        fclose($handle);

        $this->redirect_admin('simple-booking-system', 'csv_imported', ['count' => $imported, 'skipped' => $skipped]);
    }

    public function delete_member(): void
    {
        $id = $this->verify_admin_action('sbs_delete_member');
        global $wpdb;
        $wpdb->delete($this->bookings_table, ['member_id' => $id], ['%d']);
        $deleted = $wpdb->delete($this->members_table, ['id' => $id], ['%d']);
        $this->redirect_admin('simple-booking-system', $deleted ? 'member_removed' : 'action_failed');
    }

    public function toggle_member(): void
    {
        $id = $this->verify_admin_action('sbs_toggle_member');
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->members_table} SET invite_disabled = IF(invite_disabled = 1, 0, 1) WHERE id = %d",
            $id
        ));
        $this->redirect_admin('simple-booking-system', $updated === false ? 'action_failed' : 'member_updated');
    }

    public function bulk_member_invites(): void
    {
        $this->require_capability();
        check_admin_referer('sbs_bulk_member_invites');

        $mode = sanitize_key(wp_unslash($_POST['bulk_mode'] ?? ''));
        if (!in_array($mode, ['disable', 'enable'], true)) {
            $this->redirect_admin('simple-booking-system', 'action_failed');
        }

        global $wpdb;
        $disabled = $mode === 'disable' ? 1 : 0;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->members_table} SET invite_disabled = %d",
            $disabled
        ));
        if ($updated === false) {
            $this->redirect_admin('simple-booking-system', 'action_failed');
        }

        $this->redirect_admin('simple-booking-system', $disabled ? 'all_invites_disabled' : 'all_invites_enabled');
    }

    public function add_slot(): void
    {
        $this->verify_admin_action('sbs_add_slot');
        $date_value = sanitize_text_field(wp_unslash($_POST['slot_date'] ?? ''));
        $start_time = sanitize_text_field(wp_unslash($_POST['start_time'] ?? ''));
        $end_time = sanitize_text_field(wp_unslash($_POST['end_time'] ?? ''));
        $people_needed_value = sanitize_text_field(wp_unslash($_POST['people_needed'] ?? ''));
        $slot = $this->parse_slot($date_value, $start_time, $end_time, $people_needed_value);
        if ($slot === null) {
            $this->redirect_admin('sbs-schedule', 'invalid_datetime');
        }

        $this->redirect_admin('sbs-schedule', $this->insert_slot($slot) ? 'slot_added' : 'slot_exists');
    }

    public function import_slots_csv(): void
    {
        $this->verify_admin_action('sbs_import_slots_csv');
        if (empty($_FILES['slots_csv']['tmp_name']) || !is_uploaded_file($_FILES['slots_csv']['tmp_name'])) {
            $this->redirect_admin('sbs-schedule', 'csv_upload_failed');
        }

        $handle = fopen($_FILES['slots_csv']['tmp_name'], 'r');
        if (!$handle) {
            $this->redirect_admin('sbs-schedule', 'csv_read_failed');
        }

        $result = $this->import_slot_rows($handle);
        fclose($handle);

        if ($result === null) {
            $this->redirect_admin('sbs-schedule', 'csv_empty');
        }
        $this->redirect_admin('sbs-schedule', 'slots_imported', $result);
    }

    private function import_slot_rows($handle): ?array
    {
        global $wpdb;

        $first_line = (string) fgets($handle);
        $delimiter = substr_count($first_line, ';') > substr_count($first_line, ',') ? ';' : ',';
        rewind($handle);

        $counts = ['count' => 0, 'existing' => 0, 'invalid' => 0, 'failed' => 0];
        $is_first_row = true;
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $row = array_map(static fn($value) => trim((string) $value), $row);
            if ($is_first_row) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
            }
            if (implode('', $row) === '') {
                continue;
            }
            if ($is_first_row) {
                $is_first_row = false;
                if (in_array(strtolower($row[0]), ['date', 'datum'], true)) {
                    continue;
                }
            }

            [$date, $start_time, $end_time, $people_needed] = array_pad($row, 4, '');
            // Spreadsheets often export day-month-year dates and times such as 9:00 or 09:00:00.
            if (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/', $date, $parts)) {
                $date = sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
            }
            $slot = $this->parse_slot($date, $this->normalize_csv_time($start_time), $this->normalize_csv_time($end_time), $people_needed);
            if ($slot === null) {
                $counts['invalid']++;
                continue;
            }

            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->slots_table} WHERE starts_at = %s", $slot['starts_at']))) {
                $counts['existing']++;
            } elseif ($this->insert_slot($slot)) {
                $counts['count']++;
            } else {
                error_log('Simple Booking System could not import a time slot: ' . $wpdb->last_error);
                $counts['failed']++;
            }
        }

        return $is_first_row ? null : $counts;
    }

    private function normalize_csv_time(string $time): string
    {
        return preg_match('/^(\d{1,2}):(\d{2})(?::00)?$/', $time, $parts)
            ? sprintf('%02d:%02d', $parts[1], $parts[2])
            : $time;
    }

    private function parse_slot(string $date, string $start_time, string $end_time, string $people): ?array
    {
        $people_needed = filter_var($people, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 100],
        ]);
        $start_value = $date . ' ' . $start_time;
        $end_value = $date . ' ' . $end_time;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $start_value, wp_timezone());
        $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $end_value, wp_timezone());
        if (
            !$start
            || !$end
            || $start->format('Y-m-d H:i') !== $start_value
            || $end->format('Y-m-d H:i') !== $end_value
            || $end <= $start
            || $start->getTimestamp() <= time()
            || $people_needed === false
        ) {
            return null;
        }

        return [
            'starts_at' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'ends_at' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'people_needed' => $people_needed,
        ];
    }

    private function insert_slot(array $slot): bool
    {
        global $wpdb;
        return (bool) $wpdb->insert(
            $this->slots_table,
            $slot + ['created_at' => current_time('mysql', true)],
            ['%s', '%s', '%d', '%s']
        );
    }

    public function delete_slot(): void
    {
        $id = $this->verify_admin_action('sbs_delete_slot');
        if (!$id) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        global $wpdb;
        $slot = $wpdb->get_row($wpdb->prepare(
            "SELECT id, starts_at, ends_at, people_needed FROM {$this->slots_table} WHERE id = %d",
            $id
        ));
        if (!$slot) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        $bookings = $wpdb->get_results($wpdb->prepare(
            "SELECT b.id, b.seat_number, m.first_name, m.last_name, m.email
            FROM {$this->bookings_table} b
            INNER JOIN {$this->members_table} m ON m.id = b.member_id
            WHERE b.slot_id = %d",
            $id
        ));
        if ($bookings === null || $wpdb->last_error !== '') {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE s, b
            FROM {$this->slots_table} s
            LEFT JOIN {$this->bookings_table} b ON b.slot_id = s.id
            WHERE s.id = %d",
            $id
        ));
        if ($deleted === false || $deleted === 0) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        $sent = 0;
        $failed = 0;
        foreach ($bookings as $booking) {
            $booking->starts_at = $slot->starts_at;
            $booking->ends_at = $slot->ends_at;
            $booking->people_needed = $slot->people_needed;
            if ($this->send_booking_cancellation_email($booking)) {
                $sent++;
            } else {
                $failed++;
            }
        }

        $this->redirect_admin('sbs-schedule', 'slot_removed', ['sent' => $sent, 'failed' => $failed]);
    }

    public function admin_book_slot(): void
    {
        $this->require_capability();
        $slot_id = absint($_POST['slot_id'] ?? 0);
        $seat_number = absint($_POST['seat_number'] ?? 0);
        check_admin_referer('sbs_admin_book_' . $slot_id . '_' . $seat_number);

        $member_id = absint($_POST['member_id'] ?? 0);
        if (!$slot_id || !$seat_number || !$member_id) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        global $wpdb;
        $slot = $wpdb->get_row($wpdb->prepare(
            "SELECT id, starts_at, ends_at, people_needed FROM {$this->slots_table} WHERE id = %d",
            $slot_id
        ));
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, first_name, last_name, email FROM {$this->members_table} WHERE id = %d",
            $member_id
        ));
        if (!$slot || !$member || $seat_number > (int) $slot->people_needed || strtotime($slot->starts_at . ' UTC') <= time()) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        $inserted = $wpdb->insert($this->bookings_table, [
            'slot_id' => $slot_id,
            'seat_number' => $seat_number,
            'member_id' => $member_id,
            'booked_at' => current_time('mysql', true),
        ], ['%d', '%d', '%d', '%s']);
        if (!$inserted) {
            $already_booked = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->bookings_table} WHERE slot_id = %d AND seat_number = %d",
                $slot_id,
                $seat_number
            ));
            $this->redirect_admin('sbs-schedule', $already_booked ? 'seat_unavailable' : 'action_failed');
        }

        $this->redirect_admin(
            'sbs-schedule',
            $this->send_booking_confirmation_email($member, $slot, $seat_number, (int) $wpdb->insert_id)
                ? 'admin_booking_confirmed'
                : 'admin_booking_email_failed'
        );
    }

    public function cancel_booking(): void
    {
        $id = $this->verify_admin_action('sbs_cancel_booking');
        if (!$id) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        global $wpdb;
        $booking = $wpdb->get_row($wpdb->prepare(
            "SELECT b.id, b.seat_number, m.first_name, m.last_name, m.email, s.starts_at, s.ends_at, s.people_needed
            FROM {$this->bookings_table} b
            INNER JOIN {$this->members_table} m ON m.id = b.member_id
            INNER JOIN {$this->slots_table} s ON s.id = b.slot_id
            WHERE b.id = %d",
            $id
        ));
        if (!$booking) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        $deleted = $wpdb->delete($this->bookings_table, ['id' => $id], ['%d']);
        if ($deleted !== 1) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }

        $this->redirect_admin(
            'sbs-schedule',
            $this->send_booking_cancellation_email($booking) ? 'booking_cancelled' : 'booking_cancelled_email_failed'
        );
    }

    public function update_slot_capacity(): void
    {
        $this->require_capability();
        $slot_id = absint($_POST['slot_id'] ?? 0);
        check_admin_referer('sbs_update_slot_capacity_' . $slot_id);

        $capacity = filter_var(
            sanitize_text_field(wp_unslash($_POST['people_needed'] ?? '')),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 100]]
        );
        if (!$slot_id || $capacity === false) {
            $this->redirect_admin('sbs-schedule', 'invalid_capacity');
        }

        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->slots_table} WHERE id = %d", $slot_id));
        $highest_booked_place = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(seat_number) FROM {$this->bookings_table} WHERE slot_id = %d",
            $slot_id
        ));
        if (!$exists || $highest_booked_place === false) {
            $this->redirect_admin('sbs-schedule', 'action_failed');
        }
        if ((int) $capacity < (int) $highest_booked_place) {
            $this->redirect_admin('sbs-schedule', 'capacity_too_low');
        }

        $updated = $wpdb->update(
            $this->slots_table,
            ['people_needed' => $capacity],
            ['id' => $slot_id],
            ['%d'],
            ['%d']
        );
        $this->redirect_admin('sbs-schedule', $updated === false ? 'action_failed' : 'slot_capacity_updated');
    }

    public function send_member_mail(): void
    {
        $this->verify_admin_action('sbs_send_mail');
        global $wpdb;

        $recipient = wp_unslash($_POST['recipient'] ?? '');
        $member_id = is_string($recipient) && ctype_digit($recipient)
            ? filter_var($recipient, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($recipient !== 'all' && $member_id === false) {
            $this->redirect_admin('sbs-email', 'invalid_recipient');
        }

        $subject = sanitize_text_field(wp_unslash($_POST['subject'] ?? ''));
        $body = sanitize_textarea_field(wp_unslash($_POST['body'] ?? ''));
        if ($subject === '' || $body === '' || strpos($body, '[invite-link]') === false) {
            update_option('sbs_email_subject', $subject);
            update_option('sbs_email_body', $body);
            $this->redirect_admin('sbs-email', 'email_needs_invite', ['recipient' => $recipient]);
        }
        update_option('sbs_email_subject', $subject);
        update_option('sbs_email_body', $body);

        $query = "SELECT * FROM {$this->members_table} WHERE invite_disabled = 0";
        if ($recipient !== 'all') {
            $query = $wpdb->prepare($query . ' AND id = %d', $member_id);
        }
        $members = $wpdb->get_results($query . ' ORDER BY id');
        if ($members === null || $wpdb->last_error !== '') {
            error_log('Simple Booking System could not load email recipients: ' . $wpdb->last_error);
            $this->redirect_admin('sbs-email', 'action_failed');
        }
        if ($recipient !== 'all' && !$members) {
            $this->redirect_admin('sbs-email', 'invalid_recipient');
        }
        $sent = 0;
        $failed = 0;
        foreach ($members as $member) {
            $token = $this->get_or_create_invite_token($member);
            if (!$token) {
                $failed++;
                continue;
            }
            $message = strtr($body, [
                '[invite-link]' => $this->get_invite_url($token),
                '[first-name]' => $member->first_name,
                '[last-name]' => $member->last_name,
                '[full-name]' => trim($member->first_name . ' ' . $member->last_name),
            ]);
            if (wp_mail($member->email, $subject, $message, ['Content-Type: text/plain; charset=UTF-8'])) {
                $sent++;
            } else {
                $failed++;
            }
        }

        $this->redirect_admin('sbs-email', 'email_sent', ['sent' => $sent, 'failed' => $failed]);
    }

    public function book_slot(): void
    {
        $token = sanitize_text_field(wp_unslash($_POST['invite_token'] ?? ''));
        $slot_id = absint($_POST['slot_id'] ?? 0);
        $seat_number = absint($_POST['seat_number'] ?? 0);
        $nonce = sanitize_text_field(wp_unslash($_POST['_sbs_nonce'] ?? ''));
        $member = $this->find_member_by_token($token);
        if (
            !$member
            || !$slot_id
            || !$seat_number
            || !wp_verify_nonce($nonce, 'sbs_book_' . $slot_id . '_' . $seat_number)
        ) {
            $this->redirect_invite($token, 'invalid_link');
        }

        global $wpdb;
        $slot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->slots_table} WHERE id = %d", $slot_id));
        if (!$slot || $seat_number > (int) $slot->people_needed || strtotime($slot->starts_at . ' UTC') <= time() || !$this->is_bookable_in_active_season($slot->starts_at)) {
            $this->redirect_invite($token, 'slot_unavailable');
        }

        $inserted = $wpdb->insert($this->bookings_table, [
            'slot_id' => $slot_id,
            'seat_number' => $seat_number,
            'member_id' => $member->id,
            'booked_at' => current_time('mysql', true),
        ], ['%d', '%d', '%d', '%s']);
        if (!$inserted) {
            $already_booked = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->bookings_table} WHERE slot_id = %d AND seat_number = %d",
                $slot_id,
                $seat_number
            ));
            $this->redirect_invite($token, $already_booked ? 'slot_unavailable' : 'booking_failed');
        }

        $mail_sent = $this->send_booking_confirmation_email($member, $slot, $seat_number, (int) $wpdb->insert_id);
        $this->redirect_invite($token, $mail_sent ? 'booking_confirmed' : 'booking_email_failed');
    }

    public function booking_calendar_shortcode(): string
    {
        $token = sanitize_text_field(wp_unslash($_GET['invite'] ?? ''));
        $member = $this->find_member_by_token($token);
        if (!$member) {
            return '<div class="sbs-message sbs-error">' . esc_html__('This booking link is invalid. Please use the personal link in your invitation email.', 'simple-booking-system') . '</div>';
        }
        global $wpdb;
        $season = $this->get_active_season();
        $season_filter = '';
        if ($season !== null) {
            [$from, $until] = $this->season_utc_range($season);
            $season_filter = $wpdb->prepare('AND s.starts_at >= %s AND s.starts_at < %s', $from, $until);
        }
        $rows = $wpdb->get_results(
            "SELECT s.id AS slot_id, s.starts_at, s.ends_at, s.people_needed, b.seat_number, m.first_name, m.last_name
            FROM {$this->slots_table} s
            LEFT JOIN {$this->bookings_table} b ON b.slot_id = s.id
            LEFT JOIN {$this->members_table} m ON m.id = b.member_id
            WHERE s.starts_at >= UTC_TIMESTAMP() {$season_filter}
            ORDER BY s.starts_at ASC"
        );
        if ($rows === null || $wpdb->last_error !== '') {
            error_log('Simple Booking System could not load the booking calendar: ' . $wpdb->last_error);
            return '<div class="sbs-message sbs-error">' . esc_html__('The booking calendar could not be loaded. Please try again.', 'simple-booking-system') . '</div>';
        }
        $months = [];
        $has_bookings = false;
        foreach ($rows as $row) {
            $timestamp = strtotime($row->starts_at . ' UTC');
            $month_key = wp_date('Y-m', $timestamp);
            $months[$month_key]['label'] = wp_date('F Y', $timestamp);
            if (!isset($months[$month_key]['slots'][$row->slot_id])) {
                $months[$month_key]['slots'][$row->slot_id] = [
                    'slot' => $row,
                    'booked_seats' => [],
                ];
            }
            if ($row->seat_number) {
                $months[$month_key]['slots'][$row->slot_id]['booked_seats'][(int) $row->seat_number] = $row;
                $has_bookings = true;
            }
        }
        $first_names = [];
        if ($has_bookings) {
            $members = $wpdb->get_results("SELECT first_name FROM {$this->members_table}");
            if ($members === null || $wpdb->last_error !== '') {
                error_log('Simple Booking System could not load member names for the booking calendar: ' . $wpdb->last_error);
                return '<div class="sbs-message sbs-error">' . esc_html__('The booking calendar could not be loaded. Please try again.', 'simple-booking-system') . '</div>';
            }
            $first_names = $this->count_member_first_names($members);
        }

        ob_start();
        ?>
        <div class="sbs-calendar">
            <?php $this->render_frontend_notice(); ?>
            <h2><?php echo esc_html(sprintf(__('Welcome, %s', 'simple-booking-system'), $member->first_name)); ?></h2>
                        <?php if ($season !== null) : ?>
                            <p class="sbs-season"><strong><?php echo esc_html($season->title); ?></strong> (<?php echo esc_html($this->format_date($season->start_date) . ' – ' . $this->format_date($season->end_date)); ?>)</p>
                        <?php endif; ?>
            <p><?php esc_html_e('Choose one or more available places. Each place can only be booked once.', 'simple-booking-system'); ?></p>
            <?php if (!$months) : ?>
                <p class="sbs-message"><?php esc_html_e('There are no upcoming time slots available right now.', 'simple-booking-system'); ?></p>
            <?php else : ?>
                <div class="sbs-month-nav" aria-label="<?php esc_attr_e('Calendar months', 'simple-booking-system'); ?>">
                    <button type="button" class="sbs-month-prev" aria-label="<?php esc_attr_e('Previous month', 'simple-booking-system'); ?>">&larr;</button>
                    <strong class="sbs-month-current"></strong>
                    <button type="button" class="sbs-month-next" aria-label="<?php esc_attr_e('Next month', 'simple-booking-system'); ?>">&rarr;</button>
                </div>
                <?php foreach ($months as $month_key => $month) : ?>
                    <section class="sbs-month" data-month="<?php echo esc_attr($month_key); ?>" data-label="<?php echo esc_attr($month['label']); ?>">
                        <h3><?php echo esc_html($month['label']); ?></h3>
                        <div class="sbs-slot-list">
                        <?php foreach ($month['slots'] as $slot_data) :
                            $row = $slot_data['slot'];
                            for ($seat_number = 1; $seat_number <= (int) $row->people_needed; $seat_number++) :
                                $is_booked = isset($slot_data['booked_seats'][$seat_number]);
                                ?>
                                <article class="sbs-slot-card <?php echo $is_booked ? 'is-booked' : 'is-available'; ?>">
                                    <strong><?php echo esc_html(wp_date('l j F Y', strtotime($row->starts_at . ' UTC'))); ?></strong>
                                    <span><?php echo esc_html($this->format_time_interval($row->starts_at, $row->ends_at)); ?></span>
                                    <span><?php echo esc_html(sprintf(__('Place %1$d of %2$d', 'simple-booking-system'), $seat_number, $row->people_needed)); ?></span>
                                    <?php if ($is_booked) : ?>
                                        <span class="sbs-status sbs-booked"><?php
                                            esc_html_e('Booked', 'simple-booking-system');
                                            $booked_member = $slot_data['booked_seats'][$seat_number];
                                            if ($booked_member->first_name !== null && $booked_member->first_name !== '') {
                                                echo ': ' . esc_html($this->format_member_booking_name($booked_member, $first_names));
                                            }
                                        ?></span>
                                    <?php else : ?>
                                        <span class="sbs-status sbs-available"><?php esc_html_e('Available', 'simple-booking-system'); ?></span>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                            <input type="hidden" name="action" value="sbs_book">
                                            <input type="hidden" name="invite_token" value="<?php echo esc_attr($token); ?>">
                                            <input type="hidden" name="slot_id" value="<?php echo esc_attr($row->slot_id); ?>">
                                            <input type="hidden" name="seat_number" value="<?php echo esc_attr($seat_number); ?>">
                                            <?php wp_nonce_field('sbs_book_' . $row->slot_id . '_' . $seat_number, '_sbs_nonce'); ?>
                                            <button type="submit" class="sbs-book-button"><?php esc_html_e('Book this time', 'simple-booking-system'); ?></button>
                                        </form>
                                    <?php endif; ?>
                                </article>
                            <?php endfor; ?>
                        <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public function booked_dates_shortcode(): string
    {
        global $wpdb;
        $today = current_datetime()->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.starts_at, s.ends_at, m.id AS member_id, m.first_name, m.last_name
            FROM {$this->bookings_table} b
            INNER JOIN {$this->slots_table} s ON s.id = b.slot_id
            INNER JOIN {$this->members_table} m ON m.id = b.member_id
            WHERE s.starts_at >= %s
            ORDER BY s.starts_at ASC",
            $today->format('Y-m-d H:i:s')
        ));
        if ($rows === null || $wpdb->last_error !== '') {
            error_log('Simple Booking System could not load booked dates: ' . $wpdb->last_error);
            return '<p class="sbs-message sbs-error">' . esc_html__('The booked dates could not be loaded. Please try again.', 'simple-booking-system') . '</p>';
        }
        $members = $wpdb->get_results("SELECT first_name FROM {$this->members_table}");
        if ($members === null || $wpdb->last_error !== '') {
            error_log('Simple Booking System could not load member names for booked dates: ' . $wpdb->last_error);
            return '<p class="sbs-message sbs-error">' . esc_html__('The booked dates could not be loaded. Please try again.', 'simple-booking-system') . '</p>';
        }
        $first_names = $this->count_member_first_names($members);

        ob_start();
        if (!$rows) {
            echo '<p class="sbs-booked-dates-empty">' . esc_html__('No upcoming bookings.', 'simple-booking-system') . '</p>';
        } else {
            echo '<ul class="sbs-booked-dates">';
            foreach ($rows as $row) {
                $name = $this->format_member_booking_name($row, $first_names);
                $date = wp_date('l j F Y', strtotime($row->starts_at . ' UTC'));
                $time = $this->format_time_interval($row->starts_at, $row->ends_at);
                echo '<li><time>' . esc_html($date . ', ' . $time) . '</time> — ' . esc_html($name) . '</li>';
            }
            echo '</ul>';
        }
        return (string) ob_get_clean();
    }

    private function count_member_first_names(array $members): array
    {
        $first_names = [];
        foreach ($members as $member) {
            $key = function_exists('mb_strtolower') ? mb_strtolower($member->first_name) : strtolower($member->first_name);
            $first_names[$key] = ($first_names[$key] ?? 0) + 1;
        }
        return $first_names;
    }

    private function format_member_booking_name(object $member, array $first_names): string
    {
        $key = function_exists('mb_strtolower') ? mb_strtolower($member->first_name) : strtolower($member->first_name);
        $name = $member->first_name;
        if (($first_names[$key] ?? 0) > 1 && $member->last_name !== '') {
            $initial = function_exists('mb_substr') ? mb_substr($member->last_name, 0, 1) : substr($member->last_name, 0, 1);
            $name .= ' ' . (function_exists('mb_strtoupper') ? mb_strtoupper($initial) : strtoupper($initial));
        }
        return $name;
    }

    private function find_member_by_token(string $token)
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->members_table} WHERE invite_token_hash = %s AND invite_disabled = 0",
            hash('sha256', $token)
        ));
    }

    private function get_or_create_invite_token(object $member): ?string
    {
        if (!empty($member->invite_token_hash)) {
            return $this->decrypt_invite_token((string) $member->invite_token_encrypted, (string) $member->invite_token_hash);
        }

        global $wpdb;
        $token = bin2hex(random_bytes(32));
        $encrypted = $this->encrypt_invite_token($token);
        if ($encrypted === null) {
            return null;
        }
        $updated = $wpdb->update(
            $this->members_table,
            [
                'invite_token_hash' => hash('sha256', $token),
                'invite_token_encrypted' => $encrypted,
            ],
            ['id' => $member->id, 'invite_token_hash' => null],
            ['%s', '%s'],
            ['%d', '%s']
        );
        if ($updated === false || $updated === 0) {
            $fresh = $wpdb->get_row($wpdb->prepare("SELECT invite_token_hash, invite_token_encrypted FROM {$this->members_table} WHERE id = %d", $member->id));
            if ($fresh && hash_equals((string) $fresh->invite_token_hash, hash('sha256', $token))) {
                return $token;
            }
            return $fresh ? $this->decrypt_invite_token((string) $fresh->invite_token_encrypted, (string) $fresh->invite_token_hash) : null;
        }
        return $token;
    }

    private function encrypt_invite_token(string $token): ?string
    {
        if (!function_exists('openssl_encrypt')) {
            return null;
        }

        $iv = random_bytes(16);
        $key = hash('sha256', wp_salt('auth'), true);
        $ciphertext = openssl_encrypt($token, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $ciphertext === false ? null : base64_encode($iv . $ciphertext);
    }

    private function decrypt_invite_token(string $encrypted, string $expected_hash): ?string
    {
        if ($encrypted === '' || !function_exists('openssl_decrypt')) {
            return null;
        }

        $decoded = base64_decode($encrypted, true);
        if ($decoded === false || strlen($decoded) < 17) {
            return null;
        }

        $iv = substr($decoded, 0, 16);
        $ciphertext = substr($decoded, 16);
        $key = hash('sha256', wp_salt('auth'), true);
        $token = openssl_decrypt($ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if (!is_string($token) || !hash_equals(hash('sha256', $token), $expected_hash)) {
            return null;
        }
        return $token;
    }

    private function get_invite_url(string $token): string
    {
        $page_id = absint(get_option('sbs_invite_page_id'));
        $url = $page_id ? get_permalink($page_id) : home_url('/');
        return add_query_arg('invite', rawurlencode($token), $url);
    }

    private function redirect_invite(string $token, string $notice): void
    {
        wp_safe_redirect(add_query_arg('sbs_notice', $notice, $this->get_invite_url($token)));
        exit;
    }

    private function format_datetime(string $utc_datetime): string
    {
        return wp_date(
            get_option('date_format') . ' ' . get_option('time_format'),
            strtotime($utc_datetime . ' UTC')
        );
    }

    private function format_time_interval(string $utc_start, string $utc_end): string
    {
        $start = strtotime($utc_start . ' UTC');
        $end = strtotime($utc_end . ' UTC');
        $same_day = wp_date('Y-m-d', $start) === wp_date('Y-m-d', $end);
        $end_format = $same_day
            ? get_option('time_format')
            : get_option('date_format') . ' ' . get_option('time_format');

        return wp_date(get_option('time_format'), $start) . '–' . wp_date($end_format, $end);
    }

    private function format_slot_interval(string $utc_start, string $utc_end): string
    {
        $start = strtotime($utc_start . ' UTC');
        $end = strtotime($utc_end . ' UTC');
        $same_day = wp_date('Y-m-d', $start) === wp_date('Y-m-d', $end);
        $end_format = $same_day
            ? get_option('time_format')
            : get_option('date_format') . ' ' . get_option('time_format');

        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $start)
            . '–'
            . wp_date($end_format, $end);
    }

    private function render_frontend_notice(): void
    {
        $notice = sanitize_key(wp_unslash($_GET['sbs_notice'] ?? ''));
        $messages = [
            'booking_confirmed' => [__('Your booking is confirmed. A confirmation email has been sent.', 'simple-booking-system'), 'success'],
            'booking_email_failed' => [__('Your booking is confirmed, but the confirmation email could not be sent. Please contact the organizer.', 'simple-booking-system'), 'error'],
            'slot_unavailable' => [__('That time is no longer available. Please choose another slot.', 'simple-booking-system'), 'error'],
            'invalid_link' => [__('The booking link could not be verified.', 'simple-booking-system'), 'error'],
            'booking_failed' => [__('We could not complete the booking. Please try again or contact the organizer.', 'simple-booking-system'), 'error'],
        ];
        if (isset($messages[$notice])) {
            echo '<p class="sbs-message sbs-' . esc_attr($messages[$notice][1]) . '">' . esc_html($messages[$notice][0]) . '</p>';
        }
    }

    private function render_notice(): void
    {
        $notice = sanitize_key(wp_unslash($_GET['sbs_notice'] ?? ''));
        $messages = [
            'member_added' => __('Member added.', 'simple-booking-system'),
            'member_exists' => __('That email address already exists or could not be saved.', 'simple-booking-system'),
            'member_removed' => __('Member and their bookings removed.', 'simple-booking-system'),
            'member_updated' => __('Member settings updated.', 'simple-booking-system'),
            'all_invites_disabled' => __('Invitations disabled for all members.', 'simple-booking-system'),
            'all_invites_enabled' => __('Invitations enabled for all members.', 'simple-booking-system'),
            'invalid_member' => __('Enter a first name, last name, and valid email address.', 'simple-booking-system'),
            'csv_upload_failed' => __('Choose a valid CSV file to upload.', 'simple-booking-system'),
            'csv_read_failed' => __('The uploaded CSV file could not be read.', 'simple-booking-system'),
            'csv_empty' => __('The CSV file is empty.', 'simple-booking-system'),
            'slot_added' => __('Time slot added.', 'simple-booking-system'),
            'slot_exists' => __('That date and time already exists or could not be saved.', 'simple-booking-system'),
            'slot_removed' => __('Time slot removed.', 'simple-booking-system'),
            'admin_booking_confirmed' => __('Member assigned to the time slot. A confirmation email was sent.', 'simple-booking-system'),
            'admin_booking_email_failed' => __('Member assigned to the time slot, but the confirmation email could not be sent.', 'simple-booking-system'),
            'seat_unavailable' => __('That place is no longer available. Please refresh the schedule and try again.', 'simple-booking-system'),
            'booking_cancelled' => __('Booking canceled. A cancellation email was sent.', 'simple-booking-system'),
            'booking_cancelled_email_failed' => __('Booking canceled, but the cancellation email could not be sent.', 'simple-booking-system'),
            'slot_capacity_updated' => __('The number of places for this time slot has been updated.', 'simple-booking-system'),
            'capacity_too_low' => __('Capacity cannot be lower than the highest already-booked place.', 'simple-booking-system'),
            'invalid_capacity' => __('Enter a whole number of people between 1 and 100.', 'simple-booking-system'),
            'invalid_datetime' => __('Enter a valid start and end time, and choose between 1 and 100 people. The start must be in the future and the end after the start.', 'simple-booking-system'),
            'action_failed' => __('The requested change could not be completed.', 'simple-booking-system'),
            'email_needs_invite' => __('The subject and message are required, and the message must include [invite-link].', 'simple-booking-system'),
            'invalid_recipient' => __('Select an active member or all active members.', 'simple-booking-system'),
            'templates_saved' => __('Email templates saved.', 'simple-booking-system'),
            'templates_need_invite' => __('Email templates saved, but the invitation can only be sent when its message includes [invite-link].', 'simple-booking-system'),
            'season_saved' => __('Season saved.', 'simple-booking-system'),
            'season_removed' => __('Season removed.', 'simple-booking-system'),
            'season_activated' => __('Season set as active.', 'simple-booking-system'),
            'season_deactivated' => __('Season deactivated.', 'simple-booking-system'),
            'invalid_season' => __('Enter a title and valid dates. The end date cannot be before the start date and a season can last at most two years.', 'simple-booking-system'),
        ];
        if ($notice === 'csv_imported') {
            $message = sprintf(
                __('CSV import complete: %1$d imported, %2$d skipped (invalid rows or existing email addresses).', 'simple-booking-system'),
                absint($_GET['count'] ?? 0),
                absint($_GET['skipped'] ?? 0)
            );
        } elseif ($notice === 'slots_imported') {
            $message = sprintf(
                __('CSV import complete: %1$d time slots added, %2$d already existed, %3$d invalid or past rows, %4$d could not be saved.', 'simple-booking-system'),
                absint($_GET['count'] ?? 0),
                absint($_GET['existing'] ?? 0),
                absint($_GET['invalid'] ?? 0),
                absint($_GET['failed'] ?? 0)
            );
        } elseif ($notice === 'email_sent') {
            $message = sprintf(
                __('Email results: %1$d sent, %2$d failed.', 'simple-booking-system'),
                absint($_GET['sent'] ?? 0),
                absint($_GET['failed'] ?? 0)
            );
        } elseif ($notice === 'slot_removed' && absint($_GET['sent'] ?? 0) + absint($_GET['failed'] ?? 0) > 0) {
            $message = sprintf(
                __('Time slot removed. Cancellation emails: %1$d sent, %2$d failed.', 'simple-booking-system'),
                absint($_GET['sent'] ?? 0),
                absint($_GET['failed'] ?? 0)
            );
        } else {
            $message = $messages[$notice] ?? '';
        }
        if ($message !== '') {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    }

    private function require_capability(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to manage bookings.', 'simple-booking-system'));
        }
    }

    private function verify_admin_action(string $nonce_action): int
    {
        $this->require_capability();
        check_admin_referer($nonce_action);
        return absint($_POST['id'] ?? 0);
    }

    private function admin_action_form(
        string $action,
        int $id,
        string $label,
        string $button_class = 'secondary',
        string $confirm_message = ''
    ): void
    {
        $confirmation = '';
        if ($button_class === 'delete') {
            $confirm_message = $confirm_message !== '' ? $confirm_message : __('Remove this item?', 'simple-booking-system');
            $confirmation = ' onclick="' . esc_attr('return confirm(' . wp_json_encode($confirm_message) . ')') . '"';
        }
        ?>
        <form class="sbs-action-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
            <?php wp_nonce_field($action); ?>
            <button type="submit" class="button <?php echo esc_attr($button_class); ?>"<?php echo $confirmation; ?>><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private function send_booking_cancellation_email(object $booking): bool
    {
        return $this->send_booking_email('cancellation', $booking, $booking, (int) $booking->seat_number);
    }

    private function send_booking_email(string $type, object $member, object $slot, int $seat_number, string $calendar_url = ''): bool
    {
        $last_name = $member->last_name ?? '';
        $values = [
            '[first-name]' => $member->first_name,
            '[last-name]' => $last_name,
            '[full-name]' => trim($member->first_name . ' ' . $last_name),
            '[date]' => $this->format_slot_interval($slot->starts_at, $slot->ends_at),
            '[place]' => (string) $seat_number,
            '[capacity]' => (string) (int) $slot->people_needed,
        ];
        $template = $this->get_email_template($type);
        if ($calendar_url !== '') {
            $values['[calendar-link]'] = $calendar_url;
            // Customized messages must not silently lose the calendar.
            if (strpos($template['body'], '[calendar-link]') === false) {
                $template['body'] .= "\n\n[calendar-link]";
            }
        }

        return wp_mail(
            $member->email,
            strtr($template['subject'], $values),
            strtr($template['body'], $values),
            ['Content-Type: text/plain; charset=UTF-8']
        );
    }

    private function send_booking_confirmation_email(object $member, object $slot, int $seat_number, int $booking_id): bool
    {
        $calendar_url = add_query_arg([
            'action' => 'sbs_calendar',
            'booking' => $booking_id,
            'key' => $this->calendar_key($booking_id, (int) $member->id, (int) $slot->id),
        ], admin_url('admin-post.php'));

        return $this->send_booking_email('confirmation', $member, $slot, $seat_number, $calendar_url);
    }

    private function calendar_key(int $booking_id, int $member_id, int $slot_id): string
    {
        return wp_hash('sbs_calendar|' . $booking_id . '|' . $member_id . '|' . $slot_id);
    }

    public function download_calendar(): void
    {
        global $wpdb;
        $booking_id = absint($_GET['booking'] ?? 0);
        $key = sanitize_text_field(wp_unslash($_GET['key'] ?? ''));
        $booking = $wpdb->get_row($wpdb->prepare(
            "SELECT b.member_id, b.slot_id, b.seat_number, s.starts_at, s.ends_at, s.people_needed
            FROM {$this->bookings_table} b
            INNER JOIN {$this->slots_table} s ON s.id = b.slot_id
            WHERE b.id = %d",
            $booking_id
        ));
        $calendar = null;
        if ($booking && hash_equals($this->calendar_key($booking_id, (int) $booking->member_id, (int) $booking->slot_id), $key)) {
            $calendar = $this->create_booking_calendar($booking);
        }
        if ($calendar === null) {
            wp_die(esc_html__('This calendar link is no longer valid.', 'simple-booking-system'), '', ['response' => 404]);
        }

        nocache_headers();
        header('Content-Type: text/calendar; charset=UTF-8');
        header('Content-Disposition: attachment; filename="booking.ics"');
        echo $calendar;
        exit;
    }

    private function create_booking_calendar(object $booking): ?string
    {
        $start = strtotime($booking->starts_at . ' UTC');
        $end = strtotime($booking->ends_at . ' UTC');
        if ($start === false || $end === false || $end <= $start) {
            error_log('Simple Booking System could not create a calendar file for an invalid booking time.');
            return null;
        }

        $uid = hash('sha256', $booking->member_id . ':' . $booking->slot_id . ':' . $booking->seat_number) . '@simple-booking-system';
        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Simple Booking System//Booking//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . gmdate('Ymd\THis\Z', $start),
            'DTEND:' . gmdate('Ymd\THis\Z', $end),
            'SUMMARY:Booking',
            'DESCRIPTION:' . $this->escape_icalendar_text(sprintf(
                __('Place %1$d of %2$d', 'simple-booking-system'),
                (int) $booking->seat_number,
                (int) $booking->people_needed
            )),
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    }

    private function escape_icalendar_text(string $text): string
    {
        return str_replace(
            ["\\", ";", ",", "\r\n", "\r", "\n"],
            ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"],
            $text
        );
    }

    private function send_booking_reminder_email(object $booking): bool
    {
        return $this->send_booking_email('reminder', $booking, $booking, (int) $booking->seat_number);
    }

    private function redirect_admin(string $page, string $notice, array $extra = []): void
    {
        if ($page === 'sbs-schedule') {
            // Return to the season the schedule form was submitted from.
            wp_parse_str((string) wp_parse_url((string) wp_get_referer(), PHP_URL_QUERY), $referer);
            if (!empty($referer['sbs_season'])) {
                $extra['sbs_season'] = absint($referer['sbs_season']);
            }
        }
        wp_safe_redirect(add_query_arg(array_merge(['page' => $page, 'sbs_notice' => $notice], $extra), admin_url('admin.php')));
        exit;
    }

    private function header_index(array $headers, array $candidates): int
    {
        foreach ($candidates as $candidate) {
            $index = array_search($candidate, $headers, true);
            if ($index !== false) {
                return (int) $index;
            }
        }
        return -1;
    }

    private function csv_row_score($row): int
    {
        if (!is_array($row)) {
            return PHP_INT_MIN;
        }

        $normalized = array_map(static fn($value) => strtolower(trim((string) $value)), $row);
        if (isset($normalized[0])) {
            $normalized[0] = preg_replace('/^\xEF\xBB\xBF/', '', $normalized[0]);
        }
        $has_header = in_array('email', $normalized, true)
            && (in_array('firstname', $normalized, true) || in_array('first_name', $normalized, true));
        if ($has_header) {
            return 100;
        }

        $score = count($row) >= 3 ? 1 : 0;
        if (isset($row[2]) && is_email(trim((string) $row[2]))) {
            $score += 10;
        }
        return $score;
    }
}

register_activation_hook(__FILE__, ['Simple_Booking_System', 'activate']);
register_deactivation_hook(__FILE__, ['Simple_Booking_System', 'deactivate']);
new Simple_Booking_System();
