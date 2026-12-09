<script setup>
import { Fieldtype } from '@statamic/cms';
import { router } from '@statamic/cms/inertia';
import { Select } from '@statamic/cms/ui';

/**
 * Whose hours the availability screen shows. Choosing a host loads the screen again with `?host=`,
 * the same page a link would reach; the save button of the form already sends that host along.
 */
const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose, isReadOnly } = Fieldtype.use(emit, props);
defineExpose(expose);

function visit(host) {
    if (host === props.config.selected) return;
    router.get(props.config.url, { host });
}
</script>

<template>
    <Select :id="id" :read-only="isReadOnly" :model-value="config.selected" :options="config.options" @update:model-value="visit" />
</template>
