<template>
    <fieldset class="mt-5 rounded-lg border border-slate-200 bg-slate-50 p-4">
        <legend class="px-1 text-sm font-semibold text-brand">Education</legend>

        <div v-if="showAttainment" class="mb-4">
            <label class="rbim-label" :for="`${idPrefix}-highest_education`">
                Highest level of education attained<span class="rbim-required" aria-hidden="true">*</span>
            </label>
            <select
                :id="`${idPrefix}-highest_education`"
                :value="modelValue.highest_education_attained"
                class="rbim-input"
                :class="{ 'rbim-input-error': errors.highest_education_attained }"
                @change="patch('highest_education_attained', $event.target.value)"
            >
                <option value="">Select highest level attained</option>
                <option v-for="option in highestEducationLevels" :key="option" :value="option">{{ option }}</option>
            </select>
            <p v-if="errors.highest_education_attained" class="rbim-error">{{ errors.highest_education_attained }}</p>
        </div>

        <div v-if="showEnrollment" class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="rbim-label" :for="`${idPrefix}-enrollment`">
                    Enrollment status<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-enrollment`"
                    :value="modelValue.enrollment_status"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.enrollment_status }"
                    @change="patch('enrollment_status', $event.target.value)"
                >
                    <option value="">Select enrollment status</option>
                    <option v-for="option in enrollmentStatuses" :key="option" :value="option">{{ option }}</option>
                </select>
                <p v-if="errors.enrollment_status" class="rbim-error">{{ errors.enrollment_status }}</p>
            </div>
            <div v-if="isEnrolled">
                <label class="rbim-label" :for="`${idPrefix}-school_level`">
                    School level<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-school_level`"
                    :value="modelValue.school_level"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.school_level, 'bg-slate-50': isEnrolled }"
                    disabled
                >
                    <option value="">Select school level</option>
                    <option v-for="option in schoolLevels" :key="option" :value="option">{{ option }}</option>
                </select>
                <p v-if="errors.school_level" class="rbim-error">{{ errors.school_level }}</p>
                <p v-else class="rbim-hint">Automatically selected from highest level of education.</p>
            </div>
            <div v-if="isEnrolled" class="sm:col-span-2">
                <label class="rbim-label" :for="`${idPrefix}-school_location`">
                    School Barangay<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <LookupCombobox
                    :model-value="modelValue.school_barangay_id"
                    :options="schoolBarangayOptions"
                    :search="searchSchoolBarangays"
                    :display-value="modelValue.school_location"
                    label=""
                    placeholder="Search barangay"
                    :input-id="`${idPrefix}-school_location`"
                    :error="errors.school_location"
                    hint="Search the barangay where the school is located."
                    required
                    @update:model-value="selectSchoolBarangay"
                />
            </div>
        </div>
    </fieldset>
</template>

<script setup>
import { computed, ref } from 'vue';
import LookupCombobox from '@/components/LookupCombobox.vue';
import * as lookupService from '@/services/lookupService';
import { ageFromDateOfBirth } from '@/utils/format';
import { schoolLevelLabelForHighestEducation } from '@/utils/residentProfiling';

const highestEducationLevels = [
    'No grade completed',
    'Preschool',
    'Elementary undergraduate',
    'Elementary graduate',
    'High school undergraduate',
    'High school graduate',
    'Vocational / TESDA',
    'College undergraduate',
    'College graduate',
    'Postgraduate',
];

const enrollmentStatuses = [
    'Currently enrolled',
    'Not currently enrolled',
];

const schoolLevels = [
    'Day care',
    'Kindergarten',
    'Elementary',
    'Junior high school',
    'Senior high school',
    'ALS',
    'Vocational / TESDA',
    'College',
    'Postgraduate',
];

const props = defineProps({
    modelValue: {
        type: Object,
        required: true,
    },
    idPrefix: {
        type: String,
        required: true,
    },
    errors: {
        type: Object,
        default: () => ({}),
    },
});

const emit = defineEmits(['update:modelValue']);

const age = computed(() => ageFromDateOfBirth(props.modelValue.date_of_birth));
const showAttainment = computed(() => age.value !== null && age.value >= 5);
const showEnrollment = computed(() => age.value !== null && age.value >= 3 && age.value <= 24);
const isEnrolled = computed(() => props.modelValue.enrollment_status === 'Currently enrolled');

const schoolBarangayResults = ref([]);

const schoolBarangayOptions = computed(() => {
    const id = Number(props.modelValue.school_barangay_id);
    const name = String(props.modelValue.school_location ?? '').trim();

    if (!Number.isInteger(id) || id <= 0 || name === '') {
        return [];
    }

    return [{ id, label: name }];
});

function searchSchoolBarangays(term) {
    return lookupService.searchBarangays(term).then((items) => {
        schoolBarangayResults.value = items;

        return items;
    });
}

function selectSchoolBarangay(id) {
    const option = schoolBarangayResults.value.find((item) => Number(item.id) === Number(id))
        ?? schoolBarangayOptions.value.find((item) => Number(item.id) === Number(id));
    const name = option?.barangay_name || '';

    patch('school_location', name, { school_barangay_id: id || null });
}

function patch(field, value, extra = {}) {
    const next = {
        ...props.modelValue,
        ...extra,
        [field]: value,
    };

    if (next.enrollment_status === 'Currently enrolled') {
        next.school_level = schoolLevelLabelForHighestEducation(
            next.highest_education_attained,
            schoolLevels,
        ) || '';
    } else if (field === 'enrollment_status' || field === 'highest_education_attained') {
        next.school_level = '';
        if (field === 'enrollment_status') {
            next.school_location = '';
            next.school_barangay_id = null;
        }
    }

    emit('update:modelValue', next);
}
</script>
