<script setup lang="ts">
import { defineAsyncComponent, onMounted, ref } from 'vue';
import AppIcon from '@/components/AppIcon.vue';
import { useT } from '@/composables/useT';
import type { ShieldStyles } from '@/lib/map-theme';
import { timelineTint } from '@/lib/timeline';

export type ReviewTripsData = { lines: string[]; shields: ShieldStyles };

defineProps<{ trips: ReviewTripsData }>();

const { t } = useT();

// The map is large: only loaded for a page that has one, and only in a browser.
const ReviewMap = defineAsyncComponent(
    () => import('@/components/ReviewMap.vue'),
);
const mounted = ref(false);
onMounted(() => (mounted.value = true));
</script>

<template>
    <section class="overflow-hidden rounded-xl border bg-card">
        <header class="flex items-center gap-3 p-4 sm:p-5">
            <span
                :class="[
                    'flex size-9 shrink-0 items-center justify-center rounded-lg',
                    timelineTint('road'),
                ]"
            >
                <AppIcon name="mdi:map-marker-path" class="size-5" />
            </span>
            <div>
                <h2 class="font-semibold">{{ t('Highlighted trips') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{ t('A few of the journeys from this period.') }}
                </p>
            </div>
        </header>
        <div class="h-80 sm:h-[28rem]">
            <ReviewMap
                v-if="mounted"
                :lines="trips.lines"
                :shields="trips.shields"
            />
        </div>
    </section>
</template>
