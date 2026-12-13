<script setup lang="ts">
import type { RecapPersonaKey } from '@/types/recap';

withDefaults(
    defineProps<{
        personaKey: RecapPersonaKey;
        accentHex?: string;
        strokeColor?: string;
        size?: number;
        x?: number;
        y?: number;
    }>(),
    {
        accentHex: '#10b981',
        strokeColor: 'currentColor',
        size: 56,
        x: undefined,
        y: undefined,
    },
);
</script>

<template>
    <svg
        :x="x"
        :y="y"
        :width="size"
        :height="size"
        viewBox="0 0 64 64"
        fill="none"
        xmlns="http://www.w3.org/2000/svg"
        aria-hidden="true"
        class="shrink-0"
    >
        <g v-if="personaKey === 'ascender'">
            <circle
                cx="32"
                cy="32"
                r="26"
                :stroke="strokeColor"
                stroke-opacity="0.16"
                stroke-width="1.25"
            />
            <path
                d="M11 46 L23 28 L33 41 L42 30 L53 46 Z"
                :fill="strokeColor"
                fill-opacity="0.1"
                :stroke="strokeColor"
                stroke-opacity="0.34"
                stroke-width="1.4"
                stroke-linejoin="round"
            />
            <path
                d="M16 46 L32 20 L48 46 Z"
                :fill="accentHex"
                fill-opacity="0.2"
                :stroke="accentHex"
                stroke-width="2"
                stroke-linejoin="round"
            />
            <path
                d="M32 20 L37.5 46"
                :stroke="accentHex"
                stroke-opacity="0.55"
                stroke-width="1.4"
                stroke-linecap="round"
            />
            <path
                d="M10 46 H54"
                :stroke="strokeColor"
                stroke-opacity="0.45"
                stroke-width="1.5"
                stroke-linecap="round"
            />
            <polygon points="32,8 36,12 32,16 28,12" :fill="accentHex" />
        </g>

        <g v-else-if="personaKey === 'record_breaker'">
            <path
                d="M27 8 H37"
                :stroke="strokeColor"
                stroke-opacity="0.55"
                stroke-width="2"
                stroke-linecap="round"
            />
            <path
                d="M32 8 V13"
                :stroke="strokeColor"
                stroke-opacity="0.55"
                stroke-width="1.8"
                stroke-linecap="round"
            />
            <path
                d="M47 15 L51 19"
                :stroke="accentHex"
                stroke-width="2"
                stroke-linecap="round"
            />
            <path
                d="M27 14.6 A20 20 0 1 0 38 53.1"
                :stroke="strokeColor"
                stroke-opacity="0.34"
                stroke-width="2"
                stroke-linecap="round"
            />
            <path
                d="M36 14.4 A20 20 0 0 1 46.5 47.8"
                :stroke="accentHex"
                stroke-width="2.2"
                stroke-linecap="round"
            />
            <path
                d="M32 16 V19 M32 49 V52 M14 34 H17 M47 34 H50"
                :stroke="strokeColor"
                stroke-opacity="0.35"
                stroke-width="1.4"
                stroke-linecap="round"
            />
            <polygon
                points="34.5,21 24.5,35.5 32,35.5 29.5,47 40.5,32 33,32"
                :fill="accentHex"
                fill-opacity="0.24"
                :stroke="accentHex"
                stroke-width="1.9"
                stroke-linejoin="round"
            />
        </g>

        <g v-else-if="personaKey === 'metronome'">
            <path
                d="M12 46 A24 24 0 0 1 52 46"
                :stroke="strokeColor"
                stroke-opacity="0.22"
                stroke-width="1.5"
                stroke-linecap="round"
            />
            <path
                d="M18 46 A18 18 0 0 1 46 46"
                :stroke="strokeColor"
                stroke-opacity="0.4"
                stroke-width="1.6"
                stroke-linecap="round"
            />
            <path
                d="M24 46 A11.5 11.5 0 0 1 40 46"
                :stroke="accentHex"
                stroke-opacity="0.65"
                stroke-width="1.8"
                stroke-linecap="round"
            />
            <path
                d="M16 51 V47 M24 51 V45 M32 52 V44 M40 51 V45 M48 51 V47"
                :stroke="strokeColor"
                stroke-opacity="0.45"
                stroke-width="1.5"
                stroke-linecap="round"
            />
            <path
                d="M32 14 V21"
                :stroke="strokeColor"
                stroke-opacity="0.35"
                stroke-width="1.4"
                stroke-linecap="round"
            />
            <path
                d="M32 46 L43.5 16"
                :stroke="accentHex"
                stroke-width="2.2"
                stroke-linecap="round"
            />
            <polygon
                points="40,21 44.5,23.5 42,28 37.5,25.5"
                :fill="accentHex"
                fill-opacity="0.28"
                :stroke="accentHex"
                stroke-width="1.6"
                stroke-linejoin="round"
            />
            <circle cx="32" cy="46" r="3" :fill="accentHex" />
        </g>

        <g v-else-if="personaKey === 'explorer'">
            <circle
                cx="32"
                cy="32"
                r="23"
                :stroke="strokeColor"
                stroke-opacity="0.26"
                stroke-width="1.4"
            />
            <ellipse
                cx="32"
                cy="32"
                rx="25"
                ry="10"
                transform="rotate(-30 32 32)"
                :stroke="strokeColor"
                stroke-opacity="0.22"
                stroke-width="1.25"
                stroke-dasharray="3 3"
            />
            <polygon
                points="32,12 36,28 32,32 28,28"
                :fill="accentHex"
                fill-opacity="0.32"
                :stroke="accentHex"
                stroke-width="1.8"
                stroke-linejoin="round"
            />
            <polygon
                points="32,52 36,36 32,32 28,36"
                :fill="strokeColor"
                fill-opacity="0.1"
                :stroke="strokeColor"
                stroke-opacity="0.5"
                stroke-width="1.6"
                stroke-linejoin="round"
            />
            <polygon
                points="52,32 36,36 32,32 36,28"
                :fill="accentHex"
                fill-opacity="0.18"
                :stroke="accentHex"
                stroke-width="1.6"
                stroke-linejoin="round"
            />
            <polygon
                points="12,32 28,36 32,32 28,28"
                :fill="strokeColor"
                fill-opacity="0.08"
                :stroke="strokeColor"
                stroke-opacity="0.45"
                stroke-width="1.6"
                stroke-linejoin="round"
            />
            <circle cx="32" cy="32" r="2.6" :fill="accentHex" />
            <circle
                cx="50"
                cy="18"
                r="2"
                :fill="accentHex"
                fill-opacity="0.8"
            />
        </g>

        <g v-else-if="personaKey === 'dawn_chaser'">
            <path
                d="M19 42 A13 13 0 0 1 45 42 Z"
                :fill="accentHex"
                fill-opacity="0.22"
                :stroke="accentHex"
                stroke-width="2"
                stroke-linejoin="round"
            />
            <path
                d="M25 42 A7 7 0 0 1 39 42"
                :stroke="accentHex"
                stroke-opacity="0.6"
                stroke-width="1.5"
                stroke-linecap="round"
            />
            <path
                d="M32 12 V22 M17 18 L23 25 M47 18 L41 25 M9 31 L16 34 M55 31 L48 34"
                :stroke="accentHex"
                stroke-width="2"
                stroke-linecap="round"
            />
            <path
                d="M24 14 L26.5 21.5 M40 14 L37.5 21.5"
                :stroke="strokeColor"
                stroke-opacity="0.35"
                stroke-width="1.4"
                stroke-linecap="round"
            />
            <path
                d="M8 42 H56"
                :stroke="strokeColor"
                stroke-opacity="0.6"
                stroke-width="1.8"
                stroke-linecap="round"
            />
            <path
                d="M16 48 H48"
                :stroke="strokeColor"
                stroke-opacity="0.32"
                stroke-width="1.5"
                stroke-linecap="round"
            />
            <path
                d="M24 53.5 H40"
                :stroke="accentHex"
                stroke-opacity="0.55"
                stroke-width="1.5"
                stroke-linecap="round"
            />
        </g>

        <g v-else-if="personaKey === 'night_owl'">
            <circle
                cx="32"
                cy="32"
                r="25"
                :stroke="strokeColor"
                stroke-opacity="0.16"
                stroke-width="1.25"
            />
            <path
                d="M35.5 14 A18 18 0 1 0 49.5 39.5 A13.5 13.5 0 1 1 35.5 14 Z"
                :fill="accentHex"
                fill-opacity="0.22"
                :stroke="accentHex"
                stroke-width="2"
                stroke-linejoin="round"
            />
            <path
                d="M38 22 L46 18 L49 27 L41 31"
                :stroke="strokeColor"
                stroke-opacity="0.34"
                stroke-width="1.25"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <polygon
                points="46,14 47.2,16.8 50,18 47.2,19.2 46,22 44.8,19.2 42,18 44.8,16.8"
                :fill="accentHex"
            />
            <circle
                cx="38"
                cy="22"
                r="1.8"
                :fill="strokeColor"
                fill-opacity="0.65"
            />
            <circle cx="49" cy="27" r="1.8" :fill="accentHex" />
            <circle
                cx="41"
                cy="31"
                r="1.4"
                :fill="strokeColor"
                fill-opacity="0.5"
            />
            <circle
                cx="24"
                cy="17"
                r="1.3"
                :fill="strokeColor"
                fill-opacity="0.38"
            />
        </g>

        <g v-else-if="personaKey === 'voyager'">
            <path
                d="M10 52 C20 52, 23 39, 34 36 C44 33, 47 24, 55 24"
                :stroke="strokeColor"
                stroke-opacity="0.22"
                stroke-width="1.4"
                stroke-linecap="round"
                stroke-dasharray="3 3"
            />
            <path
                d="M10 44 C19 44, 21 31, 32 28 C43 25, 45 15, 53 15"
                :stroke="accentHex"
                stroke-width="2.2"
                stroke-linecap="round"
            />
            <path
                d="M10 44 C19 44, 21 31, 32 28 C43 25, 45 15, 53 15 L53 48 H10 Z"
                :fill="accentHex"
                fill-opacity="0.08"
            />
            <circle
                cx="10"
                cy="44"
                r="2.8"
                :fill="strokeColor"
                fill-opacity="0.6"
            />
            <circle
                cx="32"
                cy="28"
                r="3.4"
                :fill="strokeColor"
                fill-opacity="0.14"
                :stroke="accentHex"
                stroke-width="1.8"
            />
            <circle
                cx="53"
                cy="15"
                r="5.5"
                :stroke="accentHex"
                stroke-opacity="0.35"
                stroke-width="1.4"
            />
            <circle cx="53" cy="15" r="2.8" :fill="accentHex" />
        </g>

        <g v-else-if="personaKey === 'storm_chaser'">
            <path
                d="M14 23 C14 14, 22 10, 32 10 C42 10, 50 14, 50 23 C50 38, 41.5 48.5, 32 53 C22.5 48.5, 14 38, 14 23 Z"
                :fill="strokeColor"
                fill-opacity="0.07"
                :stroke="strokeColor"
                stroke-opacity="0.36"
                stroke-width="1.7"
                stroke-linejoin="round"
            />
            <path
                d="M17 18 L24 14 M41 44 L47 40"
                :stroke="strokeColor"
                stroke-opacity="0.32"
                stroke-width="1.4"
                stroke-linecap="round"
            />
            <path
                d="M22 33 L32 21 L42 33"
                :stroke="accentHex"
                stroke-width="2.2"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <path
                d="M24 41.5 L32 32 L40 41.5"
                :stroke="accentHex"
                stroke-opacity="0.65"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <path
                d="M32 15 V19"
                :stroke="accentHex"
                stroke-width="1.8"
                stroke-linecap="round"
            />
        </g>

        <g v-else-if="personaKey === 'all_rounder'">
            <circle
                cx="32"
                cy="32"
                r="24"
                :stroke="strokeColor"
                stroke-opacity="0.18"
                stroke-width="1.25"
            />
            <path
                d="M34 30 V14 A16 16 0 0 1 50 30 Z"
                :fill="accentHex"
                fill-opacity="0.28"
                :stroke="accentHex"
                stroke-width="1.8"
                stroke-linejoin="round"
            />
            <path
                d="M30 34 V50 A16 16 0 0 1 14 34 Z"
                :fill="accentHex"
                fill-opacity="0.2"
                :stroke="accentHex"
                stroke-width="1.8"
                stroke-linejoin="round"
            />
            <path
                d="M30 30 H14 A16 16 0 0 1 30 14 Z"
                :fill="strokeColor"
                fill-opacity="0.1"
                :stroke="strokeColor"
                stroke-opacity="0.48"
                stroke-width="1.6"
                stroke-linejoin="round"
            />
            <path
                d="M34 34 H50 A16 16 0 0 1 34 50 Z"
                :fill="strokeColor"
                fill-opacity="0.1"
                :stroke="strokeColor"
                stroke-opacity="0.48"
                stroke-width="1.6"
                stroke-linejoin="round"
            />
            <polygon
                points="32,27.5 36.5,32 32,36.5 27.5,32"
                :fill="accentHex"
            />
        </g>

        <g v-else>
            <circle
                cx="32"
                cy="32"
                r="22"
                :stroke="strokeColor"
                stroke-opacity="0.24"
                stroke-width="1.5"
            />
            <circle
                cx="32"
                cy="32"
                r="14"
                :stroke="strokeColor"
                stroke-opacity="0.42"
                stroke-width="1.6"
            />
            <circle
                cx="32"
                cy="32"
                r="6.5"
                :fill="accentHex"
                fill-opacity="0.22"
                :stroke="accentHex"
                stroke-width="1.8"
            />
            <path
                d="M14 50 L49 15"
                :stroke="accentHex"
                stroke-width="2.2"
                stroke-linecap="round"
            />
            <path
                d="M38 15 H49 V26"
                :stroke="accentHex"
                stroke-width="2.2"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <circle cx="32" cy="32" r="2.5" :fill="accentHex" />
        </g>
    </svg>
</template>
