<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RotationTier;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\WebdavUploader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Sorts the uploaded archives into daily/, weekly/, … on the WebDAV server and deletes the expired ones. Each archive is
 * stored once and moves on when it gets older.
 *
 * Works from what is really on the server, not from the history. It can be interrupted at any point, the next run
 * finishes the rest. Files that do not carry the name of a backup of this app are never touched.
 */
final class RemoteRotation
{
    public function __construct(private readonly Settings $settings) {}

    public function isActive(): bool
    {
        return $this->settings->rotationEnabled()
            && array_sum($this->settings->rotationKeep()) > 0
            && WebdavUploader::fromConfig()->isConfigured();
    }

    /**
     * What would happen now; changes nothing.
     *
     * @return list<RotationStep> newest first
     */
    public function plan(): array
    {
        return $this->steps($this->scan(WebdavUploader::fromConfig())[0]);
    }

    /** @return list<RotationStep> what was done, newest first */
    public function run(): array
    {
        $webdav = WebdavUploader::fromConfig();
        [$archives, $missing] = $this->scan($webdav);
        $steps = $this->steps($archives);

        // Deleting comes last: if anything goes wrong before, there is too much on the server, never too little
        foreach ($steps as $step) {
            if ($step->action() === 'move') {
                $tier = $step->tier->value;
                if (in_array($tier, $missing, true)) {
                    $webdav->ensureDirectory($this->path($webdav, $tier));
                    $missing = array_diff($missing, [$tier]);
                }
                $this->move($webdav, $step->archive, $tier);
            }
            if (in_array($step->action(), ['move', 'keep'], true)) {
                $this->record($step->archive, ['remote_folder' => $step->tier->value]);
            }
        }

        foreach ($steps as $step) {
            if ($step->action() === 'delete') {
                $this->delete($webdav, $step->archive);
                $this->record($step->archive, ['remote_deleted_at' => now()]);
            }
        }

        $count = array_count_values(array_map(fn (RotationStep $step) => $step->action(), $steps));
        Log::info('Backup: WebDAV rotation done', $count);
        if (isset($count['skip'])) {
            Log::warning('Backup: incomplete archives on the WebDAV server were left alone', [
                'archives' => array_values(array_map(fn (RotationStep $step) => $step->archive->name, array_filter($steps, fn (RotationStep $step) => $step->skipped))),
            ]);
        }

        return $steps;
    }

    /**
     * Any directory that cannot be listed stops the rotation here, before something is changed.
     *
     * @return array{0: array<string, RemoteArchive>, 1: list<string>} archives by name, and missing tier directories
     */
    private function scan(WebdavUploader $webdav): array
    {
        $archives = [];
        $missing = [];

        // All tiers, also unused ones: after a change of the settings their archives have to move on
        foreach (['', ...array_column(RotationTier::cases(), 'value')] as $folder) {
            $files = $webdav->files($this->path($webdav, $folder));
            if ($files === null) {
                $missing[] = $folder;
            }

            foreach ($files ?? [] as $file => $bytes) {
                if ([$archive, $part] = RemoteArchive::parse((string) $file)) {
                    $archives[$archive->name] ??= $archive;
                    $archives[$archive->name]->parts[$part][$folder] = $bytes;
                }
            }
        }

        return [$archives, $missing];
    }

    /**
     * @param  array<string, RemoteArchive>  $archives
     * @return list<RotationStep>
     */
    private function steps(array $archives): array
    {
        $runs = new Collection;
        foreach (array_chunk(array_keys($archives), 500) as $names) {
            $runs = $runs->union(BackupRun::query()->whereIn('remote_name', $names)->get()->keyBy('remote_name'));
        }

        $steps = [];
        $complete = [];
        foreach ($archives as $name => $archive) {
            $run = $runs->get($name);
            // The upload was given up and cannot continue without the local archive
            $abandoned = $run !== null && $run->uploaded_at === null && $run->status->isFinished() && ! $run->hasLocalArchive();

            if ($abandoned || $archive->isPartlyDeleted()) {
                $steps[] = new RotationStep($archive, null);
            } elseif ($archive->isComplete($run)) {
                $complete[$archive->type->value][$name] = $archive->date;
            } else {
                $steps[] = new RotationStep($archive, null, skipped: true);
            }
        }

        // Each type on its own: a database backup must not push out a full one
        foreach (BackupType::cases() as $type) {
            foreach (RotationPlan::make($complete[$type->value] ?? [], $this->settings->rotationKeep()) as $name => $tier) {
                $steps[] = new RotationStep($archives[$name], $tier);
            }
        }

        usort($steps, fn (RotationStep $a, RotationStep $b) => $b->archive->date <=> $a->archive->date);

        return $steps;
    }

    private function move(WebdavUploader $webdav, RemoteArchive $archive, string $tier): void
    {
        foreach ($archive->parts as $part => $copies) {
            $file = WebdavUploader::partName($archive->name, $part);

            // Two copies: the server was interrupted while moving, the bigger one is whole
            arsort($copies);
            $complete = array_key_exists($tier, $copies) && $copies[$tier] === max($copies);
            $source = $complete ? $tier : (string) array_key_first($copies);
            if ($source !== $tier) {
                $webdav->move($this->path($webdav, $source), $this->path($webdav, $tier), $file);
            }

            foreach (array_diff(array_keys($copies), [$tier, $source]) as $folder) {
                $webdav->delete($this->path($webdav, (string) $folder), $file);
            }
        }
    }

    private function delete(WebdavUploader $webdav, RemoteArchive $archive): void
    {
        ksort($archive->parts); // part 1 first, see RemoteArchive::isPartlyDeleted()
        foreach ($archive->parts as $part => $copies) {
            foreach (array_keys($copies) as $folder) {
                $webdav->delete($this->path($webdav, (string) $folder), WebdavUploader::partName($archive->name, $part));
            }
        }
    }

    /** @param  array<string, mixed>  $values */
    private function record(RemoteArchive $archive, array $values): void
    {
        BackupRun::query()->where('remote_name', $archive->name)->update($values);
    }

    private function path(WebdavUploader $webdav, string $folder): string
    {
        return trim($webdav->directory().'/'.$folder, '/');
    }
}
