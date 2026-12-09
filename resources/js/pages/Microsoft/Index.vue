<script setup>
import ExternalCalendarSettings from '../../components/ExternalCalendarSettings.vue';

defineOptions({ inheritAttrs: false });
</script>

<template>
    <ExternalCalendarSettings v-bind="$attrs" provider="microsoft" docs-url="https://github.com/goldnead/statamic-booking#microsoft-365--outlook" />
</template>
