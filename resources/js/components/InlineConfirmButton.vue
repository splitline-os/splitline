<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';

const props = withDefaults(
    defineProps<{
        busy?: boolean;
        prompt?: string;
        cancelLabel?: string;
        confirmLabel?: string;
        busyLabel?: string;
        confirmAriaLabel?: string;
        size?: 'xs' | 'sm';
        framed?: boolean;
    }>(),
    {
        busy: false,
        prompt: undefined,
        cancelLabel: 'Cancel',
        confirmLabel: 'Confirm',
        busyLabel: 'Deleting...',
        confirmAriaLabel: undefined,
        size: 'xs',
        framed: false,
    },
);

const emit = defineEmits<{
    confirm: [];
    cancel: [];
}>();

const cancelButtonRef = ref<HTMLButtonElement | null>(null);

const buttonSizeClass = computed<string>(() =>
    props.size === 'sm' ? 'h-7 px-2.5 text-[11px]' : 'px-2 py-1 text-[10px]',
);

function handleEscape(): void {
    if (!props.busy) {
        emit('cancel');
    }
}

onMounted(async () => {
    await nextTick();
    cancelButtonRef.value?.focus();
});
</script>

<template>
    <div
        :class="
            framed
                ? 'inline-flex items-center gap-1.5 rounded-lg border border-rose-500/35 bg-rose-500/10 px-2.5 py-1'
                : 'inline-flex items-center gap-1.5'
        "
        @keydown.escape.stop.prevent="handleEscape"
    >
        <span
            v-if="prompt"
            class="font-mono text-[11px] font-medium text-rose-700 dark:text-rose-300"
        >
            {{ prompt }}
        </span>
        <button
            ref="cancelButtonRef"
            type="button"
            :disabled="busy"
            :class="[
                'inline-flex cursor-pointer items-center justify-center rounded-md border border-zinc-200 bg-white font-mono font-medium text-zinc-600 transition-colors hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800',
                buttonSizeClass,
            ]"
            @click="emit('cancel')"
        >
            {{ cancelLabel }}
        </button>
        <button
            type="button"
            :disabled="busy"
            :aria-label="confirmAriaLabel"
            :class="[
                'inline-flex cursor-pointer items-center justify-center rounded-md border border-transparent bg-rose-600 font-mono font-medium text-white transition-colors hover:bg-rose-700 disabled:cursor-not-allowed disabled:opacity-60',
                buttonSizeClass,
            ]"
            @click="emit('confirm')"
        >
            {{ busy ? busyLabel : confirmLabel }}
        </button>
    </div>
</template>
