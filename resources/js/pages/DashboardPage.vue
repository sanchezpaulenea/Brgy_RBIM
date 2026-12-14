<template>
    <AppLayout title="Dashboard">
        <div class="space-y-6">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="text-xl font-semibold text-slate-900">
                        Welcome back, {{ displayName }}!
                    </h2>
                    <p class="mt-0.5 text-sm font-medium text-slate-700">
                        Today is {{ todayLabel }}
                    </p>
                    <p class="mt-0.5 text-sm text-slate-600">
                        Choose a statistic to see its chart and matching records.
                    </p>
                </div>

                <div class="flex items-center gap-3">
                    <p v-if="updatedLabel" class="text-xs text-slate-500">
                        Updated {{ updatedLabel }}
                    </p>
                    <button
                        type="button"
                        class="rbim-btn-outline py-2"
                        :disabled="loading"
                        @click="load"
                    >
                        Refresh
                    </button>
                </div>
            </header>

            <div
                v-if="error && !tiles.length"
                class="rounded-2xl bg-white px-6 py-14 text-center shadow-sm ring-1 ring-slate-200"
                role="alert"
            >
                <h3 class="text-base font-semibold text-slate-900">Statistics could not be loaded</h3>
                <p class="mt-1 text-sm text-slate-600">{{ error }}</p>
                <button type="button" class="rbim-btn mt-5" @click="load">
                    Try again
                </button>
            </div>

            <template v-else>
                <p
                    v-if="error"
                    class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
                    role="alert"
                >
                    Refresh failed: {{ error }} Showing the last loaded statistics.
                </p>

                <section
                    v-if="birthdays.length || migrantsReturning.length || transientsPromoted.length"
                    aria-label="Today's Notices"
                    class="grid grid-cols-1 gap-4 lg:grid-cols-[repeat(auto-fit,minmax(20rem,1fr))]"
                >
                    <div
                        v-if="birthdays.length"
                        class="rounded-2xl border border-[#2f3e33] bg-white px-5 py-4"
                    >
                        <h3 class="text-sm font-bold text-[#344d3f]">
                            Happy birthday to our {{ birthdays.length === 1 ? 'resident' : 'residents' }} today!
                        </h3>
                        <ul class="mt-2 flex flex-wrap gap-2">
                            <li v-for="person in birthdays" :key="person.resident_id">
                                <RouterLink
                                    :to="{ name: 'resident-detail', params: { id: person.resident_id } }"
                                    class="inline-flex items-center rounded-full bg-[#c6cbbb]/60 px-3 py-1 text-xs font-medium text-slate-800 hover:bg-[#c6cbbb]"
                                >
                                    {{ person.name }}<span v-if="person.age !== null" class="ml-1 text-slate-600">({{ person.age }})</span>
                                </RouterLink>
                            </li>
                        </ul>
                    </div>
                    <div
                        v-if="transientsPromoted.length"
                        class="rounded-2xl border border-[#2f3e33] bg-white px-5 py-4"
                    >
                        <h3 class="text-sm font-bold text-[#344d3f]">
                            {{ transientsPromoted.length === 1 ? 'Transient resident' : 'Transient residents' }} promoted to Migrant today
                        </h3>
                        <ul class="mt-2 flex flex-wrap gap-2">
                            <li v-for="person in transientsPromoted" :key="person.resident_id">
                                <RouterLink
                                    :to="{ name: 'resident-detail', params: { id: person.resident_id } }"
                                    class="inline-flex items-center rounded-full bg-[#9fe030]/40 px-3 py-1 text-xs font-medium text-slate-800 hover:bg-[#9fe030]/70"
                                >
                                    {{ person.name }}
                                </RouterLink>
                            </li>
                        </ul>
                    </div>
                    <div
                        v-if="migrantsReturning.length"
                        class="rounded-2xl border border-[#2f3e33] bg-white px-5 py-4"
                    >
                        <h3 class="text-sm font-bold text-[#344d3f]">
                            {{ migrantsReturning.length === 1 ? 'Migrant' : 'Migrants' }} due to return to their previous residence this month
                        </h3>
                        <ul class="mt-2 flex flex-wrap gap-2">
                            <li v-for="person in migrantsReturning" :key="person.resident_id">
                                <RouterLink
                                    :to="{ name: 'resident-detail', params: { id: person.resident_id } }"
                                    class="inline-flex items-center rounded-full bg-[#ffdc50]/50 px-3 py-1 text-xs font-medium text-slate-800 hover:bg-[#ffdc50]/80"
                                >
                                    {{ person.name }}
                                </RouterLink>
                            </li>
                        </ul>
                    </div>
                </section>

                <section
                    v-if="flagSummary.length"
                    aria-label="Records Needing Attention"
                    class="rounded-2xl border border-[#2f3e33] bg-white px-5 py-4"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-sm font-bold text-[#344d3f]">Records needing attention</h3>
                        <RouterLink :to="{ name: 'flags' }" class="text-xs font-semibold text-[#247a3f] hover:underline">
                            View all flags
                        </RouterLink>
                    </div>
                    <ul class="mt-3 flex flex-wrap gap-2">
                        <li v-for="flag in flagSummary" :key="flag.type">
                            <RouterLink
                                :to="{ name: 'flags', query: { type: flag.type } }"
                                class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-xs font-medium ring-1 transition"
                                :class="flag.count
                                    ? 'bg-amber-50 text-amber-900 ring-amber-200 hover:bg-amber-100'
                                    : 'bg-slate-50 text-slate-500 ring-slate-200 hover:bg-slate-100'"
                                :title="flag.description"
                            >
                                {{ flag.label }}:
                                <span class="font-bold">{{ flag.count.toLocaleString('en-PH') }}</span>
                            </RouterLink>
                        </li>
                    </ul>
                </section>

                <section aria-label="Barangay Overview">
                    <h3 class="mb-3 text-sm font-bold uppercase tracking-wide text-slate-900">
                        Barangay Overview
                    </h3>
                    <div class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 lg:grid-cols-4" :aria-busy="loading">
                        <template v-if="loading && !tiles.length">
                            <div
                                v-for="item in 12"
                                :key="item"
                                class="h-[6.5rem] animate-pulse rounded-[1.75rem] border border-[#2f3e33] bg-white"
                            />
                        </template>
                        <template v-else>
                            <StatTile v-for="tile in overviewTiles" :key="tile.id" :tile="tile" />
                            <CategoryCard
                                v-for="card in OVERVIEW_CATEGORY_CARDS"
                                :key="card.key"
                                :card="card"
                                layout="tile"
                            />
                        </template>
                    </div>
                </section>

                <section
                    v-for="section in DASHBOARD_CATEGORY_SECTIONS"
                    :key="section.key"
                    :aria-label="section.title"
                    class="mt-12"
                >
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <h3 class="text-sm font-bold uppercase tracking-wide text-slate-900">
                            {{ section.title }}
                        </h3>
                        <button
                            type="button"
                            class="rbim-btn-outline px-3 py-1 text-xs"
                            :aria-expanded="!isHidden(section.key)"
                            :disabled="savingPreferences"
                            @click="toggleSection(section.key)"
                        >
                            {{ isHidden(section.key) ? 'Show' : 'Hide' }}
                        </button>
                    </div>
                    <p v-if="isHidden(section.key)" class="text-sm text-slate-500">
                        Hidden. Select Show to see these statistics again.
                    </p>
                    <div v-else class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 lg:grid-cols-4">
                        <template v-if="section.key === 'household'">
                            <StatTile v-for="tile in householdSectionTiles" :key="tile.id" :tile="tile" />
                        </template>
                        <CategoryCard v-for="card in section.cards" :key="card.key" :card="card" />
                    </div>
                </section>
                <p v-if="preferenceError" class="text-sm text-red-700" role="alert">{{ preferenceError }}</p>
            </template>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import CategoryCard from '@/components/dashboard/CategoryCard.vue';
import StatTile from '@/components/dashboard/StatTile.vue';
import { useAuth } from '@/composables/useAuth';
import {
    DASHBOARD_CATEGORY_SECTIONS,
    HOUSEHOLD_SECTION_TILE_ORDER,
    OVERVIEW_CATEGORY_CARDS,
    OVERVIEW_TILE_LABELS,
    OVERVIEW_TILE_ORDER,
} from '@/constants/dashboardCharts';
import AppLayout from '@/layouts/AppLayout.vue';
import { fetchCensusTiles, saveDashboardPreferences } from '@/services/censusStatisticService';
import { extractErrorMessage } from '@/services/http';
import { formatDateTime, formatDisplayName } from '@/utils/format';

const { user } = useAuth();
const tiles = ref([]);
const loading = ref(true);
const error = ref('');
const generatedAt = ref('');
const today = ref({ birthdays: [], migrants_returning: [], transients_promoted: [] });
const flags = ref([]);
const hiddenSections = ref([]);
const savingPreferences = ref(false);
const preferenceError = ref('');
const now = ref(new Date());

const todayLabel = computed(() => now.value.toLocaleDateString('en-PH', {
    weekday: 'long',
    year: 'numeric',
    month: 'long',
    day: 'numeric',
    timeZone: 'Asia/Manila',
}));

const birthdays = computed(() => today.value?.birthdays ?? []);
const migrantsReturning = computed(() => today.value?.migrants_returning ?? []);
const transientsPromoted = computed(() => today.value?.transients_promoted ?? []);
const flagSummary = computed(() => flags.value ?? []);

const displayName = computed(() => (
    user.value?.full_name || formatDisplayName(user.value?.username) || 'User'
));

const updatedLabel = computed(() => (generatedAt.value ? formatDateTime(generatedAt.value) : ''));

function orderedTiles(order) {
    const byId = new Map(tiles.value.map((tile) => [tile.id, tile]));
    const labels = OVERVIEW_TILE_LABELS;

    return order
        .map((id) => byId.get(id))
        .filter(Boolean)
        .map((tile) => ({
            ...tile,
            label: labels[tile.id] ?? tile.label,
        }));
}

const overviewTiles = computed(() => orderedTiles(OVERVIEW_TILE_ORDER));
const householdSectionTiles = computed(() => orderedTiles(HOUSEHOLD_SECTION_TILE_ORDER));

function isHidden(key) {
    return hiddenSections.value.includes(key);
}

async function toggleSection(key) {
    const previous = [...hiddenSections.value];
    const next = isHidden(key)
        ? previous.filter((item) => item !== key)
        : [...previous, key];

    hiddenSections.value = next;
    preferenceError.value = '';
    savingPreferences.value = true;

    try {
        hiddenSections.value = await saveDashboardPreferences(next);
    } catch (exception) {
        hiddenSections.value = previous;
        preferenceError.value = extractErrorMessage(exception, 'Your dashboard layout could not be saved.');
    } finally {
        savingPreferences.value = false;
    }
}

async function load() {
    loading.value = true;
    error.value = '';

    try {
        const data = await fetchCensusTiles();
        tiles.value = data.tiles ?? [];
        today.value = data.today ?? { birthdays: [], migrants_returning: [], transients_promoted: [] };
        flags.value = data.flags ?? [];
        hiddenSections.value = data.preferences?.hidden_sections ?? [];
        now.value = new Date();
        generatedAt.value = data.generated_at || '';
    } catch (exception) {
        error.value = extractErrorMessage(exception, 'Please check your connection and try again.');
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>
