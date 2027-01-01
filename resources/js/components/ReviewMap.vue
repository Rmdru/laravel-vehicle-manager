<script setup lang="ts">
import maplibregl from 'maplibre-gl';
import type { Map as MapLibreMap } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useAppearance } from '@/composables/useAppearance';
import { MAP_THEMES, themedStyle } from '@/lib/map-theme';
import type { ShieldStyles } from '@/lib/map-theme';
import { decodePolyline } from '@/lib/polyline';

// Lines on a map, to look at rather than to plan with.
const props = defineProps<{
    // As encoded polylines.
    lines: string[];
    shields: ShieldStyles;
}>();

const { resolvedAppearance } = useAppearance();

const STYLE = 'https://tiles.openfreemap.org/styles/liberty';

const container = ref<HTMLElement>();
const coordinates = props.lines.map(decodePolyline);
let map: MapLibreMap | undefined;

function applyStyle() {
    const theme =
        MAP_THEMES[resolvedAppearance.value === 'dark' ? 'dark' : 'light'];

    map?.setStyle(STYLE, {
        // The lines are part of the style, so that they are there in both themes.
        transformStyle: (previous, next) => {
            const style = themedStyle(next, theme, props.shields);
            const line = (id: string, color: string, width: number) => ({
                id,
                type: 'line' as const,
                source: 'trips',
                layout: {
                    'line-join': 'round' as const,
                    'line-cap': 'round' as const,
                },
                paint: { 'line-color': color, 'line-width': width },
            });

            return {
                ...style,
                sources: {
                    ...style.sources,
                    trips: {
                        type: 'geojson',
                        data: {
                            type: 'Feature',
                            properties: {},
                            geometry: { type: 'MultiLineString', coordinates },
                        },
                    },
                },
                layers: [
                    ...style.layers,
                    line('trips-casing', '#ffffff', 6),
                    line('trips', '#2563eb', 3.5),
                ],
            };
        },
    });
}

watch(resolvedAppearance, applyStyle);

onMounted(() => {
    const points = coordinates.flat();

    map = new maplibregl.Map({
        container: container.value!,
        bounds: points.reduce(
            (bounds, point) => bounds.extend(point),
            new maplibregl.LngLatBounds(points[0], points[0]),
        ),
        fitBoundsOptions: { padding: 32, maxZoom: 9 },
        maxZoom: 11,
        attributionControl: { compact: true },
        // The page scrolls on over the map, also with a finger.
        scrollZoom: false,
        dragPan: !window.matchMedia('(pointer: coarse)').matches,
        dragRotate: false,
    });
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }));
    applyStyle();
});

onBeforeUnmount(() => map?.remove());
</script>

<template>
    <div ref="container" class="h-80 w-full sm:h-[28rem]" />
</template>
