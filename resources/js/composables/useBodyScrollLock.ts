import { type MaybeRefOrGetter, onBeforeUnmount, toValue, watch } from 'vue';

let activeLockCount = 0;
let savedBodyOverflow = '';

/**
 * Ref-counted `document.body` scroll lock so overlapping modals and drawers
 * never unlock each other or clear overflow state they did not acquire.
 */
export function useBodyScrollLock(locked: MaybeRefOrGetter<boolean>): void {
    let ownsLock = false;

    function acquire(): void {
        if (ownsLock || typeof document === 'undefined') {
            return;
        }

        if (activeLockCount === 0) {
            savedBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }

        activeLockCount += 1;
        ownsLock = true;
    }

    function release(): void {
        if (!ownsLock || typeof document === 'undefined') {
            return;
        }

        ownsLock = false;
        activeLockCount = Math.max(0, activeLockCount - 1);

        if (activeLockCount === 0) {
            document.body.style.overflow = savedBodyOverflow;
        }
    }

    watch(
        () => toValue(locked),
        (isLocked) => {
            if (isLocked) {
                acquire();
            } else {
                release();
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(() => {
        release();
    });
}
