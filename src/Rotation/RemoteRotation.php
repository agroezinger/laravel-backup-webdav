<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RotationTier;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\WebdavUploader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sorts the uploaded archives into daily/2026-12-15/, weekly/2026-12-06/, … on the WebDAV server and deletes the expired
 * ones. Each archive is stored once and moves on when it gets older. Directories that become empty are removed.
 *
 * Protected archives are kept in protected/ and do not count for the tiers, see Protection.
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

    /**
     * Everything of this app on the server, also without the rotation; changes nothing.
     *
     * @return list<array{archive: RemoteArchive, complete: bool, protection: Protection|null}> newest first
     */
    public function archives(?WebdavUploader $webdav = null): array
    {
        $archives = $this->scan($webdav ?? WebdavUploader::fromConfig())[0];
        $runs = $this->runs($archives);
        uasort($archives, fn (RemoteArchive $a, RemoteArchive $b) => $b->date <=> $a->date);

        return array_map(fn (RemoteArchive $archive) => [
            'archive' => $archive,
            'complete' => ! $archive->isPartlyDeleted() && $archive->isComplete($runs->get($archive->name)),
            'protection' => $this->protection($archive, $runs->get($archive->name)),
        ], array_values($archives));
    }

    /** @return list<RotationStep> what was done, newest first */
    public function run(): array
    {
        $webdav = WebdavUploader::fromConfig();
        [$archives, $existing] = $this->scan($webdav);
        $steps = $this->steps($archives);

        // Deleting comes last: if anything goes wrong before, there is too much on the server, never too little
        foreach ($steps as $step) {
            if ($step->action() === 'move') {
                $folder = (string) $step->folder();
                if (! in_array($folder, $existing, true)) {
                    $webdav->ensureDirectory($this->path($webdav, $folder));
                    $existing[] = $folder;
                }
                $this->move($webdav, $step->archive, $folder);
            }
            if (in_array($step->action(), ['move', 'keep'], true)) {
                $this->record($step->archive, ['remote_folder' => $step->folder()]);
                if ($step->protection === null) {
                    BackupRun::query()->where('remote_name', $step->archive->name)
                        ->where('protection', Protection::REMOVED)->update(['protection' => null]);
                }
            }
        }

        foreach ($steps as $step) {
            if ($step->action() === 'delete' && ! $this->protectedMeanwhile($step->archive)) {
                $this->delete($webdav, $step->archive);
                $this->record($step->archive, ['remote_deleted_at' => now()]);
            }
        }

        $this->removeEmptyDirectories($webdav, $existing, $steps);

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
     * @return array{0: array<string, RemoteArchive>, 1: list<string>} archives by name, and existing date directories
     */
    private function scan(WebdavUploader $webdav): array
    {
        $archives = [];
        $existing = [];

        // All tiers, also unused ones: after a change of the settings their archives have to move on
        $folders = ['', Protection::DIRECTORY, ...array_column(RotationTier::cases(), 'value')];
        while (($folder = array_shift($folders)) !== null) {
            $entries = $webdav->entries($this->path($webdav, $folder));

            // tier/date; version 2.0 stored the archives directly in the tier directory
            if ($folder !== '' && ! str_contains($folder, '/')) {
                $pattern = $folder === Protection::DIRECTORY ? '~^\d{4}-\d\d-\d\d(_forever|_until-\d{4}-\d\d-\d\d)?$~' : '~^\d{4}-\d\d-\d\d$~';
                foreach (preg_grep($pattern, $entries['directories'] ?? []) as $date) {
                    $folders[] = $existing[] = $folder.'/'.$date;
                }
            }

            foreach ($entries['files'] ?? [] as $file => $bytes) {
                if ([$archive, $part] = RemoteArchive::parse((string) $file)) {
                    $archives[$archive->name] ??= $archive;
                    $archives[$archive->name]->parts[$part][$folder] = $bytes;
                }
            }
        }

        return [$archives, $existing];
    }

    /**
     * @param  array<string, RemoteArchive>  $archives
     * @return list<RotationStep>
     */
    private function steps(array $archives): array
    {
        $runs = $this->runs($archives);
        $steps = [];
        $complete = $expired = [];
        foreach ($archives as $name => $archive) {
            $run = $runs->get($name);
            $protection = $this->protection($archive, $run);
            $isProtected = $protection !== null && ! $protection->isExpired();
            // The upload was given up and cannot continue without the local archive
            $abandoned = $run !== null && $run->uploaded_at === null && $run->status->isFinished() && ! $run->hasLocalArchive();

            if ($abandoned || ($archive->isPartlyDeleted() && ! $isProtected)) {
                $steps[] = new RotationStep($archive, null);
            } elseif ($archive->isComplete($run)) {
                if ($isProtected) {
                    $steps[] = new RotationStep($archive, null, protection: $protection);
                } elseif ($protection !== null) {
                    $expired[$name] = $protection;
                } else {
                    $complete[$archive->type->value][$name] = $archive->date;
                }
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

        // Deleted instead of sorted in, where they could push out a regular backup. But never the last one there is
        foreach ($expired as $name => $protection) {
            $archive = $archives[$name];
            $newer = array_filter($complete[$archive->type->value] ?? [], fn ($date) => $date > $archive->date);
            $steps[] = new RotationStep($archive, null, protection: $newer === [] ? $protection : null);
        }

        usort($steps, fn (RotationStep $a, RotationStep $b) => $b->archive->date <=> $a->archive->date);

        return $steps;
    }

    /** What was set last on the page counts, else the directory. */
    private function protection(RemoteArchive $archive, ?BackupRun $run): ?Protection
    {
        return $run?->protection === null ? Protection::fromFolders($archive->directories()) : Protection::parse($run->protection);
    }

    /** Somebody may have protected it since the rotation started. */
    private function protectedMeanwhile(RemoteArchive $archive): bool
    {
        $protection = Protection::parse(BackupRun::query()->where('remote_name', $archive->name)->value('protection'));

        return $protection !== null && ! $protection->isExpired();
    }

    /**
     * @param  array<string, RemoteArchive>  $archives
     * @return Collection<string, BackupRun>
     */
    private function runs(array $archives): Collection
    {
        $runs = new Collection;
        foreach (array_chunk(array_keys($archives), 500) as $names) {
            $runs = $runs->union(BackupRun::query()->whereIn('remote_name', $names)->get()->keyBy('remote_name'));
        }

        return $runs;
    }

    private function move(WebdavUploader $webdav, RemoteArchive $archive, string $target): void
    {
        foreach ($archive->parts as $part => $copies) {
            $file = WebdavUploader::partName($archive->name, $part);

            // Two copies: the server was interrupted while moving, the bigger one is whole
            arsort($copies);
            $complete = array_key_exists($target, $copies) && $copies[$target] === max($copies);
            $source = $complete ? $target : (string) array_key_first($copies);
            if ($source !== $target) {
                $webdav->move($this->path($webdav, $source), $this->path($webdav, $target), $file);
            }

            foreach (array_diff(array_keys($copies), [$target, $source]) as $folder) {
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

    /**
     * An empty directory does no harm, so a server that refuses this does not make the rotation fail.
     *
     * @param  list<string>  $existing
     * @param  list<RotationStep>  $steps
     */
    private function removeEmptyDirectories(WebdavUploader $webdav, array $existing, array $steps): void
    {
        $used = array_map(fn (RotationStep $step) => $step->folder(), $steps);

        foreach (array_diff($existing, $used) as $folder) {
            [$tier, $date] = explode('/', $folder);
            try {
                $webdav->deleteDirectoryIfEmpty($this->path($webdav, $tier), $date);
            } catch (Throwable $e) {
                Log::warning('Backup: empty directory on the WebDAV server could not be removed', ['directory' => $folder, 'error' => $e->getMessage()]);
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
