<?php

declare(strict_types=1);

namespace Indexr\Otel\Laravel;

use Illuminate\Console\Command;
use Indexr\Otel\Core\IntrospectionDocument;
use Indexr\Otel\Core\MethodHookManifest;
use Indexr\Otel\Core\MethodHookRegistry;
use Indexr\Otel\Core\SymbolIdNormalizer;
use Throwable;

final class IndexerExportCommand extends Command
{
    protected $signature = 'indexer:export {--output= : Write JSON to a file instead of stdout} {--hooks-output= : Write a bounded method hook manifest} {--write-hooks : Write the method hook manifest to the configured hooks file}';

    protected $description = 'Export routes, services, listeners, schedules, and queue bindings for Indexr';

    public function handle(): int
    {
        try {
            $normalizer = new SymbolIdNormalizer();
            $routes = [];
            $hookClasses = [];
            foreach (app('router')->getRoutes() as $route) {
                $methods = array_values(array_filter($route->methods(), static fn (string $method): bool => !in_array($method, ['HEAD', 'OPTIONS'], true)));
                $method = $methods[0] ?? $route->methods()[0] ?? 'GET';
                $uri = '/' . ltrim($route->uri(), '/');
                $controller = $route->getActionName();
                if (is_string($controller) && $controller !== 'Closure') {
                    $hookClasses[] = explode('@', $controller, 2)[0];
                }
                try {
                    $controllerId = (string) $normalizer->normalize(['kind' => 'controller', 'controller' => $controller]);
                } catch (Throwable) {
                    $controllerId = null;
                }
                $routes[] = [
                    'route_id' => (string) $normalizer->normalize(['kind' => 'route', 'method' => $method, 'template' => $uri]),
                    'methods' => $methods,
                    'uri' => $uri,
                    'controller_id' => $controllerId,
                    'name' => $route->getName(),
                ];
            }

            $services = [];
            foreach (array_keys(app()->getBindings()) as $abstract) {
                $services[] = ['id' => $abstract];
                $hookClasses[] = $abstract;
            }
            sort($services);
            $listeners = [];
            foreach (app('events')->getRawListeners() as $event => $callbacks) {
                foreach ($callbacks as $listener) {
                    $listeners[] = ['event' => (string) $event, 'listener' => $this->listenerName($listener)];
                }
            }
            $scheduled = [];
            if (class_exists(\Illuminate\Console\Scheduling\Schedule::class)) {
                foreach (app(\Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
                    $scheduled[] = ['description' => $event->description ?? null, 'expression' => $event->expression ?? null];
                }
            }
            $queues = [];
            foreach ((array) config('queue.connections', []) as $name => $queue) {
                $queues[] = ['connection' => (string) $name, 'driver' => $queue['driver'] ?? null, 'queue' => $queue['queue'] ?? null];
            }

            $json = (new IntrospectionDocument($routes, $services, $listeners, $scheduled, $queues))->toJson();
            $writeHooks = (bool) $this->option('write-hooks');
            $hooksPath = $this->option('hooks-output');
            if ($writeHooks && (!is_string($hooksPath) || $hooksPath === '')) {
                $hooksPath = MethodHookRegistry::resolvePath(config('indexer-otel.hooks_file'), (string) config('indexer-otel.project_root', base_path()));
                if ($hooksPath === null) {
                    $this->error('--write-hooks needs INDEXER_OTEL_HOOKS_FILE (or indexer-otel.hooks_file) to be set.');
                    return self::FAILURE;
                }
            }
            if (is_string($hooksPath) && $hooksPath !== '') {
                $count = MethodHookManifest::write(
                    $hooksPath,
                    array_values(array_unique($hookClasses)),
                    (array) config('indexer-otel.hook_namespaces', ['App']),
                );
                if ($count === null) {
                    $this->error('Unable to write method hook manifest.');
                    return self::FAILURE;
                }
                if ($writeHooks && !is_string($this->option('output'))) {
                    // Only the manifest was asked for; report it instead of printing the export document.
                    $this->line(sprintf('Wrote %d hooked methods to %s', $count, $hooksPath));
                    return self::SUCCESS;
                }
            }
            $path = $this->option('output');
            if (is_string($path) && $path !== '') {
                if (file_put_contents($path, $json, LOCK_EX) === false) {
                    $this->error('Unable to write export file.');
                    return self::FAILURE;
                }
                return self::SUCCESS;
            }
            $this->output->write($json);
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Indexr export failed: ' . $exception::class);
            return self::FAILURE;
        }
    }

    private function listenerName(mixed $listener): string
    {
        if (is_string($listener)) {
            return $listener;
        }
        if (is_array($listener) && count($listener) === 2) {
            $owner = is_object($listener[0]) ? $listener[0]::class : (string) $listener[0];
            return $owner . '::' . (string) $listener[1];
        }
        if (is_object($listener) && !$listener instanceof \Closure) {
            return $listener::class . '::__invoke';
        }
        if ($listener instanceof \Closure) {
            $reflection = new \ReflectionFunction($listener);
            $file = $reflection->getFileName();
            $root = realpath(base_path());
            if (is_string($file) && $root !== false) {
                $absolute = realpath($file);
                if ($absolute !== false && str_starts_with($absolute, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                    try {
                        return (string) (new SymbolIdNormalizer())->normalize([
                            'kind' => 'closure',
                            'path' => substr($absolute, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1),
                            'line' => max(1, $reflection->getStartLine()),
                        ]);
                    } catch (\Throwable) {
                    }
                }
            }
        }
        return 'Closure';
    }
}
