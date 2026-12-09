<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Card, ConfirmationModal, Panel, PanelHeader, Skeleton, Stack, Text } from '@statamic/cms/ui';
import { agendaKey, fetchJson, formatInstant, statusClasses, statusColor, statusKey, statusSymbol } from './helpers';

const props = defineProps(['bookingId', 'bookingUrl', 'sessionUrl', 'timezone', 'locale']);
const emit = defineEmits(['close', 'changed']);
const detail = ref(null);
const failed = ref(false);
const confirming = ref(false);
const busy = ref(false);

// A group session is `s<id>` in the calendar (its guests are not drawn one by one); a booking is its number.
const isSession = (id) => typeof id === 'string' && id.startsWith('s');

watch(() => props.bookingId, async (id, _, cleanup) => {
    if (id === null) return;
    const request = new AbortController();
    cleanup(() => request.abort());
    detail.value = null;
    failed.value = false;

    try {
        const url = isSession(id) ? props.sessionUrl.replace('SESSION_ID', id.slice(1)) : props.bookingUrl.replace('BOOKING_ID', id);
        const result = await fetchJson(url, request.signal);
        if (!request.signal.aborted) detail.value = result;
    } catch {
        if (!request.signal.aborted) failed.value = true;
    }
});

function cancelSession() {
    router.post(detail.value.cancel_url, {}, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onSuccess: () => emit('changed'),
        onFinish: () => {
            busy.value = false;
            confirming.value = false;
            emit('close');
        },
    });
}

const videoUrl = computed(() => {
    try {
        const url = new URL(detail.value?.meeting_url);
        return ['https:', 'http:'].includes(url.protocol) ? url.href : null;
    } catch {
        return null;
    }
});

function displayTime(instant, zone) {
    try {
        return formatInstant(instant, props.locale, zone, { dateStyle: 'medium', timeStyle: 'short' });
    } catch {
        // A provider can supply a timezone unknown to the browser.
        return null;
    }
}
</script>

