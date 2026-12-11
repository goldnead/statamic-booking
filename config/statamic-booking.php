<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Endpoints
    |--------------------------------------------------------------------------
    |
    | One entry per booking funnel. A free consultation and a paid lesson are
    | different things: different Cal.com event types, different secrets, and
    | usually different consequences. They are configuration here rather than
    | separate controllers, because two controllers doing the same job is the
    | copy this family has already paid for once.
    |
    | The handle appears in the URL and in every stored row, so it is part of
    | your setup the moment the first booking arrives — do not rename it after.
    |
    |     POST /!/statamic-booking/{handle}
    |
    | Each endpoint needs its own `secret`, set in the environment and matching
    | the one entered in Cal.com. **Without a secret the endpoint refuses every
    | request**: an unverified booking webhook is an open write endpoint, and
    | failing closed is the only defensible default.
    |
    | Empty on purpose. An addon cannot know which funnels a site runs.
    |
    */

    'endpoints' => [
        // 'beratung' => [
        //     'secret' => env('BOOKING_SECRET_BERATUNG'),
        //     'label' => 'Kostenloses Erstgespräch',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Table
    |--------------------------------------------------------------------------
    |
    | Where the rows live. `bookings` unless your site already has a table of
    | that name — then choose another one here BEFORE the first migrate.
    | Changing it later leaves the old table, and every row in it, behind.
    |
    */

    'table' => 'bookings',

    'native' => [
        'contact_email' => env('BOOKING_CONTACT_EMAIL'),
        'host_email' => env('BOOKING_HOST_EMAIL'),
        'hold_minutes' => 15,
        'proposal_hold_hours' => 48,
        'embed' => [
            'allowed_origins' => array_values(array_filter(
                preg_split('/[ \t]*,[ \t]*/', (string) env('BOOKING_EMBED_ORIGINS', '')) ?: [],
                static fn (string $origin): bool => $origin !== '',
            )),
        ],
        // Brakes on the public booking form. `throttle.book_per_minute` is per
        // IP and counts book and reschedule requests together, apart from the
        // general `rate_limit` bucket. `max_open_per_email` caps the future
        // own bookings (booked, requested, held, rescheduled) one address may
        // hold at a time; 0 switches the cap off.
        'throttle' => [
            'book_per_minute' => 10,
        ],
        'max_open_per_email' => 3,
        'feeds' => [
            'allow_private_hosts' => false,

            // An active calendar that never loaded, or whose last successful fetch is older
            // than this many minutes, can no longer prove that the owner is free.
            'max_age_minutes' => (int) env('BOOKING_FEEDS_MAX_AGE', 360),

            // What an unhealthy calendar does to the slots: `block` offers no slots (and refuses
            // bookings) until it is healthy again, `ignore` keeps using its last cached data.
            'when_unhealthy' => 'block',
        ],

        // Google Calendar through OAuth (CP: Booking, Google calendar). Every site brings its own
        // Google Cloud project: create an OAuth client of type "Web application", enable the Google
        // Calendar API, and register the redirect address the CP page shows. Leave the consent screen
        // on "In production" with you as the only user, otherwise Google ends the link after 7 days.
        // The same `feeds.when_unhealthy` rule applies when Google cannot be read.
        'google' => [
            'client_id' => env('BOOKING_GOOGLE_CLIENT_ID'),
            'client_secret' => env('BOOKING_GOOGLE_CLIENT_SECRET'),

            // How far ahead the busy times are copied (at least as far as any appointment type can be booked).
            'horizon_days' => 90,

            // Whether the events written to Google block time there ("busy") or only show up ("free").
            // Free is the default: the booking table is authoritative, and a busy event would block the
            // guest's own old slot while rescheduling. Turn it on if other people or tools book against
            // this calendar.
            'mark_busy' => false,

            // Whether the guest's email address is written into the event description. On by default;
            // turn it off when the calendar is shared with people who should not see it.
            'include_guest_email' => true,

            'timeout_seconds' => 10,
        ],
        // Microsoft Graph uses the same feed health policy. The common tenant accepts
        // both work/school and personal accounts when the app registration permits them.
        'microsoft' => [
            'client_id' => env('BOOKING_MICROSOFT_CLIENT_ID'),
            'client_secret' => env('BOOKING_MICROSOFT_CLIENT_SECRET'),
            'tenant' => env('BOOKING_MICROSOFT_TENANT', 'common'),
            'horizon_days' => 90,
            'mark_busy' => false,
            'include_guest_email' => true,
            'timeout_seconds' => 10,
        ],
        // Zoom meetings per booking (event type: Conference = Zoom). Create a Server-to-Server OAuth app
        // in the Zoom Marketplace (scopes meeting:write:meeting:admin, meeting:update:meeting:admin,
        // meeting:delete:meeting:admin) and copy its three values here.
        'zoom' => [
            'account_id' => env('BOOKING_ZOOM_ACCOUNT_ID'),
            'client_id' => env('BOOKING_ZOOM_CLIENT_ID'),
            'client_secret' => env('BOOKING_ZOOM_CLIENT_SECRET'),
            // The Zoom user who hosts the meetings: an e-mail address or user id. `me` is for user-level apps.
            'user' => env('BOOKING_ZOOM_USER', 'me'),
            'timeout_seconds' => 10,
            // Guests wait in the waiting room until the host lets them in. Turn `join_before_host` on only
            // together with `waiting_room` off (Zoom ignores join_before_host while the waiting room is on).
            'waiting_room' => true,
            'join_before_host' => false,
        ],

        // CalDAV (iCloud, Fastmail, Nextcloud, any server) uses the same feed health policy and the same
        // address checks as a calendar subscription: https only, no private addresses unless
        // `feeds.allow_private_hosts` is on. The login goes to the server the host entered (host and port),
        // to pNN-caldav.icloud.com when the entered server is caldav.icloud.com, and to `allowed_hosts`.
        'caldav' => [
            'horizon_days' => 90,
            'mark_busy' => false,
            // Shared iCloud/Nextcloud calendars show the description to everyone with access: off by default.
            'include_guest_email' => false,
            'timeout_seconds' => 10,
            'allowed_hosts' => [],
            // Ports the server address may use (and a redirect may point to). 443 only by default.
            'allowed_ports' => [443],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Signature
    |--------------------------------------------------------------------------
    |
    | Cal.com signs the raw body with HMAC-SHA256 and sends the digest in
    | `X-Cal-Signature-256`. Both are configurable because a second provider
    | with the same shape should not need a second addon.
    |
    | `tolerance_seconds` bounds replay: a signature says nothing about *when*
    | it was made, so a captured delivery stays valid forever unless something
    | else limits it. Null switches the check off, which is only reasonable for
    | a provider that sends no timestamp.
    |
    */

    'signature' => [
        'header' => 'X-Cal-Signature-256',
        'algorithm' => 'sha256',
        'timestamp_header' => null,
        'tolerance_seconds' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limit
    |--------------------------------------------------------------------------
    |
    | Per minute, per IP. The endpoint writes rows, so it needs a brake even
    | though a valid signature is required to write anything.
    |
    */

    'rate_limit' => 60,

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | `php please booking:prune` deletes bookings whose appointment is older
    | than this. A booking carries a name and an address, so keeping every one
    | forever is the opposite of data minimisation. Null keeps everything.
    |
    */

    'keep_days' => 730,
];
