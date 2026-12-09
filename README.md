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
work without JavaScript in the host's time zone. With JavaScript, the picker and calendar
detect the browser's time zone and let guests choose another one. The booking keeps that
choice for the manage page, emails and calendar invitation. Exclude picker pages from full-page caching so the first slots and the session's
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

### Event types

- **Guest questions.** Add up to ten optional or required questions. Use short text, long text,
  email, telephone, a dropdown, radio buttons or a checkbox. The host and guest emails, booking
  list, agenda details and native booking events show the answers with their question labels.
- **Duration and price.** Use the regular duration and price fields for one option, or add two
  to six rows under **Durations**. The first row sets the defaults. Give each option a price
  when the event type is paid. Coaching event types use one duration. Payments lists
  `booking.<handle>` for the default and `booking.<handle>.<minutes>` for each priced duration.
- **Booking settings.** New bookings keep their settings, including question labels, price,
  cancellation deadline and reminder timing. Rescheduling carries those settings forward.
- **Redirect after booking.** An optional HTTP or HTTPS address receives the booking status,
  event type handle and UTC start time as query parameters for booked or requested appointments.
  The manage link stays in the guest email. Coaching bookings and checkouts follow their usual flow.

### Optional integrations

Each one switches on only when the named addon is installed:

- **statamic-payments:** priced event types become payable. Expired holds without a paid payment are released.
- **statamic-coaching:** an event type can track or credit coaching sessions. The coaching cancellation notice applies (`coaching.min_cancellation_notice_hours`, default 24).
- **statamic-leadhub:** guests of made and requested bookings are recorded as contacts.
- **statamic-webhook-manager:** `booking.made`, `booking.requested`, `booking.rescheduled` and `booking.cancelled` become webhook triggers.
- **statamic-email-templates:** the confirmation, request, host and cancellation mails can be customized.

### Kalender zum Selbstbuchen

```antlers
{{ booking:calendar type="erstgespraech" locale="de-DE" class="calendar-dark" month="2027-01" first_weekday="1" }}
```

| Parameter | Bedeutung |
| --- | --- |
| `type` | Handle einer aktiven Terminart, erforderlich |
| `locale` | Sprache für Datum und Beschriftung, standardmäßig die Sprache der Statamic-Site |
| `class` | Zusätzliche CSS-Klasse am Kalender |
| `month` | Optionaler Startmonat als `YYYY-MM`, standardmäßig der aktuelle Monat |
| `first_weekday` | `1` für Montag (Standard), `7` für Sonntag |

Der Kalender zeigt freie Tage im Monatsraster. Die Monatsnavigation reicht vom aktuellen Monat
bis zum letzten Monat des Buchungshorizonts der Terminart (`max_days_ahead`). Der Monat und
der gewählte Tag stehen in `booking_month=YYYY-MM` und `booking_day=YYYY-MM-DD`. Im aktuellen
Monat ist ohne gültige Tagesauswahl der erste Tag mit freien Zeiten vorausgewählt.
Monat und Tag gelten für die ganze Seite: Setze deshalb nur einen Kalender auf eine Seite
(zwei Terminarten bekommen sonst denselben Monat und Tag).

Monats- und Tageslinks, Uhrzeiten und das Formular funktionieren ohne JavaScript. Das Raster
folgt der Zeitzone des Terminplans. Mit JavaScript erscheinen die Uhrzeiten in der Zeitzone des
Gasts und zeigen bei einem Datumswechsel auch das Gastdatum an. Die Pfeiltasten bewegen
den Fokus im Raster, Pos1 und Ende springen innerhalb der Woche, Bild auf und Bild ab
wechseln den Monat. Freie Zeiten und der ausgewählte Tag sind auch ohne Farberkennung
erkennbar. Statusmeldungen werden vorgelesen.

Wie beim Picker sollten Seiten mit dem Kalender vom statischen Seiten-Cache von Statamic
ausgenommen werden. Falls eine Seite nach Query-Parametern gecacht wird, dürfen weder der
sitzungsgebundene CSRF-Token noch verfügbare Zeiten und Formularfehler als statischer Inhalt
ausgeliefert werden. Der Cache muss dazu nach `booking_month` und `booking_day` unterscheiden und
den Kalender einschließlich Formular pro Anfrage rendern.

