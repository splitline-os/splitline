<?php

namespace App\Http\Controllers;

use App\Services\Ingestion\AutoImportService;
use Illuminate\Http\RedirectResponse;

class AutoImportController extends Controller
{
    public function scan(AutoImportService $autoImport): RedirectResponse
    {
        $directory = $autoImport->configuredDirectory();

        if ($directory === null) {
            $message = 'Auto-import folder is not configured. Set AUTO_IMPORT_DIR in your environment.';
            $this->flashToast('error', $message);

            return back()->with('status', $message);
        }

        if (! is_dir($directory)) {
            $message = "Auto-import folder does not exist: {$directory}";
            $this->flashToast('error', $message);

            return back()->with('status', $message);
        }

        if (! is_readable($directory)) {
            $message = "Auto-import folder is not readable: {$directory}";
            $this->flashToast('error', $message);

            return back()->with('status', $message);
        }

        $result = $autoImport->scan();

        if ($result['busy']) {
            $message = 'An auto-import folder scan is already running. Try again in a moment.';
            $this->flashToast('warning', $message);

            return back()->with('status', $message);
        }

        $message = sprintf(
            'Scanned import folder: %d imported, %d skipped, %d failed.',
            $result['created'],
            $result['skipped'],
            $result['failed'],
        );

        if ($result['deferred_recent'] > 0) {
            $message .= sprintf(
                ' %d %s still settling and will be imported on the next scan.',
                $result['deferred_recent'],
                $result['deferred_recent'] === 1 ? 'file is' : 'files are',
            );
        }

        $toastType = match (true) {
            $result['failed'] > 0 && $result['created'] === 0 => 'error',
            $result['failed'] > 0 => 'warning',
            $result['created'] === 0 => 'info',
            default => 'success',
        };

        $this->flashToast($toastType, $message);

        return back()->with('status', $message);
    }
}
