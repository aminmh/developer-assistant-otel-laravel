<?php

declare(strict_types=1);

namespace Indexr\Otel\Laravel;

use Indexr\Otel\Core\ActiveSpan;
use Indexr\Otel\Core\ProfileRuntime;
use Indexr\Otel\Core\ServerRequestSpan;

/** Per-request join data; reset on request, command, job, and Octane boundaries. */
final class RuntimeState
{
    private ?string $routeId = null;

    private ServerRequestSpan $request;

    private bool $requestFinishScheduled = false;

    /** @var \WeakMap<object, list<ActiveSpan|null>> */
    private \WeakMap $querySpans;

    /** @var array<string, list<ActiveSpan|null>> */
    private array $activeSpans = [];

    /** Identity of the queue job object whose span is open, so only that job's terminal event closes it. */
    private ?int $jobKey = null;

    /** @var array<string, int>|null */
    private ?array $requestMeasurementBaseline = null;

    private ?ProfileRuntime $profileRuntime = null;

    /** @var array{status_code: int, attributes: array<string, int>}|null */
    private ?array $requestCompletion = null;

    public function __construct()
    {
        $this->querySpans = new \WeakMap();
        $this->request = new ServerRequestSpan();
    }

    public function request(): ServerRequestSpan
    {
        return $this->request;
    }

    public function setRouteId(string $routeId): void
    {
        $this->routeId = $routeId;
    }

    public function routeId(): ?string
    {
        return $this->routeId;
    }

    public function reset(): void
    {
        foreach ($this->querySpans as $spans) {
            foreach (array_reverse($spans) as $span) {
                $span?->finish();
            }
        }
        $this->querySpans = new \WeakMap();
        foreach (array_reverse($this->activeSpans) as $spans) {
            foreach (array_reverse($spans) as $span) {
                $span?->finish();
            }
        }
        $this->activeSpans = [];
        $this->jobKey = null;
        $this->request->finish();
        $this->requestFinishScheduled = false;
        $this->routeId = null;
        $this->requestMeasurementBaseline = null;
        $this->requestCompletion = null;
        $this->profileRuntime?->reset();
        $this->profileRuntime = null;
    }

    /** @param array<string, int> $baseline */
    public function startRequestMeasurements(array $baseline): void
    {
        $this->requestMeasurementBaseline = $baseline;
    }

    public function hasRequestMeasurements(): bool
    {
        return $this->requestMeasurementBaseline !== null;
    }

    /** @param array<string, int> $current @return array<string, int> */
    public function finishRequestMeasurements(array $current): array
    {
        $baseline = $this->requestMeasurementBaseline;
        $this->requestMeasurementBaseline = null;
        if ($baseline === null) {
            return [];
        }

        $attributes = [];
        if (isset($baseline['cpu_us'], $current['cpu_us']) && $current['cpu_us'] >= $baseline['cpu_us']) {
            $attributes['indexer.php.cpu_time_us'] = $current['cpu_us'] - $baseline['cpu_us'];
        }
        if (isset($baseline['memory_bytes'], $current['peak_bytes']) && $current['peak_bytes'] >= $baseline['memory_bytes']) {
            $attributes['indexer.php.peak_memory_bytes'] = $current['peak_bytes'] - $baseline['memory_bytes'];
        }
        return $attributes;
    }

    /** @param array<string, int> $attributes */
    public function recordRequestCompletion(int $statusCode, array $attributes): void
    {
        $this->requestCompletion = ['status_code' => $statusCode, 'attributes' => $attributes];
        $this->request->respond($statusCode);
    }

    /** The response has left the application: fix the span's end time and close the request profile. */
    public function responseSent(?string $projectRoot = null): void
    {
        $this->request->markResponseSent();
        $completion = $this->requestCompletion;
        $this->requestCompletion = null;
        $this->finishProfile('request', $completion['status_code'] ?? 200, $projectRoot);
        if ($completion !== null) {
            $this->request->enrich($completion['attributes']);
        }
    }

    /** Returns true only for the first caller, which then owns ending the request after termination work. */
    public function scheduleRequestFinish(): bool
    {
        if ($this->requestFinishScheduled || !$this->request->isActive()) {
            return false;
        }
        return $this->requestFinishScheduled = true;
    }

    public function finishRequestTelemetry(?string $projectRoot = null): void
    {
        $this->responseSent($projectRoot);
        $this->reset();
    }

    public function enrichActiveSpan(string $scope, array $attributes): void
    {
        $this->spanFor($scope)?->enrich($attributes);
    }

    public function pushActiveSpan(string $scope, ?ActiveSpan $span): void
    {
        $this->activeSpans[$scope] ??= [];
        $this->activeSpans[$scope][] = $span;
    }

    public function finishActiveSpan(string $scope, ?\Throwable $failure = null): void
    {
        $stack = $this->activeSpans[$scope] ?? [];
        $span = array_pop($stack);
        $this->activeSpans[$scope] = $stack;
        $span?->finish($failure);
    }

    /**
     * Opens a job span, first closing any job span a previous job left open (for example after a release).
     * The span is created by $startSpan only after that cleanup, so it cannot become a child of the leftover.
     *
     * @param callable(): ?ActiveSpan $startSpan
     */
    public function beginJob(object $job, callable $startSpan): void
    {
        if (($this->activeSpans['job'] ?? []) !== []) {
            $this->profileRuntime?->reset();
            $this->profileRuntime = null;
            foreach (array_reverse($this->activeSpans['job']) as $leaked) {
                $leaked?->finish();
            }
            $this->activeSpans['job'] = [];
        }
        $this->jobKey = null;
        $span = $startSpan();
        $this->activeSpans['job'] = [$span instanceof ActiveSpan ? $span : null];
        $this->jobKey = spl_object_id($job);
    }

    /** Closes the span of this job object; a second terminal event for the same job is ignored. */
    public function finishJob(object $job, ?\Throwable $failure, ?string $projectRoot = null): bool
    {
        if ($this->jobKey === null || $this->jobKey !== spl_object_id($job)) {
            return false;
        }
        $this->jobKey = null;
        $this->finishProfile('job', $failure !== null ? 500 : 200, $projectRoot);
        $this->finishActiveSpan('job', $failure);
        return true;
    }

    /** @param list<string> $applicationNamespaces */
    public function startProfile(array $applicationNamespaces, ?string $rootSymbolId = null): void
    {
        $this->profileRuntime?->reset();
        $this->profileRuntime = new ProfileRuntime();
        $this->profileRuntime->start($applicationNamespaces, $rootSymbolId);
    }

    public function finishProfile(string $scope, int $statusCode, ?string $projectRoot = null): void
    {
        $this->profileRuntime?->finish($this->spanFor($scope), $statusCode, $projectRoot);
        $this->profileRuntime = null;
    }

    public function pushQuerySpan(object $connection, ?ActiveSpan $span): void
    {
        $stack = $this->querySpans[$connection] ?? [];
        $stack[] = $span;
        $this->querySpans[$connection] = $stack;
    }

    public function finishQuerySpan(object $connection, ?\Throwable $failure = null): void
    {
        $stack = $this->querySpans[$connection] ?? [];
        $span = array_pop($stack);
        $this->querySpans[$connection] = $stack;
        $span?->finish($failure);
    }

    private function spanFor(string $scope): ?ActiveSpan
    {
        if ($scope === 'request') {
            return $this->request->activeSpan();
        }
        $stack = $this->activeSpans[$scope] ?? [];
        $span = end($stack);
        return $span instanceof ActiveSpan ? $span : null;
    }
}
