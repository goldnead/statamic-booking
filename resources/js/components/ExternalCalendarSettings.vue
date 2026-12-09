<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Alert, Badge, Button, Card, Checkbox, CommandPaletteItem, ConfirmationModal, Description,
    DocsCallout, Dropdown, DropdownItem, DropdownMenu, Field, Header, Heading, Input, Panel, PanelHeader, Radio, RadioGroup, Select,
} from '@statamic/cms/ui';

const props = defineProps({
    title: { type: String, required: true },
    hosts: { type: Array, default: () => [] },
    provider: { type: String, required: true },
    docsUrl: { type: String, required: true },
    currentTarget: { type: Object, default: null },
    hostTargets: { type: Array, default: () => [] },
    configured: { type: Boolean, default: false },
    redirectUri: { type: String, required: true },
    accounts: { type: Array, default: () => [] },
    writeError: { type: String, default: null },
    writeFailedAt: { type: String, default: null },
    eventCount: { type: Number, default: 0 },
    waiting: { type: Number, default: 0 },
    urls: { type: Object, required: true },
});

const entries = computed(() => props.accounts.flatMap((account) => account.calendars));
const read = ref([]);
// Every host has its own target calendar: one choice per host, by host id. 0 stands for "write no events":
// a radio needs a value for that choice too.
const targets = ref({});
const saving = ref(false);
const disconnecting = ref(null);

const groups = computed(() => [...new Set(props.accounts.map((account) => account.hostId))].map((hostId) => ({
    hostId,
    name: props.hosts.find((host) => host.value === hostId)?.label,
    accounts: props.accounts.filter((account) => account.hostId === hostId),
})));

function reset() {
    read.value = entries.value.filter((entry) => entry.readBusy).map((entry) => entry.id);
    targets.value = Object.fromEntries(groups.value.map((group) => [
        group.hostId,
        group.accounts.flatMap((account) => account.calendars).find((entry) => entry.isTarget)?.id ?? 0,
    ]));
}
reset();
watch(() => props.accounts, reset);

const connected = computed(() => props.accounts.length > 0);
const needsReauth = computed(() => props.accounts.some((account) => account.status === 'reauth_required'));
// Whether a host writes into another provider's calendar: its "none" choice then keeps that one.
const otherProvider = (hostId) => {
    const target = props.hostTargets.find((entry) => entry.hostId === hostId)?.target;
    return Boolean(target) && target.provider !== props.provider;
};
const copy = (key) => 'statamic-booking::cp.' + props.provider + '_' + key;

function toggle(id, on) {
    read.value = on ? [...new Set([...read.value, id])] : read.value.filter((value) => value !== id);
}

function save() {
    const chosen = Object.fromEntries(groups.value.map((group) => [group.hostId, targets.value[group.hostId] || null]));

    router.patch(props.urls.update, { read: read.value, targets: chosen }, {
        preserveScroll: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
    });
}

