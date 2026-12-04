<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Moon, RefreshCw, Settings, Sun, X } from '@lucide/vue';
import type { Component } from 'vue';
import SplitlineMark from '@/components/SplitlineMark.vue';

export interface StudioNavChild {
    key: string;
    label: string;
    href: string;
    icon: Component;
    accentHex?: string;
}

export interface StudioNavItem {
    key: string;
    label: string;
    href: string;
    icon: Component;
    accentHex?: string;
    exact?: boolean;
    activePrefixes?: string[];
    children?: StudioNavChild[];
}

export interface StudioNavGroup {
    title: string;
    items: StudioNavItem[];
}

const props = withDefaults(
    defineProps<{
        appName: string;
        appVersion: string;
        dashboardHref: string;
        settingsHref: string;
        navGroups: StudioNavGroup[];
        isNavActive: (
            item: Pick<
                StudioNavItem,
                'href' | 'exact' | 'activePrefixes' | 'children'
            >,
        ) => boolean;
        isSyncing: boolean;
        isSyncFailed: boolean;
        isProviderConfigured: boolean;
        syncLabel: string;
        syncDotClass: string;
        syncErrorMessage?: string | null;
        syncButtonTooltip?: string;
        lastSyncedLabel: string;
        hasActiveEnrichments: boolean;
        activeEnrichmentJobs: number;
        enrichmentTooltip?: string;
        isDarkMode?: boolean;
        showThemeToggle?: boolean;
        showCloseButton?: boolean;
        scrollableNav?: boolean;
    }>(),
    {
        syncErrorMessage: null,
        syncButtonTooltip: undefined,
        enrichmentTooltip: undefined,
        isDarkMode: false,
        showThemeToggle: false,
        showCloseButton: false,
        scrollableNav: false,
    },
);

const emit = defineEmits<{
    close: [];
    triggerSync: [];
    toggleTheme: [];
}>();

function handleNavLinkClick(event: MouseEvent): void {
    if (
        !props.showCloseButton ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey ||
        event.button !== 0
    ) {
        return;
    }

    emit('close');
}
</script>

