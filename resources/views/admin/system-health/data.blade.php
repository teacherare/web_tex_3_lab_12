@php
    $colors = ['healthy' => 'success', 'warning' => 'warning', 'critical' => 'danger', 'unknown' => 'secondary'];
    $icons = ['database' => '▤', 'cache' => '⚡', 'disk' => '▣', 'scheduler' => '◷', 'gemini' => '✦', 'scholar' => '◎', 'external_web' => '↗'];
    $timestamp = static fn ($time) => $time ? now(config('app.display_timezone'))->setTimestamp($time)->format('Y-m-d H:i:s P') : '—';
    $traffic = $health['traffic'];
@endphp

<p class="text-body-secondary">{{ __('system-health.checked') }} · {{ $timestamp($health['checked_at']) }}</p>

@if ($health['stale'])
    <p class="alert alert-warning">{{ __('system-health.stale') }}</p>
@endif

<div class="row g-3 mb-4">
    @foreach ($health['services'] as $service => $measurement)
        @php($color = $colors[$measurement['status']])
        <div class="col-sm-6 col-xl-4">
            <section class="card h-100 border-start border-4 border-{{ $color }}">
                <div class="card-body">
                    <h3 class="h6"><span aria-hidden="true">{{ $icons[$service] ?? '⇥' }}</span> {{ __('system-health.'.$service) }}</h3>
                    <span class="badge text-bg-{{ $color }}">{{ __('system-health.status.'.$measurement['status']) }}</span>
                    @isset($measurement['ms'])
                        <span class="ms-2 small">{{ $measurement['ms'] }} ms</span>
                    @endisset
                    @if (array_key_exists('code', $measurement))
                        <span class="ms-2 small">{{ $measurement['code'] ? 'HTTP '.$measurement['code'] : __('system-health.network_error') }}</span>
                    @endif
                    @isset($measurement['at'])
                        <div class="small text-body-secondary mt-2">{{ __('system-health.observed') }} · {{ $timestamp($measurement['at']) }}</div>
                    @endisset
                    @isset($measurement['percent'])
                        <div class="progress mt-3" role="progressbar" aria-label="{{ __('system-health.disk') }}" aria-valuenow="{{ $measurement['percent'] }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar bg-{{ $color }}" style="width: {{ $measurement['percent'] }}%"></div>
                        </div>
                        <div class="small mt-1">{{ $measurement['percent'] }}%</div>
                    @endisset
                </div>
            </section>
        </div>
    @endforeach
</div>

<section aria-labelledby="system-health-traffic-title">
    <h3 class="h5" id="system-health-traffic-title">{{ __('system-health.traffic') }}
        <span class="badge text-bg-{{ $colors[$health['traffic_status']] }}">{{ __('system-health.status.'.$health['traffic_status']) }}</span>
    </h3>
    @if ($traffic)
        <p class="small text-body-secondary mb-2">{{ __('system-health.observed') }} · {{ $timestamp($traffic['at']) }}</p>
        @if ($traffic['at'] <= now()->timestamp - config('system-health.stale_minutes') * 60)
            <p class="alert alert-warning">{{ __('system-health.traffic_stale') }}</p>
        @endif
        <dl class="row row-cols-2 row-cols-lg-5 g-2">
            @foreach (['requests' => '', 'response_time' => ' ms', 'server_errors' => '%', 'exceptions' => '', 'failed_jobs' => ''] as $label => $unit)
                @php($key = ['response_time' => 'average_ms', 'server_errors' => 'error_percent'][$label] ?? $label)
                <div class="col">
                    <dt class="small">{{ __('system-health.'.$label) }}</dt>
                    <dd>{{ $traffic[$key] !== null ? $traffic[$key].$unit : '—' }}</dd>
                </div>
            @endforeach
        </dl>
        <div class="row g-3">
            @include('admin.system-health.chart', ['points' => $traffic['points'], 'title' => 'response_time', 'series' => ['ms' => ['primary', 'response_time', ' ms']]])
            @include('admin.system-health.chart', ['points' => $traffic['points'], 'title' => 'errors_chart', 'series' => ['errors' => ['danger', 'server_errors', ''], 'exceptions' => ['warning', 'exceptions', '']]])
        </div>
    @else
        <p class="text-body-secondary">{{ __('system-health.empty') }}</p>
    @endif
</section>
