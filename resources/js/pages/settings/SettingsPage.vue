<template>
    <AppLayout title="System settings">
        <div class="space-y-6">

            <div v-if="error" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                {{ error }}
            </div>
            <div v-if="successMessage" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                {{ successMessage }}
            </div>

            <section v-if="canUpdateSettings && !loading && settings.length" class="rbim-card p-6">
                <h2 class="text-sm font-semibold text-slate-900">Official location</h2>
                <p class="mt-1 text-sm text-slate-600">
                    Choose the province, city or municipality, and barangay from the registry. Saving updates the barangay name, city name, and address in Barangay Information below; those three are not edited directly.
                </p>
                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <GeographicPlaceFields
                        v-model="officialPlace"
                        id-prefix="official-location"
                        :name-keys="{ province: 'province', municipality: 'city', barangay: 'barangay' }"
                        :can-create="canUpdateSettings"
                        required
                    />
                </div>
                <p v-if="locationError" class="rbim-error">{{ locationError }}</p>
                <div class="mt-4">
                    <button
                        type="button"
                        class="rbim-btn"
                        :disabled="savingLocation"
                        @click="saveOfficialLocation"
                    >
                        {{ savingLocation ? 'Saving...' : 'Save location' }}
                    </button>
                </div>
            </section>
            <div v-if="loading" class="rbim-card p-8 text-center text-sm text-slate-500">
                Loading settings...
            </div>
            <div v-else-if="!settings.length" class="rbim-card p-8 text-center text-sm text-slate-500">
                No settings found.
            </div>
            <section v-for="group in settingGroups" :key="group.title" class="rbim-card overflow-hidden">
                <header class="border-b border-slate-200 bg-slate-50 py-3 pl-16 pr-6">
                    <h2 class="text-sm font-semibold text-slate-900">{{ group.title }}</h2>
                    <p class="mt-0.5 text-xs text-slate-500">{{ group.description }}</p>
                </header>
                <div class="w-full overflow-x-auto">
                    <table class="w-full table-fixed text-sm">
                        <colgroup v-if="canUpdateSettings">
                            <col class="w-[25%]" />
                            <col class="w-[30%]" />
                            <col class="w-[30%]" />
                            <col class="w-[15%]" />
                        </colgroup>
                        <colgroup v-else>
                            <col class="w-[30%]" />
                            <col class="w-[35%]" />
                            <col class="w-[35%]" />
                        </colgroup>
                        <thead class="bg-slate-50 font-semibold text-slate-600">
                            <tr>
                                <th class="px-4 py-3 text-center">Setting</th>
                                <th class="px-4 py-3 text-center">Value</th>
                                <th class="px-4 py-3 text-center">Description</th>
                                <th v-if="canUpdateSettings" class="px-4 py-3 text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="setting in group.settings" :key="setting.setting_id">
                                <td class="whitespace-nowrap py-3 pl-16 pr-4 text-left font-medium text-slate-900">
                                    {{ formatSettingLabel(setting.setting_key) }}
                                </td>
                                <td class="py-3" :class="group.centerValues ? 'px-4 text-center' : 'pl-24 pr-4'">
                                    <template v-if="setting.setting_key === 'punong_barangay_signature'" />
                                    <template v-else-if="canUpdateSettings && editingId === setting.setting_id">
                                        <input
                                            v-model="editValues[setting.setting_id]"
                                            :type="setting.data_type === 'int' ? 'number' : 'text'"
                                            :inputmode="inputModeFor(setting)"
                                            :placeholder="placeholderFor(setting)"
                                            :min="rangeFor(setting)?.min"
                                            :max="rangeFor(setting)?.max"
                                            maxlength="45"
                                            class="rbim-input py-1.5"
                                            :class="{ 'rbim-input-error': editError, 'text-center': group.centerValues }"
                                            @input="editError = ''"
                                        >
                                        <p v-if="editError" class="rbim-error">{{ editError }}</p>
                                        <p v-else-if="hintFor(setting)" class="rbim-hint">{{ hintFor(setting) }}</p>
                                    </template>
                                    <template v-else>
                                        <span class="whitespace-nowrap font-medium text-slate-900">
                                            {{ setting.typed_value ?? setting.setting_value }}
                                        </span>
                                        <p v-if="isLocationSetting(setting)" class="rbim-hint whitespace-nowrap">
                                            Set from Official location above.
                                        </p>
                                    </template>
                                </td>
                                <td class="break-words py-3 pl-24 pr-4 text-slate-600">
                                    {{ setting.description }}
                                </td>
                                <td v-if="canUpdateSettings" class="whitespace-nowrap px-4 py-3">
                                    <div class="flex justify-center">
                                        <div v-if="setting.setting_key === 'punong_barangay_signature'" class="flex flex-col items-center gap-2">
                                            <input
                                                id="punong-barangay-signature"
                                                type="file"
                                                accept="image/png"
                                                class="sr-only"
                                                :disabled="signatureUploading"
                                                @change="uploadSignature"
                                            >
                                            <label
                                                for="punong-barangay-signature"
                                                class="inline-flex h-9 w-[5.75rem] cursor-pointer items-center justify-center rounded-lg border border-brand bg-brand text-sm font-semibold text-white transition hover:bg-brand-dark focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                                                :class="signatureUploading ? 'pointer-events-none opacity-60' : ''"
                                            >
                                                {{ signatureUploading ? 'Uploading...' : 'Upload' }}
                                            </label>
                                            <button
                                                v-if="setting.setting_value"
                                                type="button"
                                                class="inline-flex h-9 w-[5.75rem] cursor-pointer items-center justify-center rounded-lg border border-red-500 bg-white text-sm font-medium text-red-600 transition hover:bg-red-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-600 disabled:cursor-not-allowed disabled:opacity-60"
                                                :disabled="signatureUploading"
                                                @click="confirmRemoveSignature = true"
                                            >
                                                Remove
                                            </button>
                                        </div>
                                        <p v-else-if="isLocationSetting(setting)" class="whitespace-nowrap text-xs text-slate-500">
                                            Read only here.
                                        </p>
                                        <div v-else-if="editingId === setting.setting_id" class="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                class="rbim-btn px-3 py-1.5 text-xs"
                                                :disabled="savingId === setting.setting_id"
                                                @click="saveSetting(setting)"
                                            >
                                                Save
                                            </button>
                                            <button type="button" class="rbim-btn-outline px-3 py-1.5 text-xs" @click="cancelEdit">
                                                Cancel
                                            </button>
                                        </div>
                                        <button
                                            v-else
                                            type="button"
                                            class="inline-flex h-9 w-[4.75rem] cursor-pointer items-center justify-center rounded-lg border border-brand bg-white text-sm font-medium text-brand transition hover:bg-brand-muted focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                                            @click="startEdit(setting)"
                                        >
                                            Edit
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!group.settings.length">
                                <td :colspan="canUpdateSettings ? 4 : 3" class="px-4 py-8 text-center text-slate-500">
                                    No settings in this category.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
            <ConfirmDialog
                :open="confirmRemoveSignature"
                title="Remove Punong Barangay signature"
                message="The signature image will be removed. Certificates can still be issued with a blank signature line."
                confirm-label="Remove"
                variant="danger"
                @cancel="confirmRemoveSignature = false"
                @confirm="removeSignature"
            />
            <PasswordConfirmDialog
                :open="passwordPrompt.open"
                :title="passwordPrompt.title"
                :message="passwordPrompt.message"
                :confirm-label="passwordPrompt.confirmLabel"
                :error="passwordPrompt.error"
                :submitting="passwordPrompt.submitting"
                @confirm="confirmAdministratorPassword"
                @cancel="cancelAdministratorPassword"
            />
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AppLayout from '@/layouts/AppLayout.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import GeographicPlaceFields from '@/components/GeographicPlaceFields.vue';
import PasswordConfirmDialog from '@/components/PasswordConfirmDialog.vue';
import { useAdministratorPasswordConfirm } from '@/composables/useAdministratorPasswordConfirm';
import { useAuth } from '@/composables/useAuth';
import { extractErrorMessage, extractValidationErrors } from '@/services/http';
import * as settingService from '@/services/settingService';
import { formatSettingLabel } from '@/utils/format';
import { SETTING_INT_RANGES, settingValueValidationError } from '@/utils/validation';

