<div @if ($remote === null) wire:init="loadRemote" @endif>
    <x-filament::section :heading="__('backup-webdav::filament.remote.title')">
        <x-slot name="afterHeader">
            <x-filament::button color="gray" size="sm" icon="heroicon-o-arrow-path" wire:click="loadRemote" wire:target="loadRemote">
                {{ __('backup-webdav::filament.remote.refresh') }}
            </x-filament::button>
        </x-slot>

        @if ($remoteError)
            <p class="bw-error">{{ __('backup-webdav::filament.remote.failed') }} {{ $remoteError }}</p>
        @elseif ($remote === null)
            <p class="bw-muted">{{ __('backup-webdav::filament.remote.loading') }}</p>
        @elseif ($remote === [])
            <p class="bw-muted">{{ __('backup-webdav::filament.remote.empty') }}</p>
        @else
            @foreach ($remote as $group)
                <details class="bw-tier" open wire:key="remote-{{ $group['folder'] }}">
                    <summary>
                        <strong>{{ $group['label'] }}</strong>
                        <span>{{ $group['folder'] }}</span>
                        <span>{{ trans_choice('backup-webdav::filament.remote.count', count($group['archives'])) }}{{ $group['size'] ? ' · ' . $group['size'] : '' }}</span>
                    </summary>
                    <ul>
                        @foreach ($group['archives'] as $archive)
                            <li>
                                <span class="bw-path">{{ $archive['folder'] }}</span>
                                <span>{{ $archive['time'] }}</span>
                                <span>
                                    {{ $archive['type'] }}
                                    @if ($archive['comment'] ?? null)
                                        <em class="bw-comment">{{ $archive['comment'] }}</em>
                                    @endif
                                </span>
                                <span>
                                    {{ $archive['size'] ?? '–' }} · {{ trans_choice('backup-webdav::filament.parts_done', $archive['parts']) }}
                                    @unless ($archive['complete'])
                                        <b>{{ __('backup-webdav::filament.remote.incomplete') }}</b>
                                    @endunless
                                    @if ($archive['protection'] ?? null)
                                        <em class="bw-comment">{{ $archive['protection'] }}</em>
                                    @endif
                                </span>
                                @if ($archive['complete'])
                                    <span>{{ ($this->protectRemoteAction)(['archive' => $archive['name']]) }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endforeach
        @endif
    </x-filament::section>
</div>
