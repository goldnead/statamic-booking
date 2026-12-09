<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Alert, Badge, Button, Card, Checkbox, CommandPaletteItem, ConfirmationModal, Description,
    DocsCallout, Dropdown, DropdownItem, DropdownMenu, Field, Header, Heading, Input, Panel, PanelHeader, Radio, RadioGroup,
} from '@statamic/cms/ui';

/**
 * Connect Google accounts, tick their calendars and choose where bookings are written.
 *
 * Page body in the shape of core's settings screens (Panel > PanelHeader > Card);
 * disconnecting asks in a ConfirmationModal. Several accounts can be connected: the ticks
 * (busy times to respect) are per calendar, the target (where events go) is one for the whole site.
 */
const props = defineProps({
    title: { type: String, required: true },
    configured: { type: Boolean, default: false },
    redirectUri: { type: String, required: true },
    accounts: { type: Array, default: () => [] },
    writeError: { type: String, default: null },
    writeFailedAt: { type: String, default: null },
    eventCount: { type: Number, default: 0 },
    urls: { type: Object, required: true },
});

const entries = computed(() => props.accounts.flatMap((account) => account.calendars));
const read = ref([]);
// 0 stands for "write no events": a radio needs a value for that choice too.
const target = ref(0);
const saving = ref(false);
const disconnecting = ref(null);

function reset() {
    read.value = entries.value.filter((entry) => entry.readBusy).map((entry) => entry.id);
    target.value = entries.value.find((entry) => entry.isTarget)?.id ?? 0;
}
reset();
watch(() => props.accounts, reset);

const connected = computed(() => props.accounts.length > 0);
const needsReauth = computed(() => props.accounts.some((account) => account.status === 'reauth_required'));
const writableTargets = computed(() => entries.value.filter((entry) => entry.writable));

function toggle(id, on) {
    read.value = on ? [...new Set([...read.value, id])] : read.value.filter((value) => value !== id);
}

function save() {
    router.patch(props.urls.update, { read: read.value, target: target.value || null }, {
        preserveScroll: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
    });
}

const resync = () => router.post(props.urls.resync, {}, { preserveScroll: true });
const refreshList = (account) => router.post(account.urls.refresh, {}, { preserveScroll: true });
const connect = () => router.visit(props.urls.connect);

function disconnect() {
    router.delete(disconnecting.value.urls.disconnect, { onFinish: () => (disconnecting.value = null) });
}
</script>

<template>
    <Head :title="[title, __('statamic-booking::messages.utility_nav')]" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="title" icon="calendar">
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
        <Alert v-if="writeError" class="mb-6" variant="warning" :live="false">
            <strong>{{ __('statamic-booking::cp.google_write_error') }}:</strong> {{ writeError }}
            <date-time v-if="writeFailedAt" :of="writeFailedAt" :options="{ relative: true }" />
        </Alert>

        <Panel class="mb-6">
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

        <template v-if="connected">
            <Description class="mb-4">{{ __('statamic-booking::cp.google_calendars_help') }}</Description>

            <RadioGroup v-model="target" class="space-y-6">
                <Panel v-for="account in accounts" :key="account.id">
                    <PanelHeader>
                        <Heading>{{ account.email || __('statamic-booking::cp.google_account') + ' ' + account.id }}</Heading>
                        <Badge
                            pill
                            :color="account.status === 'reauth_required' ? 'red' : 'green'"
                            :text="__(account.status === 'reauth_required' ? 'statamic-booking::cp.google_status_reauth' : 'statamic-booking::cp.google_status_connected')"
                        />
                        <Dropdown>
                            <DropdownMenu>
                                <DropdownItem :text="__('statamic-booking::cp.google_refresh_calendars')" icon="sync" @click="refreshList(account)" />
                                <DropdownItem
                                    variant="destructive"
                                    :text="__('statamic-booking::cp.google_disconnect')"
                                    icon="trash"
                                    @click="disconnecting = account"
                                />
                            </DropdownMenu>
                        </Dropdown>
                    </PanelHeader>
                    <Card class="space-y-4">
                        <Alert v-if="account.lastError" variant="error" :live="false">{{ account.lastError }}</Alert>
                        <Description v-if="!account.calendars.length">{{ __('statamic-booking::cp.google_no_calendars') }}</Description>

                        <div v-for="entry in account.calendars" :key="entry.id" class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
                            <div class="min-w-0 space-y-1">
                                <Checkbox
                                    :model-value="read.includes(entry.id)"
                                    :label="entry.summary"
                                    :description="entry.calendarId !== entry.summary ? entry.calendarId : null"
                                    :disabled="!account.canRead"
                                    @update:model-value="toggle(entry.id, $event)"
                                />
                                <p v-if="read.includes(entry.id) && entry.lastError" class="text-sm text-red-600 dark:text-red-400">
                                    {{ __('statamic-booking::cp.google_read_error') }}: {{ entry.lastError }}
                                </p>
                                <p v-else-if="read.includes(entry.id) && entry.healthReason" class="text-sm text-amber-700 dark:text-amber-400">
                                    {{ __('statamic-booking::cp.google_unhealthy') }}
                                </p>
                                <p v-else-if="read.includes(entry.id) && entry.readBusy" class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ __('statamic-booking::cp.google_last_read') }}:
                                    <date-time v-if="entry.fetchedAt" :of="entry.fetchedAt" :options="{ relative: true }" />
                                    <span v-else>{{ __('statamic-booking::cp.google_never') }}</span>
                                </p>
                            </div>
                            <Radio
                                v-if="entry.writable"
                                :value="entry.id"
                                :label="__('statamic-booking::cp.google_calendars_target')"
                                :disabled="!account.canWrite"
                            />
                        </div>
                    </Card>
                </Panel>

                <Panel>
                    <Card class="space-y-4">
                        <Radio :value="0" :label="__('statamic-booking::cp.google_target_none')" />
                        <div class="flex flex-wrap items-center gap-3">
                            <Button variant="primary" :text="__('Save')" :loading="saving" @click="save" />
                            <Button :text="__('statamic-booking::cp.google_resync')" @click="resync" />
                            <span class="text-sm text-gray-600 dark:text-gray-400">
                                {{ __('statamic-booking::cp.google_events') }}: <span class="tabular-nums">{{ eventCount }}</span>
                            </span>
                        </div>
                    </Card>
                </Panel>
            </RadioGroup>
        </template>

        <ConfirmationModal
            :open="disconnecting !== null"
            :title="__('statamic-booking::cp.google_disconnect')"
            :body-text="__('statamic-booking::cp.google_disconnect_confirm')"
            :button-text="__('statamic-booking::cp.google_disconnect')"
            danger
            @update:open="(open) => open || (disconnecting = null)"
            @confirm="disconnect"
        />

        <DocsCallout :topic="title" url="https://github.com/goldnead/statamic-booking#google-calendar" />
    </div>
</template>
