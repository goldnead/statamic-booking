<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Alert, Badge, Button, Card, CommandPaletteItem, ConfirmationModal, Description,
    DocsCallout, Dropdown, DropdownItem, DropdownMenu, Field, Header, Heading, Input, Panel, PanelHeader, Switch,
} from '@statamic/cms/ui';

/**
 * Connect, set up and disconnect the host's Google calendar.
 *
 * Page body in the shape of core's settings screens (Panel > PanelHeader > Card);
 * a destructive action lives in the header menu and asks in a ConfirmationModal.
 */
const props = defineProps({
    title: { type: String, required: true },
    configured: { type: Boolean, default: false },
    redirectUri: { type: String, required: true },
    connected: { type: Boolean, default: false },
    status: { type: String, default: null },
    healthReason: { type: String, default: null },
    calendarId: { type: String, default: 'primary' },
    readBusy: { type: Boolean, default: true },
    writeEvents: { type: Boolean, default: true },
    canRead: { type: Boolean, default: true },
    canWrite: { type: Boolean, default: true },
    fetchedAt: { type: String, default: null },
    lastError: { type: String, default: null },
    writeError: { type: String, default: null },
    writeFailedAt: { type: String, default: null },
    connectedAt: { type: String, default: null },
    eventCount: { type: Number, default: 0 },
    urls: { type: Object, required: true },
});

const form = ref({
    calendar_id: props.calendarId,
    read_busy: props.readBusy,
    write_events: props.writeEvents,
});
const saving = ref(false);
const confirmingDisconnect = ref(false);
const needsReauth = computed(() => props.status === 'reauth_required');

function save() {
    router.patch(props.urls.update, form.value, {
        preserveScroll: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
    });
}

function resync() {
    router.post(props.urls.resync, {}, { preserveScroll: true });
}

function disconnect() {
    router.delete(props.urls.disconnect, { onFinish: () => (confirmingDisconnect.value = false) });
}

function connect() {
    router.visit(props.urls.connect);
}
</script>

<template>
    <Head :title="[title, __('statamic-booking::messages.utility_nav')]" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="title" icon="calendar">
            <Dropdown v-if="connected">
                <DropdownMenu>
                    <DropdownItem
                        variant="destructive"
                        :text="__('statamic-booking::cp.google_disconnect')"
                        icon="trash"
                        @click="confirmingDisconnect = true"
                    />
                </DropdownMenu>
            </Dropdown>

            <CommandPaletteItem
                v-if="configured"
                category="Actions"
                :text="__(connected ? 'statamic-booking::cp.google_reconnect' : 'statamic-booking::cp.google_connect')"
                icon="calendar"
                :action="connect"
                prioritize
                v-slot="{ text }"
            >
                <Button :text="text" :variant="connected && !needsReauth ? 'default' : 'primary'" @click="connect" />
            </CommandPaletteItem>
        </Header>

        <Description class="mb-6">{{ __('statamic-booking::cp.google_intro') }}</Description>

        <Alert v-if="!configured" class="mb-6" variant="warning" :live="false">
            {{ __('statamic-booking::cp.google_not_configured') }}
        </Alert>
        <Alert v-if="needsReauth" class="mb-6" variant="error" :live="false">
            {{ __('statamic-booking::cp.google_reauth_hint') }}
        </Alert>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <Panel>
                <PanelHeader>
                    <Heading>{{ __('statamic-booking::cp.google_setup_title') }}</Heading>
                </PanelHeader>
                <Card class="space-y-4">
                    <Description>{{ __('statamic-booking::cp.google_setup_text') }}</Description>
                    <Field :label="__('statamic-booking::cp.google_redirect_uri')" :id="'google-redirect-uri'">
                        <Input id="google-redirect-uri" :model-value="redirectUri" read-only copyable />
                    </Field>
                </Card>
            </Panel>

            <Panel v-if="connected">
                <PanelHeader>
                    <Heading>{{ __('statamic-booking::cp.google_status') }}</Heading>
                    <Badge
                        pill
                        :color="needsReauth || healthReason ? 'red' : 'green'"
                        :text="__(needsReauth ? 'statamic-booking::cp.google_status_reauth' : 'statamic-booking::cp.google_status_connected')"
                    />
                </PanelHeader>
                <Card class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-sm text-gray-600 dark:text-gray-400">{{ __('statamic-booking::cp.google_last_read') }}</span>
                        <date-time v-if="fetchedAt" :of="fetchedAt" :options="{ relative: true }" />
                        <span v-else>{{ __('statamic-booking::cp.google_never') }}</span>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-sm text-gray-600 dark:text-gray-400">{{ __('statamic-booking::cp.google_events') }}</span>
                        <span class="tabular-nums">{{ eventCount }}</span>
                    </div>
                    <Alert v-if="lastError" variant="error" :live="false">
                        <strong>{{ __('statamic-booking::cp.google_last_error') }}:</strong> {{ lastError }}
                    </Alert>
                    <Alert v-if="writeError" variant="warning" :live="false">
                        <strong>{{ __('statamic-booking::cp.google_write_error') }}:</strong> {{ writeError }}
                        <date-time v-if="writeFailedAt" :of="writeFailedAt" :options="{ relative: true }" />
                    </Alert>
                    <Button size="sm" :text="__('statamic-booking::cp.google_resync')" @click="resync" />
                </Card>
            </Panel>
        </div>

        <Panel v-if="connected" class="mt-6">
            <PanelHeader>
                <Heading>{{ __('statamic-booking::cp.google_settings') }}</Heading>
            </PanelHeader>
            <Card class="space-y-6">
                <Field
                    :label="__('statamic-booking::cp.google_calendar_id')"
                    :instructions="__('statamic-booking::cp.google_calendar_id_instructions')"
                    id="google-calendar-id"
                >
                    <Input id="google-calendar-id" v-model="form.calendar_id" autocomplete="off" />
                </Field>
                <Field
                    inline
                    :label="__('statamic-booking::cp.google_read_busy')"
                    :instructions="__('statamic-booking::cp.google_read_busy_instructions')"
                    id="google-read-busy"
                >
                    <Switch id="google-read-busy" v-model="form.read_busy" :disabled="!canRead" />
                </Field>
                <Field
                    inline
                    :label="__('statamic-booking::cp.google_write_events')"
                    :instructions="__('statamic-booking::cp.google_write_events_instructions')"
                    id="google-write-events"
                >
                    <Switch id="google-write-events" v-model="form.write_events" :disabled="!canWrite" />
                </Field>
                <div>
                    <Button variant="primary" :text="__('Save')" :loading="saving" @click="save" />
                </div>
            </Card>
        </Panel>

        <ConfirmationModal
            v-model:open="confirmingDisconnect"
            :title="__('statamic-booking::cp.google_disconnect')"
            :body-text="__('statamic-booking::cp.google_disconnect_confirm')"
            :button-text="__('statamic-booking::cp.google_disconnect')"
            danger
            @confirm="disconnect"
        />

        <DocsCallout :topic="title" url="https://github.com/goldnead/statamic-booking#google-calendar" />
    </div>
</template>
