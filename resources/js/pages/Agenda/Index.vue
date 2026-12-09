<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import { Alert, Badge, Button, ButtonGroup, Card, CommandPaletteItem, Header, Heading, Select, Skeleton, Switch, Text } from '@statamic/cms/ui';
import BookingStack from './BookingStack.vue';
import MonthGrid from './MonthGrid.vue';
import WeekGrid from './WeekGrid.vue';
import { agendaKey, fetchJson, formatDay, hostDate, move, statusClasses, statusColor, statusKey, statusSymbol, visibleDays } from './helpers';

const props = defineProps({
    agendaUrl: String,
    eventsUrl: String,
    bookingUrl: String,
    sessionUrl: String,
    hosts: { type: Array, default: () => [] },
    host: { type: Number, default: null },
    timezone: String,
    locale: String,
    view: String,
    date: String,
    cancelled: Boolean,
    statuses: Array,
});

const now = ref(new Date());
const today = computed(() => hostDate(now.value, props.timezone));
const days = computed(() => visibleDays(props.date, props.view));
const data = ref(null);
const failed = ref(false);
const retry = ref(0);
const selection = ref(null);
let timer;

onMounted(() => { timer = window.setInterval(() => { now.value = new Date(); }, 30_000); });
onUnmounted(() => window.clearInterval(timer));

watch([() => days.value[0], () => days.value.at(-1), () => props.cancelled, () => props.timezone, () => props.host, retry], async ([from, to, cancelled], _, cleanup) => {
    const request = new AbortController();
    cleanup(() => request.abort());
    data.value = null;
    failed.value = false;
    const url = new URL(props.eventsUrl, window.location.origin);
    url.search = new URLSearchParams({ from, to, ...(cancelled ? { cancelled: '1' } : {}), ...(props.host ? { host: String(props.host) } : {}) });

    try {
        const result = await fetchJson(url, request.signal);
        if (!request.signal.aborted) data.value = result;
    } catch {
        if (!request.signal.aborted) failed.value = true;
    }
}, { immediate: true });

// The arguments of a click are worked out from the props of the moment. A second click before the
// first visit has landed would step from the old date again (or one period too far once the props
// arrive in between), so a visit in flight blocks further steps. onFinish also fires when a visit is
// cancelled or fails, so the lock cannot stick.
const navigating = ref(false);

function navigate(view = props.view, date = props.date, cancelled = props.cancelled, host = props.host) {
    if (navigating.value) return;
    navigating.value = true;

    router.get(props.agendaUrl, { view, date, ...(cancelled ? { cancelled: '1' } : {}), ...(host ? { host } : {}) }, {
        preserveState: true,
        preserveScroll: true,
        onFinish: () => { navigating.value = false; },
    });
}

const dayTitle = (day) => formatDay(day, props.locale, { day: 'numeric', month: 'short', year: 'numeric' });
</script>

<template>
    <Head :title="__(agendaKey('title'))" />
    <div class="mx-auto max-w-page" data-max-width-wrapper>
        <Header :title="__(agendaKey('title'))" icon="calendar">
            <Text variant="subtle" :text="__(agendaKey('host_timezone'), { zone: timezone })" />
        </Header>

        <CommandPaletteItem :text="[__('Utilities'), __(agendaKey('title'))]" :url="agendaUrl" icon="calendar" prioritize />

        <Card class="space-y-4" :aria-busy="navigating">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <Heading :level="2" :text="view === 'month'
                    ? formatDay(date, locale, { month: 'long', year: 'numeric' })
                    : __(agendaKey('week_range'), { start: dayTitle(days[0]), end: dayTitle(days.at(-1)) })" />

                <div class="flex flex-wrap gap-2">
                    <ButtonGroup>
                        <Button size="sm" :text="__(agendaKey('previous'))" @click="navigate(view, move(date, view, -1))" />
                        <Button size="sm" :text="__(agendaKey('today'))" @click="navigate(view, today)" />
                        <Button size="sm" :text="__(agendaKey('next'))" @click="navigate(view, move(date, view, 1))" />
                    </ButtonGroup>
                    <ButtonGroup>
                        <Button v-for="mode in ['week', 'month']" :key="mode" size="sm"
                            :text="__(agendaKey(mode))" :variant="view === mode ? 'pressed' : 'default'"
                            :aria-pressed="view === mode" @click="navigate(mode)" />
                    </ButtonGroup>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                <label class="flex w-fit items-center gap-2 text-sm">
                    <Switch :model-value="cancelled" @update:model-value="navigate(view, date, $event)" />
                    {{ __(agendaKey('show_cancelled')) }}
                </label>

                <Select v-if="hosts.length > 1" class="w-56" :aria-label="__(agendaKey('host'))" clearable
                    :placeholder="__(agendaKey('all_hosts'))" :options="hosts" :model-value="host"
                    @update:model-value="navigate(view, date, cancelled, $event)" />
            </div>

            <div v-if="failed" class="space-y-2" role="alert">
                <Alert variant="error" :text="__(agendaKey('load_error'))" />
                <Button size="sm" :text="__(agendaKey('retry'))" @click="retry++" />
            </div>
            <div v-else-if="!data" role="status" class="space-y-2">
                <Text variant="subtle" :text="__(agendaKey('loading'))" />
                <Skeleton class="h-56 w-full rounded-lg" />
            </div>
            <template v-else>
                <div v-if="!data.bookings.length" role="status" class="rounded-lg border border-content-border bg-gray-50 px-4 py-3 dark:bg-gray-850">
                    <Text variant="subtle" :text="__(agendaKey('empty'))" />
                </div>
                <MonthGrid v-if="view === 'month'" :days="days" :date="date" :today="today" :data="data"
                    :timezone="timezone" :locale="locale" @booking="selection = $event" @day="navigate('week', $event)" />
                <WeekGrid v-else :days="days" :today="today" :now="now" :data="data"
                    :timezone="timezone" :locale="locale" @booking="selection = $event" />

                <div class="flex flex-wrap items-center gap-2">
                    <Badge v-for="status in statuses" :key="status" pill :color="statusColor(status)" :class="statusClasses(status)">
                        <span aria-hidden="true">{{ statusSymbol(status) }}</span>
                        <span>{{ __(statusKey(status)) }}</span>
                    </Badge>
                    <Badge pill color="green" :text="__(agendaKey('available'))" />
                    <Badge pill :text="__(agendaKey('blocked'))" />
                    <Badge pill :text="__(agendaKey('closed'))" />
                </div>
            </template>
        </Card>
    </div>
    <BookingStack :booking-id="selection" :booking-url="bookingUrl" :session-url="sessionUrl" :timezone="timezone" :locale="locale"
        @close="selection = null" @changed="retry++" />
</template>
