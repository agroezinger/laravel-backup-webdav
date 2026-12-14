<ol class="bw-steps">
    @foreach ($steps as $step)
        <li class="bw-step bw-{{ $step['state'] }}">
            @if ($step['state'] === 'active')
                <x-filament::loading-indicator class="bw-icon" />
            @else
                <x-filament::icon
                    class="bw-icon"
                    :icon="match ($step['state']) {
                        'done' => 'heroicon-m-check-circle',
                        'paused' => 'heroicon-m-pause-circle',
                        'failed' => 'heroicon-m-x-circle',
                        default => 'heroicon-m-ellipsis-horizontal-circle',
                    }"
                />
            @endif

            <span>
                <strong>{{ $step['label'] }}</strong>
                <span class="bw-sr">{{ __("backup-webdav::filament.state.{$step['state']}") }}</span>
                <small>{{ implode(' · ', array_filter([$step['duration'], $step['detail']])) }}</small>
            </span>
        </li>
    @endforeach
</ol>
