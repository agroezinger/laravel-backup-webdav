<?php

namespace Agroezinger\BackupWebdav\Filament\Concerns;

use Agroezinger\BackupWebdav\Filament\RunPresenter;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Agroezinger\BackupWebdav\Rotation\RemoteRotation;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\WebdavUploader;
use Livewire\Attributes\Locked;
use Throwable;

/** What is really on the WebDAV server, by tier directory. Loaded after the page, so a slow server does not hold it up. */
trait ListsRemoteArchives
{
    /** @var list<array{folder: string, label: string, size: string|null, archives: list<array{name: string, protection: string|null, folder: string, time: string, type: string, comment: string|null, size: string|null, parts: int, complete: bool}>}>|null null = not loaded */
    #[Locked]
    public ?array $remote = null;

    #[Locked]
    public ?string $remoteError = null;

    public function loadRemote(RemoteRotation $rotation, Settings $settings): void
    {
        abort_unless(static::canAccess(), 403);

        $webdav = new WebdavUploader([...$settings->webdav(), 'timeout' => 15, 'retries' => 1]);
        if (! $webdav->isConfigured()) {
            return;
        }

        $this->remote = [];
        $this->remoteError = null;

        try {
            $archives = $rotation->archives($webdav);
        } catch (Throwable $e) {
            $this->remoteError = $e->getMessage();

            return;
        }

        // Only in the history: an archive whose run is gone keeps its comment in README-BACKUP.txt alone
        $comments = BackupRun::query()->whereNotNull('comment')
            ->whereIn('remote_name', array_map(fn (array $item) => $item['archive']->name, $archives))
            ->pluck('comment', 'remote_name');

        $groups = [];
        foreach ($archives as ['archive' => $archive, 'complete' => $complete, 'protection' => $protection]) {
            $folder = (string) $archive->directories()[0];
            $bytes = $archive->bytes();
            $groups[explode('/', $folder)[0]][] = [
                'bytes' => $bytes,
                'row' => [
                    'name' => $archive->name,
                    'protection' => RunPresenter::protection($protection),
                    'folder' => $folder === '' ? $archive->name : $folder.'/',
                    'time' => RunPresenter::time($archive->date),
                    'type' => __("backup-webdav::filament.type.{$archive->type->value}"),
                    'comment' => $comments->get($archive->name),
                    'size' => $bytes === null ? null : RunPresenter::size($bytes),
                    'parts' => count($archive->parts),
                    'complete' => $complete,
                ],
            ];
        }

        // From the upload directory to the oldest tier
        foreach (['', Protection::DIRECTORY, ...array_keys($settings->rotationKeep())] as $tier) {
            if (! isset($groups[$tier])) {
                continue;
            }
            $sizes = array_column($groups[$tier], 'bytes');
            $this->remote[] = [
                'folder' => '/'.trim($webdav->directory().'/'.$tier, '/'),
                'label' => __('backup-webdav::filament.'.(match ($tier) {
                    '' => 'remote.unsorted',
                    Protection::DIRECTORY => 'protection.group',
                    default => "rotation.{$tier}",
                })),
                'size' => in_array(null, $sizes, true) ? null : RunPresenter::size(array_sum($sizes)),
                'archives' => array_column($groups[$tier], 'row'),
            ];
        }
    }
}
