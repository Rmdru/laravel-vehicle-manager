<script setup lang="ts">
import { Deferred, Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    Check,
    ChevronRight,
    Plus,
    RefreshCw,
    X,
} from '@lucide/vue';
import { computed, ref, useTemplateRef } from 'vue';
import AppIcon from '@/components/AppIcon.vue';
import BrandLogo from '@/components/BrandLogo.vue';
import Checkbox from '@/components/ui/checkbox/Checkbox.vue';
import ColorBadge from '@/components/ColorBadge.vue';
import ConsumptionByCircumstance from '@/components/ConsumptionByCircumstance.vue';
import type { ConsumptionByCircumstanceData } from '@/components/ConsumptionByCircumstance.vue';
import CostsChart from '@/components/CostsChart.vue';
import CountryFlag from '@/components/CountryFlag.vue';
import FilterChips from '@/components/FilterChips.vue';
import type { FilterChip } from '@/components/FilterChips.vue';
import FilterSheet from '@/components/FilterSheet.vue';
import FuelAdvice from '@/components/FuelAdvice.vue';
import type { FuelAdviceData } from '@/components/FuelAdvice.vue';
import FuelCostChange from '@/components/FuelCostChange.vue';
import type { FuelCostChangeData } from '@/components/FuelCostChange.vue';
import FuelPricesChart from '@/components/FuelPricesChart.vue';
import FuelSavings from '@/components/FuelSavings.vue';
import type { FuelSavingsData } from '@/components/FuelSavings.vue';
import LicensePlate from '@/components/LicensePlate.vue';
import MonthlySummary from '@/components/MonthlySummary.vue';
import NearbyStations from '@/components/NearbyStations.vue';
import type { NearbyStationsData } from '@/components/NearbyStations.vue';
import type { MonthlySummaryData } from '@/components/MonthlySummary.vue';
import PeriodFilter from '@/components/PeriodFilter.vue';
import PowertrainComparison from '@/components/PowertrainComparison.vue';
import type { PowertrainComparisonData } from '@/components/PowertrainComparison.vue';
import SectionCard from '@/components/SectionCard.vue';
import TollSections from '@/components/TollSections.vue';
import type { TollSectionsData } from '@/components/TollSections.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import VehicleAdvice from '@/components/VehicleAdvice.vue';
import type { VehicleAdviceData } from '@/components/VehicleAdvice.vue';
import WashingCosts from '@/components/WashingCosts.vue';
import type { WashingCostsData } from '@/components/WashingCosts.vue';
import { useT } from '@/composables/useT';
import { periodLabel as formatPeriod } from '@/lib/period';
import type { DateRange } from '@/lib/period';
import { timelineTint } from '@/lib/timeline';

type Notification = {
    key: string;
    type: 'critical' | 'warning' | 'info' | 'success';
    text: string;
    textColor: string;
    borderColor: string;
    icon: string;
    typeIcon: string;
    hasModal: boolean;
    modalTitle?: string;
    data: Record<string, unknown>[];
    // Where to do what the notification asks for.
    url?: string;
    urlLabel?: string;
    // The fuel advice: opens its own modal.
    opensFuelAdvice?: boolean;
    // An urgent tip: points to it in the tips.
    opensVehicleAdvice?: boolean;
    // Hides it until it changes; not for "all is well".
    dismissUrl?: string;
    // A check of the maintenance plan that can be ticked off at once.
    doneUrl?: string;
};

type GasStation = {
    gasStation: string;
    fuelType: string;
    visits: number;
    averagePrice: string;
    lowestPrice: string;
    highestPrice: string;
};

type GasStationRanking = {
    cheapest: GasStation[];
    mostExpensive: GasStation[];
};

type FuelPrice = {
    date: string;
    price: string;
    previousPrice: string | null;
    // 1: higher than the previous price, -1: lower, 0: the same or unknown.
    trend: number;
    // Null for a fuel the vehicle cannot run on, or when the detour has not
    // been calculated: no break-even line. 0 when no detour is worth it.
    detourFuel: number | null;
    detourAll: number | null;
};

