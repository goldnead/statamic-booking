<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@statamic/cms/inertia';
import {
    Badge, Button, Card, ConfirmationModal, Field, Header, Input, Modal, Select,
    Table, TableCell, TableColumn, TableColumns, TableRow, TableRows,
} from '@statamic/cms/ui';

const props = defineProps({
    title: { type: String, required: true },
    rows: { type: Array, required: true },
    eventTypes: { type: Array, required: true },
    storeUrl: { type: String, required: true },
    previousPage: { type: String, default: null },
    nextPage: { type: String, default: null },
});

const open = ref(false);
const created = ref(null);
const deleting = ref(null);
const deletingBusy = ref(false);
const form = useForm({ event_type_id: null, note: '', expires_in_days: '' });
const statusColor = { open: 'green', used: 'default', expired: 'red' };

function create() {
    created.value = null;
    form.reset();
    form.clearErrors();
    open.value = true;
}

function store() {
    form.post(props.storeUrl, {
        preserveScroll: true,
        onSuccess: page => (created.value = page.props.createdUrl),
    });
}

function destroy() {
    router.delete(deleting.value.deleteUrl, {
        preserveScroll: true,
        onStart: () => (deletingBusy.value = true),
        onFinish: () => {
            deletingBusy.value = false;
            deleting.value = null;
        },
    });
}
</script>

<template>
    <Head :title="title" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="title" icon="calendar">
            <Button :text="__('statamic-booking::cp.single_links.create')" variant="primary" :disabled="!eventTypes.length" @click="create" />
        </Header>

        <Card v-if="!rows.length">
            {{ __(eventTypes.length ? 'statamic-booking::cp.single_links.empty' : 'statamic-booking::cp.single_links.no_types') }}
        </Card>
        <Table v-else>
            <TableColumns>
                <TableColumn>{{ __('statamic-booking::cp.single_links.event_type') }}</TableColumn>
                <TableColumn>{{ __('statamic-booking::cp.single_links.note') }}</TableColumn>
                <TableColumn>{{ __('statamic-booking::cp.single_links.status') }}</TableColumn>
                <TableColumn>{{ __('statamic-booking::cp.single_links.booking') }}</TableColumn>
                <TableColumn>{{ __('statamic-booking::cp.single_links.url') }}</TableColumn>
                <TableColumn>{{ __('statamic-booking::cp.single_links.actions') }}</TableColumn>
            </TableColumns>
            <TableRows>
                <TableRow v-for="row in rows" :key="row.id">
                    <TableCell>{{ row.eventType }}</TableCell>
                    <TableCell class="whitespace-normal wrap-anywhere">{{ row.note || '—' }}</TableCell>
                    <TableCell>
                        <Badge :color="statusColor[row.status]" :text="__('statamic-booking::cp.single_links.' + row.status)" pill />
                        <date-time v-if="row.expiresAt" :of="row.expiresAt" class="block" />
                    </TableCell>
                    <TableCell>{{ row.booking || '—' }}</TableCell>
                    <TableCell>
                        <Input v-if="row.url" :model-value="row.url" :aria-label="__('statamic-booking::cp.single_links.url')" read-only copyable />
                        <span v-else>{{ __('statamic-booking::cp.single_links.url_unavailable') }}</span>
                    </TableCell>
                    <TableCell>
                        <Button :text="__('statamic-booking::cp.single_links.delete')" variant="ghost" @click="deleting = row" />
                    </TableCell>
                </TableRow>
            </TableRows>
        </Table>
        <div v-if="previousPage || nextPage" class="mt-4 flex gap-4">
            <Link v-if="previousPage" :href="previousPage">{{ __('statamic-booking::cp.single_links.previous') }}</Link>
            <Link v-if="nextPage" :href="nextPage">{{ __('statamic-booking::cp.single_links.next') }}</Link>
        </div>

        <Modal v-model:open="open" :title="__('statamic-booking::cp.single_links.create')" :dismissible="!form.processing">
            <Field v-if="created" id="created-booking-link" :label="__('statamic-booking::cp.single_links.created')">
                <Input id="created-booking-link" :model-value="created" read-only copyable />
            </Field>
            <form v-else class="space-y-4" @submit.prevent="store">
                <Field id="single-link-type" :label="__('statamic-booking::cp.single_links.event_type')" :error="form.errors.event_type_id" required>
                    <Select id="single-link-type" v-model="form.event_type_id" :options="eventTypes" />
                </Field>
                <Field id="single-link-note" :label="__('statamic-booking::cp.single_links.note')" :error="form.errors.note">
                    <Input id="single-link-note" v-model="form.note" maxlength="255" />
                </Field>
                <Field id="single-link-expiry" :label="__('statamic-booking::cp.single_links.expires_in_days')" :error="form.errors.expires_in_days">
                    <Input id="single-link-expiry" v-model="form.expires_in_days" type="number" min="1" step="1" />
                </Field>
                <Button type="submit" variant="primary" :text="__('statamic-booking::cp.single_links.create')" :disabled="form.processing || !form.event_type_id" />
            </form>
        </Modal>

        <ConfirmationModal
            :open="deleting !== null"
            :title="__('statamic-booking::cp.single_links.delete')"
            :body-text="__(deleting?.status === 'used' ? 'statamic-booking::cp.single_links.delete_used_confirm' : 'statamic-booking::cp.single_links.delete_confirm')"
            :button-text="__('statamic-booking::cp.single_links.delete')"
            :busy="deletingBusy"
            danger
            @update:open="(isOpen) => isOpen || (deleting = null)"
            @confirm="destroy"
        />
    </div>
</template>
