<script setup>
import { Head, Link } from '@statamic/cms/inertia';
import {
    Alert, Badge, Button, CommandPaletteItem, DropdownItem,
    EmptyStateItem, EmptyStateMenu, Header, Icon, Input, Listing,
} from '@statamic/cms/ui';

defineProps({
    page: String,
    title: String,
    icon: String,
    listingUrl: String,
    actionUrl: String,
    createUrl: String,
    preferencesPrefix: String,
    sortColumn: String,
    hasAny: Boolean,
});

function formatPrice(row) {
    return row.price === null
        ? '—'
        : new Intl.NumberFormat(document.documentElement.lang || undefined, {
            style: 'currency',
            currency: row.currency,
        }).format(row.price);
}
</script>

<template>
    <Head :title="title" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <header v-if="!hasAny" class="py-8 pt-16 text-center">
            <h1 class="text-[25px] font-medium antialiased flex justify-center items-center gap-2 sm:gap-3">
                <Icon :name="icon" class="size-5 text-gray-500" />{{ title }}
            </h1>
        </header>

        <Header v-else :title="title" :icon="icon">
            <CommandPaletteItem
                :text="__('statamic-booking::cp.create_' + page)"
                :url="createUrl"
                :icon="icon"
                category="Actions"
                v-slot="{ text, url }"
            >
                <Button :href="url" :text="text" variant="primary" />
            </CommandPaletteItem>
        </Header>

        <Alert v-if="page === 'calendars'" class="mb-6" :live="false">
            <p>{{ __('statamic-booking::cp.calendar_google') }}</p>
            <p>{{ __('statamic-booking::cp.calendar_outlook') }}</p>
            <p>{{ __('statamic-booking::cp.calendar_icloud') }}</p>
            <p>{{ __('statamic-booking::cp.calendar_delay') }}</p>
        </Alert>

        <Alert v-if="page === 'event-types'" class="mb-6" :live="false">
            {{ __('statamic-booking::cp.embed_origins_hint') }}
        </Alert>

        <EmptyStateMenu v-if="!hasAny" :heading="__('statamic-booking::cp.empty_' + page)">
            <EmptyStateItem :href="createUrl" :icon="icon" :heading="__('statamic-booking::cp.create_' + page)" />
        </EmptyStateMenu>

        <Listing
            v-else
            :url="listingUrl"
            :sort-column="sortColumn"
            :preferences-prefix="preferencesPrefix"
            :action-url="actionUrl"
            :allow-bulk-actions="false"
            push-query
        >
            <template #cell-title="{ row }">
                <Link :href="row.edit_url">{{ row.title }}</Link>
                <Input class="mt-2" :model-value="row.snippet" :aria-label="__('statamic-booking::cp.snippet')" read-only copyable />
                <template v-if="row.embed_snippet">
                    <Input class="mt-2" :model-value="row.embed_snippet" :aria-label="__('statamic-booking::cp.embed_snippet')" read-only copyable />
                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ __('statamic-booking::cp.embed_view_hint') }}</p>
                </template>
            </template>

            <template #cell-name="{ row }">
                <Link :href="row.edit_url">{{ row.name }}</Link>
                <Badge v-if="row.is_default" class="ms-2" pill :text="__('statamic-booking::cp.host_default_badge')" />
            </template>

            <template #cell-email="{ value }">
                <span v-if="value">{{ value }}</span>
                <span v-else>—</span>
            </template>

            <template #cell-user="{ value }">
                <span v-if="value">{{ value }}</span>
                <span v-else>—</span>
            </template>

            <template #cell-availability_link="{ row }">
                <Link :href="row.availability_url">{{ __('statamic-booking::cp.availability_link') }}</Link>
            </template>

            <template #cell-label="{ row }">
                <Link :href="row.edit_url">{{ row.label }}</Link>
            </template>

            <template #cell-duration_minutes="{ value }">
                {{ value }} {{ __('statamic-booking::cp.minutes_short') }}
            </template>

            <template #cell-price="{ row }">
                {{ formatPrice(row) }}
            </template>

            <template #cell-requires_confirmation="{ value }">
                {{ __(value ? 'statamic-booking::cp.manual' : 'statamic-booking::cp.automatic') }}
            </template>

            <template #cell-active="{ value }">
                <Badge
                    pill
                    :color="value ? 'green' : 'default'"
                    :text="__(value ? 'statamic-booking::cp.enabled' : 'statamic-booking::cp.disabled')"
                />
            </template>

            <template #cell-fetched_at="{ value }">
                <date-time v-if="value" :of="value" :options="{ relative: true }" />
                <span v-else>—</span>
            </template>

            <template #cell-error="{ value, row }">
                <div v-if="value || row.unhealthy_since" class="flex flex-col items-start gap-1">
                    <Badge v-if="value" pill color="red" :text="__('statamic-booking::cp.refresh_failed')" />
                    <div v-if="row.unhealthy_since" class="flex flex-wrap items-center gap-2">
                        <Badge pill color="red" :text="__('statamic-booking::cp.feed_unhealthy')" />
                        <date-time :of="row.unhealthy_since" :options="{ relative: true }" />
                    </div>
                </div>
                <span v-else>—</span>
            </template>

            <template #prepended-row-actions="{ row }">
                <DropdownItem :href="row.edit_url" :text="__('Edit')" icon="edit" />
            </template>
        </Listing>
    </div>
</template>
