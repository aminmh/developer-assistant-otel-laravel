<?php

declare(strict_types=1);

namespace Indexr\Otel\Laravel;

use Closure;
use Indexr\Otel\Core\BrowserEndpoint;
use Indexr\Otel\Core\BrowserTelemetry;
use Indexr\Otel\Core\ServerRequestSpan;
use Indexr\Otel\Core\TraceContext;
use Throwable;

/**
 * Global middleware, prepended before all others, that opens the request's `http.server` span.
 *
 * The span is back-dated to REQUEST_TIME_FLOAT, so framework bootstrap is inside it as well. Under
 * Octane this runs once per request, where provider boot does not.
 */
final class RequestTelemetryMiddleware
{
    public function __construct(private readonly RuntimeState $state)
    {
    }

    public function handle(mixed $request, Closure $next): mixed
    {
        self::begin($this->state, $request);
        return $next($request);
    }

    /** With browser telemetry on, a page of this application may say which screen view a request belongs to. */
    private static function fromOwnPage(object $request): bool
    {
        if (!(bool) config('indexer-otel.browser.enabled', false)) {
            return false;
        }
        $cookie = (string) config('session.cookie', '');
        $hasSession = $cookie !== '' && property_exists($request, 'cookies') && is_object($request->cookies) && $request->cookies->has($cookie);
        return BrowserTelemetry::trustsRequest($request->headers->get('sec-fetch-site'), $hasSession, BrowserEndpoint::devTrustEnabled());
    }

    public static function begin(RuntimeState $state, mixed $request): void
    {
        try {
            if ($state->request()->hasBegun() || !is_object($request) || !method_exists($request, 'getMethod')) {
                return;
            }
            $server = property_exists($request, 'server') && is_object($request->server) ? $request->server : null;
            $parent = null;
            $trusted = (bool) config('indexer-otel.trust_traceparent', false);
            if ($trusted && property_exists($request, 'headers') && is_object($request->headers)) {
                $parent = TraceContext::extract($request->headers->get('traceparent'), $request->headers->get('tracestate'));
            }
            $state->request()->begin(
                (string) $request->getMethod(),
                $server?->get('REQUEST_TIME_FLOAT'),
                method_exists($request, 'getScheme') ? (string) $request->getScheme() : null,
                $parent,
            );
            if (property_exists($request, 'headers') && is_object($request->headers)) {
                $state->request()->tagBenchmark($request->headers->get(ServerRequestSpan::BENCHMARK_HEADER));
                // The request stays its own trace (one request per trace is what sampling and the Runtime
                // views assume); it only records which screen view sent it.
                if (!$trusted && self::fromOwnPage($request)) {
                    $state->request()->tagBrowserView($request->headers->get('traceparent'));
                }
            }
            if (!$state->hasRequestMeasurements()) {
                $state->startRequestMeasurements(IndexerOtelServiceProvider::measurementSnapshot(true));
            }
        } catch (Throwable) {
            // Telemetry must never block the request.
        }
    }
}