const props = defineProps<{
    filters: { start: string | null; end: string | null; costTypes: string[] };
    // The cost types of the vehicle, by name, with their translated label.
    costTypeOptions: Record<string, string>;
    usesFuel: boolean;
    refreshFuelPricesUrl: string;
    notifications?: Notification[];
    statuses?: {
        title: string;
        primary: string;
        secondary: string;
        icon: string;
        // The dates it is expected, in full: shown on hover.
        expected: string[];
    }[];
    stats?: {
        title: string;
        icon: string;
        value: string;
        latest: string;
        trend: number;
        color: string;
    }[];
    fuelPricesAbroad?: {
        fuelTypes: Record<string, string>;
        countries: {
            key: string;
            name: string;
            isoCode: string | null;
            isHome: boolean;
            prices: Record<string, FuelPrice>;
        }[];
    };
    monthlySummary?: MonthlySummaryData;
    vehicleAdvice?: VehicleAdviceData;
    // Null for a vehicle that does not use fuel.
    fuelAdvice?: FuelAdviceData | null;
    fuelPricesChart?: {
        home: string | null;
        // The day the next refueling is expected, marked in the chart.
        expectedRefuelDate: string | null;
        countries: {
            key: string;
            name: string;
            isoCode: string | null;
            series: {
                key: number;
                label: string;
                points: { date: string; price: number }[];
            }[];
        }[];
    };
    fuelUsageByType?: {
        fuelType: string;
        consumption: string;
        speed: string;
        amount: string;
        count: number;
    }[];
    topGasStations?: {
        all: GasStationRanking;
        // Per fuel type, the one refueled most often first.
        fuelTypes: ({ key: string; label: string } & GasStationRanking)[];
    };
    // Null when there are too few refuelings to tell.
    fuelCostChange?: FuelCostChangeData | null;
    fuelSavings?: FuelSavingsData | null;
    consumptionByCircumstance?: ConsumptionByCircumstanceData | null;
    tollSections?: TollSectionsData;
    // Null when nothing was washed in the period.
    washingCosts?: WashingCostsData | null;
    averageMonthlyCosts?: {
        key: number;
        label: string;
        amount: string;
        share: number;
        icon: string;
    }[];
    costsChart?: {
        labels: string[];
        series: { key: number; label: string; data: number[] }[];
    };
    powertrainComparison?: PowertrainComparisonData;
    nearbyStations?: NearbyStationsData | null;
    latestCosts?: {
        key: string;
        type: string;
        item: string;
        price: string;
        date: string;
        icon: string;
        // The navigation group it belongs to: colored as on the timeline.
        group: string;
        url: string;
    }[];
}>();

const { t } = useT();
const vehicle = computed(() => usePage().props.currentVehicle!);

// The props that depend on the filters; only these are fetched again.
const filteredProps = [
    'filters',
    'stats',
    'fuelPricesChart',
    'fuelUsageByType',
    'topGasStations',
    'consumptionByCircumstance',
    'averageMonthlyCosts',
    'costsChart',
    'latestCosts',
    'tollSections',
    'washingCosts',
];

const filtering = ref(false);
const gasStationOrder = ref<'cheapest' | 'mostExpensive'>('cheapest');
// Null as long as no fuel type is chosen: all fuel types together.
const gasStationFuelType = ref<string | null>(null);
const gasStationGroup = computed(() =>
    props.topGasStations?.fuelTypes.find(
        (group) => group.key === gasStationFuelType.value,
    ),
);
const gasStations = computed(
    () =>
        (gasStationGroup.value ?? props.topGasStations?.all)?.[
            gasStationOrder.value
        ] ?? [],
);
const details = ref<Notification | null>(null);
const fuelAdvicePanel = useTemplateRef('fuelAdvicePanel');
const vehicleAdvicePanel = useTemplateRef('vehicleAdvicePanel');

function showDetails(notification: Notification) {
    if (notification.opensFuelAdvice) {
        fuelAdvicePanel.value?.show();
    } else if (notification.opensVehicleAdvice) {
        vehicleAdvicePanel.value?.show(
            notification.key.replace(/^vehicle_advice:/, ''),
        );
    } else {
        details.value = notification;
    }
}
const refreshing = ref(false);

// Shown on the sections the date range applies to.
const periodLabel = computed(() =>
    formatPeriod(
        usePage().props.locale,
        props.filters.start,
        props.filters.end,
    ),
);

const chips = computed<FilterChip[]>(() => [
    ...(periodLabel.value ? [{ key: 'period', label: periodLabel.value }] : []),
    ...props.filters.costTypes.map((type) => ({
        key: type,
        label: props.costTypeOptions[type] ?? type,
    })),
]);

function applyFilters(filters: {
    start?: string | null;
    end?: string | null;
    costTypes?: string[];
}) {
    const { start, end, costTypes } = { ...props.filters, ...filters };

    router.get(
        '/',
        {
            ...(start ? { dashboard_start: start } : {}),
            ...(end ? { dashboard_end: end } : {}),
            ...(costTypes.length ? { cost_types: costTypes } : {}),
        },
        {
            only: filteredProps,
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => (filtering.value = true),
            onFinish: () => (filtering.value = false),
        },
    );
}

const applyPeriod = (range: DateRange) => applyFilters(range);

function toggleCostType(type: string, checked: boolean) {
    const selected = props.filters.costTypes.filter((name) => name !== type);

    applyFilters({ costTypes: checked ? [...selected, type] : selected });
}

function removeChip(key: string) {
    if (key === 'period') {
        applyFilters({ start: null, end: null });
    } else {
        toggleCostType(key, false);
    }
}

const resetFilters = () =>
    applyFilters({ start: null, end: null, costTypes: [] });

function refreshFuelPrices() {
    refreshing.value = true;
    router.post(
        props.refreshFuelPricesUrl,
        {},
        {
            preserveScroll: true,
            onFinish: () => (refreshing.value = false),
        },
    );
}

const handling = ref<string | null>(null);

// Dismissing a notification, or ticking off a check.
function handle(notification: Notification, url: string) {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            only: [
                'notifications',
                'notificationBell',
                'statuses',
                'monthlySummary',
            ],
            onStart: () => (handling.value = notification.key),
            onFinish: () => (handling.value = null),
        },
    );
}

// Notifications that ask for something to be done, as opposed to "all is well".
const attention = computed(
    () =>
        props.notifications?.filter((item) => item.type !== 'success').length ??
        0,
);

const tones: Record<string, string> = {
    critical: 'text-danger',
    warning: 'text-warning',
    info: 'text-info',
    success: 'text-success',
};

