<script setup>
import { computed, ref, watch } from 'vue';
import { Fieldtype } from '@statamic/cms';
import { Input, Select } from '@statamic/cms/ui';

/**
 * A number with a unit. The value this field holds is a plain integer in the unit the column counts in; the unit
 * select only decides what the editor types: 12 with "hours" over a minutes column holds 720. When the value comes
 * in, the biggest unit it divides into evenly is shown (720 minutes: 12 hours), so a saved value never turns into
 * a fraction and nothing about it changes until the editor touches it.
 */
const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose, update, isReadOnly } = Fieldtype.use(emit, props);
defineExpose(expose);

const units = computed(() => props.meta?.units ?? []);
const options = computed(() => units.value.map(({ value, label }) => ({ value, label })));

function fit(value) {
    if (value === null || value === undefined || value === '' || Number(value) === 0) {
        return { unit: units.value[0]?.value, amount: value === 0 || value === '0' ? 0 : '' };
    }
    const match = [...units.value].reverse().find((entry) => Number(value) % entry.factor === 0) ?? units.value[0];

    return { unit: match.value, amount: Number(value) / match.factor };
}

const shown = fit(props.value);
const unit = ref(shown.unit);
const amount = ref(shown.amount);
let emitted = props.value ?? null;

// Another change to the value (a reset, a loaded revision) is shown anew; our own is not.
watch(() => props.value, (value) => {
    if ((value ?? null) === emitted) return;
    emitted = value ?? null;
    const next = fit(value);
    unit.value = next.unit;
    amount.value = next.amount;
});

function factor() {
    return units.value.find((entry) => entry.value === unit.value)?.factor ?? 1;
}

function send() {
    const number = amount.value === '' || amount.value === null ? null : Math.round(Number(amount.value));
    emitted = number === null || Number.isNaN(number) ? null : number * factor();
    update(emitted);
}

function setAmount(value) {
    amount.value = value;
    send();
}

function setUnit(value) {
    unit.value = value;
    send();
}
</script>

<template>
    <div class="flex items-center gap-2" :id="id">
        <div class="min-w-0 flex-1">
            <Input
                type="number"
                min="0"
                :id="id + '-amount'"
                :model-value="amount"
                :read-only="isReadOnly"
                :append="units.length === 1 ? units[0].label : undefined"
                @update:model-value="setAmount"
                @focus="$emit('focus')"
                @blur="$emit('blur')"
            />
        </div>
        <Select
            v-if="units.length > 1"
            class="w-36 shrink-0"
            :model-value="unit"
            :options="options"
            :read-only="isReadOnly"
            @update:model-value="setUnit"
        />
    </div>
</template>
