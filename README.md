<!-- statamic:hide -->
# Statamic Booking

> Takes appointments on your own site, and records Cal.com bookings in Statamic — signed, idempotent, and out of your way.
<!-- /statamic:hide -->

This addon does **not** replace your calendar. For Cal.com bookings, Cal.com does availability, time
zones and reschedules; this records what it decided and gives your site a place to react. Native
appointments (below) come with their own slot finder: weekly hours, date overrides, blocks, and iCal
feeds read as busy time.

## Requirements

Statamic 6 · PHP 8.2+ · a database · a Cal.com account (the free plan is enough) for Cal.com
bookings. Native appointments need no Cal.com account.

## Installation

```bash
composer require goldnead/statamic-booking
php artisan migrate
php please vendor:publish --tag=statamic-booking-config
```

Then define at least one endpoint and point Cal.com at it.

## Usage

Define an endpoint, point Cal.com at it, and listen for what arrives.

### Endpoints

One entry per funnel. A free consultation and a paid lesson are different things — different event
types, different secrets, usually different consequences.

```php
// config/statamic-booking.php
'endpoints' => [
    'beratung' => [
        'secret' => env('BOOKING_SECRET_BERATUNG'),
        'label' => 'Kostenloses Erstgespräch',
    ],
],
```

In Cal.com: **Settings → Webhooks → New**, subscriber URL
`https://your-site.test/!/statamic-booking/beratung`, secret the same value, triggers `BOOKING_CREATED`, `BOOKING_RESCHEDULED`, `BOOKING_CANCELLED` — and, if your event type
needs confirming, `BOOKING_REQUESTED` and `BOOKING_REJECTED` as well.

A requested booking is recorded but is **not** upcoming: it has been asked for, not agreed, and
showing it as an appointment is how a calendar tells its owner a lie. A rejected one is closed the
same way a cancellation is.

**An endpoint without a secret refuses every request.** That is deliberate: an unverified booking
webhook is an open write endpoint, and "the site has not been configured yet" must not mean "anyone
may post here".

### Reacting

Four events, each dispatched **once per real change** — never on a redelivery, so a listener may
assume it is being told something new:

```php
use Goldnead\StatamicBooking\Events\BookingMade;

Event::listen(BookingMade::class, function (BookingMade $event) {
    $event->booking->email;        // who booked
    $event->booking->scheduled_at; // when
    $event->booking->endpoint;     // which funnel
});
```

