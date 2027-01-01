# Changelog

## Unreleased

### Added

- The Webhook Manager payload carries `cancellation_reason`, `cancelled_by`, `previous_external_id`, `previous_scheduled_at` and `conference_id`.
- The embed URL takes `radius` (0 to 24), `font` (`system`, `geist`) and `title=0`.

### Fixed

- A long month name no longer runs into the month arrows on narrow screens.

## 1.11.1 (2026-12-11)

### Added

- Managed `booking-proposed` templates can style their own buttons using `proposal_1_text`, `proposal_1_url`, `proposal_2_text`, `proposal_2_url`, `proposal_3_text`, `proposal_3_url` and `decline_url`. Buttons for missing proposals are removed. Templates without `proposal_1_url` still receive the standard buttons.

## 1.11.0 (2026-12-11)

### Added

- **Control Panel: clearer event type settings.** Durations with a unit (minutes, hours, days), coaching mode and type as selects, redirect as a link field (site page, web address or relative path like `/f/thanks`), an "Embed" dialog in the setup list, and a new page "Connected calendars" with all calendars of all providers in one view.

- Hosts can suggest up to three available times for an unpaid booking request. The guest confirms one from the email and the original time becomes available as soon as the suggestions are sent. Suggestions expire after 48 hours by default (`native.proposal_hold_hours`). Customize the email with `booking-proposed`.

## 1.10.0 (2026-12-10)

### Added

- **Mail templates for reminder, meeting link, host and cancellation to the host.** `booking-reminder`, `booking-meeting-link` and the new kinds `booking-cancelled-host` (falls back to `booking-cancelled`) and `booking-rejected` (a declined request; without a template the plain texts `rejected_mail` go out) are managed templates. A template per event type (`booking-<kind>-<handle>`) wins over the shared one and then does not get the automatic answer list.
- **New placeholders:** `reason_text`, `location_url`, `location_text`, `booking_url` (default: the embed page of the event type; a host app can supply its own page with `BookingTemplates::variablesUsing()`), plus anything the host app adds through that hook (`BookingTemplates::variablesUsing()`, e.g. a preparation link).
- **Optional reason for a cancellation or declined request** (`reason_text`): a field "Reason (sent to the guest)" in the Control Panel actions Cancel and Reject, "Reason (optional)" on the guest's manage page. Stored as plain text in `meta.cancel_reason` (500 characters), escaped in mails with line breaks kept. `cancel()`, `cancelByHost()` and `reject()` take an optional `?string $reason`.
- **Layouts can say where answers, notice and host rows go** with the comment `<!--booking-extra-->`.
- **Mails to the host** (new booking, cancellation) list name, email, status and the answers as rows (`row_name`, `row_email`, `row_status`).

### Changed

- **`confirm()` issues a new manage token.** Only the hash is stored, so the confirmation mail can only carry a working manage link with a new token. The manage link in the request mail stops working once the request is confirmed; the confirmation mail has the one that works.
- A paragraph, button or list item with a link whose placeholder came out empty (no meeting link, no location) is dropped from a managed template instead of leaving a dead link. A paragraph with an optional value (`Grund: {{ reason_text }}`, `Ort: {{ location_text }}`) is dropped when the value is empty. Link placeholders only take http(s) addresses.
- Without a first name the placeholder `first_name` is "du" in German and empty in other languages; a space before a comma is removed then ("Hello ,").

## 1.9.0 (2026-12-09)

### Added

