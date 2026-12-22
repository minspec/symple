<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\PreparationSnapshot;
use Uri\WhatWg\Url;

/** Reads project-local evidence recorded by symple-browser or the Playwright fixture. */
final class BrowserDiagnostics
{
    private const FILENAME = 'browser-diagnostics.json';
    private const MAX_BYTES = 1024 * 1024;
    private const REQUEST_FIELDS = ['requestId' => 'request ID', 'method' => 'string', 'url' => 'string', 'turboFrame' => 'nullable string'];

    public function __construct(private readonly ProjectInspector $inspector)
    {
    }

    public function read(string $directory, string $path): array
    {
        $root = $this->inspector->root($directory);
        if ('' === $path) {
            $project = (new ApplicationFiles($this->inspector))->project($root);
            $path = $project['config']->browserOutput;
        }
        $file = $this->artifact($root, $path);
        $json = file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (false === $json || strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('The browser diagnostics artifact is unreadable or exceeds 1 MiB.');
        }
        try {
            $document = json_decode($json, depth: 8, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('The browser diagnostics artifact is not valid JSON.', 0, $e);
        }
        if (!$document instanceof \stdClass || 1 !== ($document->version ?? null)) {
            throw new \InvalidArgumentException('The browser diagnostics artifact must use version 1.');
        }

        $routeCorrelation = $this->loadRouteCorrelation($root);
        $responses = $this->rows($document, 'responses', self::REQUEST_FIELDS + ['token' => 'token', 'status' => 'status']);
        foreach ($responses as &$response) {
            $response['profileUri'] = 'symfony-profiler://profile/'.$response['token'];
            // Use the same URL semantics as Playwright. Keep the original capture as evidence.
            $url = Url::parse($response['url'], errors: $errors);
            if (!$url || $errors || !in_array($url->getScheme(), ['http', 'https'], true)) {
                continue;
            }
            $matched = $this->correlateRoute($url->getPath(), $response['method'], $routeCorrelation);
            if (null !== $matched) {
                $response['requestPath'] = $url->getPath();
                $response['semanticNode'] = $matched['route_node'];
                if (null !== $matched['handler_symbol']) {
                    $response['handlerSymbol'] = $matched['handler_symbol'];
                }
            }
        }
        unset($response);
        $requestFailures = $this->rows($document, 'requestFailures', self::REQUEST_FIELDS + ['error' => 'string']);
        $pageErrors = $this->rows($document, 'pageErrors', ['name' => 'string', 'message' => 'string', 'stack' => 'nullable string']);

        $result = [
            'summary' => sprintf('Read %d profiled responses, %d failed requests, and %d page errors.', count($responses), count($requestFailures), count($pageErrors)),
            'artifact' => $path,
            'version' => 1,
            'responses' => $responses,
            'requestFailures' => $requestFailures,
            'pageErrors' => $pageErrors,
        ];

        if (property_exists($document, 'dropped')) {
            $result['dropped'] = $this->droppedCounts($document->dropped);
            if ($result['dropped']['requestFailures'] > 0) {
                $result['summary'] .= sprintf(' The capture omitted %d additional failed request entries.', $result['dropped']['requestFailures']);
            }
        }

        if (property_exists($document, 'visit')) {
            $visit = $this->entry($document->visit, 'visit', ['url' => 'string', 'status' => 'nullable status', 'error' => 'nullable string']);
            $result['visit'] = $visit;
            if (null !== $visit['status']) {
                $result['summary'] .= sprintf(' The visit returned HTTP %d.', $visit['status']);
            }
            if (null !== $visit['error']) {
                $result['summary'] .= ' The browser reported a visit error.';
            }
        }

        return $result;
    }

    private function droppedCounts(mixed $dropped): array
    {
        if (!$dropped instanceof \stdClass) {
            throw new \InvalidArgumentException('The browser diagnostics dropped counts must be an object.');
        }
        $counts = [];
        foreach (['responses', 'requestFailures', 'pageErrors'] as $section) {
            $count = $dropped->$section ?? null;
            if (!is_int($count) || $count < 0) {
                throw new \InvalidArgumentException(sprintf('Invalid browser diagnostics dropped count for %s.', $section));
            }
            $counts[$section] = $count;
        }

        return $counts;
    }

    private function artifact(string $root, string $path): string
    {
        if (str_starts_with($path, '/') || strpbrk($path, "\\:\0") !== false
            || in_array('..', explode('/', $path), true) || self::FILENAME !== basename($path)) {
            throw new \InvalidArgumentException('Select a project-relative browser-diagnostics.json artifact path.');
        }
        $candidate = $root.'/'.$path;
        $file = realpath($candidate);
        if (false === $file || !str_starts_with($file, rtrim($root, '/\\').DIRECTORY_SEPARATOR)
            || is_link($candidate) || !is_file($file) || !is_readable($file)) {
            throw new \InvalidArgumentException('The browser diagnostics artifact must be a readable file in the selected project.');
        }

        return $file;
    }

    private function rows(\stdClass $document, string $section, array $fields): array
    {
        $entries = $document->$section ?? null;
        if (!is_array($entries)) {
            throw new \InvalidArgumentException(sprintf('The browser diagnostics artifact requires a %s list.', $section));
        }
        $rows = [];
        foreach ($entries as $index => $entry) {
            $rows[] = $this->entry($entry, sprintf('%s entry %d', $section, $index), $fields);
        }

        return $rows;
    }

    private function entry(mixed $entry, string $label, array $fields): array
    {
        if (!$entry instanceof \stdClass) {
            throw new \InvalidArgumentException(sprintf('Invalid browser diagnostics %s.', $label));
        }
        $row = [];
        foreach ($fields as $key => $type) {
            if (!property_exists($entry, $key) || !$this->isValid($entry->$key, $type)) {
                throw new \InvalidArgumentException(sprintf('Invalid browser diagnostics %s field %s.', $label, $key));
            }
            $row[$key] = $entry->$key;
        }

        return $row;
    }

    private function isValid(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'nullable string' => null === $value || is_string($value),
            'request ID' => is_int($value) && $value >= 0,
            'status' => is_int($value) && $value >= 100 && $value <= 599,
            'nullable status' => null === $value || $this->isValid($value, 'status'),
            'token' => is_string($value) && 1 === preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value),
        };
    }

    /**
     * Optionally load fresh route -> handler bindings from Symple's prepared
     * semantic graph so browser captures link directly into semantic node IDs.
     *
     * @return list<array{route_node: string, path: string, methods: list<string>, handler_symbol: ?string}>
     */
    private function loadRouteCorrelation(string $root): array
    {
        try {
            $snapshot = new PreparationSnapshot();
            $readiness = $snapshot->readiness($root);
            if (!$readiness['enabled'] || !$readiness['fresh']) {
                return [];
            }
            $layout = $snapshot->layout($root);
            $paths = PreparationSnapshot::pathsFor($layout['state_dir']);
            $raw = $snapshot->readFile($root, $paths['graph'], PreparationSnapshot::MAX_OUTPUT_BYTES);
            $data = PreparationSnapshot::decodeGraph($raw);
            $handlers = [];
            foreach ($data['edges'] as $edge) {
                if (is_array($edge) && 'handled_by' === ($edge['kind'] ?? null)
                    && is_string($edge['from'] ?? null) && str_starts_with($edge['from'], 'route:')
                    && is_string($edge['to'] ?? null)) {
                    $handlers[$edge['from']] = $edge['to'];
                }
            }
            $routes = [];
            foreach ($data['nodes'] as $nodeId => $node) {
                if (!is_string($nodeId) || !is_array($node) || 'route' !== ($node['kind'] ?? null)) {
                    continue;
                }
                $routePath = is_string($node['path'] ?? null) ? $node['path'] : null;
                if (null === $routePath || '' === $routePath) {
                    continue;
                }
                $methods = is_array($node['methods'] ?? null) ? array_values(array_filter($node['methods'], 'is_string')) : [];
                $routes[] = [
                    'route_node' => $nodeId,
                    'path' => $routePath,
                    'methods' => array_map('strtoupper', $methods),
                    'handler_symbol' => $handlers[$nodeId] ?? null,
                ];
            }

            return $routes;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Match an HTTP request path and method against compiled route templates using
     * exact segment matching (literal segments preferred over `{param}` placeholders).
     *
     * @param list<array{route_node: string, path: string, methods: list<string>, handler_symbol: ?string}> $routes
     *
     * @return array{route_node: string, handler_symbol: ?string}|null
     */
    private function correlateRoute(string $path, string $method, array $routes): ?array
    {
        if ([] === $routes) {
            return null;
        }
        $reqMethod = strtoupper($method);
        $reqSegs = $this->splitUrlSegments($path);
        $best = null;
        $bestScore = -1;

        foreach ($routes as $route) {
            if ([] !== $route['methods'] && !in_array($reqMethod, $route['methods'], true)) {
                continue;
            }
            $routeSegs = $this->splitUrlSegments($route['path']);
            if (count($routeSegs) !== count($reqSegs)) {
                continue;
            }
            $score = 0;
            $matched = true;
            foreach ($routeSegs as $idx => $rSeg) {
                if (str_starts_with($rSeg, '{') && str_ends_with($rSeg, '}') && strlen($rSeg) > 2) {
                    $score += 1;
                } elseif ($rSeg === $reqSegs[$idx]) {
                    $score += 10;
                } else {
                    $matched = false;
                    break;
                }
            }
            if ($matched && $score > $bestScore) {
                $bestScore = $score;
                $best = ['route_node' => $route['route_node'], 'handler_symbol' => $route['handler_symbol']];
            }
        }

        return $best;
    }

    /** @return list<string> */
    private function splitUrlSegments(string $path): array
    {
        $trimmed = trim($path, '/');

        return '' === $trimmed ? [] : explode('/', $trimmed);
    }
}
