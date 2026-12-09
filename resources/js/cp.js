/**
 * Control Panel entry.
 *
 * Statamic 6 mounts an Inertia + Vue SPA; an addon page is registered by the
 * exact name its controller passes to `Inertia::render()`.
 */

import BookingsIndex from './pages/Bookings/Index.vue';
import GoogleIndex from './pages/Google/Index.vue';
import SetupIndex from './pages/Setup/Index.vue';
import SetupRequired from './pages/SetupRequired.vue';

Statamic.booting(() => {
    Statamic.$components.register('calendar_subscription-fieldtype', import.meta.glob('./CalendarSubscription.vue', { eager: true, import: 'default' })['./CalendarSubscription.vue']);
    Statamic.$inertia.register('statamic-booking::Setup/Index', SetupIndex);
    Statamic.$inertia.register('statamic-booking::Bookings/Index', BookingsIndex);
    Statamic.$inertia.register('statamic-booking::Google/Index', GoogleIndex);
    Statamic.$inertia.register('statamic-booking::SetupRequired', SetupRequired);
});
