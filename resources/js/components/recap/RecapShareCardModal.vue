<script setup lang="ts">
import {
    Check,
    Copy,
    Download,
    FileCode,
    Flame,
    Grid3x3,
    LayoutGrid,
    Shield,
    Sparkles,
    TrendingUp,
    UserRound,
    X,
} from '@lucide/vue';
import {
    type Component,
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';
import RecapCardHeatmap from '@/components/recap/share/RecapCardHeatmap.vue';
import RecapCardOverview from '@/components/recap/share/RecapCardOverview.vue';
import RecapCardPersona from '@/components/recap/share/RecapCardPersona.vue';
import RecapCardRings from '@/components/recap/share/RecapCardRings.vue';
import {
    buildCardPalette,
    CARD_FRAME_METRICS,
    type CardAspectPreset,
    type CardTemplate,
    type CardThemePreset,
    FONT_MONO,
} from '@/components/recap/share/cardTheme';
import { useBodyScrollLock } from '@/composables/useBodyScrollLock';
import { useDismissable } from '@/composables/useDismissable';
import { formatShortDate } from '@/lib/format';
import { buildPerspectiveHighlights } from '@/lib/recap';
import {
    downloadBlob,
    rasterizeSvgToPngBlob,
    serializeSvgElement,
} from '@/lib/svgExport';
import type { AnnualRecapPageProps } from '@/types/recap';

const props = defineProps<{
    open: boolean;
    recap: AnnualRecapPageProps;
}>();

const emit = defineEmits<{
    close: [];
}>();

const cardTemplate = ref<CardTemplate>('overview');
const aspectPreset = ref<CardAspectPreset>('portrait');
const themePreset = ref<CardThemePreset>('dark');
const showYoy = ref<boolean>(true);
const showHighlights = ref<boolean>(true);
const privacyMode = ref<boolean>(false);
const customLabel = ref<string>('');
const isExportingPng = ref<boolean>(false);
const isCopyingPng = ref<boolean>(false);
const justCopied = ref<boolean>(false);

const dialogRef = ref<HTMLElement | null>(null);
const svgRef = ref<SVGSVGElement | null>(null);
const closeButtonRef = ref<HTMLButtonElement | null>(null);
let previouslyFocused: HTMLElement | null = null;
let copiedTimer: ReturnType<typeof setTimeout> | null = null;

const TEMPLATE_OPTIONS: Array<{
    value: CardTemplate;
    label: string;
    icon: Component;
    iconClass: string;
}> = [
    {
        value: 'overview',
        label: 'Overview',
        icon: LayoutGrid,
        iconClass: 'text-emerald-500',
    },
    {
        value: 'rings',
        label: 'Months',
        icon: Flame,
        iconClass: 'text-amber-500',
    },
    {
        value: 'persona',
        label: 'Persona',
        icon: UserRound,
        iconClass: 'text-sky-500',
    },
    {
        value: 'heatmap',
        label: 'Calendar',
        icon: Grid3x3,
        iconClass: 'text-violet-500',
    },
];

const ASPECT_PRESETS: Array<{
    value: CardAspectPreset;
    label: string;
    ratio: string;
}> = [
    { value: 'portrait', label: 'Portrait', ratio: '4:5' },
    { value: 'story', label: 'Story', ratio: '9:16' },
    { value: 'landscape', label: 'Landscape', ratio: '1.91:1' },
];

const THEME_PRESETS: Array<{ value: CardThemePreset; label: string }> = [
    { value: 'dark', label: 'Dark' },
    { value: 'light', label: 'Light' },
    { value: 'accent', label: 'Accent' },
    { value: 'transparent', label: 'Transparent' },
];

const frame = computed(() => CARD_FRAME_METRICS[aspectPreset.value]);

const primaryAccent = computed<string>(() => {
    const raw =
        props.recap.sport_breakdown[0]?.accent_hex ||
        props.recap.persona?.accent_hex ||
        '#059669';

    return /^#[0-9a-fA-F]{6}$/.test(raw) ? raw : '#059669';
});

const palette = computed(() =>
    buildCardPalette(themePreset.value, primaryAccent.value),
);

const trimmedCustomLabel = computed<string>(() =>
    customLabel.value.trim().slice(0, 32),
);

const hasYoyData = computed<boolean>(
    () =>
        props.recap.yoy.has_previous_data ||
        props.recap.weekly.some(
            (w) => w.prev_distance_meters > 0 || w.prev_duration_seconds > 0,
        ),
);

const supportsYoyOption = computed<boolean>(
    () =>
        hasYoyData.value &&
        (cardTemplate.value === 'overview' || cardTemplate.value === 'persona'),
);

const hasHighlightsData = computed<boolean>(
    () =>
        buildPerspectiveHighlights(
            props.recap.totals,
            props.recap.insights,
            props.recap.milestones,
        ).length > 0,
);

const supportsHighlightsOption = computed<boolean>(
    () => cardTemplate.value === 'overview' && hasHighlightsData.value,
);

const supportsPrivacyOption = computed<boolean>(
    () =>
        (cardTemplate.value === 'heatmap' &&
            Boolean(
                props.recap.milestones.most_repeated_route?.encoded_polyline,
            )) ||
        (cardTemplate.value === 'persona' &&
            props.recap.places.top_places.length > 0),
);

const privacyOptionLabel = computed<string>(() =>
    cardTemplate.value === 'persona' ? 'Hide places' : 'Trim route start/end',
);

const periodPillText = computed<string>(() => {
    if (props.recap.is_current_year) {
        const cutoff = props.recap.yoy.ytd_cutoff_date || props.recap.today;

        return `YTD · ${formatShortDate(cutoff).toUpperCase()}`;
    }

    return 'FULL YEAR';
});

const previewFrameClass = computed<string>(() => {
    if (aspectPreset.value === 'story') {
        return 'max-w-[300px] sm:max-w-[330px]';
    }

    if (aspectPreset.value === 'portrait') {
        return 'max-w-[420px]';
    }

    return 'max-w-full';
});

const filenameBase = computed<string>(
    () =>
        `splitline-${props.recap.selected_year}-${cardTemplate.value}-${aspectPreset.value}`,
);

function captureExportSnapshot(): {
    markup: string;
    width: number;
    height: number;
    filenameBase: string;
} | null {
    const width = frame.value.width;
    const height = frame.value.height;
    const base = filenameBase.value;
    const markup = serializeSvgElement(svgRef.value, width, height);

    if (!markup) {
        return null;
    }

    return { markup, width, height, filenameBase: base };
}

function downloadSvg(): void {
    const snapshot = captureExportSnapshot();

    if (!snapshot) {
        toast.error('Could not serialize SVG card.');

        return;
    }

    const blob = new Blob([snapshot.markup], {
        type: 'image/svg+xml;charset=utf-8',
    });
    downloadBlob(blob, `${snapshot.filenameBase}.svg`);
    toast.success('Downloaded SVG card');
}

async function downloadPng(): Promise<void> {
    if (isExportingPng.value) {
        return;
    }

    const snapshot = captureExportSnapshot();

    if (!snapshot) {
        toast.error('Could not serialize SVG card.');

        return;
    }

    isExportingPng.value = true;

    try {
        const blob = await rasterizeSvgToPngBlob(
            snapshot.markup,
            snapshot.width,
            snapshot.height,
            2,
        );
        downloadBlob(blob, `${snapshot.filenameBase}.png`);
        toast.success('Downloaded PNG card');
    } catch {
        toast.error('Could not export PNG card.');
    } finally {
        isExportingPng.value = false;
    }
}

async function copyPngToClipboard(): Promise<void> {
    if (isCopyingPng.value) {
        return;
    }

    if (
        typeof navigator === 'undefined' ||
        !navigator.clipboard?.write ||
        typeof ClipboardItem === 'undefined'
    ) {
        toast.info('Could not copy the image. Download the PNG instead.');

        return;
    }

    const snapshot = captureExportSnapshot();

    if (!snapshot) {
        toast.error('Could not serialize SVG card.');

        return;
    }

    isCopyingPng.value = true;

    try {
        const blob = await rasterizeSvgToPngBlob(
            snapshot.markup,
            snapshot.width,
            snapshot.height,
            2,
        );
        await navigator.clipboard.write([
            new ClipboardItem({ 'image/png': blob }),
        ]);
        justCopied.value = true;
        toast.success('Copied PNG to clipboard');

        if (copiedTimer) {
            clearTimeout(copiedTimer);
        }

        copiedTimer = setTimeout(() => {
            justCopied.value = false;
            copiedTimer = null;
        }, 2000);
    } catch {
        toast.error('Could not copy the image. Download the PNG instead.');
    } finally {
        isCopyingPng.value = false;
    }
}

function handleDialogKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Tab' || !dialogRef.value) {
        return;
    }

    const focusables = Array.from(
        dialogRef.value.querySelectorAll<HTMLElement>(
            'button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ),
    );

    if (focusables.length === 0) {
        return;
    }

    const first = focusables[0];
    const last = focusables[focusables.length - 1];

    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
}

