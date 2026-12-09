<script setup>
import ExternalCalendarSettings from '../../components/ExternalCalendarSettings.vue';

defineOptions({ inheritAttrs: false });
</script>

<template>
    <ExternalCalendarSettings v-bind="$attrs" provider="google" docs-url="https://github.com/goldnead/statamic-booking#google-calendar" />
</template>
