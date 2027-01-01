<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { defineAsyncComponent, onMounted, ref } from 'vue';
import AppIcon from '@/components/AppIcon.vue';
import ReviewCards from '@/components/ReviewCards.vue';
import type { ReviewData } from '@/components/ReviewCards.vue';
import { useT } from '@/composables/useT';
import SharedLayout from '@/layouts/SharedLayout.vue';
import type { ShieldStyles } from '@/lib/map-theme';
import { timelineTint } from '@/lib/timeline';

defineOptions({ layout: SharedLayout });

defineProps<{
    review: ReviewData;
    photo: { url: string } | null;
    // Null when they are not shared.
    trips: { lines: string[]; shields: ShieldStyles } | null;
    // Null for the preview of the owner.
    expires: string | null;
}>();

const { t } = useT();

// The map is large: only loaded for a page that has one, and only in a browser.
const ReviewMap = defineAsyncComponent(
    () => import('@/components/ReviewMap.vue'),
);
const mounted = ref(false);
onMounted(() => (mounted.value = true));
</script>

<template>
    <Head :title="`${review.vehicle} · ${review.period}`">
        <meta name="robots" content="noindex, nofollow" head-key="robots" />
    </Head>

    <h1 class="sr-only">{{ review.vehicle }} · {{ review.period }}</h1>

    <p
        v-if="!expires"
        class="rounded-lg bg-info-muted px-4 py-3 text-sm text-info"
    >
        {{ t('This is what others see with the link.') }}
    </p>

    <ReviewCards :review="review" :photo="photo" />

    <section v-if="trips" class="overflow-hidden rounded-xl border bg-card">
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

    <p v-if="expires" class="text-center text-xs text-muted-foreground">
        {{ t('This page can be viewed until :date.', { date: expires }) }}
    </p>
</template>