useBodyScrollLock(() => props.open);

useDismissable({
    isOpen: () => props.open,
    containers: dialogRef,
    onDismiss: () => emit('close'),
    restoreFocusTo: () => previouslyFocused,
});

watch(
    () => props.open,
    async (isOpen) => {
        if (typeof document === 'undefined') {
            return;
        }

        if (isOpen) {
            previouslyFocused =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
            await nextTick();
            closeButtonRef.value?.focus();
        } else if (previouslyFocused?.isConnected) {
            previouslyFocused.focus();
            previouslyFocused = null;
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    if (copiedTimer) {
        clearTimeout(copiedTimer);
        copiedTimer = null;
    }
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open"
            class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6"
            role="dialog"
            aria-modal="true"
            aria-label="Share year card"
            @keydown="handleDialogKeydown"
        >
            <div
                class="fixed inset-0 bg-zinc-950/70 backdrop-blur-xs"
                @click="emit('close')"
            />

            <div
                ref="dialogRef"
                class="relative z-10 flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-xl border border-zinc-200/90 bg-white shadow-2xl dark:border-zinc-800 dark:bg-[#141417]"
            >
                <div
                    class="flex items-center justify-between border-b border-zinc-200/80 px-5 py-3.5 dark:border-zinc-800/80"
                >
                    <h2
                        class="text-sm font-semibold text-zinc-950 dark:text-zinc-100"
                    >
                        Share Year Card · {{ recap.selected_year }}
                    </h2>

                    <button
                        ref="closeButtonRef"
                        type="button"
                        aria-label="Close share card modal"
                        class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg text-zinc-500 transition-colors hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                        @click="emit('close')"
                    >
                        <X class="size-4" />
                    </button>
                </div>

                <div
                    class="grid flex-1 gap-6 overflow-y-auto p-5 lg:grid-cols-12"
                >
                    <div
                        class="flex items-center justify-center rounded-xl border border-zinc-200/80 bg-[#f1f1ef] p-4 sm:p-6 lg:col-span-8 dark:border-zinc-800/80 dark:bg-zinc-950/70"
                    >
                        <div
                            :class="[
                                'w-full overflow-hidden rounded-2xl shadow-xl',
                                previewFrameClass,
                                themePreset === 'transparent'
                                    ? 'bg-[repeating-conic-gradient(#27272a_0%_25%,#18181b_0%_50%)] bg-[length:20px_20px]'
                                    : '',
                            ]"
                        >
                            <svg
                                ref="svgRef"
                                :viewBox="`0 0 ${frame.width} ${frame.height}`"
                                class="block h-auto w-full"
                                xmlns="http://www.w3.org/2000/svg"
                            >
                                <defs>
                                    <clipPath id="recapCardClip">
                                        <rect
                                            x="0"
                                            y="0"
                                            :width="frame.width"
                                            :height="frame.height"
                                            rx="32"
                                        />
                                    </clipPath>
                                    <linearGradient
                                        id="recapBgGrad"
                                        x1="0%"
                                        y1="0%"
                                        x2="100%"
                                        y2="100%"
                                    >
                                        <stop
                                            offset="0%"
                                            :stop-color="palette.bgStart"
                                        />
                                        <stop
                                            offset="100%"
                                            :stop-color="palette.bgEnd"
                                        />
                                    </linearGradient>
                                    <radialGradient
                                        id="recapGlowGrad"
                                        cx="82%"
                                        cy="14%"
                                        r="62%"
                                    >
                                        <stop
                                            offset="0%"
                                            :stop-color="palette.glowColor"
                                            :stop-opacity="palette.glowOpacity"
                                        />
                                        <stop
                                            offset="100%"
                                            :stop-color="palette.glowColor"
                                            stop-opacity="0"
                                        />
                                    </radialGradient>
                                    <linearGradient
                                        id="recapWaveGrad"
                                        x1="0%"
                                        y1="0%"
                                        x2="0%"
                                        y2="100%"
                                    >
                                        <stop
                                            offset="0%"
                                            :stop-color="palette.chartFillTop"
                                            :stop-opacity="
                                                palette.chartFillTopOpacity
                                            "
                                        />
                                        <stop
                                            offset="100%"
                                            :stop-color="palette.chartFillTop"
                                            stop-opacity="0"
                                        />
                                    </linearGradient>
                                </defs>

                                <g clip-path="url(#recapCardClip)">
                                    <template
                                        v-if="themePreset !== 'transparent'"
                                    >
                                        <rect
                                            x="0"
                                            y="0"
                                            :width="frame.width"
                                            :height="frame.height"
                                            fill="url(#recapBgGrad)"
                                        />
                                        <rect
                                            x="0"
                                            y="0"
                                            :width="frame.width"
                                            :height="frame.height"
                                            fill="url(#recapGlowGrad)"
                                        />
                                        <rect
                                            x="1"
                                            y="1"
                                            :width="frame.width - 2"
                                            :height="frame.height - 2"
                                            rx="31"
                                            fill="none"
                                            :stroke="palette.frameStroke"
                                            stroke-width="2"
                                        />
                                    </template>

                                    <g>
                                        <rect
                                            :x="frame.padX"
                                            :y="frame.headerY"
                                            width="32"
                                            height="32"
                                            rx="8"
                                            :fill="palette.brandBg"
                                        />
                                        <path
                                            :d="`M${frame.padX + 7} ${frame.headerY + 21} L${frame.padX + 13} ${frame.headerY + 12} L${frame.padX + 18} ${frame.headerY + 18} L${frame.padX + 25} ${frame.headerY + 10}`"
                                            fill="none"
                                            :stroke="palette.brandStroke"
                                            stroke-width="2.5"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                        />
                                        <text
                                            :x="frame.padX + 44"
                                            :y="frame.headerY + 21"
                                            :fill="palette.textPrimary"
                                            :font-family="FONT_MONO"
                                            font-size="14"
                                            font-weight="700"
                                            letter-spacing="2"
                                        >
                                            SPLITLINE
                                        </text>
                                        <text
                                            :x="frame.width - frame.padX"
                                            :y="frame.headerY + 21"
                                            text-anchor="end"
                                            :fill="palette.textMuted"
                                            :font-family="FONT_MONO"
                                            font-size="12"
                                            font-weight="600"
                                            letter-spacing="1.6"
                                        >
                                            {{ periodPillText }}
                                        </text>
                                    </g>

                                    <RecapCardOverview
                                        v-if="cardTemplate === 'overview'"
                                        :recap="recap"
                                        :aspect="aspectPreset"
                                        :theme-preset="themePreset"
                                        :palette="palette"
                                        :frame="frame"
                                        :primary-accent="primaryAccent"
                                        :show-yoy="supportsYoyOption && showYoy"
                                        :show-highlights="
                                            supportsHighlightsOption &&
                                            showHighlights
                                        "
                                        :custom-label="trimmedCustomLabel"
                                    />
                                    <RecapCardRings
                                        v-else-if="cardTemplate === 'rings'"
                                        :recap="recap"
                                        :aspect="aspectPreset"
                                        :palette="palette"
                                        :frame="frame"
                                    />
                                    <RecapCardPersona
                                        v-else-if="cardTemplate === 'persona'"
                                        :recap="recap"
                                        :aspect="aspectPreset"
                                        :palette="palette"
                                        :frame="frame"
                                        :show-yoy="supportsYoyOption && showYoy"
                                        :privacy-mode="privacyMode"
                                    />
                                    <RecapCardHeatmap
                                        v-else
                                        :recap="recap"
                                        :aspect="aspectPreset"
                                        :palette="palette"
                                        :frame="frame"
                                        :primary-accent="primaryAccent"
                                        :privacy-mode="privacyMode"
                                    />

                                    <g>
                                        <text
                                            :x="frame.padX"
                                            :y="frame.footerY + 14"
                                            :fill="palette.textMuted"
                                            :font-family="FONT_MONO"
                                            font-size="12"
                                            font-weight="600"
                                            letter-spacing="1.6"
                                        >
                                            {{
                                                trimmedCustomLabel
                                                    ? trimmedCustomLabel.toUpperCase()
                                                    : `SPLITLINE · ${recap.selected_year}`
                                            }}
                                        </text>
                                        <text
                                            v-if="trimmedCustomLabel"
                                            :x="frame.width - frame.padX"
                                            :y="frame.footerY + 14"
                                            text-anchor="end"
                                            :fill="palette.textMuted"
                                            :font-family="FONT_MONO"
                                            font-size="12"
                                            font-weight="600"
                                            letter-spacing="1.4"
                                        >
                                            SPLITLINE ·
                                            {{ recap.selected_year }}
                                        </text>
                                    </g>
                                </g>
                            </svg>
                        </div>
                    </div>

                    <div
                        class="flex flex-col justify-between gap-5 lg:col-span-4"
                    >
                        <div class="space-y-4">
                            <div class="space-y-2">
                                <p
                                    class="font-mono text-[10px] font-semibold tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                                >
                                    Template
                                </p>
                                <div class="grid grid-cols-2 gap-1.5">
                                    <button
                                        v-for="tpl in TEMPLATE_OPTIONS"
                                        :key="tpl.value"
                                        type="button"
                                        :class="[
                                            'flex cursor-pointer items-center gap-1.5 rounded-lg border px-3 py-2 text-left text-xs font-semibold transition-colors',
                                            cardTemplate === tpl.value
                                                ? 'border-emerald-500/60 bg-emerald-500/10 text-zinc-950 dark:text-white'
                                                : 'border-zinc-200 bg-white text-zinc-600 hover:bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900/50 dark:text-zinc-300 dark:hover:bg-zinc-900',
                                        ]"
                                        @click="cardTemplate = tpl.value"
                                    >
                                        <component
                                            :is="tpl.icon"
                                            :class="['size-3.5', tpl.iconClass]"
                                        />
                                        {{ tpl.label }}
                                    </button>
                                </div>
                            </div>

                            <div class="space-y-2">
                                <p
                                    class="font-mono text-[10px] font-semibold tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                                >
                                    Aspect Ratio
                                </p>
                                <div class="grid grid-cols-3 gap-1.5">
                                    <button
                                        v-for="aspect in ASPECT_PRESETS"
                                        :key="aspect.value"
                                        type="button"
                                        :class="[
                                            'cursor-pointer rounded-lg border px-2.5 py-2 text-left transition-colors',
                                            aspectPreset === aspect.value
                                                ? 'border-emerald-500/60 bg-emerald-500/10 text-zinc-950 dark:text-white'
                                                : 'border-zinc-200 bg-white text-zinc-600 hover:bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900/50 dark:text-zinc-300 dark:hover:bg-zinc-900',
                                        ]"
                                        @click="aspectPreset = aspect.value"
                                    >
                                        <div class="text-xs font-semibold">
                                            {{ aspect.label }}
                                        </div>
                                        <div
                                            class="font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
                                        >
                                            {{ aspect.ratio }}
                                        </div>
                                    </button>
                                </div>
                            </div>

                            <div class="space-y-2">
                                <p
                                    class="font-mono text-[10px] font-semibold tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                                >
                                    Theme
                                </p>
                                <div class="grid grid-cols-2 gap-1.5">
                                    <button
                                        v-for="preset in THEME_PRESETS"
                                        :key="preset.value"
                                        type="button"
                                        :class="[
                                            'flex cursor-pointer items-center justify-between gap-2 rounded-lg border px-3 py-2 text-left text-xs font-medium transition-colors',
                                            themePreset === preset.value
                                                ? 'border-emerald-500/60 bg-emerald-500/10 text-zinc-950 dark:text-white'
                                                : 'border-zinc-200 bg-white text-zinc-600 hover:bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900/50 dark:text-zinc-300 dark:hover:bg-zinc-900',
                                        ]"
                                        @click="themePreset = preset.value"
                                    >
                                        <span class="truncate">{{
                                            preset.label
                                        }}</span>
                                        <span
                                            v-if="preset.value === 'dark'"
                                            class="size-3.5 shrink-0 rounded-full border border-zinc-600 bg-zinc-900"
                                        />
                                        <span
                                            v-else-if="preset.value === 'light'"
                                            class="size-3.5 shrink-0 rounded-full border border-zinc-300 bg-[#f7f7f5]"
                                        />
                                        <span
                                            v-else-if="
                                                preset.value === 'accent'
                                            "
                                            class="size-3.5 shrink-0 rounded-full border border-white/30"
                                            :style="{
                                                backgroundColor: primaryAccent,
                                            }"
                                        />
                                        <span
                                            v-else
                                            class="size-3.5 shrink-0 rounded-full border border-zinc-400 bg-[repeating-conic-gradient(#71717a_0%_25%,#e4e4e7_0%_50%)] bg-[length:6px_6px]"
                                        />
                                    </button>
                                </div>
                            </div>

                            <div class="space-y-2">
                                <p
                                    class="font-mono text-[10px] font-semibold tracking-widest text-zinc-500 uppercase dark:text-zinc-400"
                                >
                                    Options
                                </p>

                                <label
                                    v-if="supportsYoyOption"
                                    class="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-zinc-200/80 bg-[#f7f7f5]/60 px-3 py-2 dark:border-zinc-800 dark:bg-zinc-900/50"
                                >
                                    <span
                                        class="flex items-center gap-2 text-xs font-medium text-zinc-800 dark:text-zinc-200"
                                    >
                                        <TrendingUp
                                            class="size-3.5 text-emerald-500"
                                        />
                                        Show YoY deltas
                                    </span>
                                    <input
                                        v-model="showYoy"
                                        type="checkbox"
                                        class="size-4 accent-emerald-600"
                                    />
                                </label>

                                <label
                                    v-if="supportsHighlightsOption"
                                    class="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-zinc-200/80 bg-[#f7f7f5]/60 px-3 py-2 dark:border-zinc-800 dark:bg-zinc-900/50"
                                >
                                    <span
                                        class="flex items-center gap-2 text-xs font-medium text-zinc-800 dark:text-zinc-200"
                                    >
                                        <Sparkles
                                            class="size-3.5 text-amber-500"
                                        />
                                        Show highlights
                                    </span>
                                    <input
                                        v-model="showHighlights"
                                        type="checkbox"
                                        class="size-4 accent-emerald-600"
                                    />
                                </label>

                                <label
                                    v-if="supportsPrivacyOption"
                                    class="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-zinc-200/80 bg-[#f7f7f5]/60 px-3 py-2 dark:border-zinc-800 dark:bg-zinc-900/50"
                                >
                                    <span
                                        class="flex items-center gap-2 text-xs font-medium text-zinc-800 dark:text-zinc-200"
                                    >
                                        <Shield class="size-3.5 text-sky-500" />
                                        {{ privacyOptionLabel }}
                                    </span>
                                    <input
                                        v-model="privacyMode"
                                        type="checkbox"
                                        class="size-4 accent-emerald-600"
                                    />
                                </label>

                                <div class="space-y-1">
                                    <label
                                        for="recap-custom-label"
                                        class="block font-mono text-[10px] font-medium text-zinc-500 dark:text-zinc-400"
                                    >
                                        Name or label
                                    </label>
                                    <input
                                        id="recap-custom-label"
                                        v-model="customLabel"
                                        type="text"
                                        maxlength="32"
                                        placeholder="Optional"
                                        class="w-full rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs text-zinc-900 placeholder:text-zinc-400 focus:border-emerald-500 focus:outline-none dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500"
                                    />
                                </div>
                            </div>
                        </div>

                        <div
                            class="space-y-2 border-t border-zinc-200/80 pt-4 dark:border-zinc-800/80"
                        >
                            <button
                                type="button"
                                :disabled="isExportingPng"
                                class="flex w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-60"
                                @click="downloadPng"
                            >
                                <Download class="size-3.5" />
                                <span>
                                    {{
                                        isExportingPng
                                            ? 'Rendering PNG...'
                                            : 'Download PNG (2×)'
                                    }}
                                </span>
                            </button>

                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    :disabled="isCopyingPng"
                                    class="flex cursor-pointer items-center justify-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs font-semibold text-zinc-800 transition-colors hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700"
                                    @click="copyPngToClipboard"
                                >
                                    <Check
                                        v-if="justCopied"
                                        class="size-3.5 text-emerald-500"
                                    />
                                    <Copy v-else class="size-3.5" />
                                    <span>{{
                                        isCopyingPng
                                            ? 'Copying...'
                                            : justCopied
                                              ? 'Copied'
                                              : 'Copy PNG'
                                    }}</span>
                                </button>

                                <button
                                    type="button"
                                    class="flex cursor-pointer items-center justify-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs font-semibold text-zinc-800 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700"
                                    @click="downloadSvg"
                                >
                                    <FileCode class="size-3.5" />
                                    <span>Download SVG</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