#### 1. CSS-Variablen

Setze die Variablen auf `.booking-calendar` oder einem Vorfahren.

| Variable | Verwendung |
| --- | --- |
| `--booking-accent`, `--booking-accent-text` | Fläche und Schrift für Auswahl und Buchungsschaltfläche |
| `--booking-bg`, `--booking-text` | Hintergrund und Schrift |
| `--booking-muted`, `--booking-border` | Inaktive Elemente und Rahmen |
| `--booking-radius`, `--booking-gap` | Ecken und Abstände |
| `--booking-max-width`, `--booking-day-size` | Maximale Kalenderbreite und Mindesthöhe der Tageszellen |
| `--booking-font` | Schriftfamilie, standardmäßig geerbt |

```css
/* class="calendar-dark" auf dunkler Bühne */
.booking-calendar.calendar-dark {
    --booking-bg: #171d29;
    --booking-text: #f0f3f9;
    --booking-muted: #b6bfd1;
    --booking-border: #58647c;
    --booking-accent: #adc5ff;
    --booking-accent-text: #152546;
}

/* class="calendar-light" auf heller Fläche */
.booking-calendar.calendar-light {
    --booking-bg: #fffaf1;
    --booking-text: #2e2a24;
    --booking-muted: #6b5c4c;
    --booking-border: #c8b9a5;
    --booking-accent: #73501c;
    --booking-accent-text: #fff;
    --booking-radius: .65rem;
    --booking-gap: 1rem;
    --booking-day-size: 48px;
}
```

#### 2. Blade-Vorlage überschreiben

```bash
php artisan vendor:publish --tag=statamic-booking-calendar
```

Bearbeite anschließend `resources/views/vendor/statamic-booking/calendar.blade.php`.
Die Vorlage markiert Raster, Uhrzeiten und Formular. Wenn du das mitgelieferte JavaScript
weiterverwendest, behalte seine `data-*`-Attribute, das Formular und das Template für die
Uhrzeit-Auswahl bei.

#### 3. JSON-Schnittstelle für eigene Oberflächen

Basis ist `/!/statamic-booking/native/{type}` mit dem Handle einer aktiven Terminart.
Sende `Accept: application/json`. Unbekannte oder inaktive Typen liefern HTTP 404.

**`GET /slots?from=2027-01-01&to=2027-01-31`** erwartet zwei inklusive Datumsgrenzen als
`YYYY-MM-DD` in der Zeitzone des Terminplans. `to` darf höchstens 42 Tage nach `from` liegen.
HTTP 200 liefert `timezone` (IANA-Zeitzone des Terminplans), `duration` (Minuten), eine Liste
`slots` mit jeweils `start` als UTC-Zeit und `unavailable` (Boolean).

```json
{"timezone":"Europe/Berlin","duration":30,"slots":[{"start":"2027-01-14T09:00:00Z"}],"unavailable":false}
```

**`GET /days?month=2027-01`** erwartet `YYYY-MM`. HTTP 200 liefert `timezone`, den
angefragten `month`, `days` als Objekt mit Datumswerten in der Terminplan-Zeitzone und der
jeweiligen Zahl freier Zeiten sowie `unavailable`. Nur Tage mit freien Zeiten erscheinen
in `days`. Eine leere Antwort enthält `"days":{}`.

```json
{"timezone":"Europe/Berlin","month":"2027-01","days":{"2027-01-14":3},"unavailable":false}
```

Beide Antworten setzen `unavailable` auf `true`, wenn das Ergebnis leer ist und ein
Kalenderfeed die Buchung blockiert. Formatiere die UTC-Zeiten zur Anzeige im Browser z. B.
mit `Intl.DateTimeFormat` und sende den ursprünglichen UTC-Wert zur Buchung zurück.

`GET /slots`, `GET /days` und `POST /book` akzeptieren optional `duration` in Minuten.
Ohne den Parameter gilt die Standarddauer. Eine Dauer außerhalb der Optionen liefert HTTP 422.

