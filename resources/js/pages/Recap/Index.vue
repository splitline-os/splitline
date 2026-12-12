<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Calendar } from '@lucide/vue';
import { computed, defineAsyncComponent, ref } from 'vue';
import RecapConsistencySection from '@/components/recap/RecapConsistencySection.vue';
import RecapHeroSection from '@/components/recap/RecapHeroSection.vue';
import RecapIdentitySection from '@/components/recap/RecapIdentitySection.vue';
import RecapMilestonesSection from '@/components/recap/RecapMilestonesSection.vue';
import RecapPlacesWeatherSection from '@/components/recap/RecapPlacesWeatherSection.vue';
import RecapRecoverySection from '@/components/recap/RecapRecoverySection.vue';
import type { AnnualRecapPageProps } from '@/types/recap';

const RecapShareCardModal = defineAsyncComponent(
    () => import('@/components/recap/RecapShareCardModal.vue'),
);

const props = defineProps<AnnualRecapPageProps>();

const shareModalOpen = ref<boolean>(false);

const hasPlacesOrWeather = computed<boolean>(
    () => props.places.total_places > 0 || props.weather.sample_count > 0,
);

const hasRecoveryData = computed<boolean>(
    () => props.health.has_data || props.recovery.has_data,
);
</script>

<template>
    <div class="space-y-6 pb-10">
        <Head :title="`${selected_year} Year in Sport`" />

        <RecapHeroSection
            :selected-year="selected_year"
            :available-years="available_years"
            :today="today"
            :is-current-year="is_current_year"
            :has-data="has_data"
            :totals="totals"
            :yoy="yoy"
            :insights="insights"
            :weekly="weekly"
            :chapters="chapters"
            @open-share-modal="shareModalOpen = true"
        />

        <section
            v-if="!has_data"
            class="flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300/90 bg-white px-6 py-16 text-center dark:border-zinc-800 dark:bg-[#141417]"
        >
            <Calendar class="size-8 text-zinc-400 dark:text-zinc-500" />
            <h2
                class="mt-3 text-base font-semibold text-zinc-900 dark:text-zinc-100"
            >
                No activities in {{ selected_year }}
            </h2>
            <p class="mt-1 max-w-md text-xs text-zinc-500 dark:text-zinc-400">
                Sync activities or select another year.
            </p>
        </section>

        <template v-else>
            <RecapIdentitySection
                :selected-year="selected_year"
                :persona="persona"
                :lifetime="lifetime"
                :sport-breakdown="sport_breakdown"
                :rhythm="rhythm"
                :yoy="yoy"
            />

            <RecapConsistencySection
                :selected-year="selected_year"
                :totals="totals"
                :insights="insights"
                :consistency="consistency"
                :monthly="monthly"
                :rhythm="rhythm"
                :longest-duration-activity="peaks.longest_duration_activity"
                :annual-summary="annual_summary"
            />

            <RecapMilestonesSection
                :selected-year="selected_year"
                :peaks="peaks"
                :milestones="milestones"
            />

            <RecapPlacesWeatherSection
                v-if="hasPlacesOrWeather"
                :selected-year="selected_year"
                :places="places"
                :weather="weather"
            />

            <RecapRecoverySection
                v-if="hasRecoveryData"
                :selected-year="selected_year"
                :health="health"
                :recovery="recovery"
            />
        </template>

        <RecapShareCardModal
            v-if="has_data && shareModalOpen"
            :open="shareModalOpen"
            :recap="props"
            @close="shareModalOpen = false"
        />
    </div>
</template>
