<template>
    <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-4">
        <h3 class="text-sm font-semibold text-slate-900">Complete Demographics</h3>
        <p class="mt-1 text-sm text-slate-600">
            This certificate checks the resident's age and citizenship. Record the {{ missingText }} to continue.
        </p>

        <p v-if="!canUpdate" class="mt-3 text-sm text-red-700">
            You do not have permission to update demographics. Ask an encoder to add them from the resident's profile.
        </p>
        <p v-else-if="loading" class="mt-3 text-sm text-slate-500">Loading the demographics form...</p>
        <p v-else-if="loadError" class="mt-3 text-sm text-red-700">{{ loadError }}</p>
        <form v-else class="mt-4 space-y-4" @submit.prevent="save">
            <div v-if="show.date_of_birth">
                <label for="certificate-demographics-dob" class="rbim-label">
                    Date of Birth<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    id="certificate-demographics-dob"
                    v-model="form.date_of_birth"
                    type="date"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.date_of_birth }"
                    :max="todayDate()"
                    @input="delete errors.date_of_birth"
                >
                <p v-if="errors.date_of_birth" class="rbim-error">{{ errors.date_of_birth }}</p>
            </div>
            <BirthPlaceFields v-if="show.birth_place" v-model="form" :errors="errors" id-prefix="certificate-demographics" />
            <LookupCombobox
                v-if="show.nationality"
                v-model="form.nationality_id"
                v-model:query="form.nationality_name"
                :options="nationalities"
                input-id="certificate-demographics-nationality"
                label="Nationality"
                placeholder="Search a nationality"
                :can-create="false"
                :error="errors.nationality_id"
                required
                @change="delete errors.nationality_id"
            />
            <p v-if="saveError" class="rbim-error">{{ saveError }}</p>
            <div class="flex justify-end">
                <button type="submit" class="rbim-btn" :disabled="saving">
                    {{ saving ? 'Saving...' : 'Save Demographics' }}
                </button>
            </div>
        </form>
    </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import BirthPlaceFields from '@/components/BirthPlaceFields.vue';
import LookupCombobox from '@/components/LookupCombobox.vue';
import { useAuth } from '@/composables/useAuth';
import { extractErrorMessage, extractValidationErrors } from '@/services/http';
import * as lookupService from '@/services/lookupService';
import * as residentService from '@/services/residentService';
import { todayDate } from '@/utils/format';
import { applyValidationErrors, DEFAULT_BIRTH_COUNTRY, toOptionalLookupId } from '@/utils/residentForm';

const props = defineProps({
    residentId: {
        type: [Number, String],
        required: true,
    },
});

const emit = defineEmits(['saved']);

const auth = useAuth();
const canUpdate = computed(() => auth.hasPermission('resident.update'));

const loading = ref(false);
const loadError = ref('');
const saving = ref(false);
const saveError = ref('');
const nationalities = ref([]);
const errors = reactive({});
// Only the details the resident's profile does not have yet are asked for.
const show = reactive({ date_of_birth: true, birth_place: true, nationality: true });
const missingText = computed(() => {
    const parts = [
        show.date_of_birth ? 'date of birth' : null,
        show.birth_place ? 'place of birth' : null,
        show.nationality ? 'nationality' : null,
    ].filter(Boolean);

    return parts.length > 1 ? `${parts.slice(0, -1).join(', ')} and ${parts.at(-1)}` : (parts[0] ?? 'missing details');
});
const form = reactive({
    date_of_birth: '',
    birth_barangay_id: null,
    birth_barangay: '',
    birth_city_municipality_id: null,
    birth_city_municipality: '',
    birth_province_id: null,
    birth_province: '',
    birth_country_id: null,
    birth_country: DEFAULT_BIRTH_COUNTRY,
    nationality_id: '',
    nationality_name: '',
});

async function load() {
    if (!canUpdate.value) {
        return;
    }

    loading.value = true;
    loadError.value = '';

    try {
        const [item, options] = await Promise.all([
            residentService.fetchResident(props.residentId),
            lookupService.fetchNationalities(),
        ]);

        nationalities.value = options;
        show.date_of_birth = !item?.date_of_birth;
        show.birth_place = !(item?.birth_barangay_id || item?.birth_city_municipality_id || item?.birth_province_id || item?.birth_country_id);
        show.nationality = !item?.nationality_id;
        Object.assign(form, {
            date_of_birth: item?.date_of_birth ?? '',
            birth_barangay_id: item?.birth_barangay_id ?? null,
            birth_barangay: item?.birth_barangay ?? '',
            birth_city_municipality_id: item?.birth_city_municipality_id ?? null,
            birth_city_municipality: item?.birth_city_municipality ?? '',
            birth_province_id: item?.birth_province_id ?? null,
            birth_province: item?.birth_province ?? '',
            birth_country_id: item?.birth_country_id ?? null,
            birth_country: item?.birth_country || DEFAULT_BIRTH_COUNTRY,
            nationality_id: item?.nationality_id ?? '',
            nationality_name: item?.nationality ?? '',
        });
    } catch (err) {
        loadError.value = extractErrorMessage(err, 'Unable to load the demographics form.');
    } finally {
        loading.value = false;
    }
}

function validate() {
    Object.keys(errors).forEach((key) => delete errors[key]);

    if (show.date_of_birth && !form.date_of_birth) {
        errors.date_of_birth = 'Date of birth is required.';
    } else if (show.date_of_birth && form.date_of_birth > todayDate()) {
        errors.date_of_birth = 'Date of birth cannot be in the future.';
    }

    if (show.nationality && !toOptionalLookupId(form.nationality_id)) {
        errors.nationality_id = 'Nationality is required.';
    }

    return Object.keys(errors).length === 0;
}

async function save() {
    saveError.value = '';

    if (!validate()) {
        return;
    }

    saving.value = true;

    try {
        const payload = {};

        if (show.date_of_birth) {
            payload.date_of_birth = form.date_of_birth;
        }

        if (show.birth_place) {
            Object.assign(payload, {
                birth_barangay_id: toOptionalLookupId(form.birth_barangay_id),
                birth_city_municipality_id: toOptionalLookupId(form.birth_city_municipality_id),
                birth_province_id: toOptionalLookupId(form.birth_province_id),
                birth_country_id: toOptionalLookupId(form.birth_country_id),
            });
        }

        if (show.nationality) {
            payload.nationality_id = toOptionalLookupId(form.nationality_id);
        }

        await residentService.updateResident(props.residentId, payload);

        emit('saved', 'demographics');
    } catch (err) {
        const validationErrors = extractValidationErrors(err);

        if (validationErrors && Object.keys(validationErrors).length) {
            applyValidationErrors(errors, validationErrors);
        }

        saveError.value = extractErrorMessage(err, 'Unable to save the demographics.');
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