const SETTING_HINTS = {
    low_income_annual_threshold: 'Annual income threshold, in pesos, for a family of the size below (₱351,210 for a family of 5). Low Income certificates scale it to the applicant\'s family size.',
    low_income_family_size: 'Number of family members the annual threshold is for.',
    barangay_name: 'The official barangay name, for example “Barangay Happy Hallow”.',
    barangay_address: 'Include the barangay, city, and province, for example “Barangay Happy Hallow, Baguio City, Benguet”.',
    city_name: 'The city or municipality the barangay belongs to, for example “Baguio City”.',
    barangay_code: 'Philippine Standard Geographic Code (PSGC): exactly 10 digits, for example 1430300006.',
    barangay_contact_no: 'Mobile 09XXXXXXXXX or +639XXXXXXXXX, or landline with area code such as 074-123-4567.',
    barangay_email: 'A complete email address such as brgyhappyhallow@gmail.com.',
    default_password: 'At least 8 characters with one uppercase letter, one lowercase letter, and one number, and no spaces.',
    password_min_length: 'Whole number between 8 and 32 characters.',
    max_login_attempts: 'Whole number between 3 and 10 failed attempts before lockout.',
    account_lockout_minutes: 'Whole number between 1 and 1440 minutes (24 hours).',
    session_timeout_minutes: 'Whole number between 5 and 480 minutes (8 hours).',
    audit_log_retention_days: 'Whole number between 30 and 3650 days (10 years).',
    user_log_retention_days: 'Whole number between 30 and 3650 days (10 years).',
    punong_barangay_name: 'Letters, spaces, periods, hyphens, and apostrophes only. Example: Soriano A. Palunan.',
};

