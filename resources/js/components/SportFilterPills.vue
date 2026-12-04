<script setup lang="ts">
import { computed } from 'vue';
import { useSports } from '@/lib/sports';

export interface SportFilterPillOption {
    key: string;
    label?: string;
    short_label?: string;
    accent_hex?: string | null;
    count?: number;
}

const props = withDefaults(
    defineProps<{
        options: SportFilterPillOption[];
        selected: string | null;
        allLabel?: string;
        allDot?: boolean;
        showAll?: boolean;
        size?: 'sm' | 'md';
        labelMode?: 'short' | 'full';
        ariaLabel?: string;
    }>(),
    {
        allLabel: 'All',
        allDot: undefined,
        showAll: true,
        size: 'sm',
        labelMode: undefined,
        ariaLabel: undefined,
    },
);

const emit = defineEmits<{
    select: [sport: string | null];
}>();

const { getSportMeta, isKnownSportKey } = useSports();

const isAllSelected = computed<boolean>(
    () =>
        props.selected === null ||
        props.selected === '' ||
        props.selected === 'all',
);

const showAllDot = computed<boolean>(() =>
    props.allDot !== undefined ? props.allDot : props.size === 'md',
);

const effectiveLabelMode = computed<'short' | 'full'>(
    () => props.labelMode ?? (props.size === 'md' ? 'full' : 'short'),
);

const containerClass = computed<string>(() =>
    props.size === 'md'
        ? 'flex flex-wrap items-center gap-1.5'
        : 'flex flex-wrap items-center gap-1',
);

const pillBaseClass = computed<string>(() =>
    props.size === 'md'
        ? 'inline-flex cursor-pointer items-center gap-1.5 rounded-lg border px-2.5 py-1.5 font-mono text-[11px] font-medium transition-colors'
        : 'inline-flex cursor-pointer items-center gap-1.5 rounded-md border px-2 py-1 font-mono text-[11px] font-medium tabular-nums transition-colors',
);

const activeClasses =
    'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-950';

const inactiveClasses = computed<string>(() =>
    props.size === 'md'
        ? 'border-zinc-200/90 bg-white text-zinc-600 hover:border-zinc-300 hover:text-zinc-950 dark:border-zinc-800/90 dark:bg-zinc-900/50 dark:text-zinc-400 dark:hover:border-zinc-700 dark:hover:text-zinc-100'
        : 'border-zinc-200/80 text-zinc-600 hover:border-zinc-300 hover:text-zinc-900 dark:border-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-100',
);

function isOptionSelected(key: string): boolean {
    if (props.selected === null || (props.showAll && isAllSelected.value)) {
        return false;
    }

    const normalizedSelected = props.selected.trim().toLowerCase();
    const normalizedKey = key.trim().toLowerCase();

    if (normalizedSelected === normalizedKey) {
        return true;
    }

    if (
        !isKnownSportKey(normalizedSelected) ||
        !isKnownSportKey(normalizedKey)
    ) {
        return false;
    }

    return (
        getSportMeta(normalizedSelected).key.toLowerCase() ===
        getSportMeta(normalizedKey).key.toLowerCase()
    );
}

function optionLabel(option: SportFilterPillOption): string {
    if (effectiveLabelMode.value === 'full') {
        return option.label || option.short_label || option.key;
    }

    return option.short_label || option.label || option.key;
}
</script>

<template>
    <div
        :class="containerClass"
        :role="ariaLabel ? 'group' : undefined"
        :aria-label="ariaLabel"
    >
        <button
            v-if="showAll"
            type="button"
            :aria-pressed="isAllSelected"
            :class="[
                pillBaseClass,
                isAllSelected ? activeClasses : inactiveClasses,
            ]"
            @click="emit('select', null)"
        >
            <span
                v-if="showAllDot"
                class="size-1.5 rounded-full bg-zinc-400 dark:bg-zinc-500"
            />
            <span>{{ allLabel }}</span>
        </button>
        <button
            v-for="option in options"
            :key="option.key"
            type="button"
            :aria-pressed="isOptionSelected(option.key)"
            :class="[
                pillBaseClass,
                isOptionSelected(option.key) ? activeClasses : inactiveClasses,
            ]"
            @click="emit('select', option.key)"
        >
            <span
                class="size-1.5 rounded-full"
                :class="
                    option.accent_hex
                        ? undefined
                        : 'bg-zinc-400 dark:bg-zinc-500'
                "
                :style="
                    option.accent_hex
                        ? { backgroundColor: option.accent_hex }
                        : undefined
                "
            />
            <span>{{ optionLabel(option) }}</span>
            <span v-if="option.count !== undefined" class="opacity-65">
                {{ option.count }}
            </span>
        </button>
    </div>
</template>
