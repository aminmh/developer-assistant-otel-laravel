<?php

declare(strict_types=1);

namespace Indexr\Otel\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Throwable;

/** Classes Laravel names itself (route controllers, container bindings); they lead the hook manifest. */
final class HookClassCollector
{
    /** @return list<string> */
    public static function collect(Application $app): array
    {
        $classes = [];
        try {
            foreach ($app->make('router')->getRoutes() as $route) {
                $controller = $route->getActionName();
                if (is_string($controller) && $controller !== 'Closure') {
                    $classes[] = explode('@', $controller, 2)[0];
                }
            }
        } catch (Throwable) {
        }
        try {
            foreach (array_keys($app->getBindings()) as $abstract) {
                $classes[] = (string) $abstract;
            }
        } catch (Throwable) {
        }
        return array_values(array_unique($classes));
    }
}
