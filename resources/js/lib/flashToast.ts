import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FlashToast } from '@/types/ui';

const TOAST_HANDLERS: Record<FlashToast['type'], (message: string) => unknown> =
    {
        success: toast.success,
        info: toast.info,
        warning: toast.warning,
        error: toast.error,
    };

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const data = event.detail.flash?.toast;

        if (!data || !data.message) {
            return;
        }

        const handler = Object.hasOwn(TOAST_HANDLERS, data.type)
            ? TOAST_HANDLERS[data.type]
            : null;

        if (handler) {
            handler(data.message);
        } else {
            toast(data.message);
        }
    });
}
