<script setup>
import { ref, watch } from 'vue';
import { Fieldtype } from '@statamic/cms';
import { Alert, Input, Select } from '@statamic/cms/ui';
import { fetchJson } from './pages/Agenda/helpers';

const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose, isReadOnly, update } = Fieldtype.use(emit, props);
defineExpose(expose);

const date = ref('');
const options = ref([]);
const loading = ref(false);
const failed = ref(false);

watch(date, async (value, _, cleanup) => {
    update(null);
    options.value = [];
    failed.value = false;
    loading.value = Boolean(value);
    if (!value) return;

    const request = new AbortController();
    cleanup(() => request.abort());
    const url = new URL(props.config.url, window.location.origin);
    url.searchParams.set('date', value);
    try {
        const { slots } = await fetchJson(url, request.signal);
        const format = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
            hour: 'numeric', minute: '2-digit', timeZone: props.config.timezone, timeZoneName: 'short',
        });
        if (!request.signal.aborted) {
            options.value = slots.map((start) => ({ value: start, label: format.format(new Date(start)) }));
        }
    } catch {
        if (!request.signal.aborted) failed.value = true;
    } finally {
        if (!request.signal.aborted) loading.value = false;
    }
});
</script>

<template>
    <div class="space-y-2">
        <Input :id="id" v-model="date" :read-only="isReadOnly" type="date" :min="config.today" />
        <Alert v-if="failed" variant="error" :text="__('statamic-booking::cp.proposal_slots_error')" />
        <Select v-else-if="date" :model-value="value" :options="options" :read-only="isReadOnly" :disabled="loading || !options.length"
            :aria-label="__('statamic-booking::cp.proposal_time')"
            :placeholder="__('statamic-booking::cp.' + (loading ? 'proposal_loading' : (options.length ? 'proposal_time' : 'proposal_no_slots')))"
            clearable @update:model-value="update" />
    </div>
</template>
