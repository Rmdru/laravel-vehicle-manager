<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import ReviewCards from '@/components/ReviewCards.vue';
import type { ReviewData } from '@/components/ReviewCards.vue';
import ReviewTrips from '@/components/ReviewTrips.vue';
import type { ReviewTripsData } from '@/components/ReviewTrips.vue';
import ShareReview from '@/components/ShareReview.vue';
import type { ReviewShare } from '@/components/ShareReview.vue';
import { Button } from '@/components/ui/button';
import { useT } from '@/composables/useT';

type PeriodLink = { label: string; url: string };

defineProps<{
    review: ReviewData;
    photo: { url: string } | null;
    // Null without any.
    trips: ReviewTripsData | null;
    periods: {
        year: PeriodLink;
        month: PeriodLink;
        // Null at the first and the last period.
        previous: PeriodLink | null;
        next: PeriodLink | null;
    };
    share: {
        storeUrl: string;
        previewUrl: string;
        days: number[];
        hasTrips: boolean;
    };
    shares: ReviewShare[];
}>();

const { t } = useT();
</script>

<template>
    <Head :title="`${t('Review')} · ${review.period}`" />

    <div class="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-4 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold tracking-tight">
                {{ t('Review') }}
            </h1>
            <ShareReview
                :key="share.storeUrl"
                :period="review.period"
                :has-photo="photo !== null"
                :shares="shares"
                v-bind="share"
            />
        </div>

        <nav
            class="flex flex-wrap items-center justify-between gap-3"
            :aria-label="t('Period')"
        >
            <div class="flex rounded-lg border bg-card p-1">
                <Link
                    v-for="option in [
                        {
                            label: t('By year'),
                            url: periods.year.url,
                            active: review.isYear,
                        },
                        {
                            label: t('By month'),
                            url: periods.month.url,
                            active: !review.isYear,
                        },
                    ]"
                    :key="option.label"
                    :href="option.url"
                    :aria-current="option.active ? 'page' : undefined"
                    :class="[
                        'flex min-h-9 items-center rounded-md px-3 text-sm font-medium',
                        option.active
                            ? 'bg-primary text-primary-foreground'
                            : 'text-muted-foreground hover:text-foreground',
                    ]"
                >
                    {{ option.label }}
                </Link>
            </div>

            <div class="flex items-center gap-1">
                <Button
                    v-if="periods.previous"
                    variant="outline"
                    size="icon"
                    as-child
                >
                    <Link
                        :href="periods.previous.url"
                        :aria-label="periods.previous.label"
                        :title="periods.previous.label"
                    >
                        <ChevronLeft />
                    </Link>
                </Button>
                <span class="min-w-36 text-center font-semibold">
                    {{ review.period }}
                </span>
                <Button
                    v-if="periods.next"
                    variant="outline"
                    size="icon"
                    as-child
                >
                    <Link
                        :href="periods.next.url"
                        :aria-label="periods.next.label"
                        :title="periods.next.label"
                    >
                        <ChevronRight />
                    </Link>
                </Button>
                <span v-else class="size-9" />
            </div>
        </nav>

        <ReviewCards :review="review" :photo="photo" />
        <!-- A map of its own for each period: it fits the lines once. -->
        <ReviewTrips v-if="trips" :key="share.storeUrl" :trips="trips" />
    </div>
</template>
