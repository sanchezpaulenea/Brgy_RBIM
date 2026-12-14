<template>
    <span v-if="flags.voter || flags.sk" class="inline-flex flex-wrap items-center justify-center gap-1">
        <span
            v-if="flags.voter"
            class="whitespace-nowrap rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-emerald-700"
            title="18 years old and above"
        >
            Voter
        </span>
        <span
            v-if="flags.sk"
            class="whitespace-nowrap rounded-full bg-sky-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-sky-700"
            title="15 to 30 years old"
        >
            SK Voter
        </span>
    </span>
</template>

<script setup>
import { computed } from 'vue';
import { votingFlags } from '@/utils/voting';

const props = defineProps({
    age: {
        type: [Number, String],
        default: null,
    },
    status: {
        type: String,
        default: 'Active',
    },
});

const flags = computed(() => votingFlags(props.age, props.status));
</script>
