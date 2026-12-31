<?php

namespace Agroezinger\BackupWebdav\Filament\Concerns;

use Agroezinger\BackupWebdav\Filament\RunPresenter;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Agroezinger\BackupWebdav\Rotation\RemoteRotation;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\WebdavUploader;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** "Do not delete", for new backups, in the history and in the list of WebDAV backups. */
trait ProtectsBackups
{
    /** @return array<Radio|TextInput> */
    private function protectionSchema(): array
    {
        $text = fn (string $key) => __("backup-webdav::filament.protection.{$key}");

        return [
            Radio::make('protection')
                ->label($text('label'))
                ->options(['none' => $text('none'), 'days' => $text('days'), 'forever' => $text('forever')])
                ->default('none')
                ->required()
                ->live(),
            TextInput::make('protection_days')
                ->label($text('number'))
                ->helperText($text('number_help'))
                ->integer()->minValue(1)->maxValue(Protection::MAX_DAYS)
                ->default(30)
                ->required()
                ->visible(fn (Get $get) => $get('protection') === 'days'),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function protectionFrom(array $data): ?Protection
    {
        return match ($data['protection'] ?? 'none') {
            'forever' => Protection::forever(),
            'days' => Protection::days((int) $data['protection_days']),
            default => null,
        };
    }

    /** In the history. */
    private function protectAction(): Action
    {
        return $this->configureProtectAction(Action::make('protect'))
            ->visible(fn (BackupRun $record) => Gate::allows('delete-backup')
                && (! $record->status->isFinished() || $record->hasLocalArchive() || $record->hasRemoteArchive()))
            ->fillForm(fn (BackupRun $record) => ['protection' => $record->isProtected() ? ($record->protection()->until === null ? 'forever' : 'days') : 'none', 'protection_days' => 30])
            ->action(function (BackupRun $record, array $data) {
                $record->protect($this->protectionFrom($data));
                $this->protectionSaved($record);
            });
    }

    /** In the list of WebDAV backups, also for those that are no longer in the history. */
    public function protectRemoteAction(): Action
    {
        return $this->configureProtectAction(Action::make('protectRemote'))
            ->link()
            ->size('sm')
            ->visible(fn () => Gate::allows('delete-backup'))
            ->fillForm(['protection' => 'none', 'protection_days' => 30])
            ->action(function (array $arguments, array $data, RemoteRotation $rotation, Settings $settings) {
                abort_unless(Gate::allows('delete-backup'), 403);

                // The name comes from the browser: only what is really there
                try {
                    $webdav = new WebdavUploader([...$settings->webdav(), 'timeout' => 15, 'retries' => 1]);
                    $archive = collect($rotation->archives($webdav))
                        ->first(fn (array $item) => $item['complete'] && $item['archive']->name === ($arguments['archive'] ?? null))['archive'] ?? null;
                } catch (Throwable $e) {
                    Notification::make()->danger()->title(__('backup-webdav::filament.remote.failed'))->body($e->getMessage())->send();

                    return;
                }
                if ($archive === null) {
                    Notification::make()->danger()->title(__('backup-webdav::filament.protection.missing'))->send();

                    return;
                }

                $run = BackupRun::query()->where('remote_name', $archive->name)->first() ?? BackupRun::fromArchive($archive);
                $run->protect($this->protectionFrom($data));
                $this->protectionSaved($run);
                $this->remote = null; // loaded again
            });
    }

    private function configureProtectAction(Action $action): Action
    {
        return $action
            ->label(__('backup-webdav::filament.protection.action'))
            ->icon(Heroicon::OutlinedLockClosed)
            ->modalHeading(__('backup-webdav::filament.protection.action'))
            ->modalDescription(__('backup-webdav::filament.protection.help'))
            ->modalWidth('lg')
            ->closeModalByClickingAway(false)
            ->schema($this->protectionSchema());
    }

    private function protectionSaved(BackupRun $run): void
    {
        Notification::make()->success()
            ->title(RunPresenter::protection($run->protection()) ?? __('backup-webdav::filament.protection.removed'))
            ->send();
    }
}
