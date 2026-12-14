<template>
    <div>
        <label class="rbim-label" :for="inputId">
            {{ label }}<span v-if="required" class="rbim-required" aria-hidden="true">*</span>
        </label>
        <div class="grid gap-2" :class="showClanSearch ? 'sm:grid-cols-2 sm:gap-x-4' : ''">
            <select
                :id="inputId"
                class="rbim-input"
                :class="{ 'rbim-input-error': error, 'py-2': dense }"
                :value="modelValue ?? ''"
                :disabled="loading"
                @change="choose($event.target.value)"
            >
                <option value="">{{ loading ? 'Loading members...' : placeholder }}</option>
                <optgroup v-if="householdOptions.length" label="Household members">
                    <option
                        v-for="option in householdOptions"
                        :key="option.resident_id"
                        :value="option.resident_id"
                        :disabled="option.disabled"
                    >
                        {{ optionLabel(option) }}
                    </option>
                </optgroup>
                <optgroup v-if="clanOptions.length" :label="clanName ? `Clan members (${clanName})` : 'Clan members'">
                    <option
                        v-for="option in clanOptions"
                        :key="option.resident_id"
                        :value="option.resident_id"
                        :disabled="option.disabled"
                    >
                        {{ optionLabel(option) }}
                    </option>
                </optgroup>
            </select>
            <input
                v-if="showClanSearch"
                v-model="clanSearch"
                type="text"
                class="rbim-input rbim-search"
                :class="{ 'py-2': dense }"
                placeholder="Search clan members"
                :aria-label="`Search clan members for ${label}`"
            >
        </div>
        <p v-if="error" class="rbim-error">{{ error }}</p>
        <p v-else-if="loadError" class="rbim-error">{{ loadError }}</p>
        <p
            v-else-if="!loading && !householdOptions.length && !clanOptions.length && !clanSearch"
            :class="emptyMessage ? 'rbim-hint' : 'rbim-error'"
        >
            {{ emptyMessage || 'No active household or clan members are registered for this resident.' }}
        </p>
        <p v-else-if="hint" class="rbim-hint">{{ hint }}</p>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { certificateErrorMessage, fetchRelatedResidents } from '@/services/certificateService';
import { fetchVerifierOptions } from '@/services/residentService';

const props = defineProps({
    /** Compact inputs (py-2), for forms whose other fields use the compact size. */
    dense: {
        type: Boolean,
        default: false,
    },
    residentId: {
        type: [Number, String, null],
        default: null,
    },
    /** Lists members of this household and its clan, for a resident not saved yet. */
    householdId: {
        type: [Number, String, null],
        default: null,
    },
    modelValue: {
        type: [Number, String, null],
        default: null,
    },
    label: {
        type: String,
        required: true,
    },
    inputId: {
        type: String,
        required: true,
    },
    placeholder: {
        type: String,
        default: 'Select a household or clan member',
    },
    hint: {
        type: String,
        default: '',
    },
    error: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
    minAge: {
        type: Number,
        default: null,
    },
    /** Lists members of this clan, for a resident whose household is not saved yet. */
    clanId: {
        type: [Number, String, null],
        default: null,
    },
    /** Disables residents whose records are not verified yet. */
    requireVerified: {
        type: Boolean,
        default: false,
    },
    /** Shown as a hint instead of an error when nobody is listed. */
    emptyMessage: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['update:modelValue', 'select', 'loaded']);

const loading = ref(false);
const loadError = ref('');
const household = ref([]);
const clan = ref([]);
const clanName = ref('');
const clanSearch = ref('');
const clanLoaded = ref(false);
const pickedRow = ref(null);
let searchTimer = null;

const tooYoung = (row) => props.minAge !== null && (row.age === null || row.age < props.minAge);
const unverified = (row) => props.requireVerified && row.is_verified === false;
const decorate = (rows) => rows.map((row) => ({
    ...row,
    tooYoung: tooYoung(row),
    unverified: unverified(row),
    disabled: tooYoung(row) || unverified(row),
}));
const householdOptions = computed(() => decorate(household.value));
const clanOptions = computed(() => {
    const options = decorate(clan.value);
    const selected = Number(props.modelValue);

    // Keep the picked clan member visible while the search narrows the list.
    if (selected && !options.some((row) => row.resident_id === selected) && pickedRow.value?.scope === 'clan') {
        options.unshift(...decorate([pickedRow.value]));
    }

    return options;
});
const showClanSearch = computed(() => clanLoaded.value && (clanName.value || clan.value.length > 0));

function optionLabel(option) {
    const parts = [option.list_name];

    if (option.relationship_to_hh && option.scope === 'household') {
        parts.push(`(${option.relationship_to_hh})`);
    }

    if (option.age !== null && option.age !== undefined) {
        parts.push(`${option.age} yrs`);
    }

    if (option.tooYoung) {
        parts.push(`- must be ${props.minAge}+`);
    } else if (option.unverified) {
        parts.push('- not verified');
    }

    return parts.join(' ');
}

function choose(value) {
    const id = Number(value) || null;
    const row = [...household.value, ...clan.value, pickedRow.value].find((item) => item && item.resident_id === id) ?? null;

    pickedRow.value = row;
    emit('update:modelValue', id);
    emit('select', row);
}

async function load(search = '') {
    loading.value = !clanLoaded.value;
    loadError.value = '';

    try {
        const data = props.householdId || props.clanId
            ? await fetchVerifierOptions({
                householdId: props.householdId,
                clanId: props.householdId ? null : props.clanId,
                residentId: props.residentId,
                search,
            })
            : await fetchRelatedResidents(props.residentId, search);
        household.value = data.household ?? [];
        clan.value = data.clan ?? [];
        clanName.value = data.clan_name ?? '';
        clanLoaded.value = true;
        emit('loaded', {
            eligible: [...householdOptions.value, ...clanOptions.value].filter((row) => !row.disabled).length,
            search,
        });
    } catch (err) {
        loadError.value = await certificateErrorMessage(err, 'Unable to load household and clan members.');
    } finally {
        loading.value = false;
    }
}

watch(clanSearch, (term) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => load(term.trim()), 350);
});

watch(() => [props.residentId, props.householdId, props.clanId], () => {
    clanSearch.value = '';
    clanLoaded.value = false;
    pickedRow.value = null;
    load();
});

onMounted(() => {
    if (props.residentId || props.householdId || props.clanId) {
        load();
    }
});
onBeforeUnmount(() => clearTimeout(searchTimer));
</script>