**`POST /book`** akzeptiert JSON oder ein HTML-Formular. Bei JSON sende
`Content-Type: application/json` sowie den CSRF-Token der aktuellen Sitzung im Header
`X-CSRF-TOKEN` oder als Feld `_token`. Übermittle auch das Sitzungscookie.

```json
{
  "start": "2027-01-14T09:00:00Z",
  "name": "Maria Beispiel",
  "email": "maria@example.com",
  "timezone": "Europe/Berlin",
  "duration": 30,
  "answers": {"topic": "Kennenlernen"},
  "website": ""
}
```

`start` ist Pflicht und erwartet einen ISO-8601-UTC-Zeitpunkt mit Sekunden, optional
1 bis 6 Nachkommastellen und dem Suffix `Z` oder `+00:00`. `name` (bis 200 Zeichen)
und `email` (bis 254 Zeichen) sind Pflicht. `timezone` ist optional und übernimmt
standardmäßig die Terminplan-Zeitzone. `answers` enthält die Antworten nach Frage-Handle
und ist erforderlich, soweit Pflichtfragen konfiguriert sind. HTML-Formulare verwenden
`answers[handle]`. `website` ist ein Honeypot. Ein ausgefülltes Feld liefert eine
scheinbar erfolgreiche Antwort mit `manage_url: null` und legt keine Buchung an.

| HTTP | JSON-Antwort |
| --- | --- |
| 200 | `{"status":"booked","manage_url":"…"}` oder `status: "requested"` bei Bestätigungspflicht |
| 200 | `{"status":"booked","redirect_url":"…"}` bei konfigurierter Weiterleitung, auch mit `status: "requested"` möglich |
| 200 | `{"status":"held","checkout_url":"…"}` für kostenpflichtige Termine |
| 200 | `{"status":"booked","manage_url":null,"check_email":true}` bei Coaching, auch mit `status: "requested"` möglich |
| 409 | `{"message":"…"}`, wenn der Termin nicht mehr verfügbar ist oder ein Feed die Buchung blockiert |
| 419 | CSRF-Prüfung fehlgeschlagen |
| 422 | `{"message":"…","errors":{"start":["…"]}}` bei ungültigen Eingaben oder fachlicher Validierung. Die Feldschlüssel variieren, z. B. `email` oder `answers.topic` |
| 429 | `{"message":"…"}` und `Retry-After` bei zu vielen Anfragen. `slots` und `days` teilen das allgemeine Limit, `book` hat zusätzlich ein engeres Limit |
| 502 | `{"message":"…"}`, wenn der Zahlungsdienst den Checkout technisch nicht erstellen konnte |
| 503 | `{"message":"…"}`, wenn Coaching-Guthaben vorübergehend nicht geprüft werden kann |

Bei `checkout_url`, `redirect_url` oder `manage_url` leite den Gast zur jeweiligen URL weiter. Bei
`check_email: true` erhält der Gast den Link per E-Mail. Bei 409 frage die Verfügbarkeit erneut ab.

## Embedding on other sites

The embed URL is `https://booking.example/!/statamic-booking/native/embed/intro`. Replace
`intro` with the handle of an active event type. By default, only the booking site's own
origin can frame it. To allow other sites, list their exact origins in the booking site's
environment or set `statamic-booking.native.embed.allowed_origins` to an array in the published
configuration.

```dotenv
BOOKING_EMBED_ORIGINS=https://www.example.com,https://partner.example:8443
```

Use HTTP(S) origins with an optional port. Leave out paths, including a trailing slash.
Invalid entries are ignored and logged. **The wildcard `*` is unsafe.** It allows any site
to frame your booking form. The embed sends a `Content-Security-Policy` header with
`frame-ancestors`. If your web server or proxy adds its own framing policy, allow the same
origins on the embed path there as well.

The handles `embed`, `once`, `manage`, `booked`, `assets`, `feed`, `slots` and `days` are
reserved and cannot be used for event types.

The embed form carries a hidden proof that is bound to the event type, expires after 30
minutes and, with a working cache store, can be redeemed only once after a successful booking.
A failed attempt (validation error, slot taken) does not use it up. **This is a bot hurdle,
not CSRF protection:** the embed route has no session or cookie on purpose, so any page can
fetch a fresh proof. Abuse is limited by the throttle, the honeypot field,
`max_open_per_email` and the slot lock. Without a usable cache store the proof still works,
only without the single-use check.

