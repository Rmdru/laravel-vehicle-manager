<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';

// For who is not (necessarily) a user: no menu, and no links into the app.
const page = usePage();
</script>

<template>
    <div class="min-h-svh bg-background">
        <main class="mx-auto flex w-full max-w-4xl flex-col gap-4 p-4 sm:py-8">
            <div class="flex items-center gap-2 font-semibold">
                <AppLogoIcon class="size-6 fill-current" />
                {{ page.props.name }}
            </div>
            <slot />
        </main>
    </div>
</template>
