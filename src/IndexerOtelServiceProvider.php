<?php

declare(strict_types=1);

namespace Indexr\Otel\Laravel;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Indexr\Otel\Core\BrowserEndpoint;
use Indexr\Otel\Core\BrowserTelemetry;
use Indexr\Otel\Core\BrowserTraceId;
use Indexr\Otel\Core\ExceptionContext;
use Indexr\Otel\Core\MethodHookManifestRefresher;
use Indexr\Otel\Core\MethodHookRegistry;
use Indexr\Otel\Core\ProfileExportQueue;
use Indexr\Otel\Core\ResourceDetector;
use Indexr\Otel\Core\SqlSpanRunner;
use Indexr\Otel\Core\SpanEnricher;
use Indexr\Otel\Core\SpanRunner;
use Indexr\Otel\Core\TelemetryBootstrap;
use Indexr\Otel\Core\SymbolIdNormalizer;
use Indexr\Otel\Core\TraceContext;
use OpenTelemetry\API\Trace\SpanInterface;
use Throwable;

final class IndexerOtelServiceProvider extends ServiceProvider
{
    private bool $databaseHookActive = false;

    public function register(): void
    {
        try {
            $this->mergeConfigFrom(__DIR__ . '/../config/indexer-otel.php', 'indexer-otel');
            TelemetryBootstrap::register(
                (array) config('indexer-otel.application_namespaces', ['App']),
                (string) config('indexer-otel.project_root', base_path()),
            );
            $this->app->singleton(RuntimeState::class);
            $this->app->singleton(SpanEnricher::class);
            $this->app->singleton(SymbolIdNormalizer::class);
            $this->commands([IndexerExportCommand::class]);
        } catch (Throwable) {
            // Configuration failure disables this package without affecting boot.
        }
    }

