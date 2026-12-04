<?php

namespace App\Http\Controllers;

use Inertia\Inertia;

abstract class Controller
{
    /**
     * Flash a toast notification to the next Inertia response.
     *
     * @param  'success'|'info'|'warning'|'error'  $type
     */
    protected function flashToast(string $type, string $message): void
    {
        Inertia::flash('toast', [
            'type' => $type,
            'message' => $message,
        ]);
    }
}
