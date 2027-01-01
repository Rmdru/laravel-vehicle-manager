<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { Check, Copy, Share2, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useT } from '@/composables/useT';

export type ReviewShare = {
    id: string;
    period: string;
    expires: string;
    withAmounts: boolean;
    withPhoto: boolean;
    withTrips: boolean;
    destroyUrl: string;
};

const props = defineProps<{
    period: string;
    hasPhoto: boolean;
    hasTrips: boolean;
    storeUrl: string;
    previewUrl: string;
    // The days a link can be valid for.
    days: number[];
    // The links of the vehicle that still work, of any period.
    shares: ReviewShare[];
}>();

const { t } = useT();
// Also without https, where the browser has no clipboard of its own.
const { copy, copied } = useClipboard({ legacy: true });

const open = ref(false);
// Only known right after it was made.
const url = ref<string | null>(null);
const failed = ref(false);
const http = useHttp({ days: 7, amounts: false, photo: false, trips: false });

const preview = computed(
    () =>
        `${props.previewUrl}?amounts=${Number(http.amounts)}&photo=${Number(http.photo)}&trips=${Number(http.trips)}`,
);

watch(open, () => {
    url.value = null;
    failed.value = false;
});

async function create() {
    failed.value = false;

    try {
        const response = (await http.post(props.storeUrl)) as { url: string };
        url.value = response.url;
        router.reload({ only: ['shares'] });
    } catch {
        failed.value = true;
    }
}

function withdraw(share: ReviewShare) {
    url.value = null;
    router.delete(share.destroyUrl, {
        preserveScroll: true,
        preserveState: true,
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="outline">
                <Share2 />
                {{ t('Share') }}
            </Button>
        </DialogTrigger>
        <DialogContent class="max-h-[90svh] overflow-y-auto sm:max-w-md">
            <DialogHeader>
                <DialogTitle>
                    {{ t('Share :period', { period }) }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'Anyone with the link can view this review, without an account. Your favorite gas station and most driven toll road are shown; your license plate, where you parked, fines and damage never are.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <div v-if="url" class="flex flex-col gap-3">
                <div class="flex gap-2">
                    <Input
                        :model-value="url"
                        readonly
                        :aria-label="t('Link')"
                        @focus="
                            (event: FocusEvent) =>
                                (event.target as HTMLInputElement).select()
                        "
                    />
                    <Button type="button" @click="copy(url)">
                        <component :is="copied ? Check : Copy" />
                        {{ copied ? t('Copied') : t('Copy') }}
                    </Button>
                </div>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Copy the link now: for your safety it is not stored, so it cannot be shown again.',
                        )
                    }}
                </p>
            </div>

            <form v-else class="flex flex-col gap-4" @submit.prevent="create">
                <fieldset class="flex flex-col gap-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ t('Valid for') }}
                    </legend>
                    <div class="grid grid-cols-3 gap-2">
                        <Button
                            v-for="option in days"
                            :key="option"
                            type="button"
                            size="sm"
                            :variant="
                                http.days === option ? 'default' : 'outline'
                            "
                            :aria-pressed="http.days === option"
                            @click="http.days = option"
                        >
                            {{
                                option === 1
                                    ? t('1 day')
                                    : t(':days days', { days: option })
                            }}
                        </Button>
                    </div>
                </fieldset>

                <label class="flex items-start gap-3 text-sm">
                    <Checkbox v-model="http.amounts" class="mt-0.5" />
                    <span>
                        <span class="font-medium">{{ t('Show amounts') }}</span>
                        <span class="block text-muted-foreground">
                            {{ t('The costs and the fuel prices.') }}
                        </span>
                    </span>
                </label>
                <label v-if="hasTrips" class="flex items-start gap-3 text-sm">
                    <Checkbox v-model="http.trips" class="mt-0.5" />
                    <span>
                        <span class="font-medium">{{ t('Trips') }}</span>
                        <span class="block text-muted-foreground">
                            {{
                                t(
                                    'A map with the routes of the trips you planned here and whose date has passed. The areas around your home, starting points and destinations are left out.',
                                )
                            }}
                        </span>
                    </span>
                </label>
                <label v-if="hasPhoto" class="flex items-start gap-3 text-sm">
                    <Checkbox v-model="http.photo" class="mt-0.5" />
                    <span>
                        <span class="font-medium">{{
                            t('Show the photo')
                        }}</span>
                        <span class="block text-muted-foreground">
                            {{
                                t(
                                    'Mind that your license plate may be readable on it.',
                                )
                            }}
                        </span>
                    </span>
                </label>

                <p v-if="failed" role="alert" class="text-sm text-destructive">
                    {{ t('The link could not be made. Try again.') }}
                </p>

                <div class="flex flex-wrap justify-between gap-2">
                    <Button type="button" variant="ghost" as-child>
                        <a :href="preview" target="_blank" rel="noopener">{{
                            t('Preview')
                        }}</a>
                    </Button>
                    <Button type="submit" :disabled="http.processing">
                        {{ t('Create link') }}
                    </Button>
                </div>
            </form>

            <div v-if="shares.length" class="border-t pt-4">
                <h3 class="text-sm font-medium">{{ t('Active links') }}</h3>
                <ul class="divide-y">
                    <li
                        v-for="item in shares"
                        :key="item.id"
                        class="flex items-center gap-3 py-2 text-sm"
                    >
                        <span class="min-w-0 flex-1">
                            {{ item.period }}
                            <span class="block text-xs text-muted-foreground">
                                {{
                                    [
                                        t('Until :date', {
                                            date: item.expires,
                                        }),
                                        item.withAmounts && t('with amounts'),
                                        item.withPhoto && t('with photo'),
                                        item.withTrips && t('with trips'),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}
                            </span>
                        </span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="withdraw(item)"
                        >
                            <Trash2 />
                            {{ t('Withdraw') }}
                        </Button>
                    </li>
                </ul>
            </div>
        </DialogContent>
    </Dialog>
</template>
