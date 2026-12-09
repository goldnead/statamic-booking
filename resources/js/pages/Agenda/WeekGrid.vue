<script setup>
import { computed } from 'vue';
import { Badge, Button } from '@statamic/cms/ui';
import { agendaKey, bookingLabel, eventTitle, formatDay, seatCount, formatTime, placeBookings, segments, statusClasses, statusColor, statusKey, statusSymbol } from './helpers';

const props = defineProps(['days', 'today', 'now', 'data', 'timezone', 'locale']);
defineEmits(['booking']);

const columns = computed(() => props.days.map((day) => {
    const override = props.data.overrides.find(({ date }) => date === day);
    return {
        day,
        override,
        windows: segments(props.data.windows[day] ?? [], day),
        blocks: segments(props.data.blocks, day),
        bookings: placeBookings(segments(props.data.bookings, day)),
    };
}));

const bounds = computed(() => {
    let start = 7;
    let end = 20;
    for (const column of columns.value) {
        // Blocks (a holiday can span days) do not stretch the grid; they are cut to it below.
        for (const item of [...column.windows, ...column.bookings]) {
            start = Math.min(start, Math.floor(item.start / 60));
            end = Math.max(end, Math.ceil(item.end / 60));
        }
    }
    return { start, end };
});

const hourHeight = 64;
const hours = computed(() => Array.from({ length: bounds.value.end - bounds.value.start }, (_, index) => bounds.value.start + index));
const position = (minute) => (minute / 60 - bounds.value.start) * hourHeight;
const clamp = (minute) => Math.min(Math.max(minute, bounds.value.start * 60), bounds.value.end * 60);
const intervalStyle = ({ start, end }) => ({ top: position(clamp(start)) + 'px', height: (position(clamp(end)) - position(clamp(start))) + 'px' });
const hourLabel = (hour) => formatTime(Date.UTC(2000, 0, 1, hour), props.locale, 'UTC');
const nowMinute = computed(() => {
    const parts = new Intl.DateTimeFormat('en', { timeZone: props.timezone, hourCycle: 'h23', hour: 'numeric', minute: 'numeric' })
        .formatToParts(props.now);
    return Number(parts.find(({ type }) => type === 'hour').value) * 60 + Number(parts.find(({ type }) => type === 'minute').value);
});
</script>

<template>
    <div class="overflow-x-auto">
        <div class="grid min-w-[55rem] grid-cols-[4.5rem_repeat(7,minmax(0,1fr))] overflow-hidden rounded-lg border border-content-border">
            <div class="border-e border-content-border bg-gray-50 dark:bg-gray-850"></div>
            <div v-for="{ day } in columns" :key="day"
                class="border-e border-content-border px-2 py-2 text-center text-sm font-medium last:border-e-0"
                :class="day === today ? 'bg-primary/10 dark:bg-primary/25' : 'bg-gray-50 dark:bg-gray-850'"
                :aria-current="day === today ? 'date' : undefined">
                {{ formatDay(day, locale, { weekday: 'short', day: 'numeric', month: 'short' }) }}
            </div>

            <div class="border-e border-content-border bg-gray-50 dark:bg-gray-850">
                <div v-for="hour in hours" :key="hour" :style="{ height: hourHeight + 'px' }"
                    class="border-t border-content-border px-2 pt-1 text-end text-xs tabular-nums text-gray-600 dark:text-gray-400">
                    {{ hourLabel(hour) }}
                </div>
            </div>

            <div v-for="column in columns" :key="column.day" class="relative min-w-0 border-e border-content-border last:border-e-0">
                <div v-for="hour in hours" :key="hour" :style="{ height: hourHeight + 'px' }"
                    class="border-t border-content-border bg-content-bg dark:bg-gray-900"></div>
                <div v-for="item in column.windows" :key="item.event.start"
                    :style="intervalStyle(item)" class="absolute inset-x-0 bg-success/15 dark:bg-success/20"
                    :title="column.override?.note || __(agendaKey(column.override ? 'adjusted' : 'available'))">
                    <span class="sr-only">{{ column.override?.note || __(agendaKey(column.override ? 'adjusted' : 'available')) }}</span>
                </div>
                <div v-if="column.override?.closed" class="agenda-block absolute inset-0 bg-gray-200/70 text-gray-400 dark:bg-gray-800/80 dark:text-gray-600"
                    :title="column.override.note || __(agendaKey('closed'))">
                    <span class="sr-only">{{ column.override.note || __(agendaKey('closed')) }}</span>
                </div>
                <div v-for="item in column.blocks" :key="item.event.id"
                    :style="intervalStyle(item)" class="agenda-block absolute inset-x-0 bg-gray-200/70 text-gray-400 dark:bg-gray-800/80 dark:text-gray-600"
                    :title="item.event.note || __(agendaKey('blocked'))">
                    <span class="sr-only">{{ item.event.note || __(agendaKey('blocked')) }}</span>
                </div>

                <div v-for="item in column.bookings" :key="item.event.id" class="absolute py-px"
                    :style="{ ...intervalStyle(item), insetInlineStart: (100 * item.column / item.width) + '%', width: (100 / item.width) + '%' }">
                    <Button variant="default" size="xs" class="agenda-event w-full min-w-0 items-start justify-start overflow-hidden"
                        :style="{ height: '100%', minHeight: '5px', paddingInline: '2px' }"
                        :title="bookingLabel(item.event, locale, timezone, item.event.name || __(agendaKey('unnamed')), __(statusKey(item.event.status)))"
                        :aria-label="bookingLabel(item.event, locale, timezone, item.event.name || __(agendaKey('unnamed')), __(statusKey(item.event.status)))"
                        @click="$emit('booking', item.event.id)">
                        <!-- The seat count sits in front and never shrinks; the title wraps (the box clips it, the tooltip has it all). -->
                        <Badge :color="statusColor(item.event.status)" :class="statusClasses(item.event.status)"
                            class="rounded-lg h-auto max-h-full min-h-0 w-full min-w-0 max-w-full items-start whitespace-normal py-px text-start leading-tight">
                            <span aria-hidden="true">{{ statusSymbol(item.event.status) }}</span>
                            <span v-if="seatCount(item.event)" class="shrink-0 font-semibold tabular-nums">{{ seatCount(item.event) }}</span>
                            <span class="min-w-0 break-words">{{ formatTime(item.event.start, locale, timezone) }} {{ eventTitle(item.event) || __(agendaKey('unnamed')) }}</span>
                        </Badge>
                    </Button>
                </div>

                <div v-if="column.day === today && nowMinute >= bounds.start * 60 && nowMinute < bounds.end * 60"
                    :style="{ top: position(nowMinute) + 'px' }"
                    class="pointer-events-none absolute inset-x-0 z-10 border-t-2 border-primary dark:border-focus-outline"
                    role="img" :aria-label="__(agendaKey('current_time'))"></div>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* The button wraps its content in a flex row of its own: it must take the width of the block, or a long title widens it past the column. */
.agenda-event > :deep(div) {
    width: 100%;
    min-width: 0;
    align-items: flex-start;
}

.agenda-block {
    background-image: repeating-linear-gradient(135deg, transparent 0 5px, color-mix(in srgb, currentColor 35%, transparent) 5px 6px);
}
</style>
