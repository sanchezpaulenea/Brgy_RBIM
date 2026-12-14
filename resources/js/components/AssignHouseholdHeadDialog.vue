<template>
    <div
        v-if="open"
        class="fixed inset-0 z-[70] flex items-center justify-center bg-slate-900/40 p-4"
        @click.self="emit('cancel')"
    >
        <div class="w-full max-w-lg rounded-xl bg-white shadow-xl" role="dialog" aria-modal="true">
            <div class="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4">
                <div>
                    <h2 class="text-base font-semibold text-slate-900">Assign a new household head</h2>
                    <p class="mt-1 text-sm text-slate-600">
                        This household is still active. Choose a household member to become the new head before this status change can be saved.
                    </p>
                </div>
                <button
                    type="button"
                    class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                    aria-label="Close"
                    @click="emit('cancel')"
                >
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M10 8.586 15.293 3.293a1 1 0 111.414 1.414L11.414 10l5.293 5.293a1 1 0 01-1.414 1.414L10 11.414l-5.293 5.293a1 1 0 01-1.414-1.414L8.586 10 3.293 4.707a1 1 0 011.414-1.414L10 8.586z" clip-rule="evenodd" />
                    </svg>
                </button>
            </div>

            <div class="space-y-4 px-5 py-4">
                <p v-if="!candidates.length" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    No eligible household members are available. Register an active member who is at least 15 years old first.
                </p>

                <template v-else>
                    <div>
                        <label for="assign-new-head" class="rbim-label">
                            New household head<span class="rbim-required" aria-hidden="true">*</span>
                        </label>
                        <select id="assign-new-head" v-model="selectedHeadId" class="rbim-input">
                            <option value="">Select household member</option>
                            <option
                                v-for="member in candidates"
                                :key="member.resident_id"
                                :value="member.resident_id"
                                :disabled="member.is_verified === false"
                            >
                                {{ candidateLabel(member) }}
                            </option>
                        </select>
                        <p class="rbim-hint">The new head must be an active, verified resident aged 15 or older.</p>
                    </div>
                    <div v-if="needsSupportingDocument">
                        <SupportingDocumentField
                            v-model="supportingDocumentId"
                            v-model:document-label="supportingDocumentLabel"
                            input-id="assign-supporting-document"
                            placeholder="Search a document, for example Last Will and Testament"
                            hint="Required because the new head is not related to the household (non-relative, boarder or domestic helper). Choose Add if it is not listed."
                            required
                        />
                    </div>
                    <p v-if="formerHeadDeceased" class="rbim-hint">
                        The former head is recorded as deceased, so their relationship to the new head is filled in automatically.
                    </p>
                    <div v-else>
                        <label for="assign-former-relationship" class="rbim-label">
                            Former head's relationship to the new household head<span class="rbim-required" aria-hidden="true">*</span>
                        </label>
                        <select id="assign-former-relationship" v-model="selectedRelationshipId" class="rbim-input">
                            <option value="">Select relationship</option>
                            <option v-for="option in relationshipOptions" :key="option.id" :value="option.id">
                                {{ option.label }}
                            </option>
                        </select>
                    </div>
                </template>
            </div>

            <div class="flex justify-end gap-2 px-5 py-4">
                <button type="button" class="rbim-btn-outline" @click="emit('cancel')">
                    Cancel
                </button>
                <button
                    type="button"
                    class="rbim-btn"
                    :disabled="!canConfirm"
                    @click="confirm"
                >
                    Assign household head
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import SupportingDocumentField from '@/components/SupportingDocumentField.vue';
import { HEAD_RELATIONSHIP_ID } from '@/utils/residentForm';

/** Non-relative, Boarder, Domestic Helper (relationship_to_hh ids). */
const NON_RELATIVE_IDS = [20, 21, 22];

const props = defineProps({
    open: {
        type: Boolean,
        default: false,
    },
    candidates: {
        type: Array,
        default: () => [],
    },
    relationships: {
        type: Array,
        default: () => [],
    },
    /** The former head is being marked Deceased: their relationship is inferred. */
    formerHeadDeceased: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['confirm', 'cancel']);

const selectedHeadId = ref('');
const selectedRelationshipId = ref('');
const supportingDocumentId = ref(null);
const supportingDocumentLabel = ref('');

const selectedHead = computed(() => props.candidates
    .find((member) => Number(member.resident_id) === Number(selectedHeadId.value)) ?? null);
const needsSupportingDocument = computed(() => (
    NON_RELATIVE_IDS.includes(Number(selectedHead.value?.relationship_to_hh_id))
));

function candidateLabel(member) {
    const parts = [member.full_name];

    if (member.relationship_to_hh) {
        parts.push(`(${member.relationship_to_hh})`);
    }

    if (member.is_verified === false) {
        parts.push('- not verified');
    }

    return parts.join(' ');
}

const relationshipOptions = computed(() => (
    props.relationships.filter((option) => Number(option.id) !== HEAD_RELATIONSHIP_ID)
));

const canConfirm = computed(() => (
    props.candidates.length > 0
    && selectedHeadId.value !== ''
    && selectedHead.value?.is_verified !== false
    && (props.formerHeadDeceased || selectedRelationshipId.value !== '')
    && (!needsSupportingDocument.value || Boolean(supportingDocumentId.value))
));

watch(() => props.open, (open) => {
    if (open) {
        selectedHeadId.value = '';
        selectedRelationshipId.value = '';
        supportingDocumentId.value = null;
        supportingDocumentLabel.value = '';
    }
});

function confirm() {
    if (!canConfirm.value) {
        return;
    }

    emit('confirm', {
        new_head_resident_id: Number(selectedHeadId.value),
        former_head_relationship_to_hh_id: props.formerHeadDeceased ? null : Number(selectedRelationshipId.value),
        new_head_supporting_document_id: needsSupportingDocument.value ? Number(supportingDocumentId.value) : null,
    });
}
</script>