- **Calendar layout.** The calendar view is split into days, times and details. Days and times stand side by side from a flow width of `40rem` (container query), times are grouped as morning, afternoon and evening, the month name sits centred with small arrows at its right, and days with free times can be soft tiles while the others are a faint number (`--booking-tile`, `--booking-day-border`, `--booking-day-gap`, `--booking-month-size`, `--booking-time-gap`, `--booking-columns`). New tag parameters: `steps` (labelled steps with a drawn tick), `intro` (context beside the flow) and `counts` (hide the number of free times per day). Times rise in one after the other on choosing a day (`--i` per time), not under `prefers-reduced-motion`. The time zone is a quiet line "Time zone X · change" that opens the select. A required checkbox answers with the short key `validation_accepted` instead of repeating its label, and with the script on the form validates on the server only (`novalidate`), so every message shows in the page. Month steps (arrows, PageUp and PageDown) count from the month last asked for, so two quick forward steps end two months on, within the usual limits. An empty submit marks every invalid required field in the page, each with its own message (keys `validation_start`, `validation_name`, `validation_email`, `validation_required`, `validation_accepted`), and focuses the first; a field that becomes valid loses its mark and message at once, and the status line goes with the last mark. A day click counts at once: the tile is selected, the heading switches and the old times are parked (`aria-busy`, not selectable) until the month data arrives; an older answer never overwrites a newer click. The confirmation sentence moved below the button. After choosing a day the status line no longer repeats the date and the number of times; the times list is a polite live region and announces them. Without the new parameters the markup and look stay as before, apart from the layout above. New language keys `calendar_step_*` and `calendar_part_*`.
- **Native booking forms.** Pickers and calendars offer up to six durations with individual prices, automatically select the guest's time zone and allow guests to change it. Event types support up to ten guest questions, including phone numbers and radio buttons, and an optional redirect after booking. Labelled answers appear in emails, the Control Panel and booking events and webhooks. New bookings retain their event type settings when edited or rescheduled. Run `php artisan migrate`.
- **Calendar subscription (ICS).** Copy or rotate a secret subscription URL under Bookings → Availability. The feed exports active native and Cal.com appointments for Google Calendar, Apple Calendar and Outlook. Run `php artisan migrate` to add the encrypted token.
- **Google Calendar over OAuth.** Several Google accounts, per account any number of calendars ticked for busy times and one target calendar for the events. One Google Cloud project per site (`BOOKING_GOOGLE_CLIENT_ID`, `BOOKING_GOOGLE_CLIENT_SECRET`), no Google SDK. Busy times are read as one more busy source with the same health rule as the feeds; bookings are written, moved and removed as events after the transaction commits, in a queued job with retries. Tokens are encrypted, a lost authorisation is detected and mailed, disconnecting revokes the grant. New command `statamic:booking:google` (scheduled every ten minutes). Run `php artisan migrate`.
- **Microsoft 365 / Outlook over OAuth.** Connect personal, work and school accounts, read busy times via Graph and sync booking events to one target calendar shared with Google. The `statamic:booking:microsoft` command runs every ten minutes. Run `php artisan migrate` and register the OAuth app in Microsoft Entra.
- **Apple / iCloud and other CalDAV servers.** Connect iCloud (app-specific password), Fastmail, Nextcloud or any CalDAV server with a user name and password, read busy times with `calendar-query` and write booking events to the one shared target calendar (create with `If-None-Match: *`, change with `If-Match`). Server addresses get the same SSRF checks as calendar subscriptions. The `statamic:booking:caldav` command runs every ten minutes. Run `php artisan migrate`.
- **Video conferencing per event type.** Choose none, a fixed link, Zoom (Server-to-Server OAuth, `BOOKING_ZOOM_*`), Google Meet (through the Google target calendar) or Microsoft Teams (through the Microsoft target calendar). Every booking gets its own meeting after the commit, tried once at once for up to five seconds (link in the first mail) and then by queue jobs with retries; a late link goes out as a short follow-up mail with an updated calendar file. A reschedule moves the same Zoom meeting, a cancellation deletes it. The link shows in mails, manage page, `.ics`, subscription feed, Google/Outlook/CalDAV events and the Control Panel; an outage never fails a booking. New command `statamic:booking:conferences` (every ten minutes). Run `php artisan migrate`.
- **Languages (German and English).** New **Language** setting on event types (`php artisan migrate`; empty uses the application locale). Pages, embed, single-use links, mails, calendar files and events, and the manage page use the language of the event type and then the booking keeps it, whoever triggers a mail. The tags take `locale="en"`, the embed `?lang=en`; only shipped languages are accepted. Mail dates follow the language. Changed: a booking mail now uses the booking language before a brand locale (BrandContext), and mails to the host use it too. A test compares the keys and placeholders of all language files and rejects texts hard-coded in views.
- **Control Panel calendar view** with week and month grids, booking details, availability and schedule exceptions in the host timezone.

