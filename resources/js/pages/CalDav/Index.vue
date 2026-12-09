<script setup>
import { computed, getCurrentInstance, ref, watch } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Alert, Badge, Button, Card, Checkbox, ConfirmationModal, Description, DocsCallout, Dropdown, DropdownItem,
    DropdownMenu, Field, Header, Heading, Input, Modal, Panel, PanelHeader, Radio, RadioGroup, Select,
} from '@statamic/cms/ui';

/**
 * CalDAV has no browser sign-in like Google and Microsoft: the host adds an account with a server address,
 * a user name and a password (for iCloud an app-specific password). The login is tried before it is saved.
 * The calendars part is the same as on the other two pages: ticks for busy time, one target for the whole site.
 */
defineOptions({ inheritAttrs: false });

const props = defineProps({
    title: { type: String, required: true },
    hosts: { type: Array, default: () => [] },
    currentTarget: { type: Object, default: null },
    hostTargets: { type: Array, default: () => [] },
    presets: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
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
    return Boolean(target) && target.provider !== 'caldav';
};
// `__` is a template global of the Control Panel app; the script reaches it through the component instance.
const instance = getCurrentInstance();
const t = (key) => instance.proxy.__('statamic-booking::cp.caldav_' + key);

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

function disconnect() {
    router.delete(disconnecting.value.urls.disconnect, { onFinish: () => (disconnecting.value = null) });
}

// The add-account window. An account that needs a new password opens it with its own server and user.
const adding = ref(false);
const connecting = ref(false);
const errors = ref({});
const preset = ref(props.presets[0]?.key ?? 'custom');
const form = ref(blank());

function blank() {
    return { label: '', server_url: props.presets[0]?.url ?? '', username: '', password: '' };
}

function openAdd(account = null) {
    errors.value = {};
    form.value = account
        ? { label: account.name, server_url: account.serverUrl, username: account.username, password: '' }
        : blank();
    preset.value = account ? 'custom' : (props.presets[0]?.key ?? 'custom');
    adding.value = true;
}

function pickPreset(key) {
    preset.value = key;
    const chosen = props.presets.find((item) => item.key === key);
    if (chosen && chosen.url) form.value.server_url = chosen.url;
}

function submit() {
    router.post(props.urls.store, form.value, {
        preserveScroll: true,
        onStart: () => (connecting.value = true),
        onError: (validation) => (errors.value = validation),
        onSuccess: () => {
            errors.value = {};
            form.value.password = '';
            adding.value = false;
        },
        onFinish: () => {
            connecting.value = false;
            // Never keep the password in memory longer than the request.
            form.value.password = '';
        },
    });
}
</script>

<template>
    <Head :title="[title, __('statamic-booking::messages.utility_nav')]" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="title" icon="calendar">
            <Button :text="t('add')" :variant="connected && !needsReauth ? 'default' : 'primary'" @click="openAdd()" />
        </Header>

        <Description class="mb-6">{{ t('intro') }}</Description>

        <Description class="mb-4">
            {{ __('statamic-booking::cp.calendar_target_site') }}
            <span v-for="entry in hostTargets" :key="entry.hostId" :class="{ block: hostTargets.length > 1 }">
                <strong v-if="hostTargets.length > 1">{{ entry.name }}:</strong>
                {{ entry.target
                    ? [__('statamic-booking::cp.' + entry.target.provider), entry.target.account, entry.target.calendar].filter(Boolean).join(' / ')
                    : __('statamic-booking::cp.calendar_target_unset') }}
            </span>
        </Description>

        <Alert v-if="waiting > 0" class="mb-6" variant="default" :live="false">
            {{ __('statamic-booking::cp.calendar_waiting', { count: waiting }) }}
            <Button class="ms-2" size="sm" :text="__('statamic-booking::cp.calendar_waiting_write')" @click="resync" />
        </Alert>
        <Alert v-if="needsReauth" class="mb-6" variant="error" :live="false">
            {{ t('reauth_hint') }}
        </Alert>

        <Panel class="mb-6">
            <PanelHeader>
                <Heading>{{ t('setup_title') }}</Heading>
            </PanelHeader>
            <Card class="space-y-4">
                <Description>{{ t('setup_text') }}</Description>
            </Card>
        </Panel>

        <template v-if="connected">
            <Description class="mb-4">{{ t('calendars_help') }}</Description>

            <div class="space-y-10">
            <RadioGroup v-for="group in groups" :key="group.hostId" class="space-y-6"
                :model-value="targets[group.hostId]" @update:model-value="targets[group.hostId] = $event">
                <Heading v-if="hosts.length > 1" size="lg">{{ group.name }}</Heading>
                <Panel v-for="account in group.accounts" :key="account.id">
                    <PanelHeader>
                        <Heading>{{ account.name }}</Heading>
                        <Badge
                            pill
                            :color="account.status === 'reauth_required' ? 'red' : 'green'"
                            :text="account.status === 'reauth_required' ? t('status_reauth') : t('status_connected')"
                        />
                        <Dropdown>
                            <DropdownMenu>
                                <DropdownItem :text="t('refresh_calendars')" icon="sync" @click="refreshList(account)" />
                                <DropdownItem :text="t('new_password')" icon="key" @click="openAdd(account)" />
                                <DropdownItem
                                    variant="destructive"
                                    :text="t('disconnect')"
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
                            <strong>{{ t('write_error') }}:</strong> {{ account.writeError }}
                            <date-time v-if="account.writeFailedAt" :of="account.writeFailedAt" :options="{ relative: true }" />
                        </Alert>
                        <Alert v-if="account.lastError" variant="error" :live="false">{{ account.lastError }}</Alert>
                        <Description v-if="!account.calendars.length">{{ t('no_calendars') }}</Description>

                        <div v-for="entry in account.calendars" :key="entry.id" class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
                            <div class="min-w-0 space-y-1">
                                <Checkbox
                                    :model-value="read.includes(entry.id)"
                                    :label="entry.summary"
                                    :description="entry.writable ? null : t('read_only')"
                                    @update:model-value="toggle(entry.id, $event)"
                                />
                                <p v-if="read.includes(entry.id) && entry.lastError" class="text-sm text-red-600 dark:text-red-400">
                                    {{ t('read_error') }}: {{ entry.lastError }}
                                </p>
                                <p v-else-if="read.includes(entry.id) && entry.healthReason" class="text-sm text-amber-700 dark:text-amber-400">
                                    {{ t('unhealthy') }}
                                </p>
                                <p v-if="read.includes(entry.id) && entry.readBusy" class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ t('last_read') }}:
                                    <date-time v-if="entry.fetchedAt" :of="entry.fetchedAt" :options="{ relative: true }" />
                                    <span v-else>{{ t('never') }}</span>
                                </p>
                            </div>
                            <Radio
                                v-if="entry.writable || entry.isTarget"
                                :value="entry.id"
                                :label="t('calendars_target')"
                                :disabled="!entry.writable"
                            />
                        </div>
                    </Card>
                </Panel>

                <Panel>
                    <Card>
                        <Radio :value="0" :label="otherProvider(group.hostId) ? __('statamic-booking::cp.calendar_target_other_provider') : t('target_none')" />
                    </Card>
                </Panel>
            </RadioGroup>

            <Panel>
                <Card class="flex flex-wrap items-center gap-3">
                    <Button variant="primary" :text="__('Save')" :loading="saving" @click="save" />
                    <Button :text="t('resync')" @click="resync" />
                    <span class="text-sm text-gray-600 dark:text-gray-400">
                        {{ t('events') }}: <span class="tabular-nums">{{ eventCount }}</span>
                    </span>
                </Card>
            </Panel>
            </div>
        </template>

        <Modal v-model:open="adding" :title="t('add_title')" icon="calendar">
            <form class="space-y-4" autocomplete="off" @submit.prevent="submit">
                <Field :label="t('preset')" id="caldav-preset">
                    <Select
                        id="caldav-preset"
                        :model-value="preset"
                        :options="presets"
                        option-label="label"
                        option-value="key"
                        class="w-full"
                        @update:model-value="pickPreset"
                    />
                </Field>
                <Field :label="t('label')" id="caldav-label" :error="errors.label">
                    <Input id="caldav-label" v-model="form.label" />
                </Field>
                <Field :label="t('server_url')" id="caldav-server-url" :instructions="t('server_url_help')" :error="errors.server_url">
                    <Input id="caldav-server-url" v-model="form.server_url" type="url" required />
                </Field>
                <Field :label="t('username')" id="caldav-username" :error="errors.username">
                    <Input id="caldav-username" v-model="form.username" autocomplete="off" required />
                </Field>
                <Field :label="t('password')" id="caldav-password" :instructions="t('password_help')" :error="errors.password">
                    <Input id="caldav-password" v-model="form.password" type="password" autocomplete="new-password" required />
                </Field>
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <Button type="button" :text="t('cancel')" @click="adding = false" />
                    <Button type="submit" variant="primary" :text="t('connect')" :loading="connecting" />
                </div>
            </form>
        </Modal>

        <ConfirmationModal
            :open="disconnecting !== null"
            :title="t('disconnect')"
            :body-text="t('disconnect_confirm')"
            :button-text="t('disconnect')"
            danger
            @update:open="(open) => open || (disconnecting = null)"
            @confirm="disconnect"
        />

        <DocsCallout :topic="title" url="https://github.com/goldnead/statamic-booking#apple--icloud-caldav" />
    </div>
</template>
