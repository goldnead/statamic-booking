<script setup>
import { computed, ref, watch } from 'vue';
import { Alert, Badge, Button, Card, Panel, PanelHeader, Skeleton, Stack, Text } from '@statamic/cms/ui';
import { agendaKey, fetchJson, formatInstant, statusClasses, statusColor, statusKey, statusSymbol } from './helpers';

const props = defineProps(['bookingId', 'bookingUrl', 'timezone', 'locale']);
const emit = defineEmits(['close']);
const detail = ref(null);
const failed = ref(false);

watch(() => props.bookingId, async (id, _, cleanup) => {
    if (id === null) return;
    const request = new AbortController();
    cleanup(() => request.abort());
    detail.value = null;
    failed.value = false;

    try {
        const result = await fetchJson(props.bookingUrl.replace('BOOKING_ID', id), request.signal);
        if (!request.signal.aborted) detail.value = result;
    } catch {
        if (!request.signal.aborted) failed.value = true;
    }
});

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
            <PanelHeader :title="detail?.name || __(agendaKey('details'))" />
            <Card>
                <Alert v-if="failed" variant="error" :text="__(agendaKey('detail_error'))" />
                <div v-else-if="!detail" role="status" class="space-y-2">
                    <Text variant="subtle" :text="__(agendaKey('detail_loading'))" />
                    <Skeleton class="h-24 w-full rounded-lg" />
                </div>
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
