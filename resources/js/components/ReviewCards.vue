<script setup lang="ts">
import AppIcon from '@/components/AppIcon.vue';
import BrandLogo from '@/components/BrandLogo.vue';
import CountryFlag from '@/components/CountryFlag.vue';
import RoadBadge from '@/components/trips/RoadBadge.vue';
import { timelineTint } from '@/lib/timeline';

type Tone = 'neutral' | 'success' | 'warning';

export type ReviewData = {
    vehicle: string;
    // Null for a brand without a logo.
    brandLogo: string | null;
    period: string;
    isYear: boolean;
    headline: string;
    conclusion: string | null;
    // Null when the distance is not known.
    km: string | null;
    asFarAs: string | null;
    notes: string[];
    cards: {
        key: string;
        group: string;
        icon: string;
        title: string;
        value: string | null;
        detail: string | null;
        tone: Tone;
        rows: {
            label: string;
            value: string;
            detail: string | null;
            icon: string | null;
            // Percent of the whole, drawn as a bar; null without one.
            share: number | null;
            tone: Tone;
            // Of a section of toll road: where it is, and the numbers of its roads.
            country: { isoCode: string; name: string } | null;
            roads: { label: string; classes: string }[];
        }[];
        // One per month of a year.
        bars: {
            label: string;
            short: string;
            value: string;
            height: number;
            highest: boolean;
            estimated: boolean;
        }[];
        countries: { isoCode: string; name: string }[];
        wide: boolean;
    }[];
};

defineProps<{ review: ReviewData; photo: { url: string } | null }>();

const tones: Record<Tone, string> = {
    neutral: 'text-muted-foreground',
    success: 'text-success',
    warning: 'text-warning',
};

const tint = (group: string) =>
    group === 'record' ? 'bg-primary/10 text-primary' : timelineTint(group);
</script>

