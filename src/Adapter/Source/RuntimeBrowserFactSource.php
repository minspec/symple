<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Source;

use Minspec\Symple\ApplicationFiles;
use Minspec\Symple\BrowserDiagnostics;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\ProjectInspector;

/**
 * FactSource adapter for the Runtime plane: observes local browser-diagnostics.json
 * HTTP captures and correlates observed URL paths with prepared routes.
 */
final class RuntimeBrowserFactSource implements FactSource
{
    private readonly BrowserDiagnostics $browserDiagnostics;

    public function __construct(?BrowserDiagnostics $browserDiagnostics = null)
    {
        $this->browserDiagnostics = $browserDiagnostics ?? new BrowserDiagnostics(new ProjectInspector());
    }

    public function name(): string
    {
        return 'runtime_browser';
    }

    public function plane(): Plane
    {
        return Plane::Runtime;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        if (!$context->budget->consume(1)) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Runtime,
                completeness: Completeness::Unavailable,
                freshnessToken: 'budget-exhausted',
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Runtime, 'budget_exhausted', 'Budget exhausted before reading runtime browser diagnostics.'),
                ],
            );
        }

        $artifactPath = 'var/symple/browser-diagnostics.json';
        try {
            $project = (new ApplicationFiles(new ProjectInspector()))->project($context->root);
            $artifactPath = $project['config']->browserOutput;
        } catch (\Throwable) {
        }

        if (!$context->fileStore->exists($artifactPath)) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Runtime,
                completeness: Completeness::Unavailable,
                freshnessToken: 'runtime-unavailable',
                blindSpots: [
                    new BlindSpot(
                        $this->name(),
                        Plane::Runtime,
                        'runtime_capture_unavailable',
                        'No runtime browser diagnostics artifact found; runtime route attribution is unavailable.',
                        $artifactPath,
                    ),
                ],
                meta: ['capture_present' => false, 'artifact' => $artifactPath],
            );
        }

        try {
            $diag = $this->browserDiagnostics->read($context->root, $artifactPath);
        } catch (\Throwable $e) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Runtime,
                completeness: Completeness::Unavailable,
                freshnessToken: 'runtime-error',
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Runtime, 'parse_error', $e->getMessage(), $artifactPath),
                ],
            );
        }

        $nodes = [];
        $facts = [];

        foreach ((array) ($diag['responses'] ?? []) as $resp) {
            if (!is_array($resp)) {
                continue;
            }
            $url = (string) ($resp['url'] ?? '');
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
            $status = (int) ($resp['status'] ?? 0);
            $method = strtoupper((string) ($resp['method'] ?? 'GET'));
            $token = is_string($resp['token'] ?? null) ? $resp['token'] : null;

            // 404 (Not Found) and 405 (Method Not Allowed) mean Symfony's router rejected dispatch;
            // never label rejected requests as a Proven dispatched route!
            if (404 === $status || 405 === $status) {
                continue;
            }

            if (is_string($resp['semanticNode'] ?? null) && '' !== $resp['semanticNode']) {
                $matchedRouteId = NodeId::normalize($resp['semanticNode']);
                $parsed = NodeId::parse($matchedRouteId);
                $nodes[$matchedRouteId] = [
                    'id' => $matchedRouteId,
                    'kind' => 'route',
                    'name' => $parsed['name'] ?? $matchedRouteId,
                    'path' => $path,
                    'last_status' => $status,
                    'last_method' => $method,
                    'profile_token' => $token,
                ];
                $facts[] = new Fact(
                    subject: 'runtime:browser',
                    relation: 'observed_route',
                    object: $matchedRouteId,
                    plane: Plane::Runtime,
                    certainty: Certainty::Proven,
                    source: $this->name(),
                    evidence: [
                        'url' => $url,
                        'path' => $path,
                        'method' => $method,
                        'status' => $status,
                        'token' => $token,
                    ],
                );
            }
        }

        return new Observation(
            source: $this->name(),
            plane: Plane::Runtime,
            completeness: Completeness::Complete,
            freshnessToken: hash('sha256', json_encode($diag['responses'] ?? [], JSON_THROW_ON_ERROR)),
            nodes: $nodes,
            facts: $facts,
            meta: ['capture_present' => true, 'responses_count' => count((array) ($diag['responses'] ?? []))],
        );
    }
}