If the booking site sends its own `Content-Security-Policy`, `style-src` needs
`'unsafe-inline'` on the embed pages: the `accent`, `text` and `bg` parameters are set as an
inline `style` attribute. Without those parameters the page uses no inline style.

`embed.js` and `embed-frame.js` are served with `Cache-Control: public, max-age=3600` and an
`ETag`, because host pages include them without a version in the URL. Other assets stay
immutable and are versioned by the `v` parameter.

### Inline

```html
<div data-statamic-booking="intro" data-accent="325da8" data-text="17212b" data-bg="fff"></div>
<script defer src="https://booking.example/!/statamic-booking/native/assets/embed.js?v=1"></script>
```

You can also put the embed URL directly into an `iframe` with a descriptive `title` and an
initial height. The booking form and month links work without JavaScript. The script adds
automatic height based on the content.

### Popup

```html
<button type="button" data-statamic-booking-popup="intro">Book an appointment</button>
<script defer src="https://booking.example/!/statamic-booking/native/assets/embed.js?v=1"></script>
```

Load the script once if you use both variants. Change the `v` query value when you deploy a new
version of the script under the same URL.

If you prefer to mount the widget in your own JavaScript, call
`StatamicBookingEmbed.inline(target, { type, host, height })` or
`StatamicBookingEmbed.popup({ type, host, closeOnBooked })` after the script loads.
`target` can be a selector or an element. `host` defaults to the script's origin and
`height` is the inline frame's initial pixel height. The data-attribute equivalents are
`data-host`, `data-height`, and `data-close-on-booked="true"`. The popup stays open by default.

Use `accent`, `text`, and `bg` in the JavaScript options or as query parameters on the iframe URL.
They set `--booking-accent`, `--booking-text`, and `--booking-bg` inside the frame. Use three or six hex
digits without `#`. Override the other picker CSS variables in styles served by the booking site.

```js
document.addEventListener('statamic-booking:booked', ({ detail }) => {
    // detail.status is "booked" or "requested". detail.redirect is present if configured.
    console.log(detail.status);
});
```

The widget checks the iframe window and its exact origin before forwarding the event.
Confirmation stays inside the iframe. The management or checkout link opens in a new tab.
Checkout reservations have to be paid before they become bookings. If the booking response
includes a redirect URL, the embed passes it to the host page through the event and leaves
navigation to that page.

## Single-use links

Run `php artisan migrate`, then open **Bookings → Single-use links** with the
`manage booking setup` permission. Choose an active event type, optionally add a private
note and specify how many days the link should last. Copy the generated URL from the
dialog or the listing. Guests can use it once. Deleting a link revokes access through
that URL. The event type's public booking form remains available.

The link is spent once the booking or a paid appointment's reservation is saved. An
unpaid hold that is released makes the link available again, subject to its expiry.
Guest cancellation leaves the link spent. The CP lists the external booking ID
associated with a spent link. Keep the URL private because anyone with it can book.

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

## Google Calendar

Two-way link to the host's Google calendars through OAuth (Control Panel: **Bookings → Google calendar**). Connect
as many Google accounts as you use (a business and a private one); tick the calendars of each account that count as
"busy", and choose the one calendar that receives the bookings.
Every site brings its own Google Cloud project, so no Google verification process is involved:

