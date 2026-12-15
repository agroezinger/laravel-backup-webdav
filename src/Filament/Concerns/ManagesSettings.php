<?php

namespace Agroezinger\BackupWebdav\Filament\Concerns;

use Agroezinger\BackupWebdav\Enums\RotationTier;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\WebdavUploader;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** The settings form, in the modal of the backup page or on its own page. */
trait ManagesSettings
{
    protected static function canManageSettings(): bool
    {
        return Gate::check(['create-backup', 'delete-backup']);
    }

    /** @return list<Component> */
    private function settingsSchema(): array
    {
        return [
            Grid::make(['default' => 1, 'lg' => 2])->columnSpanFull()->schema([
                Group::make([$this->webdavSection(), $this->mailSection()]),
                Group::make([$this->retentionSection(), $this->scheduleSection()]),
            ]),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function saveSettings(array $data): void
    {
        // Hidden fields are not submitted and keep their stored value
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                str_starts_with($key, 'rotation_') && $key !== 'rotation_enabled',
                in_array($key, ['webdav_chunk_mb', 'stale_alert_hours'], true) => (int) $value, // rotation: empty = 0 = not used
                in_array($key, ['keep_local', 'process_max_minutes'], true) => filled($value) ? (int) $value : null,
                default => $value,
            };
        }
        if (blank($data['webdav_password'] ?? null)) {
            unset($data['webdav_password']); // unchanged
        }

        app(Settings::class)->save($data);
        Notification::make()->success()->title(__('backup-webdav::filament.settings.saved'))->send();
    }

    private function webdavSection(): Section
    {
        $text = fn (string $key) => __("backup-webdav::filament.settings.{$key}");
        $uploads = fn (Get $get) => (bool) $get('upload_enabled');

        return Section::make($text('group_webdav'))->compact()->columns(2)->schema([
            Toggle::make('upload_enabled')->label($text('upload_enabled'))->live()->columnSpanFull(),
            TextInput::make('webdav_url')->label($text('webdav_url'))->helperText($text('webdav_url_help'))
                ->placeholder('https://cloud.example.com/remote.php/dav/files/backup')
                ->rule('url:http,https')->maxLength(2000)->visible($uploads)->columnSpanFull(),
            TextInput::make('webdav_username')->label($text('webdav_username'))->requiredWith('webdav_url')
                ->autocomplete('off')->maxLength(255)->visible($uploads),
            TextInput::make('webdav_password')->label($text('webdav_password'))
                ->password()->revealable()->autocomplete('new-password')->maxLength(1000)
                ->placeholder(fn (Settings $settings) => $settings->hasPassword() ? '••••••••' : null)
                ->helperText(fn (Settings $settings) => match (true) {
                    $settings->passwordIsUnusable() => $text('webdav_password_unusable'),
                    $settings->hasPassword() => $text('webdav_password_stored'),
                    default => null,
                })
                ->required(fn (Get $get) => $this->needsPassword($get))
                ->validationMessages(['required' => $text('webdav_password_required')])
                ->visible($uploads),
            TextInput::make('webdav_directory')->label($text('webdav_directory'))->helperText($text('webdav_directory_help'))
                ->placeholder('/backups/my-app')->maxLength(1000)->visible($uploads),
            TextInput::make('webdav_chunk_mb')->label($text('webdav_chunk_mb'))->helperText($text('webdav_chunk_mb_help'))
                ->integer()->minValue(1)->maxValue(1000)->required()->visible($uploads),
            Actions::make([$this->testConnectionAction()])->visible($uploads)->columnSpanFull(),
        ]);
    }

    private function retentionSection(): Section
    {
        $text = fn (string $key) => __("backup-webdav::filament.settings.{$key}");

        return Section::make($text('group_retention'))->compact()->schema([
            Toggle::make('delete_local_after_upload')->label($text('delete_local_after_upload'))
                ->helperText($text('delete_local_after_upload_help'))
                ->visible(fn (Get $get) => (bool) $get('upload_enabled')),
            TextInput::make('keep_local')->label($text('keep_local'))->helperText($text('keep_local_help'))
                ->integer()->minValue(1)->maxValue(1000),
            Toggle::make('rotation_enabled')->label($text('rotation_enabled'))->live()
                ->helperText($text('rotation_enabled_help'))
                ->visible(fn (Get $get) => (bool) $get('upload_enabled')),
            Fieldset::make($text('rotation_keep'))
                ->columns(['default' => 2, 'sm' => 3, 'lg' => 3])
                ->visible(fn (Get $get) => $get('upload_enabled') && $get('rotation_enabled'))
                ->schema(array_map(
                    fn (RotationTier $tier) => TextInput::make("rotation_{$tier->value}")
                        ->label(__("backup-webdav::filament.rotation.{$tier->value}"))
                        ->integer()->minValue(0)->maxValue(1000)
                        ->rules($tier === RotationTier::Daily ? [$this->keepsAnything(...)] : []),
                    RotationTier::cases(),
                )),
        ]);
    }

