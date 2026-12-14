<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import LookupCombobox from '@/components/LookupCombobox.vue';
import { extractErrorMessage } from '@/services/http';
import * as lookupService from '@/services/lookupService';

const place = defineModel({ type: Object, required: true });

const props = defineProps({
    errors: {
        type: Object,
        default: () => ({}),
    },
    idPrefix: {
        type: String,
        default: 'place',
    },
    idKeys: {
        type: Object,
        default: () => ({
            province: 'province_id',
            municipality: 'municipality_id',
            barangay: 'barangay_id',
        }),
    },
    nameKeys: {
        type: Object,
        default: () => ({
            province: 'province_name',
            municipality: 'municipality_name',
            barangay: 'barangay_name',
        }),
    },
    errorKeys: {
        type: Object,
        default: () => ({
            province: 'province_id',
            municipality: 'municipality_id',
            barangay: 'barangay_id',
        }),
    },
    canCreate: {
        type: Boolean,
        default: false,
    },
    required: {
        type: Boolean,
        default: false,
    },
});

const provinces = ref([]);
const municipalities = ref([]);
const barangays = ref([]);
const loadingProvinces = ref(false);
const loadingMunicipalities = ref(false);
const loadingBarangays = ref(false);
const localError = ref('');
const matching = ref(false);

const hint = computed(() => (props.canCreate
    ? 'Choose from the registry, or type a new name and press Enter to add it.'
    : 'Choose from the registry.'));

const provinceOptions = computed(() => withCurrent(
    provinces.value,
    readId('province'),
    readName('province'),
));
const municipalityOptions = computed(() => withCurrent(
    municipalities.value,
    readId('municipality'),
    readName('municipality'),
));
const barangayOptions = computed(() => withCurrent(
    barangays.value,
    readId('barangay'),
    readName('barangay'),
));

function readId(kind) {
    return place.value?.[props.idKeys[kind]] ?? null;
}

function readName(kind) {
    return place.value?.[props.nameKeys[kind]] ?? '';
}

function write(kind, id, name) {
    place.value[props.idKeys[kind]] = id;
    place.value[props.nameKeys[kind]] = name;
}

function withCurrent(items, id, label) {
    const numericId = Number(id);
    const text = String(label ?? '').trim();

    if (Number.isInteger(numericId) && numericId > 0) {
        if (items.some((item) => Number(item.id) === numericId)) {
            return items;
        }

        return text ? [{ id: numericId, label: text }, ...items] : items;
    }

    return items;
}

function placeKey(value) {
    return String(value ?? '')
        .trim()
        .toLowerCase()
        .replace(/^(barangay|brgy\.?|city of|municipality of)\s+/u, '')
        .replace(/\s+(city|municipality)$/u, '');
}

function matchOption(items, name) {
    const key = placeKey(name);

    if (!key) {
        return null;
    }

    return items.find((item) => placeKey(item.label) === key) ?? null;
}

function fieldError(kind) {
    return props.errors?.[props.errorKeys[kind]] || '';
}

onMounted(loadProvinces);

watch(
    () => [readName('province'), readName('municipality'), readName('barangay')],
    () => {
        if (!provinces.value.length || Number(readId('province')) || !readName('province')) {
            return;
        }

        matchProvince();
    },
);

async function loadProvinces() {
    loadingProvinces.value = true;

    try {
        provinces.value = await lookupService.fetchProvinces();
        await matchProvince();
    } catch (error) {
        localError.value = extractErrorMessage(error, 'Unable to load provinces.');
    } finally {
        loadingProvinces.value = false;
    }
}

async function matchProvince() {
    if (Number(readId('province'))) {
        await loadMunicipalities(readId('province'));

        return;
    }

    const match = matchOption(provinces.value, readName('province'));

    if (!match) {
        return;
    }

    matching.value = true;
    write('province', Number(match.id), match.label);
    matching.value = false;
    await loadMunicipalities(match.id);
}

async function loadMunicipalities(provinceId) {
    municipalities.value = [];

    if (!Number(provinceId)) {
        return;
    }

    loadingMunicipalities.value = true;

    try {
        municipalities.value = await lookupService.fetchMunicipalities(provinceId);
        await matchMunicipality();
    } catch (error) {
        localError.value = extractErrorMessage(error, 'Unable to load cities and municipalities.');
    } finally {
        loadingMunicipalities.value = false;
    }
}

async function matchMunicipality() {
    if (Number(readId('municipality'))) {
        await loadBarangays(readId('municipality'));

        return;
    }

    const match = matchOption(municipalities.value, readName('municipality'));

    if (!match) {
        return;
    }

    matching.value = true;
    write('municipality', Number(match.id), match.label);
    matching.value = false;
    await loadBarangays(match.id);
}

async function loadBarangays(municipalityId) {
    barangays.value = [];

    if (!Number(municipalityId)) {
        return;
    }

    loadingBarangays.value = true;

    try {
        barangays.value = await lookupService.fetchBarangays(municipalityId);
        matchBarangay();
    } catch (error) {
        localError.value = extractErrorMessage(error, 'Unable to load barangays.');
    } finally {
        loadingBarangays.value = false;
    }
}

