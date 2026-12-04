import { type MaybeRefOrGetter, onBeforeUnmount, toValue, watch } from 'vue';

export type DismissReason = 'outside' | 'escape';

export type FocusableElement = HTMLElement | SVGElement;

export interface UseDismissableOptions {
    isOpen: MaybeRefOrGetter<boolean>;
    containers:
        | MaybeRefOrGetter<HTMLElement | null | undefined>
        | ReadonlyArray<MaybeRefOrGetter<HTMLElement | null | undefined>>;
    onDismiss: (reason: DismissReason) => void;
    restoreFocusTo?: MaybeRefOrGetter<FocusableElement | null | undefined>;
    ignoreSelector?: string;
    capture?: boolean;
    stopEscapePropagation?: boolean;
}

const activeDismissableStack: symbol[] = [];
const handledEscapeEvents = new WeakSet<KeyboardEvent>();

function pushDismissable(id: symbol): void {
    const existingIndex = activeDismissableStack.indexOf(id);

    if (existingIndex !== -1) {
        activeDismissableStack.splice(existingIndex, 1);
    }

    activeDismissableStack.push(id);
}

function removeDismissable(id: symbol): void {
    const index = activeDismissableStack.indexOf(id);

    if (index !== -1) {
        activeDismissableStack.splice(index, 1);
    }
}

/**
 * Dismiss an open popover, menu, or panel on outside pointerdown or Escape key,
 * with topmost-stack Escape handling, safe focus restoration, and automatic listener lifecycle management.
 */
export function useDismissable(options: UseDismissableOptions): void {
    const capture = options.capture ?? false;
    const entryId = Symbol('dismissable');
    let attached = false;

    function resolveContainers(): HTMLElement[] {
        const rawList = Array.isArray(options.containers)
            ? options.containers
            : [options.containers];

        const resolved: HTMLElement[] = [];

        for (const item of rawList) {
            const el = toValue(item);

            if (el) {
                resolved.push(el);
            }
        }

        return resolved;
    }

    function onDocumentPointerDown(event: PointerEvent): void {
        if (!toValue(options.isOpen)) {
            return;
        }

        const target = event.target as Node | null;

        if (!target) {
            return;
        }

        if (
            options.ignoreSelector &&
            target instanceof Element &&
            target.closest(options.ignoreSelector)
        ) {
            return;
        }

        const containers = resolveContainers();

        if (containers.some((el) => el.contains(target))) {
            return;
        }

        options.onDismiss('outside');
    }

    function onDocumentKeyDown(event: KeyboardEvent): void {
        if (
            event.key !== 'Escape' ||
            !toValue(options.isOpen) ||
            handledEscapeEvents.has(event)
        ) {
            return;
        }

        if (
            activeDismissableStack.length > 0 &&
            activeDismissableStack[activeDismissableStack.length - 1] !==
                entryId
        ) {
            return;
        }

        handledEscapeEvents.add(event);

        if (options.stopEscapePropagation) {
            event.stopPropagation();
        }

        const activeElement = document.activeElement;
        const containers = resolveContainers();
        const restoreTarget = options.restoreFocusTo
            ? (toValue(options.restoreFocusTo) ?? null)
            : null;
        const shouldRestoreFocus =
            restoreTarget !== null &&
            (activeElement === null ||
                activeElement === document.body ||
                activeElement === document.documentElement ||
                activeElement === restoreTarget ||
                containers.some((el) => el.contains(activeElement)));

        options.onDismiss('escape');

        if (shouldRestoreFocus && restoreTarget.isConnected) {
            restoreTarget.focus();
        }
    }

    function attach(): void {
        if (attached || typeof document === 'undefined') {
            return;
        }

        pushDismissable(entryId);
        document.addEventListener(
            'pointerdown',
            onDocumentPointerDown,
            capture,
        );
        document.addEventListener('keydown', onDocumentKeyDown, capture);
        attached = true;
    }

    function detach(): void {
        removeDismissable(entryId);

        if (!attached || typeof document === 'undefined') {
            return;
        }

        document.removeEventListener(
            'pointerdown',
            onDocumentPointerDown,
            capture,
        );
        document.removeEventListener('keydown', onDocumentKeyDown, capture);
        attached = false;
    }

    watch(
        () => toValue(options.isOpen),
        (open) => {
            if (open) {
                attach();
            } else {
                detach();
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(() => {
        detach();
    });
}
