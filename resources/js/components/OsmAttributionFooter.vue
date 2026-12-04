<script setup lang="ts">
withDefaults(
    defineProps<{
        show?: boolean;
        includeOdbl?: boolean;
    }>(),
    {
        show: true,
        includeOdbl: true,
    },
);
</script>

<template>
    <p
        v-if="show"
        class="text-right font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
    >
        Place names &copy;
        <a
            href="https://www.openstreetmap.org/copyright"
            target="_blank"
            rel="noopener noreferrer"
            class="underline decoration-zinc-300 underline-offset-2 transition-colors hover:text-zinc-700 dark:decoration-zinc-700 dark:hover:text-zinc-200"
        >
            {{
                includeOdbl
                    ? 'OpenStreetMap contributors (ODbL)'
                    : 'OpenStreetMap contributors'
            }}
        </a>
    </p>
</template>