function setHost(account, hostId) {
    if (!hostId || hostId === account.hostId) return;
    router.patch(account.urls.host, { host_id: hostId }, { preserveScroll: true });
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
                :text="__(connected ? copy('reconnect') : copy('connect'))"
                icon="calendar"
                :action="connect"
                prioritize
                v-slot="{ text }"
            >
                <Button :text="text" :variant="connected && !needsReauth ? 'default' : 'primary'" @click="connect" />
            </CommandPaletteItem>
        </Header>

        <Description class="mb-6">{{ __(copy('intro')) }}</Description>

        <Description class="mb-4">
            {{ __('statamic-booking::cp.calendar_target_site') }}
            <span v-for="entry in hostTargets" :key="entry.hostId" :class="{ block: hostTargets.length > 1 }">
                <strong v-if="hostTargets.length > 1">{{ entry.name }}:</strong>
                {{ entry.target
                    ? [__('statamic-booking::cp.' + entry.target.provider), entry.target.account, entry.target.calendar].filter(Boolean).join(' / ')
                    : __('statamic-booking::cp.calendar_target_unset') }}
            </span>
        </Description>

        <Alert v-if="!configured" class="mb-6" variant="warning" :live="false">
            {{ __(copy('not_configured')) }}
        </Alert>
        <Alert v-if="waiting > 0" class="mb-6" variant="default" :live="false">
            {{ __('statamic-booking::cp.calendar_waiting', { count: waiting }) }}
            <Button class="ms-2" size="sm" :text="__('statamic-booking::cp.calendar_waiting_write')" @click="resync" />
        </Alert>
        <Alert v-if="needsReauth" class="mb-6" variant="error" :live="false">
            {{ __(copy('reauth_hint')) }}
        </Alert>
        <Alert v-if="writeError" class="mb-6" variant="warning" :live="false">
            <strong>{{ __(copy('write_error')) }}:</strong> {{ writeError }}
            <date-time v-if="writeFailedAt" :of="writeFailedAt" :options="{ relative: true }" />
        </Alert>

        <Panel class="mb-6">
            <PanelHeader>
                <Heading>{{ __(copy('setup_title')) }}</Heading>
            </PanelHeader>
            <Card class="space-y-4">
                <Description>{{ __(copy('setup_text')) }}</Description>
                <Field :label="__(copy('redirect_uri'))" :id="provider + '-redirect-uri'">
                    <Input :id="provider + '-redirect-uri'" :model-value="redirectUri" read-only copyable />
                </Field>
            </Card>
        </Panel>

        <template v-if="connected">
            <Description class="mb-4">{{ __(copy('calendars_help')) }}</Description>

            <div class="space-y-10">
            <RadioGroup v-for="group in groups" :key="group.hostId" class="space-y-6"
                :model-value="targets[group.hostId]" @update:model-value="targets[group.hostId] = $event">
                <Heading v-if="hosts.length > 1" size="lg">{{ group.name }}</Heading>
                <Panel v-for="account in group.accounts" :key="account.id">
                    <PanelHeader>
                        <Heading>{{ account.email || __(copy('account')) + ' ' + account.id }}</Heading>
                        <Badge
                            pill
                            :color="account.status === 'reauth_required' ? 'red' : 'green'"
                            :text="__(account.status === 'reauth_required' ? copy('status_reauth') : copy('status_connected'))"
                        />
                        <Dropdown>
                            <DropdownMenu>
                                <DropdownItem :text="__(copy('refresh_calendars'))" icon="sync" @click="refreshList(account)" />
                                <DropdownItem
                                    variant="destructive"
                                    :text="__(copy('disconnect'))"
                                    icon="trash"
                                    @click="disconnecting = account"
                                />
                            </DropdownMenu>
                        </Dropdown>
                    </PanelHeader>
                    <Card class="space-y-4">
                        <Field v-if="hosts.length > 1" :id="'account-host-' + account.id" :label="__('statamic-booking::cp.account_host')">
                            <Select
                                :id="'account-host-' + account.id"
                                class="w-64"
                                :model-value="account.hostId"
                                :options="hosts"
                                @update:model-value="setHost(account, $event)"
                            />
                        </Field>
                        <Alert v-if="account.writeError" variant="warning" :live="false">
                            <strong>{{ __(copy('write_error')) }}</strong> {{ account.writeError }}
                            <date-time v-if="account.writeFailedAt" :of="account.writeFailedAt" :options="{ relative: true }" />
                        </Alert>
                        <Alert v-if="account.lastError" variant="error" :live="false">{{ account.lastError }}</Alert>
                        <Description v-if="!account.calendars.length">{{ __(copy('no_calendars')) }}</Description>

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
                                    {{ __(copy('read_error')) }}: {{ entry.lastError }}
                                </p>
                                <p v-else-if="read.includes(entry.id) && entry.healthReason" class="text-sm text-amber-700 dark:text-amber-400">
                                    {{ __(copy('unhealthy')) }}
                                </p>
                                <p v-if="read.includes(entry.id) && entry.readBusy" class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ __(copy('last_read')) }}:
                                    <date-time v-if="entry.fetchedAt" :of="entry.fetchedAt" :options="{ relative: true }" />
                                    <span v-else>{{ __(copy('never')) }}</span>
                                </p>
                            </div>
                            <Radio
                                v-if="entry.writable || entry.isTarget"
                                :value="entry.id"
                                :label="__(copy('calendars_target'))"
                                :disabled="!entry.writable || !account.canWrite"
                            />
                        </div>
                    </Card>
                </Panel>

                <Panel>
                    <Card>
                        <Radio :value="0" :label="__(otherProvider(group.hostId) ? 'statamic-booking::cp.calendar_target_other_provider' : copy('target_none'))" />
                    </Card>
                </Panel>
            </RadioGroup>

            <Panel>
                <Card class="flex flex-wrap items-center gap-3">
                    <Button variant="primary" :text="__('Save')" :loading="saving" @click="save" />
                    <Button :text="__(copy('resync'))" @click="resync" />
                    <span class="text-sm text-gray-600 dark:text-gray-400">
                        {{ __(copy('events')) }}: <span class="tabular-nums">{{ eventCount }}</span>
                    </span>
                </Card>
            </Panel>
            </div>
        </template>

        <ConfirmationModal
            :open="disconnecting !== null"
            :title="__(copy('disconnect'))"
            :body-text="__(copy('disconnect_confirm'))"
            :button-text="__(copy('disconnect'))"
            danger
            @update:open="(open) => open || (disconnecting = null)"
            @confirm="disconnect"
        />

        <DocsCallout :topic="title" :url="docsUrl" />
    </div>
</template>