const SETTING_PLACEHOLDERS = {
    barangay_name: 'Barangay Happy Hallow',
    barangay_address: 'Barangay Happy Hallow, Baguio City, Benguet',
    city_name: 'Baguio City',
    barangay_code: '1430300006',
    barangay_contact_no: '09123456789',
    barangay_email: 'brgyhappyhallow@gmail.com',
    default_password: 'Temp12345',
    punong_barangay_name: 'Soriano A. Palunan',
};

const NUMERIC_INPUT_MODES = {
    low_income_family_size: 'numeric',
    low_income_annual_threshold: 'numeric',
    barangay_code: 'numeric',
    barangay_contact_no: 'tel',
    barangay_email: 'email',
};

/**
 * The settings table stores every key in one flat list; the page presents them
 * in categories so barangay profile, security, low income, and audit values are
 * not mixed together.
 */
const SETTING_GROUPS = [
    {
        title: 'Barangay Information',
        description: 'Official identity and contact details of the barangay.',
        keys: [
            'barangay_name',
            'barangay_address',
            'city_name',
            'barangay_code',
            'barangay_contact_no',
            'barangay_email',
            'punong_barangay_name',
            'punong_barangay_signature',
        ],
    },
    {
        title: 'Account and Security Settings',
        description: 'Password rules and sign-in protection for user accounts.',
        centerValues: true,
        keys: [
            'password_min_length',
            'max_login_attempts',
            'account_lockout_minutes',
            'default_password',
        ],
    },
    {
        title: 'Low Income Thresholds',
        description: 'Low Income certificates compare the applicant\'s annual income with this threshold, scaled to their family size.',
        centerValues: true,
        keys: [
            'low_income_annual_threshold',
            'low_income_family_size',
        ],
    },
    {
        title: 'Session and Audit Settings',
        description: 'Idle session handling and how many days logs stay in the live list before they can be archived.',
        centerValues: true,
        keys: [
            'session_timeout_minutes',
            'audit_log_retention_days',
            'user_log_retention_days',
        ],
    },
];

const { hasPermission, isSuperAdmin } = useAuth();
const {
    passwordPrompt,
    askAdministratorPassword,
    confirmAdministratorPassword,
    cancelAdministratorPassword,
} = useAdministratorPasswordConfirm();