- **Native appointments without Cal.com.** Event types (Control Panel: Bookings → Event types), a weekly schedule with date overrides and blocks (Availability), and iCal feeds as busy times (Calendars). Slots are computed by `SlotFinder`. Guests get confirmation, request, cancellation and reminder mails with an `.ics` attachment, the host gets a notification, and the manage page lets them cancel or reschedule. Run `php artisan migrate` first.
- **Picker tag** `{{ booking:picker }}` renders the slot picker and booking form. Parameters: `type` (required, the handle of an active event type), `days` (default 14, range 1–42), `locale` (default: the site's locale) and `class`. The first page of slots and the form work without JavaScript.
- **Self-booking calendar** via `{{ booking:calendar }}`, with a keyboard-accessible month grid, booking without JavaScript, CSS theme variables and a publishable Blade view. The new `GET /!/statamic-booking/native/{type}/days` endpoint returns availability counts by day.
- **Booking embeds** for inline frames and accessible popups on other sites, with an origin allowlist, automatic height, color overrides and an in-frame booking confirmation.
- **Single-use booking links** in the Control Panel, with an optional expiry, a private host note and transactional redemption. Run `php artisan migrate` to add the links table.
- **Routes** in `routes/web.php`: `/!/statamic-booking/native/{type}/slots`, `{type}/book`, `booked`, `manage/{token}` with its cancel and reschedule routes, and the picker assets. `routes/cp.php` adds the setup, availability and action routes under `booking.*`.
- **Commands** (scheduled in `src/ServiceProvider.php`; `php artisan schedule:run` every minute):
  - `statamic:booking:release-holds`, every minute: releases holds that expired without payment.
  - `statamic:booking:feeds`, every ten minutes: refreshes active iCal feeds.
  - `statamic:booking:reminders`, every five minutes: queues due reminders for native bookings.
- **Migrations:** `create_native_booking_tables` (event types, schedule, overrides, blocks), `create_booking_feeds_table`, `add_attempted_at_to_booking_feeds`, `expire_released_booking_holds`, `add_coaching_to_event_types`.
- **Config** `statamic-booking.native`: `contact_email` (`BOOKING_CONTACT_EMAIL`), `host_email` (`BOOKING_HOST_EMAIL`), `hold_minutes` (15), `throttle.book_per_minute` (10), `max_open_per_email` (3), `feeds.allow_private_hosts` (false), `feeds.max_age_minutes` (`BOOKING_FEEDS_MAX_AGE`, 360) and `feeds.when_unhealthy` (`block`).
- **Permissions** in the `statamic-booking` group: `manage booking setup` and `manage bookings`.
- **Optional integrations**, active only when the other addon is installed:
  - statamic-payments: priced event types are catalogue items `booking.<handle>`, and a `PaymentPaid` event is passed to `BookingService::paymentPaid`.
  - statamic-coaching: per event type, track or credit coaching, with the coaching cancellation notice (`coaching.min_cancellation_notice_hours`, default 24).
  - statamic-leadhub: guest contact on made and requested bookings.
  - statamic-webhook-manager: triggers `booking.made`, `booking.requested`, `booking.rescheduled` and `booking.cancelled`.
  - statamic-email-templates: the confirmation, request, host and cancellation mails.
- **Dependency:** `sabre/vobject` ^4.5, for reading iCal feeds.
- **A newly connected calendar account only receives bookings made from then on.** The first connection no longer writes every existing future booking into the real calendar; the Control Panel shows how many are held back and a button writes them on request. Run `php artisan migrate` (adds `catch_up_since` to the Google, Microsoft and CalDAV account tables).
- **One target calendar per host** on the Google, Microsoft and CalDAV pages, and an "Art" column (single, group, collective) in the event type list; "Who takes part" now follows the name in the event type form.

### Changed

- Calendar upkeep follows the host: a gone booking or session no longer puts errors on the default host's account, blocking busy sources are judged per host, the host alerts go to each host, and the catch-up no longer asks the database again for every booking.
- A collective event type, like a group one, cannot use Google Meet, Teams or Zoom (a fixed link works).
- Times in the database are stored in UTC. The booking models, the slot finder and the services read and write them through `UtcDateTime` (`src/Casts/UtcDateTime.php`).
- Booking statuses `held` and `expired` were added for paid holds. `scopeUpcoming` leaves out `requested`, `held` and `expired` bookings.

### Security

- iCal feeds: the fetcher refuses private and internal hosts unless `native.feeds.allow_private_hosts` is set (`src/Native/Feeds/FeedFetcher.php`, `HostResolver.php`). An unhealthy feed blocks slots by default (`when_unhealthy: block`).
- Manage links use a 40-character token, and the routes accept nothing else. A coaching booking hands out its manage link only by mail, also after payment.
- Booking requests are throttled per IP (`statamic-booking-book` limiter, `throttle.book_per_minute`), and `max_open_per_email` caps the open bookings one address can hold.

## 1.8.0 (2026-11-18)

### Changed

- `BookingMade`, `BookingRequested`, `BookingRescheduled` and `BookingCancelled` now implement `ShouldDispatchAfterCommit`: they fire after the recording transaction has committed, never inside it. For listener authors: a listener that throws no longer rolls the booking row back. The row stays saved, and the provider's redelivery finds it and fires nothing, so listeners must be safe to repeat on their own (queue them, or check before acting). No migration, no new config key.
- Without `signature.timestamp_header` the addon logs a one-time notice (once a day) that there is no replay protection, and drops exact replays: same endpoint, uid, trigger and `payload.updatedAt` within 24 hours answer 200 with `duplicate: true`. Needs a working cache store. Deliveries without `updatedAt` are not deduped.

### Fixed

- A signed delivery without `payload.uid` (or with unreadable JSON) now answers 422 and is logged. Before: 200, nothing in the log. Unhandled triggers still answer 200 but are logged.
- A reschedule whose original booking was already cancelled, with a new unknown uid, now records the new uid as a normal appointment. Before: the cancelled row came back and the new booking never existed.
- An unreadable `startTime` or `endTime` is logged as a warning.

### Upgrading

- No migration, no new config key. Listeners of the four booking events now run after the commit and must be safe to repeat; see Changed.

## 1.7.1 (2026-11-16)

### Changed

- The package download no longer contains `art/` and `MARKETPLACE.md` (`export-ignore`). No code change, no migration, no new config key.

## 1.7.0 (2026-10-17)

### Changed

- Settings: the addon now declares `settingsNavParent()` (`[section, name]` of its own Control Panel navigation entry). With statamic-brand-context 1.16 or newer its settings show as the sub-item "Einstellungen" under that entry; addons without a navigation of their own share one "Addon-Suite" page under Settings. Older brand-context versions ignore the method and keep the previous layout.

### Upgrading

- No migration, no new config key.

## 1.6.0 (2026-10-07)

### Fixed: an accepted request never became a booking

Cal.com sends `BOOKING_REQUESTED` when somebody asks for an event type that needs confirming, and
`BOOKING_CREATED` with the **same** uid when the organiser accepts. The second delivery found the
requested row and was treated as a redelivery: the row stayed on `requested`, never showed as
upcoming, and `BookingMade` never fired. It is now promoted to `booked` and `BookingMade` fires
once.

### Fixed: a reschedule became a second booking

Cal.com replaces a rescheduled booking with a new one and sends the new uid in `uid`, the old one
in `rescheduleUid`. Looked up by the new uid alone, every reschedule recorded a second row, fired
`BookingMade`, and left the original upcoming. The original row now moves to the new uid, and
`BookingRescheduled` carries the old one in `previousExternalId`. A redelivered reschedule fires
nothing. The row remembers its old uids (`meta.moved_from`), so a late redelivery for the old uid
does not bring the old slot back, and a cancellation that overtakes its reschedule closes the
original as well. A request that is moved stays a request.

### Fixed: a cancellation for an unknown booking was dropped

A cancellation whose booking the addon had never recorded was ignored. A site that knew the
booking from elsewhere (an import, the system before this one) never heard it was called off, and
a cancellation that overtook its own `BOOKING_CREATED` was undone by the late creation. It is now
recorded as cancelled and `BookingCancelled` fires; the late creation finds the row and does
nothing.

### Fixed: a failing listener lost its consequence for good

The row was written before the listeners ran. When a listener threw, the provider got a 500 and
retried, the retry found the row and fired nothing. Row and listeners now share one transaction,
so a failure leaves nothing behind and the retry runs every listener again.

### New: the provider's payload on every event, and `BookingRequested`

`BookingMade`, `BookingRescheduled` and `BookingCancelled` carry `$payload`, the booking object as
the provider delivered it, so a site can act on link `metadata` or form `responses` without a
second webhook. `BookingRequested` is new and fires for a request that still needs confirming.
All new constructor arguments are optional; existing listeners keep working.

### New: `table`

The table name is configurable. A site that already had a `bookings` table could not install the
addon, because the migration failed. Set `table` before the first migrate.

## 1.5.0

### Changed: the bookings screen shows an empty state instead of HTTP 500 when its table is missing

This addon can be installed without its migrations having run — composer pulls the package in, the
utility registers itself, the nav item appears, and `bookings` still does not exist. The first
thing the screen did was ask that table a question, so the visitor got HTTP 500 and a stack trace
for what is really an unfinished setup. The screen now checks before its first query and renders a
setup page that names the missing table and says to run `php artisan migrate`.

The reason does not vanish with the 500: the guarded page writes to the log why it turned somebody
away. Otherwise the site would look installed and never work.

## 1.4.0

### New: three operational values in the Control Panel

Under **Settings → Addon Settings** there is a section for this addon, with two groups:

- **Endpoint:** the requests per minute and IP the endpoint accepts, and the permitted age of a
  signature. The second is the limit below which a delivery still counts: a signature does not
  say when it was created, and without this limit a recorded delivery stays valid forever.
  Empty switches the check off and is only defensible for a counterpart that sends no
  timestamp.
- **Retention:** after how many days `php please booking:prune` deletes a past booking. A
  booking carries a name and an address, so this is a data protection decision and not a
  technical one. Empty means "keep everything".

Only what someone changes is stored; everything else keeps following
`config/statamic-booking.php`.

Not on the page, and the group texts say so: the endpoints themselves, because each carries a
secret and a secret in a database row sits in every backup and every export. Likewise the
signature header, the algorithm and the timestamp header — the protocol contract with Cal.com.
Change one of them without the other side following, and the endpoint is switched off silently,
because a rejected signature looks like an attack and not like a typo.

The rate limit is on the page despite a hit in the service provider: the call sits inside the
closure passed to `RateLimiter::for()`, and that closure runs per request, not at boot. Checked
on 07.09.2026.

**New permission `manage booking settings`.** Nobody holds it at first, and until it is assigned
to a role the section stays invisible. Existing permissions are unchanged.

**Requires `goldnead/statamic-brand-context` 1.13 or later.** Older versions show the page but
do not apply its values reliably: on an installation with a single brand, the settings of the
addons that registered last never reached the config at all, and up to 1.12 saving the same
section a second time deleted the first save's override, without a message. If you set values
before the update, check afterwards that they are still there.

## 1.3.0

### Changed: the Bookings screen leaves Utilities

The screen is registered as a Statamic utility and therefore sat under Utilities, between Cache and
PHP Info (Adrian, 03.09.2026, F36). It now hangs in the sales section of the sidebar. This addon
does not depend on `statamic-payments`: when that addon is installed, its `SuiteNav::section()` is
asked for the shared section name so both land in the same section (Statamic does not translate
section names, so two spellings would give two half-filled sections); when it is not, the entry
gets a section of its own.

Route and permission are unchanged. The entry under Utilities is removed with `Nav::remove`,
because the first attempt on 04.09. only added the new section next to it and the screen appeared
twice.

### Fixed: code style on a test stand-in

`tests/Fakes/insights-contracts.php` failed `pint --test` since it arrived in 1.2.0, which kept the
Code style job red. Formatted. The declarations are unchanged, and `InsightsContractsMatchTest`
compares signatures by reflection, so nothing it checks has moved.

## 1.2.0

### Added: this addon's figures appear in Insights

From 1.1.0 `statamic-insights` is no longer a revenue report but the family's reporting layer: an
addon registers what it can count and gets the period, the comparison against the period before,
the chart, the breakdowns and two finished screens in return.

The coupling is optional in **both** directions. Without Insights nothing here is missing; without
this addon only its own group is missing over there. `suggest`, never `require`.

Every figure follows the contract's house rules: **null is not zero** (a rate with no denominator
has no answer and does not print 0 %), `available()` decides existence and never the data, gaps in
a series are filled by Insights rather than by the metric, and a filter a metric does not
understand is ignored rather than fatal.

