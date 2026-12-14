<template>
    <LookupCombobox
        :model-value="modelValue"
        :options="options"
        :search="search"
        can-create
        :max-length="150"
        :label="label"
        :placeholder="placeholder"
        :input-id="inputId"
        :display-value="displayLabel"
        :error="error || createError"
        :hint="hint"
        :required="required"
        @update:model-value="select"
        @update:query="rememberLabel"
        @create="add"
    />
</template>

<script setup>
import { computed, ref } from 'vue';
import LookupCombobox from '@/components/LookupCombobox.vue';
import * as lookupService from '@/services/lookupService';

const props = defineProps({
    modelValue: {
        type: [Number, String, null],
        default: null,
    },
    /** Label of the picked document, kept by the parent form. */
    documentLabel: {
        type: String,
        default: '',
    },
    label: {
        type: String,
        default: 'Supporting Document',
    },
    placeholder: {
        type: String,
        default: 'Search a document, for example Death Certificate of Parents',
    },
    hint: {
        type: String,
        default: 'Type at least 2 letters to search. If the document is not listed, choose Add to save it.',
    },
    inputId: {
        type: String,
        required: true,
    },
    error: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['update:modelValue', 'update:documentLabel']);

const createError = ref('');
const displayLabel = computed(() => props.documentLabel || '');
const options = computed(() => {
    const id = Number(props.modelValue);

    return Number.isInteger(id) && id > 0 && props.documentLabel
        ? [{ id, label: props.documentLabel }]
        : [];
});

function search(term) {
    return lookupService.searchSupportingDocuments(term);
}

// The picked id, set before the parent's prop catches up.
let currentId = null;

function select(id) {
    createError.value = '';
    currentId = id || null;
    emit('update:modelValue', currentId);

    if (!currentId) {
        emit('update:documentLabel', '');
    }
}

function rememberLabel(label) {
    if (currentId ?? props.modelValue) {
        emit('update:documentLabel', label);
    }
}

async function add(name) {
    createError.value = '';

    try {
        const item = await lookupService.createSupportingDocument(name);
        currentId = item.id;
        emit('update:modelValue', item.id);
        emit('update:documentLabel', item.label);
    } catch (err) {
        createError.value = err?.response?.data?.errors?.supporting_document_name?.[0]
            ?? err?.response?.data?.message
            ?? 'Unable to add this document.';
    }
}
</script>