const settings = ref([]);
const loading = ref(false);
const savingId = ref(null);
const editingId = ref(null);
const editValues = reactive({});
const editError = ref('');
const error = ref('');
const successMessage = ref('');
const signatureUploading = ref(false);
const confirmRemoveSignature = ref(false);
const savingLocation = ref(false);
const locationError = ref('');
const officialPlace = reactive({
    province: '',
    province_id: null,
    city: '',
    municipality_id: null,
    barangay: '',
    barangay_id: null,
});

const canUpdateSettings = computed(() => (
    isSuperAdmin.value && hasPermission('setting.update')
));
const settingGroups = computed(() => {
    if (loading.value || !settings.value.length) {
        return [];
    }

    const grouped = SETTING_GROUPS.map((group) => ({
        title: group.title,
        description: group.description,
        centerValues: Boolean(group.centerValues),
        settings: group.keys
            .map((key) => settings.value.find((setting) => setting.setting_key === key))
            .filter(Boolean),
    }));

    const categorized = new Set(SETTING_GROUPS.flatMap((group) => group.keys));
    const others = settings.value.filter((setting) => !categorized.has(setting.setting_key));

    if (others.length) {
        grouped.push({
            title: 'Other Settings',
            description: 'Values that do not belong to the categories above.',
            settings: others,
        });
    }

    return grouped.filter((group) => group.settings.length);
});

const ACCOUNT_SECURITY_SETTING_KEYS = SETTING_GROUPS.find((group) => group.title === 'Account and Security Settings')?.keys ?? [];

/** Barangay name, address, and city follow the Official location picker. */
const LOCATION_SETTING_KEYS = ['barangay_name', 'barangay_address', 'city_name'];

function isLocationSetting(setting) {
    return LOCATION_SETTING_KEYS.includes(setting.setting_key);
}

function rangeFor(setting) {
    return SETTING_INT_RANGES[setting.setting_key] ?? null;
}

function hintFor(setting) {
    return SETTING_HINTS[setting.setting_key] ?? '';
}

function placeholderFor(setting) {
    return SETTING_PLACEHOLDERS[setting.setting_key] ?? '';
}

function inputModeFor(setting) {
    return NUMERIC_INPUT_MODES[setting.setting_key] ?? 'text';
}

function startEdit(setting) {
    editingId.value = setting.setting_id;
    editValues[setting.setting_id] = setting.data_type === 'int'
        ? setting.typed_value
        : setting.setting_value;
    editError.value = '';
    error.value = '';
    successMessage.value = '';
}

function cancelEdit() {
    editingId.value = null;
    editError.value = '';
}

async function loadSettings() {
    loading.value = true;
    error.value = '';

    try {
        settings.value = await settingService.fetchSettings();
        applyOfficialPlace();
    } catch (err) {
        error.value = extractErrorMessage(err, 'Unable to load settings.');
    } finally {
        loading.value = false;
    }
}

function settingByKey(key) {
    return settings.value.find((setting) => setting.setting_key === key) ?? null;
}

function applyOfficialPlace() {
    const address = String(settingByKey('barangay_address')?.setting_value ?? '');
    const parts = address.split(',').map((part) => part.trim()).filter(Boolean);

    officialPlace.barangay = String(settingByKey('barangay_name')?.setting_value ?? '')
        .replace(/^(barangay|brgy\.?)\s+/i, '');
    officialPlace.city = String(settingByKey('city_name')?.setting_value ?? '');
    officialPlace.province = parts.length >= 3 ? parts[parts.length - 1] : '';
}

