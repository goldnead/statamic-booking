<script setup>
import { ref } from 'vue';
import { Fieldtype } from '@statamic/cms';
import { router } from '@statamic/cms/inertia';
import { Button, ConfirmationModal, Input } from '@statamic/cms/ui';

/**
 * The secret subscription address, read-only and copyable, plus "generate a new one".
 *
 * A POST through the Inertia router, like every other mutation in the CP: the controller
 * redirects back, the page loads again and shows the new address. The old one stops working
 * the moment the request is answered, hence the confirmation first.
 */
const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose } = Fieldtype.use(emit, props);
defineExpose(expose);
const confirming = ref(false);
const busy = ref(false);

function regenerate() {
    router.post(props.config.regenerate_url, {}, {
        preserveScroll: true,
        // Remount the form so the field reads the new address from the fresh page props.
        preserveState: false,
        onStart: () => (busy.value = true),
        onFinish: () => {
            busy.value = false;
            confirming.value = false;
        },
    });
}
</script>

<template>
    <div class="space-y-2">
        <Input :id="id" :model-value="config.url" read-only copyable />
        <Button type="button" :text="__('statamic-booking::cp.subscription_regenerate')" @click="confirming = true" />
        <ConfirmationModal
            v-model:open="confirming"
            :title="__('statamic-booking::cp.subscription_regenerate')"
            :body-text="__('statamic-booking::cp.subscription_confirm')"
            :button-text="__('statamic-booking::cp.subscription_regenerate')"
            :busy="busy"
            danger
            @confirm="regenerate"
        />
    </div>
</template>