**Events fire after the commit** (they implement Laravel's
[`ShouldDispatchAfterCommit`](https://laravel.com/docs/12.x/events#dispatching-events-after-database-transactions)).
A listener always sees the committed row. If a listener throws, the row stays saved and the
provider's retry finds it and fires nothing, so write listeners that can be repeated safely
(queue them, or check before acting).

`BookingRescheduled` and `BookingCancelled` work the same way. A cancellation **keeps** the row and
stamps `cancelled_at`: "there was an appointment and it was cancelled" is a different fact from
"there never was one", and only one of them can be reconstructed later.

`BookingRequested` fires when an event type that needs confirming receives a request. It is not
an appointment yet; if the organiser accepts, `BookingMade` follows for the same row, if they
decline, `BookingCancelled` with status `rejected`.

**Every event carries `$event->payload`**, the provider's booking object as delivered (Cal.com's
`payload` key). The row keeps what every site needs; whatever your site hangs its own consequences
on (`metadata` from the booking link, form `responses`) is there. It holds personal data and is not
stored.

**Cal.com gives a rescheduled booking a new id.** The row follows the appointment to the new id
(sent as `uid`, with the old one in `rescheduleUid`), so a reschedule is one `BookingRescheduled`
and never a second booking. Whatever your site keyed on the old id finds it in
`$event->previousExternalId`.

**A listener that throws is retried.** The row and its listeners run in one transaction: if a
listener fails, nothing is recorded, the provider gets a 500 and delivers again, and the retry is a
first delivery for every listener. A listener that must not be retried catches its own exception.
A **queued** listener should set `public $afterCommit = true;`, otherwise its job is queued inside
the transaction and survives a rollback.

**Order is not guaranteed, and the addon copes:** a cancellation for a booking it never saw is
recorded as cancelled (and `BookingCancelled` fires, so a site that knew the booking from elsewhere
hears of it); a late `BOOKING_CREATED` after that does nothing; a late redelivery for the old uid of
a moved booking finds the moved row; a cancellation that overtakes its own reschedule closes the
original too.

### Tags

| Tag | Parameters | What it does |
|---|---|---|
| `{{ bookings }}` | `endpoint`, `limit` | Upcoming bookings, soonest first; cancelled, rejected and merely requested ones left out |
| `{{ bookings:count }}` | `endpoint` | How many there are |

```antlers
{{ bookings endpoint="beratung" limit="3" }}
    {{ if no_results }}
        <li>Zurzeit sind keine Termine eingetragen.</li>
    {{ else }}
        <li>{{ scheduled_at format="d.m.Y H:i" }} — {{ duration_minutes }} min</li>
    {{ /if }}
{{ /bookings }}
```

**The tags carry no names, addresses — or titles.** Cal.com's default booking title is
"30 Min Meeting between {organiser} and {attendee}", which is a field that looks harmless and
carries the booker. One careless template is all it takes to publish the people who booked, so the
tag simply has nothing to publish. Whoever needs the rest has the model.

## Native appointments without Cal.com

1. Run `php artisan migrate` to create the booking and availability tables.
2. In the Control Panel, open **Bookings → Event types** and create an active event type. Set its
   duration, booking rules and any questions guests should answer. Copy its handle.
3. Under **Availability**, set your schedule time zone and weekly hours. Add date overrides or
   blocks for exceptions. Under **Calendars**, optionally connect an iCal feed to block busy times.
4. Add the picker to an Antlers template:

   ```antlers
   {{ booking:picker type="intro-call" }}
   ```

The required `type` is the event type handle. Set `days` to change the number of calendar days
per page (default 14, range 1–42), `locale` to override the site's locale, or `class` to add a
CSS class to the form. The picker inherits the page's fonts and colors. Set `--booking-accent`
(default `currentColor`), `--booking-gap` (default `1rem`), `--booking-radius` (default `0`) and `--booking-max-width` (default `36rem`)
on the form or an ancestor to customize it.

The addon serves the picker assets directly. The first page of slots and the booking form
work without JavaScript. JavaScript shows the slots for one available day at a time and displays times in the guest's
time zone. Exclude picker pages from full-page caching so the first slots and the session's
CSRF token are rendered for each visitor.

Configure Laravel's mail transport and run a queue worker if you use an asynchronous queue.
Guests receive booking or request emails and confirmation or cancellation updates. Configure
the booking host email for host notifications and enable reminders per event type as needed.
Set `statamic-booking.native.contact_email` (or `BOOKING_CONTACT_EMAIL`) to show a contact address
after the cancellation deadline. It defaults to the booking host email.

Run `php artisan vendor:publish --tag=statamic-booking-views` to override the addon views, including
the manage page at `resources/views/vendor/statamic-booking/native/manage.blade.php`.

Run `php artisan schedule:run` every minute. Reminders (`statamic:booking:reminders`), calendar feed
refreshes (`statamic:booking:feeds`) and expired hold cleanup (`statamic:booking:release-holds`)
depend on the scheduler.

### Optional integrations

Each one switches on only when the named addon is installed:

- **statamic-payments:** priced event types become payable. Expired holds without a paid payment are released.
- **statamic-coaching:** an event type can track or credit coaching sessions. The coaching cancellation notice applies (`coaching.min_cancellation_notice_hours`, default 24).
- **statamic-leadhub:** guests of made and requested bookings are recorded as contacts.
- **statamic-webhook-manager:** `booking.made`, `booking.requested`, `booking.rescheduled` and `booking.cancelled` become webhook triggers.
- **statamic-email-templates:** the confirmation, request, host and cancellation mails can be customized.

## In the Control Panel

Utilities → **Bookings**. A listing of what came in: when, who, status, how long, which endpoint.
Search, sorting, column choice, filters and saved views are core's, because the screen is built on
core's `Listing` rather than a table of its own. Two filters: status, and upcoming vs. past.

The buyer's address is its own column and is **hidden until asked for**.

Cal.com bookings stay read-only, deliberately. Cal.com owns those appointments; a cancel button here
would put the site and the calendar out of step, with the site being the one that is wrong. Your own
(native) bookings can be confirmed, rejected and cancelled here.

Viewing needs the `access bookings utility` permission; acting on native bookings needs
`manage bookings`, and event types, availability and calendars need `manage booking setup`. All three
appear in Statamic's own permission list once the addon is installed. **This is the only place names and addresses are shown** — the Antlers
tags, which anyone can drop into a public template, carry none of it.

## Calendar subscription (ICS)

Run `php artisan migrate`, then open **Bookings → Availability → Calendar subscription**
and copy the secret URL (`/!/statamic-booking/feed/{token}.ics`). Anyone with the URL can
read the feed. Keep it private. **Generate new URL** revokes the previous URL and requires
existing subscribers to use the replacement.

The read-only feed includes native and Cal.com appointments from 30 days ago (UTC) onward,
up to 2,000 events. The title contains the appointment type and guest name. The feed also
includes the meeting location. It excludes cancelled, declined and expired appointments,
guest email addresses, phone numbers and form answers.

- Google Calendar on the web: choose **Other calendars → From URL** and paste the URL. Google refreshes subscriptions every few hours, so changes can take time to appear. [Google Calendar Help](https://support.google.com/calendar/answer/37100)
- Apple Calendar on Mac: choose **File → New Calendar Subscription** and paste the URL. [Apple Support](https://support.apple.com/guide/calendar/icl1022/mac)
- Outlook on the web: choose **Add calendar → Subscribe from web** and paste the URL. [Microsoft Support](https://support.microsoft.com/en-us/outlook/import-or-subscribe-to-a-calendar-in-outlook-com-or-outlook-on-the-web)

### Kalenderansicht im CP

Unter **Buchungen → Kalenderansicht** zeigt die Wochen- oder Monatsansicht Buchungen, buchbare Zeitfenster und Sperren in der Gastgeber-Zeitzone. Ein Klick öffnet die Buchungsdetails mit einem Link zur Buchungsliste. Dort lassen sich Buchungen weiterhin bestätigen oder absagen. Die Ansicht benötigt das Recht `access bookings utility`.

## Configuration

Every key lives in `config/statamic-booking.php`.

| Key | Default | What happens when it is wrong |
|---|---|---|
| `endpoints` | none | An endpoint without a `secret` refuses every request. Renaming a handle after the first booking orphans every row that carries it. |
| `table` | `bookings` | If your site already has a `bookings` table, the first migrate fails. Set another name **before** it; changing it afterwards leaves the old table and its rows behind. |
| `signature.header` | `X-Cal-Signature-256` | A wrong header name means every delivery is refused as unsigned. |
| `signature.timestamp_header` | `null` | Without one, a captured delivery can be replayed forever. Naming a header your provider does not send refuses every delivery. |
| `signature.tolerance_seconds` | `300` | Too tight and clock drift refuses real deliveries; too loose and a replay window opens. |
| `rate_limit` | `60` | Per minute, per IP. |
| `keep_days` | `730` | Null keeps every name and address forever, which is the opposite of data minimisation. |

Native appointments use the `native` block of the same file: `contact_email` and `host_email` (set by
`BOOKING_CONTACT_EMAIL` and `BOOKING_HOST_EMAIL`), `hold_minutes`, the booking throttle, `max_open_per_email`,
and `feeds`, where `max_age_minutes` reads `BOOKING_FEEDS_MAX_AGE`.

## What it stores

Endpoint, the provider's id, status, appointment time and time zone, duration, name, address,
meeting URL, and the event title. `php please booking:prune` deletes bookings whose appointment is
older than `keep_days` (default 730). Null keeps everything, which is a decision, not a default.

## Security

- **Every delivery is verified** with HMAC-SHA256 over the raw body, compared in constant time.
  A valid signature over a *different* body is refused — that is the forgery a naive check lets
  through.
- **Each endpoint has its own secret.** One leaked secret does not open the others.
- **Replay:** if your provider sends a timestamp, name the header in
  `signature.timestamp_header`. It is then **signed together with the body** (`timestamp.body`,
  Stripe's scheme) and deliveries outside `tolerance_seconds` are refused. Checking an *unsigned*
  timestamp header would be theatre: whoever replays a captured delivery simply writes the current
  time into it.
  **Cal.com sends no timestamp today.** Without one this endpoint is signature-authentic but not
  replay-proof: someone who captured a valid delivery can send it again. Said plainly rather than
  implied.
- The route drops CSRF on purpose. The caller is a server and authenticates with a signature,
  which is a stronger proof than a session token and the only one a provider can give.

## Multi-site

Bookings are not site-scoped. A booking is an appointment with a person, not a piece of content,
and it does not become a different appointment when read from another site.

## Support

Only the latest version is supported. <https://github.com/goldnead/statamic-booking/issues>

## Changelog · License

[CHANGELOG.md](CHANGELOG.md) · [LICENSE.md](LICENSE.md)
