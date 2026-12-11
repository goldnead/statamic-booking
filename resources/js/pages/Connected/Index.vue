<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Alert, Badge, Button, Card, ConfirmationModal, Description, Dropdown, DropdownItem, DropdownMenu,
    EmptyStateItem, EmptyStateMenu, Field, Header, Heading, Panel, PanelHeader, Select, Switch,
} from '@statamic/cms/ui';

const props = defineProps({
    title: { type: String, required: true },
    hosts: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    providers: { type: Array, default: () => [] },
    updateUrls: { type: Object, required: true },
});

const NONE = 'none';
const key = (account, calendar) => account.provider + ':' + calendar.id;

// The ticks as they stand on screen: they change at once and the page is loaded again with what was saved.
const reading = ref({});
const working = ref(false);
const removing = ref(null);

function reset() {
    reading.value = Object.fromEntries(props.accounts.flatMap((account) => account.calendars.map((calendar) => [key(account, calendar), calendar.readBusy])));
}
reset();
watch(() => props.accounts, reset);

const connected = computed(() => props.accounts.length > 0);
const hostName = (hostId) => props.hosts.find((host) => host.value === hostId)?.label;
const hostIds = computed(() => [...new Set(props.accounts.map((account) => account.hostId))]);
const needsGroups = computed(() => props.hosts.length > 1);

const isTarget = (calendar) => calendar.isTarget;
const accountsOf = (provider) => props.accounts.filter((account) => account.provider === provider);

// The calendar a host's bookings go to, as "provider:id", or "none".
function targetOf(hostId) {
    for (const account of props.accounts.filter((entry) => entry.hostId === hostId)) {
        const calendar = account.calendars.find(isTarget);
        if (calendar) return key(account, calendar);
    }

    return NONE;
}

function targetOptions(hostId) {
    const options = [{ value: NONE, label: __('statamic-booking::cp.connected_target_none') }];
    const current = targetOf(hostId);

    for (const account of props.accounts.filter((entry) => entry.hostId === hostId)) {
        for (const calendar of account.calendars) {
            const chosen = key(account, calendar) === current;
            if (!chosen && !(calendar.writable && account.canWrite && account.status !== 'reauth_required')) continue;
            options.push({ value: key(account, calendar), label: calendar.summary + ' (' + account.name + ')' });
        }
    }

    return options;
}

/**
 * One save of a provider's screen sets the ticks of all its calendars and the target of every host it has accounts for.
 * A host without a target in this provider sends null: that only drops what this provider held and leaves the other providers' targets alone.
 */
function save(provider, { tick = null, hostId = null, calendarId = null } = {}) {
    const accounts = accountsOf(provider);
    const read = accounts.flatMap((account) => account.calendars
        .filter((calendar) => (tick && tick.key === key(account, calendar) ? tick.on : reading.value[key(account, calendar)]))
        .map((calendar) => calendar.id));
    const targets = Object.fromEntries([...new Set(accounts.map((account) => account.hostId))].map((host) => {
        if (host === hostId) return [host, calendarId];
        const own = accounts.filter((account) => account.hostId === host).flatMap((account) => account.calendars).find(isTarget);

        return [host, own?.id ?? null];
    }));

    router.patch(props.updateUrls[provider], { read, targets }, {
        preserveScroll: true,
        onStart: () => (working.value = true),
        onError: reset,
        onFinish: () => (working.value = false),
    });
}

function chooseTarget(hostId, value) {
    if (value === targetOf(hostId)) return;

    if (value === NONE) {
        const [provider] = targetOf(hostId).split(':');
        save(provider, { hostId, calendarId: null });
        return;
    }

    const [provider, id] = value.split(':');
    save(provider, { hostId, calendarId: Number(id) });
}

function toggle(account, calendar, on) {
    reading.value = { ...reading.value, [key(account, calendar)]: on };
    save(account.provider, { tick: { key: key(account, calendar), on } });
}

const refresh = (account) => router.post(account.urls.refresh, {}, { preserveScroll: true });

function remove() {
    router.delete(removing.value.urls.disconnect, { onFinish: () => (removing.value = null) });
}
</script>

