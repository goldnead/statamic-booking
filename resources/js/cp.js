/**
 * Control Panel entry.
 *
 * Statamic 6 mounts an Inertia + Vue SPA; an addon page is registered by the
 * exact name its controller passes to `Inertia::render()`.
 */

import AgendaIndex from './pages/Agenda/Index.vue';
import BookingsIndex from './pages/Bookings/Index.vue';
import CalDavIndex from './pages/CalDav/Index.vue';
import CalendarSubscription from './CalendarSubscription.vue';
import ConnectedIndex from './pages/Connected/Index.vue';
import DurationUnit from './DurationUnit.vue';
import GoogleIndex from './pages/Google/Index.vue';
import HostSwitcher from './HostSwitcher.vue';
import ProposalSlot from './ProposalSlot.vue';
import MicrosoftIndex from './pages/Microsoft/Index.vue';
import SetupIndex from './pages/Setup/Index.vue';
import SetupRequired from './pages/SetupRequired.vue';
import SingleLinksIndex from './pages/SingleLinks/Index.vue';

Statamic.booting(() => {
    Statamic.$components.register('calendar_subscription-fieldtype', CalendarSubscription);
    Statamic.$components.register('host_switcher-fieldtype', HostSwitcher);
    Statamic.$components.register('proposal_slot-fieldtype', ProposalSlot);
    Statamic.$components.register('duration_unit-fieldtype', DurationUnit);
    Statamic.$inertia.register('statamic-booking::Setup/Index', SetupIndex);
    Statamic.$inertia.register('statamic-booking::Bookings/Index', BookingsIndex);
    Statamic.$inertia.register('statamic-booking::Google/Index', GoogleIndex);
    Statamic.$inertia.register('statamic-booking::Microsoft/Index', MicrosoftIndex);
    Statamic.$inertia.register('statamic-booking::CalDav/Index', CalDavIndex);
    Statamic.$inertia.register('statamic-booking::Connected/Index', ConnectedIndex);
    Statamic.$inertia.register('statamic-booking::Agenda/Index', AgendaIndex);
    Statamic.$inertia.register('statamic-booking::SetupRequired', SetupRequired);
    Statamic.$inertia.register('statamic-booking::SingleLinks/Index', SingleLinksIndex);
});
