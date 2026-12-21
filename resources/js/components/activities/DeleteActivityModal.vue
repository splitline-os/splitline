<script setup lang="ts">
import { Trash2, X } from '@lucide/vue';
import { nextTick, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue';
import { useBodyScrollLock } from '@/composables/useBodyScrollLock';

const props = withDefaults(
    defineProps<{
        open: boolean;
        activityName: string;
        isExcluded?: boolean;
        deleting?: boolean;
        onRestoreFocus?: () => void;
    }>(),
    {
        isExcluded: false,
        deleting: false,
        onRestoreFocus: undefined,
    },
);

const emit = defineEmits<{
    close: [];
    confirm: [];
}>();

const panelRef = ref<HTMLElement | null>(null);
const closeButtonRef = ref<HTMLButtonElement | null>(null);
let previousFocus: HTMLElement | null = null;

useBodyScrollLock(toRef(props, 'open'));

const FOCUSABLE_SELECTOR =
    'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]):not([disabled])';

function requestClose(): void {
    if (!props.deleting) {
        emit('close');
    }
}

function handleKeyDown(event: KeyboardEvent): void {
    if (!props.open) {
        return;
    }

    if (event.key === 'Escape') {
        requestClose();

        return;
    }

    if (event.key !== 'Tab') {
        return;
    }

    const panel = panelRef.value;

    if (!panel) {
        return;
    }

    const focusables = Array.from(
        panel.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR),
    ).filter((el) => el.getClientRects().length > 0);

    if (focusables.length === 0) {
        event.preventDefault();

        return;
    }

    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    const active = document.activeElement;

    if (event.shiftKey) {
        if (!panel.contains(active) || active === first) {
            event.preventDefault();
            last.focus();
        }
    } else if (!panel.contains(active) || active === last) {
        event.preventDefault();
        first.focus();
    }
}

watch(
    () => props.open,
    async (isOpen) => {
        if (typeof document === 'undefined') {
            return;
        }

        if (isOpen) {
            previousFocus =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
            await nextTick();
            closeButtonRef.value?.focus();
        } else {
            if (previousFocus?.isConnected) {
                previousFocus.focus();
            } else {
                props.onRestoreFocus?.();
            }

            previousFocus = null;
        }
    },
);

onMounted(() => {
    document.addEventListener('keydown', handleKeyDown);
});

onBeforeUnmount(() => {
    document.removeEventListener('keydown', handleKeyDown);
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open"
            role="dialog"
            aria-modal="true"
            aria-labelledby="delete-activity-title"
            class="fixed inset-0 z-50 flex items-center justify-center bg-zinc-950/60 p-4 backdrop-blur-xs"
            @click.self="requestClose"
        >
            <div
                ref="panelRef"
                class="w-full max-w-md rounded-xl border border-zinc-200/90 bg-white p-5 shadow-2xl dark:border-zinc-800/90 dark:bg-[#141417]"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <span
                            class="inline-flex size-8 items-center justify-center rounded-lg bg-rose-500/10 text-rose-600 dark:text-rose-400"
                        >
                            <Trash2 class="size-4" />
                        </span>
                        <h2
                            id="delete-activity-title"
                            class="text-base font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            Delete activity permanently?
                        </h2>
                    </div>
                    <button
                        ref="closeButtonRef"
                        type="button"
                        :disabled="deleting"
                        aria-label="Close dialog"
                        class="cursor-pointer rounded-md p-1 text-zinc-400 transition-colors hover:bg-zinc-100 hover:text-zinc-700 disabled:opacity-50 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
                        @click="requestClose"
                    >
                        <X class="size-4" />
                    </button>
                </div>

                <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-400">
                    <span class="font-medium text-zinc-900 dark:text-zinc-100">
                        {{ activityName }}
                    </span>
                    and all of its stored telemetry, streams, weather, best
                    efforts, route links, segment efforts, and cached FIT files
                    will be permanently removed from Splitline.
                </p>

                <ul
                    class="mt-3 space-y-1.5 rounded-lg border border-zinc-200/80 bg-[#f7f7f5] px-3.5 py-2.5 text-xs text-zinc-600 dark:border-zinc-800/80 dark:bg-zinc-900/60 dark:text-zinc-400"
                >
                    <li>• This action cannot be undone.</li>
                    <li>
                        • Delete it from Garmin Connect or your import folder
                        first, or future syncs will import it again.
                    </li>
                    <li v-if="!isExcluded">
                        • Want to hide it without deleting it at the source? Use
                        Exclude from stats instead.
                    </li>
                </ul>

                <div class="mt-5 flex items-center justify-end gap-2">
                    <button
                        type="button"
                        :disabled="deleting"
                        class="inline-flex h-8 cursor-pointer items-center rounded-lg border border-zinc-200/90 bg-white px-3 font-mono text-xs font-medium text-zinc-700 transition-colors hover:bg-zinc-50 disabled:opacity-60 dark:border-zinc-800/90 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800"
                        @click="requestClose"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        :disabled="deleting"
                        class="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-lg bg-rose-600 px-3 font-mono text-xs font-medium text-white transition-colors hover:bg-rose-700 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-rose-500 dark:hover:bg-rose-600"
                        @click="emit('confirm')"
                    >
                        <Trash2 class="size-3.5" />
                        <span>
                            {{
                                deleting ? 'Deleting...' : 'Delete permanently'
                            }}
                        </span>
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