<template>
    <div
        :class="[
            'flex flex-1 flex-col justify-between',
            scrollableNav ? 'min-h-0' : 'min-h-full',
        ]"
    >
        <div :class="scrollableNav ? 'overflow-y-auto' : undefined">
            <div
                :class="
                    showCloseButton
                        ? 'flex items-center justify-between px-2.5 py-2'
                        : undefined
                "
            >
                <Link
                    :href="dashboardHref"
                    prefetch
                    :class="
                        showCloseButton
                            ? 'flex items-center gap-2.5'
                            : 'flex items-center gap-2.5 px-2.5 py-2'
                    "
                    @click="handleNavLinkClick"
                >
                    <SplitlineMark />
                    <span class="text-sm font-semibold tracking-tight">
                        {{ appName }}
                    </span>
                </Link>
                <button
                    v-if="showCloseButton"
                    type="button"
                    class="inline-flex size-7 cursor-pointer items-center justify-center rounded-md text-zinc-500 transition-colors hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                    aria-label="Close navigation menu"
                    @click="emit('close')"
                >
                    <X class="size-4" />
                </button>
            </div>

            <nav class="mt-5 space-y-5">
                <div v-for="group in navGroups" :key="group.title">
                    <p
                        class="px-2.5 font-mono text-[10px] tracking-widest text-zinc-400 uppercase dark:text-zinc-500"
                    >
                        {{ group.title }}
                    </p>
                    <div class="mt-1.5 space-y-0.5">
                        <template v-for="item in group.items" :key="item.key">
                            <Link
                                :href="item.href"
                                prefetch
                                :aria-current="
                                    isNavActive(item) ? 'page' : undefined
                                "
                                :class="[
                                    'flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-medium transition-colors',
                                    isNavActive(item)
                                        ? 'bg-zinc-100 text-zinc-950 dark:bg-zinc-800 dark:text-white'
                                        : 'text-zinc-600 hover:bg-zinc-100/70 hover:text-zinc-950 dark:text-zinc-400 dark:hover:bg-zinc-800/60 dark:hover:text-white',
                                ]"
                                @click="handleNavLinkClick"
                            >
                                <component
                                    :is="item.icon"
                                    class="size-4 shrink-0"
                                    :style="
                                        item.accentHex
                                            ? { color: item.accentHex }
                                            : undefined
                                    "
                                />
                                <span class="truncate">{{ item.label }}</span>
                            </Link>

                            <div
                                v-if="item.children && item.children.length > 0"
                                class="mt-0.5 ml-3 space-y-0.5 border-l border-zinc-200/80 pl-2.5 dark:border-zinc-800"
                            >
                                <Link
                                    v-for="child in item.children"
                                    :key="child.key"
                                    :href="child.href"
                                    prefetch
                                    :aria-current="
                                        isNavActive({ href: child.href })
                                            ? 'page'
                                            : undefined
                                    "
                                    :class="[
                                        'flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-xs font-medium transition-colors',
                                        isNavActive({ href: child.href })
                                            ? 'bg-zinc-100 text-zinc-950 dark:bg-zinc-800 dark:text-white'
                                            : 'text-zinc-500 hover:bg-zinc-100/70 hover:text-zinc-950 dark:text-zinc-400 dark:hover:bg-zinc-800/60 dark:hover:text-white',
                                    ]"
                                    @click="handleNavLinkClick"
                                >
                                    <component
                                        :is="child.icon"
                                        class="size-3.5 shrink-0"
                                        :style="
                                            child.accentHex
                                                ? { color: child.accentHex }
                                                : undefined
                                        "
                                    />
                                    <span class="truncate">{{
                                        child.label
                                    }}</span>
                                </Link>
                            </div>
                        </template>
                    </div>
                </div>
            </nav>
        </div>

        <!-- Rail Footer -->
        <div class="mt-4 space-y-2.5">
            <div
                class="rounded-lg border border-zinc-200 bg-[#f7f7f5] p-3 dark:border-zinc-800 dark:bg-zinc-900/60"
                :title="
                    isSyncFailed && syncErrorMessage
                        ? syncErrorMessage
                        : syncButtonTooltip
                "
            >
                <div
                    class="flex items-center justify-between font-mono text-[11px]"
                >
                    <span
                        class="flex items-center gap-1.5 text-zinc-700 dark:text-zinc-300"
                    >
                        <span
                            :class="['size-1.5 rounded-full', syncDotClass]"
                        />
                        {{ syncLabel }}
                    </span>
                    <span class="text-zinc-400 dark:text-zinc-500">
                        {{ lastSyncedLabel }}
                    </span>
                </div>
                <p
                    v-if="isSyncFailed && syncErrorMessage"
                    class="mt-1.5 line-clamp-2 text-[10px] leading-snug text-rose-600 dark:text-rose-400"
                >
                    {{ syncErrorMessage }}
                </p>
                <Link
                    v-if="hasActiveEnrichments"
                    :href="settingsHref"
                    prefetch
                    class="mt-1.5 flex items-center gap-1.5 font-mono text-[10px] text-sky-600 transition-colors hover:text-sky-700 dark:text-sky-400 dark:hover:text-sky-300"
                    :title="enrichmentTooltip"
                    @click="handleNavLinkClick"
                >
                    <span
                        class="size-1.5 animate-pulse rounded-full bg-sky-500"
                    />
                    <span class="truncate tabular-nums">
                        Processing · {{ activeEnrichmentJobs }}
                        {{ activeEnrichmentJobs === 1 ? 'job' : 'jobs' }}
                    </span>
                </Link>
                <button
                    type="button"
                    :disabled="isSyncing || !isProviderConfigured"
                    class="mt-2.5 flex w-full cursor-pointer items-center justify-center gap-1.5 rounded-md border border-zinc-200 bg-white py-1.5 text-xs font-medium text-zinc-900 transition-colors hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700"
                    @click="emit('triggerSync')"
                >
                    <RefreshCw
                        :class="['size-3', isSyncing && 'animate-spin']"
                    />
                    {{ isSyncing ? 'Syncing...' : 'Sync Now' }}
                </button>
            </div>

            <div class="flex items-center justify-between gap-1.5">
                <Link
                    :href="settingsHref"
                    prefetch
                    :aria-current="
                        isNavActive({ href: settingsHref }) ? 'page' : undefined
                    "
                    :class="[
                        'flex flex-1 items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs font-medium transition-colors',
                        isNavActive({ href: settingsHref })
                            ? 'bg-zinc-100 text-zinc-950 dark:bg-zinc-800 dark:text-white'
                            : 'text-zinc-500 hover:bg-zinc-100/70 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800/60 dark:hover:text-zinc-100',
                    ]"
                    @click="handleNavLinkClick"
                >
                    <Settings class="size-3.5" />
                    <span>Settings</span>
                </Link>
                <button
                    v-if="showThemeToggle"
                    type="button"
                    class="inline-flex size-7 cursor-pointer items-center justify-center rounded-lg border border-zinc-200 bg-white text-zinc-600 transition-colors hover:bg-zinc-50 hover:text-zinc-900 dark:border-zinc-800 dark:bg-zinc-900/60 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                    :aria-label="
                        isDarkMode
                            ? 'Switch to light mode'
                            : 'Switch to dark mode'
                    "
                    :title="
                        isDarkMode
                            ? 'Switch to light mode'
                            : 'Switch to dark mode'
                    "
                    @click="emit('toggleTheme')"
                >
                    <Sun v-if="isDarkMode" class="size-3.5" />
                    <Moon v-else class="size-3.5" />
                </button>
            </div>

            <div
                class="flex items-center justify-between gap-2 px-2.5 pt-0.5 font-mono text-[10px] text-zinc-500 dark:text-zinc-400"
            >
                <span>Version</span>
                <span class="truncate" :title="appVersion">
                    {{ appVersion }}
                </span>
            </div>
        </div>
    </div>
</template>