    public function boot(): void
    {
        try {
            $this->publishes([__DIR__ . '/../config/indexer-otel.php' => config_path('indexer-otel.php')], 'indexer-otel-config');
        } catch (Throwable) {
        }
        if (!(bool) config('indexer-otel.enabled', true)) {
            return;
        }
        MethodHookRegistry::registerFromFile(
            config('indexer-otel.hooks_file'),
            (bool) config('indexer-otel.hooks', true),
            (string) config('indexer-otel.project_root', base_path()),
        );
        $this->registerHookManifestRefresh();

        $this->registerRequestMiddleware();
        $this->registerQueuePropagation();
        $this->registerBrowserTelemetry();

        $this->listen('Illuminate\\Routing\\Events\\RouteMatched', function (object $event): void {
            try {
                $state = $this->app->make(RuntimeState::class);
                // Normally the global middleware already opened the span; this covers apps where it did not run.
                RequestTelemetryMiddleware::begin($state, $event->request ?? null);
                $route = $event->route;
                $controller = (string) $route->getActionName();
                $controller = $controller !== '' && $controller !== 'Closure' ? $controller : null;
                $routeId = $state->request()->route((string) $route->uri(), array_values((array) $route->methods()), $controller);
                if ($routeId !== null) {
                    $state->setRouteId($routeId);
                }
                $controllerSymbol = null;
                if ($controller !== null) {
                    try {
                        $controllerSymbol = (string) (new SymbolIdNormalizer())->normalize(['kind' => 'controller', 'controller' => $controller]);
                    } catch (Throwable) {
                    }
                }
                $state->startProfile((array) config('indexer-otel.application_namespaces', ['App']), $controllerSymbol);
            } catch (Throwable) {
            }
        });

        $this->databaseHookActive = $this->registerDatabaseHook();

        $this->listen('Illuminate\\Database\\Events\\QueryExecuted', function (object $event): void {
            try {
                // With the Connection::run hook the db.query span already carries everything; this event
                // fires inside that span, so extra work here would only inflate the measured query time.
                if ($this->databaseHookActive || !(bool) config('indexer-otel.db', true)) {
                    return;
                }
                if (!SpanInterface::getCurrent()->isRecording()) {
                    return;
                }
                $connection = $event->connection ?? null;
                (new SqlSpanRunner(
                    (string) ($event->connectionName ?? 'default'),
                    (array) config('indexer-otel.application_namespaces', ['App']),
                    (string) config('indexer-otel.project_root', base_path()),
                    (array) config('indexer-otel.table_prefixes', []),
                    is_object($connection) && method_exists($connection, 'getDriverName') ? (string) $connection->getDriverName() : null,
                    is_object($connection) && method_exists($connection, 'getDatabaseName') ? (string) $connection->getDatabaseName() : null,
                    (bool) config('indexer-otel.caller_attribution', true),
                ))->record(
                    (string) $event->sql,
                    is_numeric($event->time ?? null) ? (float) $event->time : 0.0,
                    $this->app->make(RuntimeState::class)->routeId(),
                );
            } catch (Throwable) {
            }
        });

        $this->listen('Illuminate\\Queue\\Events\\JobProcessing', function (object $event): void {
            try {
                $job = $event->job;
                $name = $job->resolveName();
                $method = method_exists($name, 'handle') ? 'handle' : '__invoke';
                $symbol = (string) (new SymbolIdNormalizer())->normalize(['kind' => 'method', 'class' => $name, 'method' => $method]);
                $payload = method_exists($job, 'payload') ? $job->payload() : [];
                $trace = is_array($payload['indexer_trace'] ?? null) ? $payload['indexer_trace'] : [];
                $state = $this->app->make(RuntimeState::class);
                $state->beginJob($job, static fn () => (new SpanRunner())->begin(
                    'messaging.process',
                    ['indexer.symbol_id' => $symbol, 'messaging.message.class' => $name],
                    \OpenTelemetry\API\Trace\SpanKind::KIND_CONSUMER,
                    TraceContext::extract($trace['traceparent'] ?? null, $trace['tracestate'] ?? null),
                ));
                $state->startProfile((array) config('indexer-otel.application_namespaces', ['App']), $symbol);
            } catch (Throwable) {
            }
        });
        // A job ends with exactly one of these for the attempt. A job released for retry fires only
        // JobExceptionOccurred, so the span must close there or it would swallow the next job's trace.
        foreach ([
            'Illuminate\\Queue\\Events\\JobProcessed',
            'Illuminate\\Queue\\Events\\JobExceptionOccurred',
            'Illuminate\\Queue\\Events\\JobFailed',
        ] as $eventClass) {
            $this->listen($eventClass, function (object $event) use ($eventClass): void {
                try {
                    $failure = $eventClass === 'Illuminate\\Queue\\Events\\JobProcessed' ? null : ($event->exception ?? null);
                    $finished = $this->app->make(RuntimeState::class)->finishJob(
                        $event->job,
                        $failure instanceof Throwable ? $failure : null,
                        (string) config('indexer-otel.project_root', base_path()),
                    );
                    if ($finished) {
                        ProfileExportQueue::flushAfterResponse();
                    }
                } catch (Throwable) {
                }
            });
        }

        foreach (['Illuminate\\Console\\Events\\CommandStarting', 'Illuminate\\Console\\Events\\CommandFinished'] as $eventClass) {
            $this->listen($eventClass, function (object $event) use ($eventClass): void {
                try {
                    if ($eventClass === 'Illuminate\\Console\\Events\\CommandStarting' && is_string($event->command ?? null)) {
                        $attributes = ['indexer.command.name' => $event->command];
                        try {
                            $command = \Illuminate\Support\Facades\Artisan::all()[$event->command] ?? null;
                            if (is_object($command)) {
                                $method = method_exists($command, 'handle') ? 'handle' : 'execute';
                                $attributes['indexer.symbol_id'] = (string) (new SymbolIdNormalizer())->normalize(['kind' => 'method', 'class' => $command::class, 'method' => $method]);
                            }
                        } catch (Throwable) {
                        }
                        $this->enrich($attributes);
                        $this->app->make(RuntimeState::class)->pushActiveSpan('command', (new SpanRunner())->begin('cli.command', $attributes));
                        $this->app->make(RuntimeState::class)->startProfile(
                            (array) config('indexer-otel.application_namespaces', ['App']),
                            $attributes['indexer.symbol_id'] ?? null,
                        );
                    } else {
                        $state = $this->app->make(RuntimeState::class);
                        $state->finishProfile('command', 200, (string) config('indexer-otel.project_root', base_path()));
                        $state->finishActiveSpan('command');
                        ProfileExportQueue::flushAfterResponse();
                    }
                } catch (Throwable) {
                }
            });
        }

        $this->listen('Illuminate\\Foundation\\Events\\ExceptionReported', function (object $event): void {
            try {
                $exception = $event->exception ?? null;
                if ($exception instanceof \Throwable) {
                    $span = SpanInterface::getCurrent();
                    if ($span->isRecording()) {
                        (new SpanEnricher())->enrich($span, (new ExceptionContext())->attributes(
                            $exception,
                            (array) config('indexer-otel.application_namespaces', ['App']),
                        ));
                        $span->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR);
                    }
                }
            } catch (Throwable) {
            }
        });

