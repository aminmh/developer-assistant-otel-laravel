<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('INDEXER_OTEL_ENABLED', true),
    'db' => (bool) env('INDEXER_OTEL_DB', true),
    'cache' => (bool) env('INDEXER_OTEL_CACHE', true),
    'caller_attribution' => (bool) env('INDEXER_OTEL_CALLER_ATTRIBUTION', true),
    // Continue an incoming W3C traceparent. Off by default: a public client could otherwise choose trace
    // IDs and force sampling. Enable behind a trusted proxy or gateway that sets or sanitizes the header.
    'trust_traceparent' => (bool) env('INDEXER_OTEL_TRUST_TRACEPARENT', false),
    // Browser telemetry: serves the snippet at /{path}/script and relays its batches from /{path} to the
    // Collector. When enabled, same-origin requests that carry the session cookie also record which
    // screen view sent them. They are not joined into the browser's trace and their sampling is unchanged,
    // so this does not need `trust_traceparent`. Off by default.
    'browser' => [
        'enabled' => (bool) env('INDEXER_OTEL_BROWSER', false),
        'path' => env('INDEXER_OTEL_BROWSER_PATH', '_indexer/browser'),
        // Share of page loads that report.
        'sample_rate' => (float) env('INDEXER_OTEL_BROWSER_SAMPLE_RATE', 0.1),
        // Optional: the front-end project and revision in Developer Assistant, when it is indexed separately.
        'frontend_project_id' => env('INDEXER_OTEL_BROWSER_PROJECT_ID'),
        'frontend_revision_id' => env('INDEXER_OTEL_BROWSER_REVISION_ID'),
    ],
    'hooks' => (bool) env('INDEXER_OTEL_HOOKS', true),
    // Absolute, or relative to the project root. Written by `php artisan indexer:export --write-hooks`.
    'hooks_file' => env('INDEXER_OTEL_HOOKS_FILE'),
    // After a response, check at most this often whether app classes changed and rewrite the manifest. 0 = off.
    'hooks_refresh_seconds' => (int) env('INDEXER_OTEL_HOOKS_REFRESH', 30),
    'hook_namespaces' => array_values(array_filter(array_map('trim', explode(',', (string) env('INDEXER_OTEL_HOOK_NAMESPACES', 'App'))))),
    'project_root' => base_path(),
    'application_namespaces' => ['App'],
    'table_prefixes' => [],
];
