<x-filament-panels::page>
    @include('backup-webdav::filament.styles')

    @if (! $installed)
        <x-filament::callout
            color="warning"
            icon="heroicon-o-exclamation-triangle"
            :heading="__('backup-webdav::filament.not_installed.title')"
            :description="__('backup-webdav::filament.not_installed.body')"
        />
    @else
        {{-- Its own element with a key: Livewire reads the interval only once per element --}}
        <div wire:key="poll-{{ $poll }}" wire:poll.{{ $poll }} hidden></div>

        @if ($stale)
            <x-filament::callout
                color="danger"
                icon="heroicon-o-exclamation-triangle"
                :heading="__('backup-webdav::filament.stale.title', ['hours' => $staleHours])"
                :description="__('backup-webdav::filament.stale.body')"
            />
        @endif

        <dl class="bw-facts">
            <div>
                <dt>{{ __('backup-webdav::filament.facts.last') }}</dt>
                <dd>{{ $last }}</dd>
            </div>
            <div>
                <dt>{{ __('backup-webdav::filament.facts.next') }}</dt>
                <dd>{{ $next ?? __('backup-webdav::filament.facts.no_schedule') }}</dd>
            </div>
            <div>
                <dt>{{ __('backup-webdav::filament.facts.upload') }}</dt>
                <dd>{{ __("backup-webdav::filament.upload_state.{$uploadState}") }}</dd>
            </div>
        </dl>

        @foreach ($active as $item)
            <x-filament::section
                wire:key="run-{{ $item['run']->id }}"
                :heading="__('backup-webdav::filament.type.' . $item['run']->type->value)"
                :description="$item['headline']"
            >
                @if ($item['run']->comment)
                    <p class="bw-muted">{{ $item['run']->comment }}</p>
                @endif

                @if ($item['cronMissing'])
                    <p class="bw-hint">{{ __('backup-webdav::filament.cron_hint') }}</p>
                @endif

                @include('backup-webdav::filament.steps', ['steps' => $item['steps']])

                @if ($item['percent'] !== null)
                    <div
                        class="bw-bar"
                        role="progressbar"
                        aria-label="{{ __('backup-webdav::filament.progress.label') }}"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        aria-valuenow="{{ $item['percent'] }}"
                    >
                        <span style="width: {{ $item['percent'] }}%"></span>
                    </div>
                @endif

                @if ($item['progress'])
                    <p class="bw-muted">{{ $item['progress'] }}</p>
                @endif

                @if ($item['run']->error)
                    <p class="bw-error">{{ $item['run']->error }}</p>
                @endif
            </x-filament::section>
        @endforeach

        {{ $this->table }}

        @if ($remoteConfigured)
            @include('backup-webdav::filament.remote')
        @endif
    @endif
</x-filament-panels::page>