<template>
    <Stack :open="bookingId !== null" size="narrow" :title="__(agendaKey('details'))" icon="calendar"
        @update:open="!$event && emit('close')">
        <Panel>
            <PanelHeader :title="detail?.name || detail?.event_type || __(agendaKey('details'))" />
            <Card>
                <Alert v-if="failed" variant="error" :text="__(agendaKey('detail_error'))" />
                <div v-else-if="!detail" role="status" class="space-y-2">
                    <Text variant="subtle" :text="__(agendaKey('detail_loading'))" />
                    <Skeleton class="h-24 w-full rounded-lg" />
                </div>
                <template v-else-if="detail.kind === 'session'">
                    <dl class="mb-4 space-y-3 break-words text-sm">
                        <div>
                            <dt class="font-medium">{{ __(agendaKey('event_type')) }}</dt>
                            <dd>{{ detail.event_type }}</dd>
                        </div>
                        <div v-if="detail.host">
                            <dt class="font-medium">{{ __(agendaKey('host')) }}</dt>
                            <dd>{{ detail.host }}</dd>
                        </div>
                        <div v-if="displayTime(detail.start, timezone)">
                            <dt class="font-medium">{{ __(agendaKey('host_timezone'), { zone: timezone }) }}</dt>
                            <dd>{{ __(agendaKey('time_range'), { start: displayTime(detail.start, timezone), end: displayTime(detail.end, timezone) }) }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium">{{ __(agendaKey('session_guests')) }}</dt>
                            <dd>{{ __(agendaKey('session_seats'), { taken: detail.seats_taken, capacity: detail.capacity }) }}</dd>
                        </div>
                    </dl>
                    <Text v-if="!detail.guests.length" variant="subtle" :text="__(agendaKey('session_no_guests'))" />
                    <ul v-else class="mb-4 divide-y divide-gray-200 text-sm dark:divide-gray-700">
                        <li v-for="guest in detail.guests" :key="guest.id" class="flex items-center justify-between gap-3 py-2">
                            <span class="min-w-0 break-words">{{ guest.name || __(agendaKey('unnamed')) }}</span>
                            <Badge pill :color="statusColor(guest.status)" :class="statusClasses(guest.status)">
                                <span aria-hidden="true">{{ statusSymbol(guest.status) }}</span>
                                <span>{{ __(statusKey(guest.status)) }}</span>
                            </Badge>
                        </li>
                    </ul>
                    <Button v-if="detail.can_cancel" variant="danger" :text="__(agendaKey('cancel_session'))" @click="confirming = true" />
                    <ConfirmationModal
                        v-model:open="confirming"
                        :title="__(agendaKey('cancel_session'))"
                        :body-text="__(agendaKey('cancel_session_confirm'))"
                        :button-text="__(agendaKey('cancel_session'))"
                        :busy="busy"
                        danger
                        @confirm="cancelSession"
                    />
                </template>
                <template v-else>
                    <Badge pill :color="statusColor(detail.status)" :class="statusClasses(detail.status)">
                        <span aria-hidden="true">{{ statusSymbol(detail.status) }}</span>
                        <span>{{ __(statusKey(detail.status)) }}</span>
                    </Badge>
                    <dl class="my-4 space-y-3 break-words text-sm">
                        <div v-if="detail.email">
                            <dt class="font-medium">{{ __(agendaKey('email')) }}</dt>
                            <dd>{{ detail.email }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium">{{ __(agendaKey('event_type')) }}</dt>
                            <dd>{{ detail.event_type || detail.endpoint }}</dd>
                        </div>
                        <div v-if="detail.start">
                            <dt class="font-medium">{{ __(agendaKey('host_timezone'), { zone: timezone }) }}</dt>
                            <dd>{{ __(agendaKey('time_range'), { start: displayTime(detail.start, timezone), end: displayTime(detail.end, timezone) }) }}</dd>
                        </div>
                        <div v-if="detail.start && detail.timezone && displayTime(detail.start, detail.timezone)">
                            <dt class="font-medium">{{ __(agendaKey('guest_timezone'), { zone: detail.timezone }) }}</dt>
                            <dd>{{ __(agendaKey('time_range'), { start: displayTime(detail.start, detail.timezone), end: displayTime(detail.end, detail.timezone) }) }}</dd>
                        </div>
                        <div v-if="detail.duration_minutes !== null">
                            <dt class="font-medium">{{ __(agendaKey('duration')) }}</dt>
                            <dd>{{ __(agendaKey('minutes'), { count: detail.duration_minutes }) }}</dd>
                        </div>
                        <div v-if="detail.location && !videoUrl">
                            <dt class="font-medium">{{ __('statamic-booking::cp.location_value') }}</dt>
                            <dd>{{ detail.location }}</dd>
                        </div>
                        <div v-if="detail.conference_note">
                            <dt class="font-medium">{{ __('statamic-booking::cp.conference_provider') }}</dt>
                            <dd role="status">{{ detail.conference_note }}</dd>
                        </div>
                        <div v-if="detail.price_cents !== null && detail.currency">
                            <dt class="font-medium">{{ __('statamic-booking::cp.price') }}</dt>
                            <dd>{{ new Intl.NumberFormat(locale, { style: 'currency', currency: detail.currency }).format(detail.price_cents / 100) }}</dd>
                        </div>
                    </dl>
                    <div v-if="detail.labelled_answers?.length" class="my-4 space-y-2 break-words text-sm">
                        <p class="font-medium">{{ __(agendaKey('answers')) }}</p>
                        <dl>
                            <div v-for="{ handle, label, value } in detail.labelled_answers" :key="handle">
                                <dt>{{ label }}</dt>
                                <dd class="whitespace-pre-wrap">{{ typeof value === 'boolean' ? __('statamic-booking::native.answer_' + (value ? 'yes' : 'no')) : value }}</dd>
                            </div>
                        </dl>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="videoUrl" :href="videoUrl" target="_blank" :text="__(agendaKey('video'))" />
                        <Button :href="detail.listing_url" :text="__(agendaKey('open_listing'))" />
                    </div>
                </template>
            </Card>
        </Panel>
    </Stack>
</template>
