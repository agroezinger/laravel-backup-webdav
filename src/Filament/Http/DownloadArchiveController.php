<?php

namespace Agroezinger\BackupWebdav\Filament\Http;

use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\LocalArchives;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a local archive. A normal route behind the panel's login, because Livewire would load the whole file into
 * memory. Takes the id of a run, never a path.
 */
final class DownloadArchiveController
{
    public function __invoke(LocalArchives $archives, int $run): StreamedResponse
    {
        Gate::authorize('download-backup');

        $backup = BackupRun::query()->findOrFail($run);
        abort_unless($archives->exists($backup), 404);

        // Output buffers would collect the archive in memory
        if (! app()->runningUnitTests()) {
            while (ob_get_level() > 0 && @ob_end_clean());
        }

        return Storage::disk($backup->disk)->download($backup->path, basename($backup->path));
    }
}
