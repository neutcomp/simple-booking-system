# Simple Booking System

A WordPress plugin for managing members, sending individual booking invitations, and scheduling exclusive time slots.

## Setup

1. Upload this directory to `wp-content/plugins/simple-booking-system` and activate **Simple Booking System**.
2. Activation creates the member, slot, and booking tables, adds the **Bookings** capability to the Administrator and Editor roles (shown as “Redacteur” on Dutch WordPress sites), and creates a **Member booking** page containing the booking calendar.
3. Use **Bookings → Members** to add or search members, or import a CSV with `firstname,lastname,email` columns. Filter the list by invitation status to show all, active (invitations enabled), or inactive (invitations disabled) members; the filter can be combined with name search. Click **Download example CSV** in the import panel for a sample file. Commas and semicolons are detected automatically; the header row is optional and a last name may be blank. Rows with an email address already in the member list are skipped without changing that member. The bulk controls disable or enable invitations for all members, regardless of the list filter. While a member's invitations are disabled, their booking link does not work; enabling them makes the same link work again.
4. Use **Bookings → Seasons** to add a season with a title, start date and end date (inclusive, at most two years), or to edit or remove one. On **Bookings → Schedule**, choose a season to see its calendar and bookings; the calendar covers the months from the start date to the end date, with days outside the season greyed out. Time slots belong to a season by their date, so slots outside every season are not shown on the schedule. Removing a season keeps its time slots and bookings. Use **Set active** to make one season active; activating another replaces it. The Schedule opens on the active season, and the member booking page shows its title and only lets members see and book upcoming slots within it. Without an active season, members see all upcoming slots. Admins can still assign members in any season, and `[sbs_booked_dates]` is not limited by season.
5. Use **Bookings → Schedule** to select one date, start/end times, and the number of people needed (1–100) in the WordPress site timezone. Click a date in the calendar to add a slot directly on that date. Each person has a separately bookable place; slots default to one place and cannot cross into another day. Change a slot's capacity from its calendar entry. Admins can assign a member to any available future place; the member receives the same booking confirmation email as when booking through their invitation link. Admins can cancel individual bookings or remove a time slot; removing a booked slot also cancels its bookings and emails the affected members. Existing slots are migrated with a one-hour duration and one place. To add many slots at once, use **Import time slots from CSV** with the columns `date,start time,end time,number of people`, for example `2030-05-01,09:00,12:00,2`; click **Download example CSV** in the import panel for a sample file. Dates are accepted as year-month-day or day-month-year, commas and semicolons are detected automatically, and a header row whose first column is `date` or `datum` is optional. Rows starting at the same date and time as an existing slot are skipped without changing it; invalid rows are skipped and counted. Time slots cannot be created in the past: the start must be later than the current time, both in the forms and in the CSV import.
6. Send invitations from **Bookings → Email members** to all members with invitations enabled (the default), or select one active member from the recipient list.
7. Use **Bookings → Email templates** to change the subject and message of the invitation, booking confirmation, cancellation and reminder emails. The page lists the placeholders each email supports, such as `[first-name]`, `[date]` and `[invite-link]` (required in the invitation). Leave a field empty to restore its default text. The invitation template is shared with **Email members**. Customized text is sent as written and is not translated.

The plugin interface and default email text are translated into Dutch for WordPress sites using the `nl_NL` locale.

Booking confirmations contain a private link that downloads the booking's calendar `.ics` file, so no attachment support is needed (MailPoet's sending method [omits attachments](https://kb.mailpoet.com/article/292-choose-how-to-send-your-wordpress-websites-emails#attachments)). Place the link with `[calendar-link]` in the confirmation template; otherwise it is added at the end. The link stops working when the booking is cancelled or the WordPress authentication salts change.

Each member receives a stable, individual invitation link. The token is stored as a hash for validation and encrypted for re-sending; changing the WordPress authentication salts will prevent the plugin from decrypting existing tokens for future mail-outs. Previously issued links continue to validate unless the member record is removed. Serve the site over HTTPS because an invitation URL is a private bearer link.

## Admin dashboard

Open **Bookings → Dashboard** to view the sections below. The season selector defaults to the active season (or **All seasons** when none is active) and limits open bookings and booked hours to slots within the selected season. The list of members without bookings always covers all seasons.

- **Open bookings:** future time slots with at least one unfilled place, ordered by start time. Each row shows the date/time in the WordPress site timezone and the number of open places out of the slot's capacity.
- **Members by booked hours:** members with bookings, ranked by total duration from highest to lowest (displayed to two decimal places). Totals include past and future bookings and each booked place counts toward its member's hours. Cancelled bookings and deleted slots do not count.
- **Members without bookings:** click **Show members without bookings** to load the alphabetical list, including members whose invitations are disabled. The list is not loaded or displayed by default; use **Hide members without bookings** to close it again.

## Shortcodes

- `[sbs_booking_calendar]` — invitation-only calendar. The activation-created page uses this shortcode; booking requires a valid `?invite=` link. Invited members can see the first name of the person who booked each place, with a last-name initial when multiple members share that first name.
- `[sbs_booked_dates]` — lists booked date/times from today onwards with each member’s first name, adding the last-name initial when multiple members share that first name.

Bookings are exclusive: each time slot can be booked once. Members can use their personal link to book multiple slots. The plugin sends a confirmation email after each successful booking, with a link to an `.ics` calendar file that members can open to add the date and time to their own calendar.

## Booking reminders

Booked members automatically receive a reminder starting **two calendar days before their slot**, using the WordPress site timezone (not exactly 48 hours before). Each reminder includes the member's first name, the booked date/time interval, and their place number. Invitation settings only control invitations; disabling invitations does not disable reminders for existing bookings.

The plugin checks every 30 minutes using WP-Cron and sends through `wp_mail()`, using the same WordPress mail configuration as booking confirmations. Configure SMTP or a transactional mail provider in WordPress if needed; no separate mail service or the Team Reminder for Clubs plugin is required.

Successful reminders are recorded per booking so subsequent checks skip them. Failed sends are logged and retried on later checks until the slot starts. Delayed cron runs and bookings made within the two-day window are picked up by the next check; reminders are never sent for slots that have already started. Cancelled bookings and deleted slots are excluded. Existing future bookings are included after upgrading.

The cron event is created on activation, restored automatically if missing, and removed on deactivation. WP-Cron depends on site traffic, so delivery is not guaranteed at an exact time. For predictable checks, configure your host's scheduler to invoke WordPress cron regularly (for example every five minutes), following your host's guidance for disabling visitor-triggered cron. The scheduled hook is `sbs_send_booking_reminders`.

`wp_mail()` success means WordPress accepted the email, not that it reached the inbox. If recording a successful send fails, the error is logged and a later check may send it again.

### Development check

Run `php .github/tests/reminders.php` with PHP 7.4 or newer and PDO SQLite enabled. This exercises reminder queries and state changes against an in-memory database with stubbed WordPress mail and cron APIs; it does not send real email.

Run `php .github/tests/dashboard.php` with PDO SQLite and DOM enabled to check dashboard queries and rendering, including availability, ranked hours, on-demand member lists, permissions, and error states. The test substitutes SQLite's equivalent for MySQL's elapsed-seconds function.

Run `php .github/tests/email-recipients.php` with PDO SQLite, DOM and OpenSSL enabled to check recipient selection and invitation sending.
