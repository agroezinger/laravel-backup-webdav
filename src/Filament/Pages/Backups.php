<?php

namespace Agroezinger\BackupWebdav\Filament\Pages;

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Filament\RunPresenter;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\BackupProgress;
use Agroezinger\BackupWebdav\Runs\LocalArchives;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Runs\RunUploader;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\Runs\StaleAlert;
use Agroezinger\BackupWebdav\WebdavUploader;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use UnitEnum;

/** What backups and uploads are doing right now, the history and the settings. */
class Backups extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'backup-webdav::filament.backups';

    protected static ?string $slug = 'backups';

    /** @var array<string, mixed> set by the plugin */
    private static array $navigation = [];

    /** @param  array<string, mixed>  $navigation */
    public static function configureNavigation(array $navigation): void
    {
        self::$navigation = $navigation;
    }

    public static function canAccess(): bool
    {
        return Gate::any(['create-backup', 'download-backup', 'delete-backup']);
    }

    public static function getNavigationLabel(): string
    {
        return value(self::$navigation['label'] ?? null) ?? __('backup-webdav::filament.title');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return value(self::$navigation['group'] ?? null);
    }

    public static function getNavigationSort(): ?int
    {
        return value(self::$navigation['sort'] ?? null);
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return value(self::$navigation['icon'] ?? Heroicon::OutlinedArchiveBoxArrowDown);
    }

    public function getTitle(): string|Htmlable
    {
        return __('backup-webdav::filament.title');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->startAction('startDatabase', BackupType::Database)->color('gray'),
            $this->startAction('startFiles', BackupType::Files)->color('gray'),
            $this->startAction('startFull', BackupType::Full),
            $this->settingsAction(),
        ];
    }

    private function startAction(string $name, BackupType $type): Action
    {
        return Action::make($name)
            ->label(__("backup-webdav::filament.type.{$type->value}"))
            ->visible(fn () => $this->isInstalled() && Gate::allows('create-backup'))
            ->disabled(fn () => $this->isBlocked())
            ->action(function () use ($type) {
                if ($this->isBlocked()) { // started elsewhere since the page was rendered
                    Notification::make()->warning()->title(__('backup-webdav::messages.already_running'))->send();

                    return;
                }

                BackupWebdav::request($type, by: Filament::getUserName(Filament::auth()->user()));
                Notification::make()->success()
                    ->title(__('backup-webdav::filament.requested.title'))
                    ->body(__('backup-webdav::filament.requested.body'))->send();
            });
    }

    private function settingsAction(): Action
    {
        $text = fn (string $key) => __("backup-webdav::filament.settings.{$key}");

        return Action::make('settings')
            ->label($text('title'))
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->color('gray')
            ->iconButton()
            ->visible(fn () => $this->isInstalled() && Gate::check(['create-backup', 'delete-backup']))
            ->closeModalByClickingAway(false)
            ->modalWidth('lg')
            ->modalSubmitActionLabel($text('save'))
            ->fillForm(fn (Settings $settings) => $settings->all())
            ->schema([
                Toggle::make('upload_enabled')->label($text('upload_enabled'))->live()
                    ->helperText($this->uploadIsConfigured() ? null : $text('upload_not_configured')),
                Toggle::make('delete_local_after_upload')->label($text('delete_local_after_upload'))
                    ->helperText($text('delete_local_after_upload_help'))
                    ->disabled(fn (Get $get) => ! $get('upload_enabled'))->dehydrated(),
                TextInput::make('keep_local')->label($text('keep_local'))->helperText($text('keep_local_help'))
                    ->integer()->minValue(1)->maxValue(1000),
                Toggle::make('stale_alert_enabled')->label($text('stale_alert_enabled'))
                    ->helperText($text('stale_alert_enabled_help')),
                TextInput::make('stale_alert_hours')->label($text('stale_alert_hours'))->helperText($text('stale_alert_hours_help'))
                    ->integer()->minValue(1)->maxValue(8760)->required(),
            ])
            ->action(function (array $data, Settings $settings) {
                $settings->save([
                    ...$data,
                    'keep_local' => filled($data['keep_local']) ? (int) $data['keep_local'] : null,
                    'stale_alert_hours' => (int) $data['stale_alert_hours'],
                ]);
                Notification::make()->success()->title(__('backup-webdav::filament.settings.saved'))->send();
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(BackupRun::query())
            ->defaultSort('id', 'desc')
            ->paginated([10, 25, 50])
            ->heading(__('backup-webdav::filament.history'))
            ->emptyStateHeading(__('backup-webdav::filament.empty'))
            ->emptyStateIcon(Heroicon::OutlinedArchiveBoxArrowDown)
            ->columns([
                TextColumn::make('started_at')->label($this->column('started'))
                    ->state(fn (BackupRun $record) => RunPresenter::time($record->started_at ?? $record->created_at)),
                TextColumn::make('trigger')->label($this->column('trigger'))->visibleFrom('md')
                    ->state(fn (BackupRun $record) => $record->triggered_by ?? __("backup-webdav::filament.trigger.{$record->trigger->value}")),
                TextColumn::make('type')->label($this->column('type'))->wrap()
                    ->state(fn (BackupRun $record) => __("backup-webdav::filament.type.{$record->type->value}")),
                TextColumn::make('duration')->label($this->column('duration'))->visibleFrom('md')
                    ->state(fn (BackupRun $record) => RunPresenter::duration($record))->placeholder('–'),
                TextColumn::make('size_bytes')->label($this->column('size'))->visibleFrom('md')
                    ->formatStateUsing(fn (int $state) => RunPresenter::size($state))->placeholder('–'),
                TextColumn::make('status')->label($this->column('result'))->badge()
                    ->state(fn (BackupRun $record) => RunPresenter::result($record))
                    ->color(fn (BackupRun $record) => RunPresenter::resultColor($record)),
                TextColumn::make('location')->label($this->column('location'))->visibleFrom('md')
                    ->state(fn (BackupRun $record) => RunPresenter::location($record))->placeholder('–'),
            ])
            ->recordActions([
                ActionGroup::make([
                    $this->detailsAction(),
                    $this->retryUploadAction(),
                    $this->downloadAction(),
                    $this->deleteLocalAction(),
                ]),
            ]);
    }

    private function detailsAction(): Action
    {
        return Action::make('details')
            ->label(__('backup-webdav::filament.actions.details'))
            ->icon(Heroicon::OutlinedInformationCircle)
            ->modalHeading(fn (BackupRun $record) => __('backup-webdav::filament.details.heading', [
                'time' => RunPresenter::time($record->started_at ?? $record->created_at),
            ]))
            ->modalContent(fn (BackupRun $record, RunUploader $uploader) => view('backup-webdav::filament.details', [
                'run' => $record,
                'steps' => RunPresenter::steps($record, $uploader->isActive() && $record->finished_at === null),
            ]))
            ->closeModalByClickingAway(false)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('backup-webdav::filament.actions.close'));
    }

    private function retryUploadAction(): Action
    {
        return Action::make('retryUpload')
            ->label(__('backup-webdav::filament.actions.retry_upload'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->visible(fn (BackupRun $record, RunUploader $uploader) => Gate::allows('create-backup')
                && $record->status === RunStatus::Failed && $record->hasLocalArchive() && $uploader->isActive())
            ->action(function (BackupRun $record, RunUploader $uploader, LocalArchives $archives) {
                if (! $archives->exists($record)) {
                    $this->notifyMissing();

                    return;
                }

                $uploader->retry($record);
                Notification::make()->success()->title(__('backup-webdav::filament.requested.upload'))->send();
            });
    }

    private function downloadAction(): Action
    {
        return Action::make('download')
            ->label(__('backup-webdav::filament.actions.download'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (BackupRun $record) => Gate::allows('download-backup') && $record->hasLocalArchive())
            ->url(fn (BackupRun $record) => route(
                Filament::getCurrentOrDefaultPanel()->generateRouteName('backup-webdav.download'),
                ['run' => $record->getKey()],
            ));
    }

    private function deleteLocalAction(): Action
    {
        return Action::make('deleteLocal')
            ->label(__('backup-webdav::filament.actions.delete_local'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            // The archive of an unfinished run is still needed for the upload
            ->visible(fn (BackupRun $record) => Gate::allows('delete-backup')
                && $record->hasLocalArchive() && $record->status->isFinished())
            ->requiresConfirmation()
            ->closeModalByClickingAway(false)
            ->modalDescription(fn (BackupRun $record) => __('backup-webdav::filament.delete_local.'
                .($record->uploaded_at === null ? 'only_copy' : 'uploaded')))
            ->action(function (BackupRun $record, LocalArchives $archives) {
                $archives->delete($record);
                Notification::make()->success()->title(__('backup-webdav::filament.delete_local.done'))->send();
            });
    }

    protected function getViewData(): array
    {
        if (! $this->isInstalled()) {
            return ['installed' => false];
        }

        $runs = $this->openRuns();
        // Only probed when needed: for an instant the probe itself holds the lock
        $busy = $runs->isNotEmpty() && app(ProcessLock::class)->isBusy();
        $uploads = app(RunUploader::class)->isActive();
        $stale = app(StaleAlert::class);

        return [
            'installed' => true,
            'poll' => $runs->isEmpty() ? '30s' : '3s',
            'active' => $runs->map(function (BackupRun $run) use ($busy, $uploads) {
                $progress = BackupProgress::of($run);

                return [
                    'run' => $run,
                    'headline' => RunPresenter::headline($run, $busy),
                    'cronMissing' => RunPresenter::waitsForCron($run, $busy),
                    'steps' => RunPresenter::steps($run, $uploads),
                    'percent' => $progress->percent,
                    'progress' => RunPresenter::progressText($progress),
                ];
            })->all(),
            'stale' => $stale->isStale(),
            'staleHours' => app(Settings::class)->staleAlertHours(),
            'last' => RunPresenter::time($stale->lastComplete()),
            'next' => ($next = BackupWebdav::nextRun()) ? RunPresenter::time($next) : null,
            'uploadState' => match (true) {
                $uploads => 'on',
                app(Settings::class)->uploadEnabled() => 'not_configured',
                default => 'off',
            },
        ];
    }

    /** @return Collection<int, BackupRun> */
    private function openRuns(): Collection
    {
        return BackupRun::query()
            ->whereNotIn('status', [RunStatus::Completed, RunStatus::Failed, RunStatus::Aborted])
            ->orderBy('id')->get();
    }

    /** One backup at a time. An upload that waits for its next attempt does not block a new backup. */
    private function isBlocked(): bool
    {
        return $this->isInstalled() && BackupRun::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('status', [RunStatus::Requested, RunStatus::Uploading])
                ->orWhere(fn (Builder $query) => $query->creating()))
            ->exists();
    }

    private function isInstalled(): bool
    {
        return once(fn () => Schema::hasTable('backup_webdav_runs') && Schema::hasTable('backup_webdav_settings'));
    }

    private function uploadIsConfigured(): bool
    {
        return WebdavUploader::fromConfig()->isConfigured();
    }

    private function notifyMissing(): void
    {
        Notification::make()->danger()->title(__('backup-webdav::filament.archive_missing'))->send();
    }

    private function column(string $name): string
    {
        return __("backup-webdav::filament.columns.{$name}");
    }
}
