<script setup>
import { computed } from 'vue';
import { Badge, Button, Text } from '@statamic/cms/ui';
import { agendaKey, bookingLabel, eventTitle, formatDay, formatTime, seatCount, segments, statusClasses, statusColor, statusKey, statusSymbol } from './helpers';

const props = defineProps(['days', 'date', 'today', 'data', 'timezone', 'locale']);
defineEmits(['booking', 'day']);

const cells = computed(() => props.days.map((day) => ({
    day,
    bookings: segments(props.data.bookings, day),
    blocks: segments(props.data.blocks, day),
    override: props.data.overrides.find(({ date }) => date === day),
    windows: props.data.windows[day] ?? [],
})));
</script>

<template>
    <div class="overflow-x-auto">
        <div class="grid min-w-[49rem] grid-cols-[repeat(7,minmax(0,1fr))] overflow-hidden rounded-lg border-s border-t border-content-border">
            <div v-for="day in days.slice(0, 7)" :key="day"
                class="border-e border-b border-content-border bg-gray-50 px-2 py-2 text-sm font-medium dark:bg-gray-850">
                {{ formatDay(day, locale, { weekday: 'short' }) }}
            </div>
            <div v-for="cell in cells" :key="cell.day"
                class="min-h-36 min-w-0 space-y-1 border-e border-b border-content-border p-2"
                :class="cell.override?.closed || cell.day.slice(0, 7) !== date.slice(0, 7)
                    ? 'bg-gray-100 dark:bg-gray-850'
                    : 'bg-content-bg dark:bg-gray-900'">
                <Button size="xs" :variant="cell.day === today ? 'primary' : 'ghost'"
                    :text="formatDay(cell.day, locale, { day: 'numeric' })"
                    :aria-current="cell.day === today ? 'date' : undefined"
                    :aria-label="__(agendaKey('open_week'), { date: formatDay(cell.day, locale, { dateStyle: 'full' }) })"
                    @click="$emit('day', cell.day)" />

                <div v-if="cell.override?.closed" :title="cell.override.note || __(agendaKey('closed'))">
                    <Text size="xs" variant="subtle" :text="__(agendaKey('closed'))" />
                </div>
                <div v-else-if="cell.windows.length || cell.override" :title="cell.override?.note || __(agendaKey(cell.override ? 'adjusted' : 'available'))"
                    class="rounded-sm bg-success/15 px-1 text-xs tabular-nums dark:bg-success/20">
                    <div v-for="window in cell.windows" :key="window.start">
                        {{ __(agendaKey('time_range'), {
                            start: formatTime(window.start, locale, timezone), end: formatTime(window.end, locale, timezone),
                        }) }}
                    </div>
                </div>
                <div v-if="cell.blocks.length" :title="cell.blocks.map(({ event }) => event.note || __(agendaKey('blocked'))).join(', ')">
                    <Text size="xs" variant="subtle" :text="__(agendaKey('blocked'))" />
                </div>

                <Button v-for="{ event } in cell.bookings.slice(0, 3)" :key="event.id"
                    size="xs" variant="ghost" class="w-full min-w-0 justify-start"
                    :title="bookingLabel(event, locale, timezone, event.name || __(agendaKey('unnamed')), __(statusKey(event.status)))"
                    :aria-label="bookingLabel(event, locale, timezone, event.name || __(agendaKey('unnamed')), __(statusKey(event.status)))"
                    @click="$emit('booking', event.id)">
                    <Badge pill :color="statusColor(event.status)" :class="statusClasses(event.status)" class="max-w-full">
                        <span aria-hidden="true">{{ statusSymbol(event.status) }}</span>
                        <span v-if="seatCount(event)" class="shrink-0 font-semibold tabular-nums">{{ seatCount(event) }}</span>
                        <span class="truncate">{{ formatTime(event.start, locale, timezone) }} {{ eventTitle(event) || __(agendaKey('unnamed')) }}</span>
                    </Badge>
                </Button>
                <Button v-if="cell.bookings.length > 3" size="xs" variant="ghost"
                    :text="__(agendaKey('more'), { count: cell.bookings.length - 3 })" @click="$emit('day', cell.day)" />
            </div>
        </div>
    </div>
</template>
