<script setup lang="ts">
import { ref } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

/**
 * A tooltip that a tap shows as well, and the next tap hides: a touch screen
 * has no hover. The default slot is the one element it is about.
 */
defineProps<{ lines: string[] }>();

const open = ref(false);
// A tap focuses the element first, which opens the tooltip before the click.
let wasOpen = false;

const onPointerDown = () => {
    wasOpen = open.value;
};

const onClick = () => {
    open.value = !wasOpen;
};
</script>

<template>
    <TooltipProvider>
        <Tooltip v-model:open="open" disable-closing-trigger>
            <TooltipTrigger
                as-child
                @pointerdown="onPointerDown"
                @click="onClick"
            >
                <slot />
            </TooltipTrigger>
            <TooltipContent v-if="lines.length" class="max-sm:text-sm">
                <p v-for="line in lines" :key="line">{{ line }}</p>
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>
</template>
