<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import CountryFlag from '@/components/CountryFlag.vue';
import SectionCard from '@/components/SectionCard.vue';
import RoadBadge from '@/components/trips/RoadBadge.vue';
import { useT } from '@/composables/useT';

export type TollSectionsData = {
    key: string;
    label: string;
    company: string | null;
    isoCode: string | null;
    roads: { label: string; classes: string }[];
    // In the period.
    passages: number;
    total: string;
    // The median of the recent passages.
    usual: string;
    last: string;
    // At the pace of the last months.
    perMonth: string;
    amountPerMonth: string | null;
    perYear: string | null;
    // The latest change of the price, in the past year.
    change: {
        from: string;
        to: string;
        percent: string;
        more: boolean;
        since: string;
        // What it makes a difference of at the pace of the last months.
        perYear: string | null;
    } | null;
}[];

defineProps<{ sections: TollSectionsData; badge?: string }>();

const { t } = useT();
</script>

<template>
    <SectionCard
        :title="t('Toll by section')"
        :badge="badge"
        icon="mdi:boom-gate"
        flush
    >
        <template #actions>
            <Link
                href="/toll"
                class="mr-2 inline-flex min-h-9 items-center text-sm font-semibold"
            >
                {{ t('Toll') }}
            </Link>
        </template>
        <ul class="divide-y">
            <li
                v-for="section in sections"
                :key="section.key"
                class="flex items-start gap-3 px-4 py-3"
            >
                <CountryFlag
                    v-if="section.isoCode"
                    :iso-code="section.isoCode"
                    class="mt-0.5 [&_svg]:size-5"
                />
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <RoadBadge
                            v-for="road in section.roads"
                            :key="road.label"
                            :road="road"
                        />
                        <span class="font-semibold">{{ section.label }}</span>
                        <span
                            v-if="section.company"
                            class="text-sm text-muted-foreground"
                        >
                            · {{ section.company }}
                        </span>
                    </div>
                    <span class="text-sm text-muted-foreground tabular-nums">
                        {{
                            t(':count× · usually :price · last on :date', {
                                count: section.passages,
                                price: section.usual,
                                date: section.last,
                            })
                        }}
                    </span>
                    <span
                        v-if="section.perYear"
                        class="text-sm text-muted-foreground tabular-nums"
                    >
                        {{
                            t(
                                'At the pace of the last 3 months: :count× a month, about :month a month and :amount a year.',
                                {
                                    count: section.perMonth,
                                    month: section.amountPerMonth ?? '',
                                    amount: section.perYear,
                                },
                            )
                        }}
                    </span>
                    <span
                        v-if="section.change"
                        :class="[
                            'text-sm tabular-nums',
                            section.change.more
                                ? 'text-warning'
                                : 'text-success',
                        ]"
                    >
                        {{
                            t(
                                'Price :from → :to (:percent), first paid on :date.',
                                {
                                    from: section.change.from,
                                    to: section.change.to,
                                    percent: section.change.percent,
                                    date: section.change.since,
                                },
                            )
                        }}
                        <template v-if="section.change.perYear">
                            {{
                                t(
                                    section.change.more
                                        ? 'About :amount a year more.'
                                        : 'About :amount a year less.',
                                    { amount: section.change.perYear },
                                )
                            }}
                        </template>
                    </span>
                </div>
                <span class="font-semibold whitespace-nowrap tabular-nums">
                    {{ section.total }}
                </span>
            </li>
        </ul>
    </SectionCard>
</template>