<template>
    <div class="flex flex-col gap-4">
        <section
            class="grid overflow-hidden rounded-xl border bg-card"
            :class="{ 'md:grid-cols-5': photo }"
        >
            <img
                v-if="photo"
                :src="photo.url"
                :alt="review.vehicle"
                class="h-52 w-full object-cover sm:h-72 md:order-last md:col-span-2 md:h-full md:max-h-96"
            />
            <div
                class="flex flex-col justify-center gap-4 bg-linear-to-br from-primary/10 to-transparent p-5 sm:p-8"
                :class="{ 'md:col-span-3': photo }"
            >
                <p
                    class="flex items-center gap-3 text-sm font-semibold text-primary"
                >
                    <BrandLogo
                        v-if="review.brandLogo"
                        :name="review.brandLogo"
                        class="size-9 shrink-0"
                    />
                    {{ review.vehicle }} · {{ review.period }}
                </p>
                <p
                    v-if="review.km"
                    class="text-5xl font-bold tracking-tight tabular-nums sm:text-6xl"
                >
                    {{ review.km }}
                    <span
                        class="text-2xl font-semibold text-muted-foreground sm:text-3xl"
                        >km</span
                    >
                </p>
                <div class="flex flex-col gap-1">
                    <h2
                        class="text-xl leading-snug font-semibold text-balance sm:text-2xl"
                    >
                        {{ review.headline }}
                        <template v-if="review.conclusion">{{
                            review.conclusion
                        }}</template>
                    </h2>
                    <p v-if="review.asFarAs" class="text-muted-foreground">
                        {{ review.asFarAs }}
                    </p>
                </div>
                <p
                    v-if="review.notes.length"
                    class="text-xs text-muted-foreground"
                >
                    {{ review.notes.join(' ') }}
                </p>
            </div>
        </section>

        <!-- In columns rather than a grid: the cards differ a lot in height. -->
        <div class="-mb-4 gap-4 sm:columns-2">
            <!-- The space below is padding: a margin is dropped at the end of a column. -->
            <div
                v-for="card in review.cards"
                :key="card.key"
                class="break-inside-avoid pb-4"
                :class="{ '[column-span:all]': card.wide }"
            >
                <section
                    class="flex min-w-0 flex-col gap-4 rounded-xl border bg-card p-4 sm:p-5"
                >
                    <header class="flex items-center gap-3">
                        <span
                            :class="[
                                'flex size-9 shrink-0 items-center justify-center rounded-lg',
                                tint(card.group),
                            ]"
                        >
                            <AppIcon :name="card.icon" class="size-5" />
                        </span>
                        <h2 class="font-semibold">{{ card.title }}</h2>
                    </header>

                    <div v-if="card.value || card.detail">
                        <p
                            v-if="card.value"
                            class="text-2xl font-bold tracking-tight tabular-nums"
                        >
                            {{ card.value }}
                        </p>
                        <p
                            v-if="card.detail"
                            :class="['text-sm', tones[card.tone]]"
                        >
                            {{ card.detail }}
                        </p>
                    </div>

                    <ul
                        v-if="card.countries.length"
                        class="flex flex-wrap gap-2"
                    >
                        <li
                            v-for="country in card.countries"
                            :key="country.isoCode"
                        >
                            <CountryFlag
                                :iso-code="country.isoCode"
                                :name="country.name"
                                show-name
                                class="rounded-full bg-muted py-1 pr-3 pl-1 text-sm"
                            />
                        </li>
                    </ul>

                    <ol
                        v-if="card.bars.length"
                        class="flex h-40 gap-1 sm:gap-2"
                    >
                        <li
                            v-for="bar in card.bars"
                            :key="bar.label"
                            class="flex min-w-0 flex-1 flex-col"
                            :title="`${bar.label}: ${bar.value}`"
                        >
                            <span class="sr-only"
                                >{{ bar.label }}: {{ bar.value }}</span
                            >
                            <span
                                class="flex min-h-0 flex-1 items-end"
                                aria-hidden="true"
                            >
                                <span
                                    class="w-full rounded-t"
                                    :class="[
                                        bar.highest
                                            ? 'bg-primary'
                                            : 'bg-primary/35',
                                        {
                                            'border border-b-0 border-dashed border-primary':
                                                bar.estimated,
                                        },
                                    ]"
                                    :style="{ height: `${bar.height}%` }"
                                />
                            </span>
                            <span
                                class="truncate border-t pt-1 text-center text-[0.65rem] text-muted-foreground sm:text-xs"
                                aria-hidden="true"
                            >
                                {{ bar.short }}
                            </span>
                        </li>
                    </ol>

                    <ul
                        v-if="card.rows.length"
                        :class="
                            card.wide
                                ? 'grid gap-x-8 gap-y-3 sm:grid-cols-3'
                                : 'flex flex-col gap-3'
                        "
                    >
                        <li
                            v-for="row in card.rows"
                            :key="row.label"
                            class="flex flex-col gap-1.5"
                        >
                            <div class="flex items-center gap-3">
                                <AppIcon
                                    v-if="row.icon"
                                    :name="row.icon"
                                    class="size-5 shrink-0 text-muted-foreground"
                                />
                                <span class="min-w-0 flex-1 text-sm">
                                    {{ row.label }}
                                    <span
                                        v-if="row.detail"
                                        class="block text-xs wrap-break-word text-muted-foreground"
                                    >
                                        {{ row.detail }}
                                    </span>
                                    <span
                                        v-if="row.country || row.roads.length"
                                        class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground"
                                    >
                                        <RoadBadge
                                            v-for="road in row.roads"
                                            :key="road.label"
                                            :road="road"
                                        />
                                        <CountryFlag
                                            v-if="row.country"
                                            :iso-code="row.country.isoCode"
                                            :name="row.country.name"
                                            class="[&_svg]:size-4"
                                            show-name
                                        />
                                    </span>
                                </span>
                                <span
                                    v-if="row.value"
                                    class="text-sm font-semibold whitespace-nowrap tabular-nums"
                                    :class="
                                        row.tone === 'neutral'
                                            ? ''
                                            : tones[row.tone]
                                    "
                                >
                                    {{ row.value }}
                                </span>
                            </div>
                            <div
                                v-if="row.share !== null"
                                class="h-1.5 overflow-hidden rounded-full bg-muted"
                                aria-hidden="true"
                            >
                                <div
                                    class="h-full rounded-full bg-primary"
                                    :style="{ width: `${row.share}%` }"
                                />
                            </div>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </div>
</template>
