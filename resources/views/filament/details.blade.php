@use('Agroezinger\BackupWebdav\Filament\RunPresenter')

<div class="bw-details">
    @include('backup-webdav::filament.steps')

    @if ($run->error)
        <p class="bw-error">{{ $run->error }}</p>
    @endif

    <dl class="bw-list">
        @foreach (array_filter([
            'comment' => $run->comment,
            'result' => RunPresenter::result($run),
            'location' => RunPresenter::location($run),
            'protection' => $run->remote_deleted_at === null ? RunPresenter::protection($run->protection()) : null,
            'finished' => $run->finished_at ? RunPresenter::time($run->finished_at) : null,
            'file' => $run->hasLocalArchive() ? $run->path : null,
            'remote' => $run->parts_done > 0 && $run->remote_deleted_at === null
                ? ($run->remote_folder ? $run->remote_folder . '/' : '') . \Agroezinger\BackupWebdav\WebdavUploader::partName($run->remote_name, 1) . ($run->parts_done > 1
                    ? ' – ' . \Agroezinger\BackupWebdav\WebdavUploader::partName('', $run->parts_done)
                    : '')
                : null,
        ]) as $key => $value)
            <div>
                <dt>{{ __("backup-webdav::filament.details.{$key}") }}</dt>
                <dd>{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
</div>
