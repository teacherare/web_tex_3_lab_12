<?php

namespace App\Providers;

use App\Ai\Agents\PortfolioAssistant;
use App\Console\ServePortfolio;
use App\Jobs\SystemHealthHeartbeat;
use App\Models\User;
use App\Notifications\SystemHealthNotification;
use App\Services\ChatbotExecutionContext;
use App\Services\ChatbotPerformance;
use App\Services\EmailVerificationService;
use App\Services\NightwatchPrivacyIngest;
use App\Services\PublicScientificMetricProfileSource;
use App\Services\ScientificMetricProfileSource;
use App\Services\SystemHealthTelemetry;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Nightwatch\Core as NightwatchCore;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\Records\CacheEvent;
use Laravel\Nightwatch\Records\Exception as NightwatchException;
use Laravel\Nightwatch\Records\OutgoingRequest;
use Laravel\Nightwatch\Records\Query;
use Laravel\Nightwatch\Records\Request as NightwatchRequest;
use Laravel\Telescope\TelescopeServiceProvider as TelescopePackageServiceProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($this->app->bound(NightwatchCore::class)) {
            $this->registerNightwatchPrivacy($this->app->make(NightwatchCore::class));
        }

        if ($this->app->environment('local') && class_exists(TelescopePackageServiceProvider::class)) {
            $this->app->register(TelescopePackageServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        $this->app->extend(ServeCommand::class, static fn (): ServePortfolio => new ServePortfolio);
        $this->app->scoped(ChatbotExecutionContext::class);
        $this->app->scoped(ChatbotPerformance::class);
        $this->app->bind(
            ScientificMetricProfileSource::class,
            PublicScientificMetricProfileSource::class,
        );
    }

    private function registerNightwatchPrivacy(NightwatchCore $core): void
    {
        if ($this->app->environment('testing')) {
            $core->config['enabled'] = false;

            return;
        }

        $core->ingest = new NightwatchPrivacyIngest($core->ingest, $this->app);

        Nightwatch::user(static fn (): array => ['id' => '']);
        Nightwatch::rejectMail(static fn (): bool => true);
        Nightwatch::rejectNotifications(static fn (): bool => true);
        Nightwatch::redactRequests(static function (NightwatchRequest $record): void {
            $record->url = $record->routePath ?: '/[unmatched]';
            $record->ip = '';
            $record->headers = new HeaderBag;
            $record->payload = new InputBag;
            $record->files = new FileBag;
        });
        Nightwatch::redactOutgoingRequests(static function (OutgoingRequest $record): void {
            $record->url = NightwatchPrivacyIngest::externalOrigin($record->url);
        });
        Nightwatch::redactQueries(static function (Query $record): void {
            $record->sql = NightwatchPrivacyIngest::sqlOperation($record->sql);
        });
        Nightwatch::redactCacheEvents(static function (CacheEvent $record): void {
            $record->key = '[redacted]';
        });
        Nightwatch::redactExceptions(static function (NightwatchException $record): void {
            $record->message = '[redacted]';
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Http::globalMiddleware(static fn (callable $next): Closure => static fn (RequestInterface $request, array $options): PromiseInterface => $next($request, app(ChatbotExecutionContext::class)->limitHttpOptions($options)));
        Http::globalMiddleware(app(SystemHealthTelemetry::class)->observeHttp(...));

        Event::listen(NotificationSkipped::class, static function (NotificationSkipped $event): void {
            if ($event->notification instanceof SystemHealthNotification) {
                throw new RuntimeException('The system health notification was skipped.');
            }
        });

        Event::listen(JobFailed::class, static function (JobFailed $event): void {
            if ($event->job->resolveName() !== SystemHealthHeartbeat::class) {
                app(SystemHealthTelemetry::class)->record(['failed_jobs' => 1]);
            }
        });

        if ($this->app->environment('local', 'testing') && config('portfolio.chatbot.performance')) {
            Event::listen(QueryExecuted::class, static fn (QueryExecuted $event) => app(ChatbotPerformance::class)
                ->record('sql_queries', 'sql_ms', $event->time));
            Event::listen(RequestSending::class, static fn (RequestSending $event) => app(ChatbotPerformance::class)
                ->geminiSending($event->request->url()));
            Event::listen([ResponseReceived::class, ConnectionFailed::class], static fn (ResponseReceived|ConnectionFailed $event) => app(ChatbotPerformance::class)
                ->geminiReceived($event->request->url()));
            Event::listen(ToolInvoked::class, static function (ToolInvoked $event): void {
                if ($event->agent instanceof PortfolioAssistant) {
                    app(ChatbotPerformance::class)->record('tools', 'tools_ms', $event->time);
                }
            });
        }

        Event::listen(
            'portfolio.user.registered',
            function (User $user) {

                try {
                    app(EmailVerificationService::class)
                        ->send($user);

                    session()->flash(
                        'status',
                        'Verification code has been sent.'
                    );
                } catch (ValidationException $e) {

                    session()->flash(
                        'status',
                        $e->errors()['code'][0]
                    );
                }
            }
        );
        Gate::define(
            'manage-users',
            fn (User $user) => $user->role === 'admin'
                && $user->is_active
                && $user->hasVerifiedEmail()
        );
        Gate::define(
            'moderate-students',
            fn (User $user) => $user->role === 'admin'
                && $user->is_active
                && $user->hasVerifiedEmail()
        );

        RateLimiter::for('portfolio-chatbot', static fn (Request $request): array => [
            Limit::perMinute(6)->by('session:'.$request->session()->getId()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('portfolio-chatbot-poll', static fn (Request $request): array => [
            Limit::perMinute(180)->by('session:'.$request->session()->getId()),
            Limit::perMinute(600)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('contact-form', function (Request $request) {
            return Limit::perMinutes(10, 2)
                ->by($request->ip());
        });

        RateLimiter::for('evaluation-form', function (Request $request) {
            return Limit::perMinutes(10, 2)
                ->by($request->ip());
        });

        RateLimiter::for('admin-publication-extraction', function (Request $request) {
            return Limit::perMinutes(1, 10)
                ->by('publication-extraction:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('admin-form-autofill', function (Request $request) {
            return Limit::perMinutes(1, 10)
                ->by('form-autofill:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('admin-scientific-metrics-update', function (Request $request) {
            return Limit::perMinutes(1, 5)
                ->by('scientific-metrics:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });
    }
}
