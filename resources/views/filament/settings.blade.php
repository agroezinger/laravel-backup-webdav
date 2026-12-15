<x-filament-panels::page>
    @if ($installed)
        {{ $this->content }}
    @else
        <x-filament::callout
            color="warning"
            icon="heroicon-o-exclamation-triangle"
            :heading="__('backup-webdav::filament.not_installed.title')"
            :description="__('backup-webdav::filament.not_installed.body')"
        />
    @endif
</x-filament-panels::page>
