import { onBeforeUnmount, type Ref, ref, watch } from 'vue';

export interface UseDebouncedSearchReturn {
    searchInput: Ref<string>;
    onSearchInput: () => void;
    submitNow: () => void;
    clearSearch: () => void;
    cancel: () => void;
    reset: () => void;
}

/**
 * Manage a debounced search input synced with an external prop source,
 * automatically cancelling pending timers on unmount or explicit submit/clear/reset
 * and preventing stale in-flight echo-backs from clobbering newer typing.
 */
export function useDebouncedSearch(
    source: () => string,
    onSearch: (query: string) => void,
    delayMs = 300,
): UseDebouncedSearchReturn {
    const searchInput = ref<string>(source());
    let timer: ReturnType<typeof setTimeout> | null = null;
    let lastSubmittedQuery: string | null = null;
    const staleSubmittedQueries = new Set<string>();

    function cancel(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function submitQuery(query: string): void {
        if (
            lastSubmittedQuery !== null &&
            lastSubmittedQuery.trim() !== query.trim()
        ) {
            staleSubmittedQueries.add(lastSubmittedQuery);
            staleSubmittedQueries.add(lastSubmittedQuery.trim());
        }

        lastSubmittedQuery = query;
        onSearch(query);
    }

    watch(source, (next) => {
        if (
            lastSubmittedQuery !== null &&
            (next === lastSubmittedQuery || next === lastSubmittedQuery.trim())
        ) {
            lastSubmittedQuery = null;
            staleSubmittedQueries.clear();

            if (timer === null && searchInput.value.trim() !== next.trim()) {
                searchInput.value = next;
            }

            return;
        }

        if (timer !== null) {
            return;
        }

        if (staleSubmittedQueries.has(next)) {
            staleSubmittedQueries.delete(next);

            return;
        }

        lastSubmittedQuery = null;
        staleSubmittedQueries.clear();

        if (next !== searchInput.value) {
            searchInput.value = next;
        }
    });

    function onSearchInput(): void {
        cancel();
        timer = setTimeout(() => {
            timer = null;
            submitQuery(searchInput.value);
        }, delayMs);
    }

    function submitNow(): void {
        cancel();
        submitQuery(searchInput.value);
    }

    function clearSearch(): void {
        cancel();
        staleSubmittedQueries.clear();
        searchInput.value = '';
        submitQuery('');
    }

    function reset(): void {
        cancel();
        lastSubmittedQuery = null;
        staleSubmittedQueries.clear();
        searchInput.value = '';
    }

    onBeforeUnmount(() => {
        cancel();
    });

    return {
        searchInput,
        onSearchInput,
        submitNow,
        clearSearch,
        cancel,
        reset,
    };
}