        $this->listen('Illuminate\\Foundation\\Http\\Events\\RequestHandled', function (object $event): void {
            try {
                $state = $this->app->make(RuntimeState::class);
                $status = $event->response->getStatusCode();
                $state->recordRequestCompletion((int) $status, $state->finishRequestMeasurements(self::measurementSnapshot(false)));
            } catch (Throwable) {
                $this->safeReset();
                return;
            }
            try {
                // Laravel's own environment: with a cached configuration, .env is not in the process environment.
                $headers = BrowserTraceId::headers($state->request()->activeSpan()?->context(), $event->request->headers->get('origin'), ['APP_ENV' => (string) $this->app->environment()]);
                foreach ($headers as $name => $value) {
                    $event->response->headers->set($name, $value, false);       // added to what the application sends itself
                }
            } catch (Throwable) {
            }
        });
        // Terminating fires after the response was sent and before terminable middleware and terminating
        // callbacks. The span's duration ends here; its context stays active until the callback appended
        // below, the last one to run, so post-response queries remain in this request's trace.
        $this->listen('Illuminate\\Foundation\\Events\\Terminating', function (): void {
            try {
                $state = $this->app->make(RuntimeState::class);
                $state->responseSent((string) config('indexer-otel.project_root', base_path()));
                if ($state->scheduleRequestFinish()) {
                    $this->app->terminating(static function () use ($state): void {
                        try {
                            $state->reset();
                            ProfileExportQueue::flushAfterResponse();
                        } catch (Throwable) {
                        }
                    });
                } elseif (!$state->request()->isActive()) {
                    $state->reset();
                    ProfileExportQueue::flushAfterResponse();
                }
            } catch (Throwable) {
                $this->safeReset();
            }
        });
        $this->listen('Laravel\\Octane\\Events\\RequestTerminated', function (): void {
            try {
                $this->app->make(RuntimeState::class)->finishRequestTelemetry(
                    (string) config('indexer-otel.project_root', base_path()),
                );
                ProfileExportQueue::flushAfterResponse();
            } catch (Throwable) {
                $this->safeReset();
            }
        });
        foreach (['Laravel\\Octane\\Events\\TaskTerminated', 'Laravel\\Octane\\Events\\OperationTerminated'] as $eventClass) {
            $this->listen($eventClass, function (): void {
                $this->safeReset();
            });
        }

    }

    private function enrich(array $attributes): void
    {
        try {
            if (class_exists(SpanInterface::class)) {
                $this->app->make(SpanEnricher::class)->enrich(SpanInterface::getCurrent(), $attributes);
            }
        } catch (Throwable) {
        }
    }

    private function listen(string $event, callable $listener): void
    {
        try {
            Event::listen($event, $listener);
        } catch (Throwable) {
        }
    }

    private function registerRequestMiddleware(): void
    {
        try {
            // Under PHP-FPM the request is bound before providers boot. Opening the span here, ahead of
            // application providers, puts their boot-time queries (for example debug-tool cache checks)
            // inside the request. Long-running servers (Octane) report runningInConsole() and rely on
            // the middleware, which runs once per request.
            if (!$this->app->runningInConsole() && $this->app->bound('request')) {
                RequestTelemetryMiddleware::begin($this->app->make(RuntimeState::class), $this->app->make('request'));
            }
        } catch (Throwable) {
        }
        try {
            $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(RequestTelemetryMiddleware::class);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Browser telemetry routes: the snippet, and the relay its batches are posted to.
     *
     * The relay accepts a batch only from the application's own pages (same-origin, with the session
     * cookie) and always answers 204, so it tells a caller nothing about why a batch was dropped.
     */
    private function registerBrowserTelemetry(): void
    {
        try {
            if (!(bool) config('indexer-otel.browser.enabled', false)) {
                return;
            }
            $path = trim((string) config('indexer-otel.browser.path', '_indexer/browser'), '/');
            if (preg_match('#^[A-Za-z0-9_\-/]{1,100}$#', $path) !== 1) {
                return;
            }
            $router = $this->app->make('router');
            // No ".js" suffix: web servers commonly answer static-file extensions themselves and never reach PHP.
            $router->get($path . '/script', static function () use ($path) {
                $project = config('indexer-otel.browser.frontend_project_id');
                $revision = config('indexer-otel.browser.frontend_revision_id');
                $script = BrowserTelemetry::script(
                    $path,
                    (float) config('indexer-otel.browser.sample_rate', 0.1),
                    is_string($project) && $project !== '' ? $project : null,
                    is_string($revision) && $revision !== '' ? $revision : null,
                );
                return response($script, 200, [
                    'Content-Type' => 'application/javascript; charset=utf-8',
                    'Cache-Control' => 'public, max-age=300',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            });
            $router->post($path, static function (\Illuminate\Http\Request $request) {
                try {
                    $cookie = (string) config('session.cookie', '');
                    $fromOwnPage = BrowserTelemetry::trustsRequest(
                        $request->headers->get('sec-fetch-site'),
                        $cookie !== '' && $request->cookies->has($cookie),
                        BrowserEndpoint::devTrustEnabled(),
                    );
                    if ($fromOwnPage) {
                        $resource = (new ResourceDetector((string) config('indexer-otel.project_root', base_path())))->detect();
                        BrowserTelemetry::relay((string) $request->getContent(), $resource, BrowserTelemetry::endpoint());
                    }
                } catch (Throwable) {
                    // Telemetry must never fail a request.
                }
                return response('', 204);
            })->middleware(['web', 'throttle:120,1'])->withoutMiddleware([
                // navigator.sendBeacon cannot send a CSRF token; the same-origin and session checks stand in for it.
                'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
                'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
                'App\\Http\\Middleware\\VerifyCsrfToken',
            ]);
        } catch (Throwable) {
            // Browser telemetry is optional; a routing problem must not affect boot.
        }
    }

    /** Carries the dispatching span's trace context in queued job payloads (read back on JobProcessing). */
    private function registerQueuePropagation(): void
    {
        try {
            if (class_exists(\Illuminate\Queue\Queue::class) && method_exists(\Illuminate\Queue\Queue::class, 'createPayloadUsing')) {
                \Illuminate\Queue\Queue::createPayloadUsing(static function (): array {
                    $context = TraceContext::current();
                    return $context === [] ? [] : ['indexer_trace' => $context];
                });
            }
        } catch (Throwable) {
        }
    }

    /** @return array<string, int> */
    public static function measurementSnapshot(bool $start): array
    {
        $snapshot = [];
        if (function_exists('getrusage')) {
            $usage = getrusage();
            if (is_array($usage)) {
                $user = (($usage['ru_utime.tv_sec'] ?? 0) * 1_000_000) + ($usage['ru_utime.tv_usec'] ?? 0);
                $system = (($usage['ru_stime.tv_sec'] ?? 0) * 1_000_000) + ($usage['ru_stime.tv_usec'] ?? 0);
                $snapshot['cpu_us'] = (int) ($user + $system);
            }
        }
        if ($start && function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        if ($start && function_exists('memory_get_usage')) {
            $snapshot['memory_bytes'] = memory_get_usage(false);
        } elseif (!$start && function_exists('memory_get_peak_usage') && function_exists('memory_reset_peak_usage')) {
            $snapshot['peak_bytes'] = memory_get_peak_usage(false);
        }
        return $snapshot;
    }

    private function safeReset(): void
    {
        try {
            $this->app->make(RuntimeState::class)->reset();
        } catch (Throwable) {
        }
    }

    /** @return bool whether db.query spans come from the Connection::run hook */
    private function registerDatabaseHook(): bool
    {
        try {
            if (!function_exists('OpenTelemetry\\Instrumentation\\hook') || !(bool) config('indexer-otel.db', true)) {
                return false;
            }
            $state = $this->app->make(RuntimeState::class);
            $namespaces = (array) config('indexer-otel.application_namespaces', ['App']);
            $projectRoot = (string) config('indexer-otel.project_root', base_path());
            $tablePrefixes = (array) config('indexer-otel.table_prefixes', []);
            $callerAttribution = (bool) config('indexer-otel.caller_attribution', true);
            \OpenTelemetry\Instrumentation\hook(
                \Illuminate\Database\Connection::class,
                'run',
                pre: static function (\Illuminate\Database\Connection $connection, array $params, string $class, string $function, ?string $filename, ?int $line) use ($state, $namespaces, $projectRoot, $tablePrefixes, $callerAttribution): void {
                    try {
                        $sql = $params[0] ?? null;
                        $runner = new SqlSpanRunner(
                            (string) $connection->getName(),
                            $namespaces,
                            $projectRoot,
                            $tablePrefixes,
                            (string) $connection->getDriverName(),
                            (string) $connection->getDatabaseName(),
                            $callerAttribution,
                        );
                        $state->pushQuerySpan($connection, is_string($sql) ? $runner->begin($sql, $state->routeId()) : null);
                    } catch (Throwable) {
                        $state->pushQuerySpan($connection, null);
                    }
                },
                post: static function (\Illuminate\Database\Connection $connection, array $params, mixed $returnValue, ?Throwable $exception) use ($state): void {
                    try {
                        $state->finishQuerySpan($connection, $exception);
                    } catch (Throwable) {
                    }
                },
            );
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Rewrites the hook manifest after a response when app classes changed, so new code is counted. */
    private function registerHookManifestRefresh(): void
    {
        $interval = (int) config('indexer-otel.hooks_refresh_seconds', MethodHookManifestRefresher::DEFAULT_INTERVAL_SECONDS);
        if ($interval <= 0 || !(bool) config('indexer-otel.hooks', true) || $this->app->runningInConsole()) {
            return;
        }
        $path = MethodHookRegistry::resolvePath(config('indexer-otel.hooks_file'), (string) config('indexer-otel.project_root', base_path()));
        if ($path === null || !method_exists($this->app, 'terminating')) {
            return;
        }
        $app = $this->app;
        $this->app->terminating(static function () use ($app, $path, $interval): void {
            MethodHookManifestRefresher::refreshIfStale(
                $path,
                (array) config('indexer-otel.hook_namespaces', ['App']),
                static fn (): array => HookClassCollector::collect($app),
                $interval,
            );
        });
    }
}