Four figures: bookings, cancellations, cancellation rate, lead time.

### Fixed: the cancellation rate no longer reads as a contradiction

On screen it sat beside the cancellations as "2 cancellations, 0 %". Both were right — they simply
window on different columns, one on the day of the booking and one on the day of the cancellation.
The description now says so itself, in both languages, instead of leaving the reader to work it out.

## 1.1.0

### What's new

- **A screen in the Control Panel.** Utilities → Bookings: when, who, status, duration, endpoint.
  Built on core's `Listing`, so search, sorting, column choice and saved views behave exactly like
  the Entries screen. Read-only, because Cal.com owns these appointments and a cancel button here
  would put the site and the calendar out of step.
- Access is the `access bookings utility` permission, which core registers along with the screen.
  **This is the only place names and addresses are shown**; the Antlers tags still carry none of it.
- **Filters for status and for upcoming vs. past**, built as real Statamic filters: they show a
  badge, survive sorting and paging, and can be kept as a saved view.
- The column picker works and is remembered per user, and the buyer's address is a column of its own
  that stays hidden until asked for. A listing shared on a projector should not carry it by default.
- CI now rebuilds the committed Control Panel bundle and fails if it differs from the sources. A
  source change shipping without a rebuild would leave every installed site running the old screen,
  with green tests and no symptom to trace.


## 1.0.0

Initial release. Cal.com webhook endpoint with per-funnel secrets, HMAC verification, idempotent
recording, three events, two Antlers tags, and a retention command.
