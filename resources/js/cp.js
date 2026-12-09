/**
 * Control Panel entry.
 *
 * Statamic 6 mounts an Inertia + Vue SPA; an addon page is registered by the
 * exact name its controller passes to `Inertia::render()`.
 */

import AgendaIndex from './pages/Agenda/Index.vue';
import BookingsIndex from './pages/Bookings/Index.vue';
import SetupIndex from './pages/Setup/Index.vue';
import SetupRequired from './pages/SetupRequired.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-booking::Setup/Index', SetupIndex);
    Statamic.$inertia.register('statamic-booking::Bookings/Index', BookingsIndex);
    Statamic.$inertia.register('statamic-booking::Agenda/Index', AgendaIndex);
    Statamic.$inertia.register('statamic-booking::SetupRequired', SetupRequired);
});