    private function scheduleSection(): Section
    {
        $text = fn (string $key) => __("backup-webdav::filament.settings.{$key}");

        return Section::make($text('group_schedule'))->compact()->columns(2)->schema([
            Toggle::make('schedule_enabled')->label($text('schedule_enabled'))->live()->columnSpanFull(),
            TextInput::make('schedule_at')->label($text('schedule_at'))->type('time')->rule('date_format:H:i')->required()
                ->helperText(config('backup-webdav.schedule.timezone') ?: config('app.timezone'))
                ->visible(fn (Get $get) => (bool) $get('schedule_enabled')),
            TextInput::make('process_max_minutes')->label($text('process_max_minutes'))->helperText($text('process_max_minutes_help'))
                ->integer()->minValue(1)->maxValue(1440),
        ]);
    }

    private function mailSection(): Section
    {
        $text = fn (string $key) => __("backup-webdav::filament.settings.{$key}");

        return Section::make($text('group_mail'))->compact()->schema([
            TextInput::make('notify_mail')->label($text('notify_mail'))->helperText($text('notify_mail_help'))
                ->placeholder(fn () => is_string($to = config('backup.notifications.mail.to')) ? $to : null)
                ->email()->maxLength(255),
            Toggle::make('stale_alert_enabled')->label($text('stale_alert_enabled'))
                ->helperText($text('stale_alert_enabled_help')),
            TextInput::make('stale_alert_hours')->label($text('stale_alert_hours'))->helperText($text('stale_alert_hours_help'))
                ->integer()->minValue(1)->maxValue(8760)->required(),
        ]);
    }

    /** Uses the values in the form, also before they are saved. */
    private function testConnectionAction(): Action
    {
        $text = fn (string $key) => __("backup-webdav::filament.connection.{$key}");

        return Action::make('testConnection')
            ->label($text('test'))
            ->icon(Heroicon::OutlinedSignal)
            ->color('gray')
            ->visible(fn () => self::canManageSettings())
            ->action(function (Get $get, Settings $settings) use ($text) {
                if (blank($get('webdav_url')) || blank($get('webdav_username')) || (blank($get('webdav_password')) && $this->needsPassword($get))) {
                    Notification::make()->warning()->title($text('incomplete'))->send();

                    return;
                }

                try {
                    (new WebdavUploader([
                        ...$settings->webdav(),
                        'url' => trim((string) $get('webdav_url')),
                        'username' => $get('webdav_username'),
                        'password' => filled($get('webdav_password')) ? $get('webdav_password') : $settings->get('webdav_password'),
                        'directory' => $get('webdav_directory'),
                        'timeout' => 15, 'retries' => 1,
                    ]))->check();
                } catch (Throwable $e) {
                    Notification::make()->danger()->title($text('failed'))->body(e($e->getMessage()))->persistent()->send();

                    return;
                }

                Notification::make()->success()->title($text('ok'))->body($text('ok_body'))->send();
            });
    }

    /**
     * The stored password belongs to the stored address and user. With another address it has to be entered again, or
     * anyone with access to this page could have it sent to a server of their own.
     */
    private function needsPassword(Get $get): bool
    {
        $settings = app(Settings::class);

        return filled($get('webdav_url')) && (! $settings->hasPassword()
            || trim((string) $get('webdav_url')) !== (string) $settings->get('webdav_url')
            || (string) $get('webdav_username') !== (string) $settings->get('webdav_username'));
    }

    /** With zeros only there would be nothing left to keep. */
    private function keepsAnything(Get $get): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get) {
            if (array_sum(array_map(fn (RotationTier $tier) => (int) $get("rotation_{$tier->value}"), RotationTier::cases())) === 0) {
                $fail(__('backup-webdav::filament.settings.rotation_empty'));
            }
        };
    }

    private function isInstalled(): bool
    {
        return once(fn () => Schema::hasTable('backup_webdav_runs') && Schema::hasTable('backup_webdav_settings'));
    }
}
