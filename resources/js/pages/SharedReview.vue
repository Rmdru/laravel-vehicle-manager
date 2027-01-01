<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ReviewCards from '@/components/ReviewCards.vue';
import type { ReviewData } from '@/components/ReviewCards.vue';
import ReviewTrips from '@/components/ReviewTrips.vue';
import type { ReviewTripsData } from '@/components/ReviewTrips.vue';
import { useT } from '@/composables/useT';
import SharedLayout from '@/layouts/SharedLayout.vue';

defineOptions({ layout: SharedLayout });

defineProps<{
    review: ReviewData;
    photo: { url: string } | null;
    // Null when they are not shared.
    trips: ReviewTripsData | null;
    // Null for the preview of the owner.
    expires: string | null;
}>();

const { t } = useT();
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

    <ReviewTrips v-if="trips" :trips="trips" />

    <p v-if="expires" class="text-center text-xs text-muted-foreground">
        {{ t('This page can be viewed until :date.', { date: expires }) }}
    </p>
</template>