function matchBarangay() {
    if (Number(readId('barangay')) || !readName('barangay')) {
        return;
    }

    const match = matchOption(barangays.value, readName('barangay'));

    if (!match) {
        return;
    }

    matching.value = true;
    write('barangay', Number(match.id), match.label);
    matching.value = false;
}

function selectProvince(provinceId) {
    const province = provinceOptions.value.find((item) => Number(item.id) === Number(provinceId));
    const nextId = province ? Number(province.id) : null;

    if (Number(readId('province')) !== Number(nextId)) {
        write('municipality', null, '');
        write('barangay', null, '');
    }

    write('province', nextId, province?.label || '');
    clearError('province');
    localError.value = '';
    loadMunicipalities(nextId);
}

function selectMunicipality(municipalityId) {
    const municipality = municipalityOptions.value.find((item) => Number(item.id) === Number(municipalityId));
    const nextId = municipality ? Number(municipality.id) : null;

    if (Number(readId('municipality')) !== Number(nextId)) {
        write('barangay', null, '');
    }

    write('municipality', nextId, municipality?.label || '');
    clearError('municipality');
    localError.value = '';
    loadBarangays(nextId);
}

function selectBarangay(barangayId) {
    const barangay = barangayOptions.value.find((item) => Number(item.id) === Number(barangayId));

    write('barangay', barangay ? Number(barangay.id) : null, barangay?.label || '');
    clearError('barangay');
    localError.value = '';
}

function clearError(kind) {
    const key = props.errorKeys[kind];

    if (key && props.errors) {
        props.errors[key] = '';
    }
}

async function addProvince(name) {
    await addPlace(async () => {
        const item = await lookupService.createProvince(name);
        provinces.value = upsert(provinces.value, item);
        selectProvince(item.id);
    }, 'Unable to add that province.');
}

async function addMunicipality(name) {
    if (!Number(readId('province'))) {
        localError.value = 'Select a province before adding a city or municipality.';

        return;
    }

    await addPlace(async () => {
        const item = await lookupService.createMunicipality(readId('province'), name);
        municipalities.value = upsert(municipalities.value, item);
        selectMunicipality(item.id);
    }, 'Unable to add that city or municipality.');
}

async function addBarangay(name) {
    if (!Number(readId('municipality'))) {
        localError.value = 'Select a city or municipality before adding a barangay.';

        return;
    }

    await addPlace(async () => {
        const item = await lookupService.createBarangay(readId('municipality'), name);
        barangays.value = upsert(barangays.value, item);
        selectBarangay(item.id);
    }, 'Unable to add that barangay.');
}

async function addPlace(action, fallback) {
    localError.value = '';

    try {
        await action();
    } catch (error) {
        localError.value = extractErrorMessage(error, fallback);
    }
}

function upsert(items, item) {
    const rest = items.filter((current) => Number(current.id) !== Number(item.id));

    return [...rest, item].sort((left, right) => String(left.label).localeCompare(String(right.label)));
}
</script>

<template>
    <div class="contents">
        <div>
            <label class="rbim-label" :for="`${idPrefix}-province`">
                Province<span v-if="required" class="rbim-required" aria-hidden="true">*</span>
            </label>
            <LookupCombobox
                :input-id="`${idPrefix}-province`"
                :model-value="readId('province')"
                :options="provinceOptions"
                :disabled="loadingProvinces"
                :can-create="canCreate"
                :limit="500"
                placeholder="Select province"
                @update:model-value="selectProvince"
                @create="addProvince"
            />
            <p v-if="fieldError('province')" class="rbim-error">{{ fieldError('province') }}</p>
        </div>
        <div>
            <label class="rbim-label" :for="`${idPrefix}-municipality`">
                City/Municipality<span v-if="required" class="rbim-required" aria-hidden="true">*</span>
            </label>
            <LookupCombobox
                :input-id="`${idPrefix}-municipality`"
                :model-value="readId('municipality')"
                :options="municipalityOptions"
                :disabled="!readId('province') || loadingMunicipalities"
                :can-create="canCreate && Boolean(readId('province'))"
                :limit="500"
                placeholder="Select city or municipality"
                @update:model-value="selectMunicipality"
                @create="addMunicipality"
            />
            <p v-if="fieldError('municipality')" class="rbim-error">{{ fieldError('municipality') }}</p>
        </div>
        <div>
            <label class="rbim-label" :for="`${idPrefix}-barangay`">
                Barangay<span v-if="required" class="rbim-required" aria-hidden="true">*</span>
            </label>
            <LookupCombobox
                :input-id="`${idPrefix}-barangay`"
                :model-value="readId('barangay')"
                :options="barangayOptions"
                :disabled="!readId('municipality') || loadingBarangays"
                :can-create="canCreate && Boolean(readId('municipality'))"
                :limit="500"
                placeholder="Select barangay"
                @update:model-value="selectBarangay"
                @create="addBarangay"
            />
            <p v-if="fieldError('barangay')" class="rbim-error">{{ fieldError('barangay') }}</p>
            <p v-else-if="localError" class="rbim-error">{{ localError }}</p>
            <p v-else class="rbim-hint">{{ hint }}</p>
        </div>
    </div>
</template>
