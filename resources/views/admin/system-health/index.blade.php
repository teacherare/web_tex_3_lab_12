@extends('admin.layouts.app')

@section('title', __('system-health.title'))

@section('content')
    <h2 class="h3 mb-3">{{ __('system-health.title') }}</h2>
    <p id="system-health-refresh-error" class="alert alert-warning" role="status" hidden>{{ __('system-health.refresh_failed') }}</p>
    <div id="system-health-data" data-url="{{ route('admin.system-health.data') }}">
        @include('admin.system-health.data', ['health' => $health])
    </div>

    <script>
        (() => {
            const container = document.getElementById('system-health-data');
            const error = document.getElementById('system-health-refresh-error');

            async function refresh() {
                try {
                    const response = await fetch(container.dataset.url, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        redirect: 'error',
                        signal: AbortSignal.timeout(15000),
                    });

                    if (!response.ok) {
                        throw new Error();
                    }

                    container.innerHTML = await response.text();
                    error.hidden = true;
                } catch {
                    error.hidden = false;
                } finally {
                    window.setTimeout(refresh, 60000);
                }
            }

            window.setTimeout(refresh, 60000);
        })();
    </script>
@endsection
