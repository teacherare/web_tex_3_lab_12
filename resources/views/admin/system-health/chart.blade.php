@php
    $scale = max(1, ...array_map(static fn ($point) => max(array_intersect_key($point, $series)), $points));
    $formatHour = static fn (int $time): string => now(config('app.display_timezone'))->setTimestamp($time)->format('H:i');
@endphp
<div class="col-xl-6">
    <section class="card h-100">
        <div class="card-body">
            <h4 class="h6">{{ __('system-health.'.$title) }}</h4>
            <div class="d-flex align-items-end gap-1 border-bottom" style="height: 8rem" role="list" aria-label="{{ __('system-health.'.$title) }}">
                @foreach ($points as $point)
                    @php($hour = $formatHour($point['at']))
                    <div class="d-flex align-items-end gap-1 flex-fill h-100" role="listitem" aria-label="{{ $hour }}">
                        @foreach ($series as $key => [$color, $label, $unit])
                            @php($description = $hour.' · '.__('system-health.'.$label).' · '.($point[$key] === null ? '—' : $point[$key].$unit))
                            <span class="flex-fill bg-{{ $color }} rounded-top" role="img" aria-label="{{ $description }}" title="{{ $description }}" style="height: {{ $point[$key] === null ? 0 : max(1, $point[$key] / $scale * 100) }}%"></span>
                        @endforeach
                    </div>
                @endforeach
            </div>
            <div class="d-flex justify-content-between small text-body-secondary">
                <span>{{ $formatHour($points[0]['at']) }}</span>
                <span>{{ $formatHour($points[23]['at']) }}</span>
            </div>
            @foreach ($series as [$color, $label, $unit])
                <span class="small me-2"><span class="text-{{ $color }}" aria-hidden="true">■</span> {{ __('system-health.'.$label) }}</span>
            @endforeach
        </div>
    </section>
</div>
