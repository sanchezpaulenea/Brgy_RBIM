<template>
    <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-4">
        <h3 class="text-sm font-semibold text-slate-900">Add {{ title }} Record</h3>
        <p class="mt-1 text-sm text-slate-600">
            This certificate needs the resident's {{ title }} record. Fill it in here to continue.
        </p>

        <p v-if="!canCreate" class="mt-3 text-sm text-red-700">
            You do not have permission to add a {{ title }} record. Ask an encoder to add it from the resident's profile.
        </p>
        <p v-else-if="loading" class="mt-3 text-sm text-slate-500">Loading the {{ title }} form...</p>
        <p v-else-if="loadError" class="mt-3 text-sm text-red-700">{{ loadError }}</p>
        <form v-else class="mt-4 space-y-4" @submit.prevent="save">
            <ResidentProfilingSectionFields
                :section="section"
                :form="form"
                :errors="errors"
                :lookups="lookups"
                :resident="resident"
                :location="location"
                :id-prefix="`certificate-${section}`"
            />
            <p v-if="saveError" class="rbim-error">{{ saveError }}</p>
            <div class="flex justify-end">
                <button type="submit" class="rbim-btn" :disabled="saving">
                    {{ saving ? 'Saving...' : `Save ${title} Record` }}
                </button>
            </div>
        </form>
    </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import ResidentProfilingSectionFields from '@/components/ResidentProfilingSectionFields.vue';
import { useAuth } from '@/composables/useAuth';
import { extractErrorMessage, extractValidationErrors } from '@/services/http';
import * as householdService from '@/services/householdService';
import * as lookupService from '@/services/lookupService';
import * as residentService from '@/services/residentService';
import { applyValidationErrors } from '@/utils/residentForm';
import { emptySectionForm, prepareSectionPayload, validateSectionForm } from '@/utils/residentSectionForm';

const props = defineProps({
    residentId: {
        type: [Number, String],
        required: true,
    },
    section: {
        type: String,
        required: true,
        validator: (value) => ['migration', 'economic'].includes(value),
    },
});

const emit = defineEmits(['saved']);

const auth = useAuth();
const canCreate = computed(() => auth.hasPermission(`${props.section}.create`));
const title = computed(() => (props.section === 'migration' ? 'Migration' : 'Economic'));

const loading = ref(false);
const loadError = ref('');
const saving = ref(false);
const saveError = ref('');
const resident = ref({});
const form = reactive(emptySectionForm(props.section));
const errors = reactive({});
const location = reactive({ barangay: '', city: '' });
const lookups = reactive({
    sourceOfIncome: [],
    statusOfWorkBusiness: [],
    reasonForLeaving: [],
    reasonForTransfer: [],
});

async function load() {
    if (!canCreate.value) {
        return;
    }

    loading.value = true;
    loadError.value = '';

    try {
        const lookupRequests = props.section === 'migration'
            ? [lookupService.fetchLookup('reason-for-leaving'), lookupService.fetchLookup('reason-for-transfer')]
            : [lookupService.fetchLookup('source-of-income'), lookupService.fetchLookup('status-of-work-business')];
        const [record, profile, first, second] = await Promise.all([
            residentService.fetchResident(props.residentId),
            householdService.fetchLocationProfile(),
            ...lookupRequests,
        ]);

        resident.value = record ?? {};
        location.barangay = profile?.barangay ?? '';
        location.city = profile?.city ?? '';

        if (props.section === 'migration') {
            lookups.reasonForLeaving = first;
            lookups.reasonForTransfer = second;
        } else {
            lookups.sourceOfIncome = first;
            lookups.statusOfWorkBusiness = second;
        }
    } catch (err) {
        loadError.value = extractErrorMessage(err, `Unable to load the ${title.value} form.`);
    } finally {
        loading.value = false;
    }
}

async function save() {
    saveError.value = '';
    Object.keys(errors).forEach((key) => delete errors[key]);

    const context = { lookups, resident: resident.value, location };

    if (!validateSectionForm(props.section, form, errors, context)) {
        return;
    }

    saving.value = true;

    try {
        const payload = prepareSectionPayload(props.section, form, context);

        if (props.section === 'migration') {
            await residentService.createMigration(props.residentId, payload);
        } else {
            await residentService.createEconomic(props.residentId, payload);
        }

        emit('saved', props.section);
    } catch (err) {
        const validationErrors = extractValidationErrors(err);

        if (validationErrors && Object.keys(validationErrors).length) {
            applyValidationErrors(errors, validationErrors);
        }

        saveError.value = extractErrorMessage(err, `Unable to save the ${title.value} record.`);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