async function saveOfficialLocation() {
    locationError.value = '';

    if (!Number(officialPlace.province_id) || !Number(officialPlace.municipality_id) || !Number(officialPlace.barangay_id)) {
        locationError.value = 'Select a province, city or municipality, and barangay from the registry.';

        return;
    }

    const barangaySetting = settingByKey('barangay_name');
    const citySetting = settingByKey('city_name');
    const addressSetting = settingByKey('barangay_address');
    const currentBarangay = String(barangaySetting?.setting_value ?? '');
    let barangayName = String(officialPlace.barangay ?? '').trim();

    if (/^barangay\b/i.test(currentBarangay) && !/^barangay\b/i.test(barangayName)) {
        const prefixed = `Barangay ${barangayName}`;

        if (prefixed.length <= 45) {
            barangayName = prefixed;
        }
    }

    const cityName = String(officialPlace.city ?? '').trim();
    const provinceName = String(officialPlace.province ?? '').trim();
    const address = [barangayName, cityName, provinceName].filter(Boolean).join(', ');
    const updates = [
        [barangaySetting, barangayName],
        [citySetting, cityName],
        [addressSetting, address.length <= 45 ? address : currentAddressOrEmpty(addressSetting)],
    ];

    for (const [setting, value] of updates) {
        if (!setting) {
            continue;
        }

        const validationError = settingValueValidationError(setting, value);

        if (validationError) {
            locationError.value = validationError;

            return;
        }
    }

    savingLocation.value = true;

    try {
        for (const [setting, value] of updates) {
            if (!setting || String(setting.setting_value ?? '') === String(value)) {
                continue;
            }

            const updated = await settingService.updateSetting(setting.setting_id, value);
            settings.value = settings.value.map((row) => (
                row.setting_id === updated.setting_id ? updated : row
            ));
        }

        successMessage.value = 'Official location saved.';
    } catch (err) {
        locationError.value = extractErrorMessage(err, 'Unable to save the official location.');
    } finally {
        savingLocation.value = false;
    }
}

function currentAddressOrEmpty(setting) {
    return String(setting?.setting_value ?? '');
}

async function saveSetting(setting) {
    error.value = '';
    successMessage.value = '';

    const value = editValues[setting.setting_id];
    const validationError = settingValueValidationError(setting, value);

    if (validationError) {
        editError.value = validationError;

        return;
    }

    if (ACCOUNT_SECURITY_SETTING_KEYS.includes(setting.setting_key)) {
        const current = setting.data_type === 'int' ? setting.typed_value : setting.setting_value;

        if (String(value) === String(current ?? '')) {
            editingId.value = null;
            editError.value = '';

            return;
        }
    }

    editError.value = '';
    savingId.value = setting.setting_id;

    try {
        const updated = ACCOUNT_SECURITY_SETTING_KEYS.includes(setting.setting_key)
            ? await askAdministratorPassword({
                title: 'Update account and security setting',
                message: `Save the new ${formatSettingLabel(setting.setting_key)} value. Enter your Admin or Super Admin password to continue.`,
                confirmLabel: 'Save',
                run: (password) => settingService.updateSetting(setting.setting_id, value, password),
            })
            : await settingService.updateSetting(setting.setting_id, value);

        if (!updated) {
            return;
        }

        settings.value = settings.value.map((row) => (
            row.setting_id === updated.setting_id ? updated : row
        ));
        editingId.value = null;
        successMessage.value = `Updated "${formatSettingLabel(setting.setting_key)}" successfully.`;
    } catch (err) {
        editError.value = extractValidationErrors(err).setting_value ?? '';
        error.value = editError.value
            ? ''
            : extractErrorMessage(err, 'Unable to update setting.');
    } finally {
        savingId.value = null;
    }
}

async function uploadSignature(event) {
    const file = event.target.files?.[0];
    event.target.value = '';

    if (!file) {
        return;
    }

    signatureUploading.value = true;
    error.value = '';
    successMessage.value = '';

    try {
        const updated = await settingService.uploadPunongBarangaySignature(file);
        settings.value = settings.value.map((row) => (
            row.setting_id === updated.setting_id ? updated : row
        ));
        successMessage.value = 'Punong Barangay signature uploaded.';
    } catch (err) {
        error.value = extractValidationErrors(err).signature
            ?? extractErrorMessage(err, 'Unable to upload the Punong Barangay signature.');
    } finally {
        signatureUploading.value = false;
    }
}

async function removeSignature() {
    confirmRemoveSignature.value = false;
    signatureUploading.value = true;
    error.value = '';
    successMessage.value = '';

    try {
        const updated = await settingService.removePunongBarangaySignature();
        settings.value = settings.value.map((row) => (
            row.setting_id === updated.setting_id ? updated : row
        ));
        successMessage.value = 'Punong Barangay signature removed.';
    } catch (err) {
        error.value = extractErrorMessage(err, 'Unable to remove the Punong Barangay signature.');
    } finally {
        signatureUploading.value = false;
    }
}

onMounted(loadSettings);
</script>