1. In the [Google Cloud Console](https://console.cloud.google.com/) create a project, enable the **Google Calendar API**
   and create an OAuth client of type **Web application**.
2. Register the redirect URI shown on the Control Panel page (`<cp>/booking/google/callback`).
3. Put the client in your `.env`: `BOOKING_GOOGLE_CLIENT_ID` and `BOOKING_GOOGLE_CLIENT_SECRET`.
4. Open the page and press **Connect a Google account**; repeat for every further account. Keep the consent screen on **In production** with yourself as the
   only user. In "Testing" Google ends the refresh token after seven days
   ([Google: refresh token expiration](https://developers.google.com/identity/protocols/oauth2#expiration)).

The addon asks for three scopes, nothing broader: `calendar.freebusy` (busy times), `calendar.events.owned` (write
events) and `calendar.calendarlist.readonly` (list the account's calendars so you can tick them).

- **Accounts and calendars.** Each account lists its calendars. The first time an account is connected its primary
  calendar is ticked for busy times, and (if no target exists yet) becomes the target. Per calendar you tick **Check busy**;
  one site-wide **target** (**Write bookings**) can be selected across Google and Microsoft. Connecting an account that
  is already connected renews it instead of adding a second one. Disconnect works per account.

- **Reading.** Busy times of all ticked calendars (one call per account and time chunk) are one more source next to the
  calendar feeds. They are copied every ten minutes by `statamic:booking:google` (scheduled) and refreshed when they are older
  than a minute while somebody books. The same health rule as for feeds applies: if Google cannot be read for
  `native.feeds.max_age_minutes` (for any one ticked calendar) or an account needs a new consent, `native.feeds.when_unhealthy` decides (`block` closes
  every slot and mails the host once, `ignore` keeps using the last copy).
- **Writing.** Every new, confirmed, moved or cancelled booking is written as an event (`Guest name` in the title, the
  guest is not invited). This happens **after** the booking transaction has committed, in a queued job (`SyncGoogleEvent`,
  6 tries with growing pauses), so a Google outage never fails a booking. Run a queue worker for the retries; on the
  `sync` queue the scheduled `statamic:booking:google` run catches up whatever failed. Events are `free` in Google by
  default (`native.google.mark_busy` makes them `busy`): the booking table is authoritative, and a busy event would block
  the guest's own old slot while rescheduling.
- **Tokens** are stored encrypted (`encrypted` cast) and never serialised. **Disconnect** revokes the grant at Google,
  deletes the tokens and the link between bookings and events; events already in Google stay.
- **Lost authorisation.** When Google answers `invalid_grant` (revoked, expired, password changed, more than 100 tokens
  per account and client) the connection switches to "new sign-in needed", reading falls under the health rule and the
  host is mailed. Connect again; the next run writes everything that is missing.

Another busy source (a CalDAV calendar for iCloud, say) plugs in next to Google: implement
`Goldnead\StatamicBooking\Contracts\BlockingBusySource` (`busy()` plus `blocking()`) and tag the class
`statamic-booking.busy-sources`; the booking page asks every such source whether it is unhealthy.

Not verified against the live service while this was written (no Cloud project at hand): whether `calendar.freebusy` counts
as a sensitive scope that Google wants verified, and the largest range one `freebusy` call takes (the sync asks in chunks
of 31 days). Re-check against the first real connection.

## Microsoft 365 / Outlook

Connect work, school and personal accounts (including outlook.com) under **Bookings → Microsoft 365 / Outlook**.
Run `php artisan migrate` before connecting your first account. If you have published the addon's config, add
the `native.microsoft` block from the package config to your copy.

1. In the [Microsoft Entra admin center](https://entra.microsoft.com/), go to **App registrations → New registration**.
   Under **Supported account types**, choose **Accounts in any organizational directory and personal Microsoft accounts**.
2. In **Authentication**, add the **Web** platform and register the redirect URI exactly as shown in the Control Panel
   (`<cp>/booking/microsoft/callback`).
3. In **Certificates & secrets → Client secrets**, create a secret. Set the **Application (client) ID** as
   `BOOKING_MICROSOFT_CLIENT_ID` and the secret **Value** as `BOOKING_MICROSOFT_CLIENT_SECRET` in your `.env`.
   The default tenant `common` supports both organizational and personal accounts. Set `BOOKING_MICROSOFT_TENANT`
   to a tenant ID, `organizations` or `consumers` to restrict the sign-in audience.
4. Under **API permissions**, use delegated Microsoft Graph permissions for `User.Read`, `Calendars.Read` and
   `Calendars.ReadWrite`. The addon's sign-in request also includes `offline_access` to keep the connection fresh.
   In the Control Panel, choose **Connect a Microsoft account**, consent, then repeat for each account you want to use.
5. Tick the calendars to check for busy times and save. Use **Write bookings** to select a writable calendar.
   The target is shared across providers. Choosing an Outlook calendar replaces an existing Google target, and vice versa.
   The next sync moves existing booking events and retries cleanup if the previous calendar is temporarily unavailable.

The addon's `calendarView` sync includes recurring instances and all-day events. It treats busy, tentative and
out-of-office events as occupied and skips cancelled, free and working-elsewhere events, as well as events it manages
itself. The `statamic:booking:microsoft` command runs every ten minutes to refresh the calendar list, update busy times
and catch up missed writes. It also runs on demand via **Sync now**. The booking path refreshes cached times older
than one minute. `native.feeds.when_unhealthy` controls what happens when the cache expires or Microsoft requires a
new sign-in. Under `block`, the host receives one alert per outage.

Outlook events are written after the booking commits. Pending bookings show as tentative. Confirmed bookings show as
free by default, or busy with `native.microsoft.mark_busy`. The guest receives the addon's booking mail and ICS file.
With a queue worker, temporary write failures are retried. With the synchronous queue, the scheduled sync catches up.
Tokens are encrypted. Disconnecting deletes local credentials and event links and leaves existing Outlook events in
place. You can also remove the app's consent in your Microsoft account.

Known limit: Microsoft documents `transactionId` as protection against duplicate creates after a client timeout, but not
what Graph answers to a repeated create. After a rejected retry the addon therefore looks the event up by its
`transactionId` in the booking's time window. If that finds nothing, the next run creates the event again, so after a
lost request a rare duplicate in Outlook is possible. Pruning old bookings (`statamic:booking:prune`) also removes their
calendar links; the events in your calendar stay.

For another calendar provider, register a `Goldnead\StatamicBooking\Contracts\CalendarWriter` in
`statamic-booking.calendar-writers`. The booking service queues the selected provider after commit. A busy source
that needs a fresh cache at booking time can implement `RefreshesBusySource` alongside `BlockingBusySource`.

## Apple / iCloud (CalDAV)

Connect iCloud, Fastmail, Nextcloud or any other CalDAV server under **Bookings → Apple / iCloud (CalDAV)**. There is
no browser sign-in and no app registration: you enter the server address, a user name and a password. Run
`php artisan migrate` before the first account. If you have published the addon's config, add the `native.caldav`
block from the package config to your copy.

1. **iCloud:** the password of your Apple Account does not work here. Create an app-specific password at
   [account.apple.com](https://account.apple.com/) (**Sign-In and Security → App-Specific Passwords**,
   [Apple's description](https://support.apple.com/en-us/102654)). The user name is your Apple Account email address,
   the server address is `https://caldav.icloud.com/`. Apple revokes app-specific passwords when you change your
   Apple Account password, then the page asks for a new one.
2. **Other servers:** Fastmail uses `https://caldav.fastmail.com/` with an app password from its settings; Nextcloud uses
   `https://<your-host>/remote.php/dav/` with an app password from **Settings → Security**. Anything that speaks
   CalDAV (RFC 4791) works: the address may be the server root, the principal or the calendar home. Check the
   address and the app password with your provider's own documentation.
3. **Add account** tests the login before anything is saved and lists the calendars that hold events (task and
   reminder lists are left out). A calendar the server does not let you write to can be read but not chosen as the target.
4. Tick the calendars to check for busy times and save. **Write bookings** picks the target calendar. The target is
   shared across Google, Microsoft and CalDAV: there is exactly one for the site, and choosing a calendar here
   replaces the one at another provider. The next sync moves existing booking events and retries the cleanup if the
   previous calendar is temporarily unavailable.

Busy times are read with a `calendar-query` REPORT for the next 90 days (`native.caldav.horizon_days`, at least as far
as any appointment type can be booked). Recurring events are expanded by the addon, with the same code as for a
calendar subscription: transparent and cancelled events do not block, all-day events do, time zones are honoured.
When the server reports a collection tag, an unchanged calendar is not read again. The `statamic:booking:caldav` command
runs every ten minutes, and on demand via **Sync now**; the booking path refreshes data older than one minute.
`native.feeds.when_unhealthy` decides what a refused login or a stale copy does to the slots (under `block`, the host
gets one mail per outage), the same as for feeds and the other providers.

Events are written after the booking commits, as one calendar object resource per booking whose address and UID come
from the booking (`booking-<id>.ics`, `booking-<id>@<host>`). A create is `PUT` with `If-None-Match: *`, a change
`If-Match: <etag>`, so a retry never makes a second event. The event has no attendees; the guest gets the addon's
booking mail with the ICS file. Pending bookings show as tentative; events are transparent by default and block time
with `native.caldav.mark_busy`. The description names the guest but not the email address, because CalDAV calendars
are often shared; set `native.caldav.include_guest_email` to `true` to add it. Google and Outlook events keep the
address by default; `native.google.include_guest_email` and `native.microsoft.include_guest_email` switch it off.

**Security.** The password is stored encrypted and is never shown, logged or returned. The server address is checked
like a calendar subscription URL: https only, no address in a private range unless `native.feeds.allow_private_hosts`
is on (a Nextcloud in your own network), at most three redirects, every step checked again. The login is only sent to
the server you entered (host and port), to `pNN-caldav.icloud.com` when you entered `caldav.icloud.com`, and to hosts
listed in `native.caldav.allowed_hosts`. Only the ports in `native.caldav.allowed_ports` (default `443`) are used. Disconnecting removes the saved login, the list and the event links, but leaves the
events in the calendar; revoke the app-specific password with the provider as well.

## Video conferencing

Each event type chooses a **Conference** (Control Panel: Bookings, Event types): *None* (the location above), *Video or
meeting link* (the fixed link from "Meeting details", as before), *Zoom*, *Google Meet* or *Microsoft Teams*. The last
three make a meeting of their own for every booking. Its join link is stored as the booking's meeting URL and shows in
the confirmation and reminder mails, the manage page (a join link), the `.ics` attachment (`LOCATION` and `URL`), the
calendar subscription, the Google, Outlook and CalDAV events and the booking details in the Control Panel. The provider is
remembered with the booking, so changing the event type later does not change appointments that were already booked.

Everything happens **after the booking is committed**. The addon tries once right away, for at most five seconds in total,
so the link can be in the first mail. If that does not work out the booking stands, the mails go out without a link, the
queue retries (30 s, 2 min, 10 min, 30 min, 1 h) and, when the link arrives, the guest gets one short mail ("Your meeting
link") whose calendar file has the same UID and a higher `SEQUENCE`, so the calendar entry is updated, not duplicated.
`php please statamic:booking:conferences` (scheduled every ten minutes) catches up what a queue missed. After three
hours without a link, or at once when the provider is refused for good, the booking is marked (`meta.conference.error`,
shown in the booking details) and the host gets a mail. A request that needs confirmation gets its meeting once you
confirm it, a held (unpaid) booking never gets one, a cancelled or rejected booking loses it.

**Zoom** (Server-to-Server OAuth, `account_credentials`). In the [Zoom App Marketplace](https://marketplace.zoom.us/)
create a *Server-to-Server OAuth* app, add the granular scopes `meeting:write:meeting:admin`,
`meeting:update:meeting:admin` and `meeting:delete:meeting:admin`, activate it, and set `BOOKING_ZOOM_ACCOUNT_ID`,
`BOOKING_ZOOM_CLIENT_ID` and `BOOKING_ZOOM_CLIENT_SECRET` (plus `BOOKING_ZOOM_USER`, the host's e-mail address or user id,
default `me`). Meetings have a waiting room and no join-before-host (`native.zoom.*`). A rescheduled appointment moves
the same meeting to the new time, so the link stays; cancelling deletes the meeting. Zoom has no request id to make a
create call safe to repeat: the meeting id is saved the moment Zoom answers and a retry only updates it, but when an answer
is lost on the way a second meeting can be made, and the first one stays in the host's Zoom account (its agenda holds the
booking id, `statamic-booking:<id>`).

**Google Meet** is requested on the Google calendar event (`conferenceData.createRequest`, type `hangoutsMeet`), so the
Google calendar has to be the **target calendar** for bookings (Bookings, Google calendar). **Microsoft Teams** is
requested on the Outlook event (`isOnlineMeeting`, `teamsForBusiness`) and needs the **Microsoft 365** calendar as the
target; Teams meetings need a work or school account. Without the matching target the form warns you and bookings run
without a link. A rescheduled booking is a new calendar event, so Meet and Teams links change with it.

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
