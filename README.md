# Simple Booking System

A WordPress plugin for managing members, sending individual booking invitations, and scheduling exclusive time slots.

## Setup

1. Upload this directory to `wp-content/plugins/simple-booking-system` and activate **Simple Booking System**.
2. Activation creates the member, slot, and booking tables, adds the **Bookings** capability to the Administrator and Editor roles (shown as “Redacteur” on Dutch WordPress sites), and creates a **Member booking** page containing the booking calendar.
3. Use **Bookings → Members** to add or search members, or import a CSV with `firstname,lastname,email` columns. Commas and semicolons are detected automatically; the header row is optional and a last name may be blank. Rows with an email address already in the member list are skipped without changing that member. The bulk controls disable or enable invitations for all members.
4. Use **Bookings → Schedule** to select one date, start/end times, and the number of people needed (1–100) in the WordPress site timezone. Click a date in the calendar to add a slot directly on that date. Each person has a separately bookable place; slots default to one place and cannot cross into another day. Change a slot's capacity from its calendar entry. Admins can assign a member to any available future place; the member receives the same booking confirmation email as when booking through their invitation link. Admins can cancel individual bookings or remove a time slot; removing a booked slot also cancels its bookings and emails the affected members. Existing slots are migrated with a one-hour duration and one place.
5. Edit the default subject and message under **Bookings → Email members** and send invitations to members with invitations enabled.

The plugin interface and default email text are translated into Dutch for WordPress sites using the `nl_NL` locale.

Each member receives a stable, individual invitation link. The token is stored as a hash for validation and encrypted for re-sending; changing the WordPress authentication salts will prevent the plugin from decrypting existing tokens for future mail-outs. Previously issued links continue to validate unless the member record is removed. Serve the site over HTTPS because an invitation URL is a private bearer link.

## Shortcodes

- `[sbs_booking_calendar]` — invitation-only calendar. The activation-created page uses this shortcode; booking requires a valid `?invite=` link.
- `[sbs_booked_dates]` — lists booked date/times with each member’s first name, adding the last-name initial when multiple members share that first name.

Bookings are exclusive: each time slot can be booked once. Members can use their personal link to book multiple slots. The plugin sends a confirmation email after each successful booking.

