<template>
    <div ref="root" class="relative">
        <label v-if="label" :for="inputId" class="rbim-label">
            {{ label }}<span v-if="required" class="rbim-required" aria-hidden="true">*</span>
        </label>
        <input
            :id="inputId"
            v-model="query"
            type="text"
            autocomplete="off"
            role="combobox"
            aria-autocomplete="list"
            :aria-expanded="open"
            :placeholder="placeholder"
            :disabled="disabled"
            :maxlength="maxLength"
            class="rbim-input"
            :class="{ 'rbim-input-error': error }"
            @focus="open = true"
            @input="onInput"
            @blur="onBlur"
            @keydown.down.prevent="onArrowDown"
            @keydown.up.prevent="move(-1)"
            @keydown.enter.prevent="onEnter"
            @keydown.tab="open = false"
            @keydown.escape="open = false"
        >
        <ul
            v-if="open && itemCount"
            class="absolute z-20 mt-1 max-h-52 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-lg"
        >
            <li
                v-for="(option, index) in filtered"
                :key="option.id"
                class="cursor-pointer px-3 py-2 text-sm"
                :class="index === highlightedIndex ? 'bg-brand text-white' : 'text-slate-700 hover:bg-brand-muted'"
                @mousedown.prevent="select(option)"
            >
                {{ option.label }}
            </li>
            <li
                v-if="newName"
                class="cursor-pointer px-3 py-2 text-sm"
                :class="highlightedIndex === filtered.length ? 'bg-brand text-white' : 'text-slate-700 hover:bg-brand-muted'"
                @mousedown.prevent="createFromQuery"
            >
                Add “{{ newName }}”
            </li>
        </ul>
        <p
            v-else-if="open && query.trim() && !itemCount && !searching && !selected"
            class="absolute z-20 mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-500 shadow-lg"
        >
            No result.
        </p>
        <p v-if="error" class="rbim-error">{{ error }}</p>
        <p v-else-if="hint" class="rbim-hint">{{ hint }}</p>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { matchesSearch } from '@/utils/format';

const props = defineProps({
    modelValue: {
        type: [Number, String, null],
        default: null,
    },
    options: {
        type: Array,
        default: () => [],
    },
    canCreate: {
        type: Boolean,
        default: false,
    },
    label: {
        type: String,
        default: '',
    },
    placeholder: {
        type: String,
        default: 'Search or select',
    },
    error: {
        type: String,
        default: '',
    },
    hint: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    inputId: {
        type: String,
        required: true,
    },
    limit: {
        type: Number,
        default: 12,
    },
    preferredIds: {
        type: Array,
        default: () => [],
    },
    maxLength: {
        type: Number,
        default: 100,
    },
    search: {
        type: Function,
        default: null,
    },
    displayValue: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['update:modelValue', 'update:query', 'create']);

const query = ref('');
const open = ref(false);
const highlightedIndex = ref(0);
const root = ref(null);
const remoteResults = ref([]);
const searching = ref(false);
let searchTimer = null;
let searchSeq = 0;

const selected = computed(() => (
    props.options.find((option) => Number(option.id) === Number(props.modelValue)) ?? null
));

const filtered = computed(() => {
    if (typeof props.search === 'function') {
        return remoteResults.value.slice(0, props.limit);
    }

    const term = query.value.trim();
    const preferred = props.preferredIds
        .map((id) => Number(id))
        .filter((id) => Number.isInteger(id) && id > 0);

    if (!term && preferred.length) {
        return preferred
            .map((id) => props.options.find((option) => Number(option.id) === id))
            .filter(Boolean)
            .slice(0, props.limit);
    }

    const list = props.options.filter((option) => matchesSearch(option.label, query.value));

    return list.slice(0, props.limit);
});

const newName = computed(() => {
    const term = query.value.trim();

    if (!term || !props.canCreate) {
        return '';
    }

    const exists = props.options.some((option) => (
        String(option.label ?? '').toLowerCase() === term.toLowerCase()
    ));

    return exists ? '' : term;
});

const itemCount = computed(() => filtered.value.length + (newName.value ? 1 : 0));

watch(selected, (option) => {
    if (option) {
        query.value = option.label;
    }
}, { immediate: true });

watch(() => props.displayValue, (value) => {
    if (!selected.value && !query.value && value) {
        query.value = value;
    }
}, { immediate: true });

function onInput() {
    open.value = true;
    emit('update:query', query.value);
    emit('update:modelValue', null);
    highlightedIndex.value = 0;

    if (typeof props.search !== 'function') {
        return;
    }

    clearTimeout(searchTimer);
    const term = query.value.trim();

    if (term.length < 2) {
        remoteResults.value = [];
        searching.value = false;
        searchSeq += 1;

        return;
    }

    searching.value = true;
    searchTimer = setTimeout(() => {
        const seq = ++searchSeq;

        Promise.resolve(props.search(term)).then((items) => {
            if (seq !== searchSeq) {
                return;
            }

            remoteResults.value = Array.isArray(items) ? items : [];
            searching.value = false;
        }).catch(() => {
            if (seq === searchSeq) {
                remoteResults.value = [];
                searching.value = false;
            }
        });
    }, 250);
}

function onBlur() {
    open.value = false;
}

function closeOnOutsidePointer(event) {
    if (open.value && root.value && !root.value.contains(event.target)) {
        open.value = false;
    }
}

onMounted(() => document.addEventListener('pointerdown', closeOnOutsidePointer, true));
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', closeOnOutsidePointer, true);
    clearTimeout(searchTimer);
});

function onArrowDown() {
    if (!open.value) {
        open.value = true;

        return;
    }

    move(1);
}

function select(option) {
    emit('update:modelValue', option.id);
    emit('update:query', option.label);
    query.value = option.label;
    highlightedIndex.value = 0;
    open.value = false;
}

function move(step) {
    if (!itemCount.value) {
        return;
    }

    const next = highlightedIndex.value + step;
    highlightedIndex.value = (next + itemCount.value) % itemCount.value;
}

function createFromQuery() {
    if (!newName.value) {
        return;
    }

    emit('create', newName.value);
    emit('update:query', newName.value);
    open.value = false;
}

function onEnter() {
    if (newName.value && highlightedIndex.value >= filtered.value.length) {
        createFromQuery();

        return;
    }

    const option = filtered.value[highlightedIndex.value];

    if (open.value && option) {
        select(option);

        return;
    }

    if (newName.value) {
        createFromQuery();

        return;
    }

    if (query.value.trim()) {
        open.value = true;
    }
}
</script>