<template>
    <Head :title="[title, __('statamic-booking::messages.utility_nav')]" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="title" icon="calendar" />

        <EmptyStateMenu v-if="!connected" :heading="__('statamic-booking::cp.connected_empty')">
            <EmptyStateItem v-for="provider in providers" :key="provider.key" icon="calendar" :heading="provider.label" :href="provider.url" />
        </EmptyStateMenu>

        <template v-else>
            <Panel class="mb-6">
                <PanelHeader>
                    <Heading>{{ __('statamic-booking::cp.connected_add_title') }}</Heading>
                </PanelHeader>
                <Card class="space-y-6">
                    <Description>{{ __('statamic-booking::cp.connected_add_text') }}</Description>
                    <Field
                        v-for="hostId in hostIds"
                        :key="hostId"
                        :id="'target-' + hostId"
                        :label="__('statamic-booking::cp.connected_target_label') + (needsGroups ? ' · ' + hostName(hostId) : '')"
                    >
                        <Select
                            :id="'target-' + hostId"
                            class="w-full max-w-xl"
                            :model-value="targetOf(hostId)"
                            :options="targetOptions(hostId)"
                            :disabled="working"
                            :placeholder="__('statamic-booking::cp.connected_target_placeholder')"
                            @update:model-value="chooseTarget(hostId, $event)"
                        />
                    </Field>
                </Card>
            </Panel>

            <div class="mb-4 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <Heading size="lg">{{ __('statamic-booking::cp.connected_conflicts_title') }}</Heading>
                    <Description class="mt-1">{{ __('statamic-booking::cp.connected_conflicts_text') }}</Description>
                </div>
                <Dropdown>
                    <template #trigger>
                        <Button :text="__('statamic-booking::cp.connected_add_account')" icon="plus" />
                    </template>
                    <DropdownMenu>
                        <DropdownItem v-for="provider in providers" :key="provider.key" :text="provider.label" :href="provider.url" />
                    </DropdownMenu>
                </Dropdown>
            </div>

            <div class="space-y-6">
                <Panel v-for="account in accounts" :key="account.provider + account.id">
                    <PanelHeader>
                        <div class="flex w-full flex-wrap items-center gap-x-2 gap-y-2">
                            <Heading>{{ account.name || account.providerLabel }}</Heading>
                            <Badge pill :text="account.providerLabel" />
                            <Badge v-if="account.status === 'reauth_required'" pill color="red" :text="__('statamic-booking::cp.connected_status_reauth')" />
                            <Badge v-if="needsGroups" pill :text="hostName(account.hostId)" />
                            <div class="ms-auto flex items-center gap-2">
                                <Button size="sm" :text="__('statamic-booking::cp.connected_refresh')" icon="sync" @click="refresh(account)" />
                                <Button size="sm" :text="__('statamic-booking::cp.connected_remove')" @click="removing = account" />
                            </div>
                        </div>
                    </PanelHeader>
                    <Card class="space-y-4">
                        <Alert v-if="account.status === 'reauth_required'" variant="error" :live="false">
                            {{ __('statamic-booking::cp.' + account.provider + '_reauth_hint') }}
                        </Alert>
                        <Alert v-if="account.lastError" variant="error" :live="false">{{ account.lastError }}</Alert>
                        <Alert v-if="account.writeError" variant="warning" :live="false">{{ account.writeError }}</Alert>
                        <Alert v-if="!account.canRead" variant="warning" :live="false">{{ __('statamic-booking::cp.connected_no_read') }}</Alert>
                        <Description v-if="!account.calendars.length">{{ __('statamic-booking::cp.connected_no_calendars') }}</Description>

                        <ul v-else class="divide-y divide-gray-200 dark:divide-gray-800">
                            <li v-for="calendar in account.calendars" :key="calendar.id" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 py-3 first:pt-0 last:pb-0">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-gray-900 dark:text-gray-200">{{ calendar.summary }}</span>
                                        <Badge v-if="calendar.isTarget" pill color="green" :text="__('statamic-booking::cp.connected_target_badge')" />
                                        <Badge v-else-if="!calendar.writable" pill :text="__('statamic-booking::cp.connected_not_writable')" />
                                    </div>
                                    <p v-if="reading[account.provider + ':' + calendar.id] && calendar.lastError" class="text-sm text-red-600 dark:text-red-400">
                                        {{ __('statamic-booking::cp.connected_read_error') }}: {{ calendar.lastError }}
                                    </p>
                                    <p v-else-if="reading[account.provider + ':' + calendar.id] && calendar.healthReason" class="text-sm text-amber-700 dark:text-amber-400">
                                        {{ __('statamic-booking::cp.connected_unhealthy') }}
                                    </p>
                                </div>
                                <Switch
                                    :model-value="reading[account.provider + ':' + calendar.id]"
                                    :disabled="!account.canRead || working"
                                    :aria-label="calendar.summary"
                                    @update:model-value="toggle(account, calendar, $event)"
                                />
                            </li>
                        </ul>
                    </Card>
                </Panel>
            </div>
        </template>

        <ConfirmationModal
            :open="removing !== null"
            :title="__('statamic-booking::cp.connected_remove')"
            :body-text="removing ? __('statamic-booking::cp.' + removing.provider + '_disconnect_confirm') : ''"
            :button-text="__('statamic-booking::cp.connected_remove')"
            danger
            @update:open="(open) => open || (removing = null)"
            @confirm="remove"
        />
    </div>
</template>