// The date of the price, and the price it went up or down from.
const fuelPriceTitle = (price: FuelPrice): string =>
    price.previousPrice === null
        ? price.date
        : `${price.date} (${t('Previous: € :price/l', { price: price.previousPrice })})`;

const trends: Record<string, string> = {
    success: 'text-success',
    danger: 'text-danger',
    gray: 'text-muted-foreground',
};

const mileage = computed(() =>
    vehicle.value.mileage === null
        ? null
        : new Intl.NumberFormat(usePage().props.locale).format(
              vehicle.value.mileage,
          ),
);

const label = (key: string) => {
    const text = key.replaceAll('_', ' ');

    return t(text.charAt(0).toUpperCase() + text.slice(1));
};
</script>

<template>
    <Head :title="t('Dashboard')" />

    <div class="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-4 p-4">
        <section
            class="flex flex-wrap gap-5 rounded-xl border bg-card p-4 md:p-5"
        >
            <img
                v-if="vehicle.imageUrl"
                :src="vehicle.imageUrl"
                :srcset="vehicle.imageSrcset ?? undefined"
                sizes="(min-width: 640px) 240px, 100vw"
                alt=""
                class="h-40 w-full rounded-lg object-cover sm:h-36 sm:w-60"
            />
            <div
                class="flex min-w-0 flex-1 basis-64 flex-col justify-center gap-3"
            >
                <div class="flex items-center gap-3">
                    <BrandLogo
                        :name="vehicle.brandLogo"
                        class="size-11 shrink-0"
                    />
                    <h1 class="text-2xl leading-tight font-bold tracking-tight">
                        {{ vehicle.name }}
                    </h1>
                </div>
                <div class="flex flex-wrap items-center gap-2.5">
                    <LicensePlate
                        :plate="vehicle.licensePlate"
                        class="text-lg"
                    />
                    <ColorBadge :color="vehicle.statusColor">
                        <AppIcon
                            v-if="vehicle.statusIcon"
                            :name="vehicle.statusIcon"
                            class="size-3.5"
                        />
                        {{ vehicle.status }}
                    </ColorBadge>
                </div>
                <div class="flex flex-wrap gap-2">
                    <ColorBadge
                        v-if="mileage !== null"
                        class="tabular-nums"
                        :title="t('Mileage')"
                    >
                        <AppIcon name="ic:baseline-route" class="size-3.5" />
                        {{ mileage }} km
                    </ColorBadge>
                    <ColorBadge
                        v-if="vehicle.age !== null"
                        :title="
                            vehicle.constructionDate
                                ? `${t('Construction date')}: ${vehicle.constructionDate}`
                                : undefined
                        "
                    >
                        <AppIcon
                            name="fa7-solid:cake-candles"
                            class="size-3.5"
                        />
                        {{ vehicle.age }} {{ t('years old') }}
                    </ColorBadge>
                </div>
            </div>
            <Deferred data="statuses">
                <template #fallback>
                    <Skeleton class="h-24 flex-1 basis-72" />
                </template>
                <!-- A row per status, so that the block stays as high as the photo with three or four of them. -->
                <ul
                    v-if="statuses?.length"
                    class="flex-1 basis-72 divide-y self-center rounded-lg border"
                >
                    <TooltipProvider>
                        <Tooltip v-for="status in statuses" :key="status.title">
                            <TooltipTrigger as-child>
                                <li
                                    tabindex="0"
                                    class="flex items-center gap-3 px-3.5 py-2.5"
                                >
                                    <AppIcon
                                        :name="status.icon"
                                        class="size-4 shrink-0 text-muted-foreground"
                                    />
                                    <span
                                        class="shrink-0 text-sm whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ status.title }}
                                    </span>
                                    <!-- On a phone the value wraps, not the name of the status. -->
                                    <span class="min-w-0 flex-1 text-right">
                                        <span
                                            class="block text-sm leading-snug font-semibold"
                                        >
                                            {{ status.primary }}
                                        </span>
                                        <span
                                            v-if="status.secondary"
                                            class="block text-xs text-muted-foreground max-sm:text-sm"
                                        >
                                            {{ status.secondary }}
                                        </span>
                                    </span>
                                </li>
                            </TooltipTrigger>
                            <TooltipContent v-if="status.expected.length">
                                <p v-for="date in status.expected" :key="date">
                                    {{ date }}
                                </p>
                            </TooltipContent>
                        </Tooltip>
                    </TooltipProvider>
                </ul>
            </Deferred>
        </section>

        <SectionCard :title="t('Needs attention')" flush>
            <template #actions>
                <span
                    v-if="attention"
                    class="mr-2 rounded-full bg-danger-muted px-2.5 py-0.5 text-xs font-semibold text-danger tabular-nums"
                >
                    {{ attention }}
                </span>
                <Link
                    href="/notifications"
                    class="mr-2 inline-flex min-h-9 items-center text-sm font-semibold"
                >
                    {{ t('All notifications') }}
                </Link>
            </template>
            <Deferred data="notifications">
                <template #fallback>
                    <div class="p-4"><Skeleton class="h-10 w-full" /></div>
                </template>
                <ul class="divide-y">
                    <li
                        v-for="notification in notifications"
                        :key="notification.key"
                        class="flex items-start gap-3 px-4 py-3"
                    >
                        <span
                            :class="[
                                'flex min-h-9 shrink-0 items-center gap-2',
                                tones[notification.type],
                            ]"
                        >
                            <AppIcon
                                :name="notification.typeIcon"
                                class="size-6 shrink-0"
                            />
                            <AppIcon
                                v-if="notification.icon"
                                :name="notification.icon"
                                class="size-6 shrink-0"
                            />
                        </span>
                        <!-- The actions wrap under the text; the dismiss button stays at the end of the first line. -->
                        <div
                            class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3"
                        >
                            <span
                                class="min-h-9 min-w-0 flex-1 basis-56 content-center font-medium"
                            >
                                {{ notification.text }}
                            </span>
                            <button
                                v-if="
                                    notification.hasModal ||
                                    notification.opensFuelAdvice ||
                                    notification.opensVehicleAdvice
                                "
                                type="button"
                                class="min-h-9 cursor-pointer text-sm font-semibold underline"
                                @click="showDetails(notification)"
                            >
                                {{ t('More information') }}
                            </button>
                            <button
                                v-if="notification.doneUrl"
                                type="button"
                                class="inline-flex min-h-9 cursor-pointer items-center gap-1 text-sm font-semibold underline"
                                :disabled="handling === notification.key"
                                @click="
                                    handle(notification, notification.doneUrl)
                                "
                            >
                                <Check class="size-4" />
                                {{ t('Done') }}
                            </button>
                            <Link
                                v-if="notification.url"
                                :href="notification.url"
                                class="min-h-9 content-center text-sm font-semibold underline"
                            >
                                {{ notification.urlLabel }}
                            </Link>
                        </div>
                        <Button
                            v-if="notification.dismissUrl"
                            variant="ghost"
                            size="icon"
                            class="-mr-2 shrink-0"
                            :aria-label="t('Dismiss')"
                            :title="t('Dismiss')"
                            :disabled="handling === notification.key"
                            @click="
                                handle(notification, notification.dismissUrl)
                            "
                        >
                            <X class="size-4" />
                        </Button>
                    </li>
                </ul>
            </Deferred>
        </SectionCard>

        <Deferred data="vehicleAdvice">
            <template #fallback><Skeleton class="h-24 w-full" /></template>
            <VehicleAdvice
                v-if="vehicleAdvice"
                ref="vehicleAdvicePanel"
                :data="vehicleAdvice"
            />
        </Deferred>

        <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
            <h2 class="flex flex-wrap items-center gap-2 text-lg font-semibold">
                {{ t('Statistics') }}
                <span
                    v-if="periodLabel"
                    class="rounded-md bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground"
                >
                    {{ periodLabel }}
                </span>
            </h2>
            <FilterSheet
                :active="chips.length"
                :description="periodLabel"
                @reset="resetFilters"
            >
                <PeriodFilter
                    :start="filters.start"
                    :end="filters.end"
                    complete
                    @apply="applyPeriod"
                />
                <fieldset class="grid gap-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ t('Cost types') }}
                    </legend>
                    <label
                        v-for="(label, type) in costTypeOptions"
                        :key="type"
                        class="flex items-center gap-2 text-sm"
                    >
                        <Checkbox
                            :model-value="
                                filters.costTypes.includes(String(type))
                            "
                            @update:model-value="
                                (checked) =>
                                    toggleCostType(
                                        String(type),
                                        checked === true,
                                    )
                            "
                        />
                        {{ label }}
                    </label>
                </fieldset>
            </FilterSheet>
        </div>

        <FilterChips
            :chips="chips"
            @remove="removeChip"
            @reset="resetFilters"
        />

        <!-- Always of the month, whatever the period filter says: it has a badge of its own. -->
        <Deferred data="monthlySummary">
            <template #fallback><Skeleton class="h-40 w-full" /></template>
            <MonthlySummary v-if="monthlySummary" :data="monthlySummary" />
        </Deferred>

        <Deferred data="stats">
            <template #fallback><Skeleton class="h-56 w-full" /></template>
            <div
                class="grid grid-cols-2 gap-3 lg:grid-cols-4"
                :class="{ 'opacity-60': filtering }"
            >
                <div
                    v-for="stat in stats"
                    :key="stat.title"
                    class="flex flex-col gap-1.5 rounded-xl border bg-card p-4"
                >
                    <div
                        class="flex items-start gap-2 text-sm text-muted-foreground"
                    >
                        <AppIcon
                            :name="stat.icon"
                            class="mt-0.5 size-4 shrink-0"
                        />
                        {{ stat.title }}
                    </div>
                    <div
                        class="mt-auto text-xl font-bold tracking-tight tabular-nums sm:text-2xl"
                    >
                        {{ stat.value }}
                    </div>
                    <div
                        :class="[
                            'flex items-center gap-1 text-sm font-medium tabular-nums',
                            trends[stat.color],
                        ]"
                    >
                        <AppIcon
                            :name="
                                stat.trend > 0
                                    ? 'ic:round-trending-up'
                                    : stat.trend < 0
                                      ? 'ic:round-trending-down'
                                      : 'mdi:approximately-equal'
                            "
                            class="size-4 shrink-0"
                        />
                        {{ t('Latest:') }} {{ stat.latest }}
                    </div>
                </div>
            </div>
        </Deferred>

        <div
            class="grid grid-cols-1 items-start gap-4 lg:grid-cols-3"
            :class="{ 'opacity-60': filtering }"
        >
            <SectionCard :title="t('Monthly costs')" class="lg:col-span-2">
                <Deferred data="costsChart">
                    <template #fallback
                        ><Skeleton class="h-72 w-full"
                    /></template>
                    <CostsChart
                        v-if="costsChart?.series.length"
                        :labels="costsChart.labels"
                        :series="costsChart.series"
                    />
                    <p v-else class="text-sm text-muted-foreground">
                        {{ t('Nothing to show') }}
                    </p>
                </Deferred>
            </SectionCard>

            <div class="flex flex-col gap-4">
                <SectionCard :title="t('Average monthly costs')">
                    <Deferred data="averageMonthlyCosts">
                        <template #fallback
                            ><Skeleton class="h-40 w-full"
                        /></template>
                        <ul
                            v-if="averageMonthlyCosts?.length"
                            class="flex flex-col gap-3.5"
                        >
                            <li
                                v-for="cost in averageMonthlyCosts"
                                :key="cost.label"
                                class="flex flex-col gap-1.5"
                            >
                                <div class="flex items-center gap-2 text-sm">
                                    <AppIcon
                                        :name="cost.icon"
                                        class="size-4 shrink-0 text-muted-foreground"
                                    />
                                    <span class="min-w-0 flex-1">{{
                                        cost.label
                                    }}</span>
                                    <span class="font-semibold tabular-nums">
                                        {{ cost.amount }}
                                    </span>
                                </div>
                                <div
                                    class="h-1.5 overflow-hidden rounded-full bg-muted"
                                    aria-hidden="true"
                                >
                                    <div
                                        class="h-full rounded-full"
                                        :style="{
                                            width: `${Math.max(cost.share, 1.5)}%`,
                                            background: `var(--chart-series-${(cost.key % 14) + 1})`,
                                        }"
                                    />
                                </div>
                            </li>
                        </ul>
                        <p v-else class="text-sm text-muted-foreground">
                            {{ t('Nothing to show') }}
                        </p>
                    </Deferred>
                </SectionCard>

                <SectionCard :title="t('Most recent costs')" flush>
                    <Deferred data="latestCosts">
                        <template #fallback>
                            <div class="p-4">
                                <Skeleton class="h-24 w-full" />
                            </div>
                        </template>
                        <!-- As on the timeline: a line along the events, colored by their group. -->
                        <ol
                            v-if="latestCosts?.length"
                            class="max-h-112 overflow-y-auto px-4 pt-4 pb-1"
                        >
                            <li
                                v-for="(cost, index) in latestCosts"
                                :key="cost.key"
                                class="flex gap-3"
                            >
                                <div
                                    class="flex w-9 shrink-0 flex-col items-center"
                                    aria-hidden="true"
                                >
                                    <span
                                        :class="[
                                            'flex size-9 shrink-0 items-center justify-center rounded-full',
                                            timelineTint(cost.group),
                                        ]"
                                    >
                                        <AppIcon
                                            :name="cost.icon"
                                            class="size-5"
                                        />
                                    </span>
                                    <span
                                        v-if="index < latestCosts.length - 1"
                                        class="w-0.5 flex-1 bg-input"
                                    />
                                </div>
                                <Link
                                    :href="cost.url"
                                    class="mb-3 flex min-h-12 min-w-0 flex-1 items-center gap-3 rounded-xl border bg-card px-3 py-2 hover:border-ring/50"
                                >
                                    <span class="flex min-w-0 flex-1 flex-col">
                                        <span class="truncate font-semibold">
                                            {{ cost.item || cost.type }}
                                        </span>
                                        <span
                                            class="text-xs text-muted-foreground max-sm:text-sm"
                                        >
                                            {{ cost.date }} · {{ cost.type }}
                                        </span>
                                    </span>
                                    <span
                                        class="font-semibold whitespace-nowrap tabular-nums"
                                    >
                                        {{ cost.price }}
                                    </span>
                                    <ChevronRight
                                        class="size-4 shrink-0 text-muted-foreground"
                                    />
                                </Link>
                            </li>
                        </ol>
                        <p v-else class="p-4 text-sm text-muted-foreground">
                            {{
                                filters.start && filters.end
                                    ? t('No costs in this period')
                                    : t('No costs this month')
                            }}
                        </p>
                    </Deferred>
                </SectionCard>
            </div>
        </div>

        <!-- The period filter of the statistics applies here too. -->
        <h2
            class="flex flex-wrap items-center gap-2 pt-2 text-lg font-semibold"
        >
            {{ usesFuel ? t('Fuel') : t('Energy') }}
            <span
                v-if="periodLabel"
                class="rounded-md bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground"
            >
                {{ periodLabel }}
            </span>
        </h2>

        <div
            class="grid grid-cols-1 items-start gap-4 xl:grid-cols-2"
            :class="{ 'opacity-60': filtering }"
        >
            <!-- Of the last months and the past year: the period filter does not apply. -->
            <Deferred data="fuelCostChange">
                <template #fallback><Skeleton class="h-56 w-full" /></template>
                <FuelCostChange v-if="fuelCostChange" :data="fuelCostChange" />
            </Deferred>

            <Deferred data="fuelSavings">
                <template #fallback><Skeleton class="h-56 w-full" /></template>
                <FuelSavings v-if="fuelSavings" :data="fuelSavings" />
            </Deferred>

            <SectionCard :title="t('Top gas stations')" flush>
                <template #actions>
                    <div
                        class="mr-2 flex rounded-lg bg-muted p-0.5 text-xs font-semibold"
                    >
                        <button
                            v-for="option in [
                                { value: 'cheapest', label: t('Cheapest') },
                                {
                                    value: 'mostExpensive',
                                    label: t('Most expensive'),
                                },
                            ] as const"
                            :key="option.value"
                            type="button"
                            :aria-pressed="gasStationOrder === option.value"
                            :class="[
                                'min-h-8 cursor-pointer rounded-md px-2.5 transition pointer-coarse:min-h-10',
                                gasStationOrder === option.value
                                    ? 'bg-card text-foreground shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground',
                            ]"
                            @click="gasStationOrder = option.value"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </template>
                <Deferred data="topGasStations">
                    <template #fallback>
                        <div class="p-4"><Skeleton class="h-24 w-full" /></div>
                    </template>
                    <div
                        v-if="(topGasStations?.fuelTypes.length ?? 0) > 1"
                        class="flex flex-wrap gap-2 border-b px-4 py-3"
                    >
                        <button
                            v-for="group in topGasStations?.fuelTypes"
                            :key="group.key"
                            type="button"
                            :aria-pressed="group.key === gasStationGroup?.key"
                            :class="[
                                'inline-flex min-h-9 cursor-pointer items-center rounded-full border px-3 py-1 text-sm font-medium transition',
                                group.key === gasStationGroup?.key
                                    ? 'border-transparent bg-primary text-primary-foreground'
                                    : 'border-input text-muted-foreground hover:border-ring/50 hover:text-foreground',
                            ]"
                            @click="
                                gasStationFuelType =
                                    group.key === gasStationGroup?.key
                                        ? null
                                        : group.key
                            "
                        >
                            {{ group.label }}
                        </button>
                    </div>
                    <div v-if="gasStations.length" class="overflow-x-auto">
                        <table class="w-full text-sm tabular-nums">
                            <thead>
                                <tr
                                    class="text-right text-xs text-muted-foreground"
                                >
                                    <th
                                        class="px-4 py-2.5 text-left font-semibold"
                                    >
                                        {{ t('Gas station') }}
                                    </th>
                                    <th
                                        v-if="!gasStationGroup"
                                        class="px-3 py-2.5 text-left font-semibold"
                                    >
                                        {{ t('Fuel type') }}
                                    </th>
                                    <th class="px-3 py-2.5 font-semibold">
                                        {{ t('Visit count') }}
                                    </th>
                                    <th class="px-3 py-2.5 font-semibold">
                                        {{ t('Average price') }}
                                    </th>
                                    <th class="py-2.5 pr-4 pl-3 font-semibold">
                                        {{
                                            gasStationOrder === 'cheapest'
                                                ? t('Lowest price')
                                                : t('Highest price')
                                        }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in gasStations"
                                    :key="`${row.gasStation}-${row.fuelType}`"
                                    class="border-t text-right"
                                >
                                    <td class="px-4 py-3 text-left font-medium">
                                        {{ row.gasStation }}
                                    </td>
                                    <td
                                        v-if="!gasStationGroup"
                                        class="px-3 py-3 text-left whitespace-nowrap"
                                    >
                                        {{ row.fuelType }}
                                    </td>
                                    <td class="px-3 py-3">{{ row.visits }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap">
                                        {{ row.averagePrice }}
                                    </td>
                                    <td
                                        class="py-3 pr-4 pl-3 font-semibold whitespace-nowrap"
                                    >
                                        {{
                                            gasStationOrder === 'cheapest'
                                                ? row.lowestPrice
                                                : row.highestPrice
                                        }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="p-4 text-sm text-muted-foreground">
                        {{ t('No refuelings found') }}
                    </p>
                </Deferred>
            </SectionCard>

            <template v-if="usesFuel">
                <SectionCard :title="t('Fuel usage by fuel type')" flush>
                    <Deferred data="fuelUsageByType">
                        <template #fallback>
                            <div class="p-4">
                                <Skeleton class="h-24 w-full" />
                            </div>
                        </template>
                        <div
                            v-if="fuelUsageByType?.length"
                            class="divide-y md:hidden"
                        >
                            <dl
                                v-for="row in fuelUsageByType"
                                :key="row.fuelType"
                                class="grid grid-cols-2 gap-x-4 gap-y-2 p-4 text-sm tabular-nums"
                            >
                                <dt class="col-span-2 font-semibold">
                                    {{ row.fuelType }}
                                </dt>
                                <div>
                                    <dt
                                        class="text-xs text-muted-foreground max-sm:text-sm"
                                    >
                                        {{ t('Average consumption') }}
                                    </dt>
                                    <dd class="font-semibold">
                                        {{ row.consumption }}
                                    </dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-xs text-muted-foreground max-sm:text-sm"
                                    >
                                        {{ t('Average speed') }}
                                    </dt>
                                    <dd>{{ row.speed }}</dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-xs text-muted-foreground max-sm:text-sm"
                                    >
                                        {{ t('Total refueled') }}
                                    </dt>
                                    <dd>{{ row.amount }}</dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-xs text-muted-foreground max-sm:text-sm"
                                    >
                                        {{ t('Number of refuelings') }}
                                    </dt>
                                    <dd>{{ row.count }}</dd>
                                </div>
                            </dl>
                        </div>
                        <div
                            v-if="fuelUsageByType?.length"
                            class="hidden overflow-x-auto md:block"
                        >
                            <table class="w-full text-sm tabular-nums">
                                <thead>
                                    <tr
                                        class="text-right text-xs text-muted-foreground"
                                    >
                                        <th
                                            class="px-4 py-2.5 text-left font-semibold"
                                        >
                                            {{ t('Fuel type') }}
                                        </th>
                                        <th class="px-3 py-2.5 font-semibold">
                                            {{ t('Average consumption') }}
                                        </th>
                                        <th class="px-3 py-2.5 font-semibold">
                                            {{ t('Average speed') }}
                                        </th>
                                        <th class="px-3 py-2.5 font-semibold">
                                            {{ t('Total refueled') }}
                                        </th>
                                        <th
                                            class="py-2.5 pr-4 pl-3 font-semibold"
                                        >
                                            {{ t('Number of refuelings') }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="row in fuelUsageByType"
                                        :key="row.fuelType"
                                        class="border-t text-right"
                                    >
                                        <td
                                            class="px-4 py-3 text-left font-medium"
                                        >
                                            {{ row.fuelType }}
                                        </td>
                                        <td
                                            class="px-3 py-3 font-semibold whitespace-nowrap"
                                        >
                                            {{ row.consumption }}
                                        </td>
                                        <td class="px-3 py-3 whitespace-nowrap">
                                            {{ row.speed }}
                                        </td>
                                        <td class="px-3 py-3 whitespace-nowrap">
                                            {{ row.amount }}
                                        </td>
                                        <td class="py-3 pr-4 pl-3">
                                            {{ row.count }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-else class="p-4 text-sm text-muted-foreground">
                            {{ t('No refuelings found') }}
                        </p>
                    </Deferred>
                </SectionCard>
            </template>

            <Deferred data="consumptionByCircumstance">
                <template #fallback><Skeleton class="h-40 w-full" /></template>
                <ConsumptionByCircumstance
                    v-if="consumptionByCircumstance"
                    :data="consumptionByCircumstance"
                    :badge="periodLabel || undefined"
                />
            </Deferred>

            <template v-if="usesFuel">
                <SectionCard
                    class="xl:col-span-2"
                    :title="t('Fuel prices abroad')"
                    collapsible
                    persist-key="fuel-prices-abroad"
                    flush
                >
                    <template #actions>
                        <Button
                            variant="ghost"
                            size="icon"
                            :disabled="refreshing"
                            :aria-label="t('Refresh fuel prices')"
                            :title="t('Refresh fuel prices')"
                            @click="refreshFuelPrices"
                        >
                            <RefreshCw
                                :class="[
                                    'size-4',
                                    refreshing ? 'animate-spin' : '',
                                ]"
                            />
                        </Button>
                    </template>
                    <Deferred data="fuelAdvice">
                        <template #fallback>
                            <div class="border-b p-3">
                                <Skeleton class="h-12 w-full" />
                            </div>
                        </template>
                        <FuelAdvice
                            v-if="fuelAdvice"
                            ref="fuelAdvicePanel"
                            :data="fuelAdvice"
                        />
                    </Deferred>
                    <Deferred data="fuelPricesAbroad">
                        <template #fallback>
                            <div class="p-4">
                                <Skeleton class="h-32 w-full" />
                            </div>
                        </template>
                        <!-- A block per country instead of a wide table: nothing to scroll sideways. -->
                        <div
                            v-if="fuelPricesAbroad?.countries.length"
                            class="-mr-px -mb-px grid sm:grid-cols-2 xl:grid-cols-4"
                        >
                            <div
                                v-for="country in fuelPricesAbroad.countries"
                                :key="country.key"
                                class="border-r border-b p-4"
                            >
                                <div class="mb-3 font-semibold">
                                    <CountryFlag
                                        v-if="country.isoCode"
                                        :iso-code="country.isoCode"
                                        :name="country.name"
                                        show-name
                                    />
                                </div>
                                <dl class="space-y-2 text-sm">
                                    <div
                                        v-for="(
                                            name, type
                                        ) in fuelPricesAbroad.fuelTypes"
                                        :key="type"
                                        class="flex justify-between gap-4"
                                    >
                                        <dt>{{ name }}</dt>
                                        <dd
                                            v-if="country.prices[type]"
                                            class="text-right tabular-nums"
                                            :title="
                                                fuelPriceTitle(
                                                    country.prices[type],
                                                )
                                            "
                                        >
                                            <div
                                                class="flex items-center justify-end gap-1 font-semibold"
                                            >
                                                <ArrowUp
                                                    v-if="
                                                        country.prices[type]
                                                            .trend > 0
                                                    "
                                                    class="size-3.5 shrink-0 text-danger"
                                                    :aria-label="
                                                        t('Price increase')
                                                    "
                                                />
                                                <ArrowDown
                                                    v-else-if="
                                                        country.prices[type]
                                                            .trend < 0
                                                    "
                                                    class="size-3.5 shrink-0 text-success"
                                                    :aria-label="
                                                        t('Price decrease')
                                                    "
                                                />
                                                <span>
                                                    €
                                                    {{
                                                        country.prices[type]
                                                            .price
                                                    }}/l
                                                </span>
                                            </div>
                                            <div
                                                v-if="
                                                    !country.isHome &&
                                                    country.prices[type]
                                                        .detourFuel !== null
                                                "
                                                class="text-xs text-muted-foreground max-sm:text-sm"
                                            >
                                                {{
                                                    t(
                                                        'Break-even fuel: :km km',
                                                        {
                                                            km: country.prices[
                                                                type
                                                            ].detourFuel,
                                                        },
                                                    )
                                                }}<br />
                                                {{
                                                    t(
                                                        'Break-even full: :km km',
                                                        {
                                                            km:
                                                                country.prices[
                                                                    type
                                                                ].detourAll ??
                                                                0,
                                                        },
                                                    )
                                                }}
                                            </div>
                                        </dd>
                                        <dd
                                            v-else
                                            class="text-muted-foreground"
                                        >
                                            -
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </div>
                        <p v-else class="p-4 text-sm text-muted-foreground">
                            {{ t('No fuel price data available.') }}
                        </p>
                    </Deferred>
                </SectionCard>

                <Deferred data="nearbyStations">
                    <template #fallback
                        ><Skeleton class="h-40 w-full"
                    /></template>
                    <NearbyStations
                        v-if="nearbyStations"
                        :data="nearbyStations"
                    />
                </Deferred>

                <!-- Left out altogether when no fuel prices are known for the period. -->
                <SectionCard
                    v-if="
                        fuelPricesChart === undefined ||
                        fuelPricesChart.countries.length
                    "
                    class="xl:col-span-2"
                    :title="t('Fuel prices')"
                    :badge="periodLabel || undefined"
                >
                    <Deferred data="fuelPricesChart">
                        <template #fallback>
                            <Skeleton class="h-72 w-full" />
                        </template>
                        <FuelPricesChart
                            v-if="fuelPricesChart?.countries.length"
                            :countries="fuelPricesChart.countries"
                            :home="fuelPricesChart.home"
                            :expected-refuel-date="
                                fuelPricesChart.expectedRefuelDate
                            "
                        />
                    </Deferred>
                </SectionCard>
            </template>
        </div>

        <!-- The period filter of the statistics applies here too. Left out without toll in the period. -->
        <Deferred data="tollSections">
            <template #fallback><Skeleton class="h-24 w-full" /></template>
            <template v-if="tollSections?.length">
                <h2
                    class="flex flex-wrap items-center gap-2 pt-2 text-lg font-semibold"
                >
                    {{ t('Toll') }}
                    <span
                        v-if="periodLabel"
                        class="rounded-md bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground"
                    >
                        {{ periodLabel }}
                    </span>
                </h2>
                <TollSections
                    :class="{ 'opacity-60': filtering }"
                    :sections="tollSections"
                />
            </template>
        </Deferred>

        <Deferred data="washingCosts">
            <template #fallback><Skeleton class="h-24 w-full" /></template>
            <WashingCosts
                v-if="washingCosts"
                :class="{ 'opacity-60': filtering }"
                :data="washingCosts"
                :badge="periodLabel || undefined"
            />
        </Deferred>

        <!-- Of the past year and today's prices: the period filter does not apply. -->
        <Deferred data="powertrainComparison">
            <template #fallback><Skeleton class="h-24 w-full" /></template>
            <PowertrainComparison
                v-if="powertrainComparison"
                :data="powertrainComparison"
            />
        </Deferred>

        <!-- At the pump the phone is in one hand: adding a refueling is one tap away.
             On a phone the round add button of the header sits at the right of this bar,
             level with this button, instead of on top of it. -->
        <div
            class="sticky bottom-0 z-10 -mx-4 -mb-4 border-t bg-card p-3 max-sm:fixed max-sm:inset-x-0 max-sm:mx-0 max-sm:mb-0 max-sm:pt-2 max-sm:pr-24 max-sm:pb-[calc(1rem+env(safe-area-inset-bottom))] md:hidden"
        >
            <Button
                as-child
                size="lg"
                class="w-full max-sm:h-14 max-sm:rounded-full"
            >
                <Link href="/refuelings/create">
                    <Plus class="size-4" />
                    {{ t('Add refueling') }}
                </Link>
            </Button>
        </div>

        <Dialog :open="details !== null" @update:open="details = null">
            <DialogContent class="max-h-[80vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{{
                        details?.modalTitle ?? details?.text
                    }}</DialogTitle>
                </DialogHeader>
                <table
                    v-for="(item, index) in details?.data ?? []"
                    :key="index"
                    class="w-full rounded border text-left text-sm"
                >
                    <tr
                        v-for="(value, key) in item"
                        :key="key"
                        class="border-b last:border-0"
                    >
                        <th
                            scope="row"
                            class="px-3 py-2 align-top font-semibold"
                        >
                            {{ label(String(key)) }}:
                        </th>
                        <td class="px-3 py-2 text-muted-foreground">
                            {{
                                typeof value === 'object'
                                    ? JSON.stringify(value)
                                    : value
                            }}
                        </td>
                    </tr>
                </table>
                <p
                    v-if="!details?.data.length"
                    class="text-sm text-muted-foreground"
                >
                    {{ t('No details available') }}
                </p>
            </DialogContent>
        </Dialog>
    </div>
</template>
