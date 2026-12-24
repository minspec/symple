<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Observer;

use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Security Observer checking unprotected mutating routes and ambient protocol
 * ownership conflicts (e.g. multiple Stimulus controllers overwriting `Turbo.config.forms.confirm`).
 */
final class SecurityObserver implements Observer
{
    private const MUTATING_METHODS = ['POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true];

    public function name(): string
    {
        return 'security';
    }

    public function analyze(WorkspaceModel $model, Budget $budget): Assessment
    {
        if (!$budget->consume(1)) {
            return new Assessment(
                observer: $this->name(),
                completeness: Completeness::Unavailable,
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before running security analysis.'),
                ],
            );
        }

        $findings = [];
        $effectiveFacts = $model->effectiveFacts();

        // 1. Unprotected mutating HTTP routes (when security firewalls are configured).
        $hasSecurity = [] !== $model->effectiveNodes('firewall') || [] !== $model->nodes(Plane::Compiled, 'firewall');
        if ($hasSecurity) {
            $protectedTargets = [];
            foreach ($effectiveFacts as $fact) {
                if ('requires_permission' === $fact->relation) {
                    $protectedTargets[NodeId::normalize($fact->subject)] = true;
                }
            }
            foreach ($model->effectiveNodes('route') as $routeId => $route) {
                $methods = array_map(static fn (mixed $m): string => strtoupper((string) $m), (array) ($route['methods'] ?? []));
                $mutating = array_values(array_filter($methods, static fn (string $m): bool => isset(self::MUTATING_METHODS[$m])));
                if ([] === $mutating) {
                    continue;
                }
                $compiledRoute = $model->nodeOnPlane($routeId, Plane::Compiled);
                $hasAccessRoles = [] !== (array) ($route['access_control_roles'] ?? [])
                    || [] !== (array) ($compiledRoute['access_control_roles'] ?? []);
                if (!$hasAccessRoles && !isset($protectedTargets[$routeId])) {
                    $findings[] = new Finding(
                        category: 'unprotected_mutating_route',
                        severity: 'high',
                        target: $routeId,
                        plane: isset($model->nodes(Plane::Buffer, 'route')[$routeId]) ? Plane::Buffer : Plane::Disk,
                        certainty: Certainty::Proven,
                        source: $this->name(),
                        message: sprintf('Mutating route %s (%s) has no #[IsGranted] attribute or access_control role.', $routeId, implode('|', $mutating)),
                        evidence: ['methods' => $mutating, 'path' => $route['path'] ?? null, 'file' => $route['file'] ?? null],
                        recommendedAction: 'Add #[IsGranted(...)] or an explicit access_control rule.',
                    );
                }
            }
        }

        // 2. Ambient protocol ownership conflicts (e.g. 2+ Stimulus controllers handling `protocol:turbo-confirm`).
        /** @var array<string, list<array{handler: string, file: ?string, plane: Plane}>> $handlersByProtocol */
        $handlersByProtocol = [];
        foreach ($effectiveFacts as $fact) {
            if ('handles_protocol' !== $fact->relation) {
                continue;
            }
            $protoId = NodeId::normalize($fact->object);
            $handlerId = NodeId::normalize($fact->subject);
            $handlersByProtocol[$protoId][$handlerId] = [
                'handler' => $handlerId,
                'file' => is_string($fact->evidence['file'] ?? null) ? $fact->evidence['file'] : null,
                'plane' => $fact->plane,
            ];
        }

        foreach ($handlersByProtocol as $protoId => $handlersMap) {
            if (count($handlersMap) < 2) {
                continue;
            }
            ksort($handlersMap, SORT_STRING);
            $handlerIds = array_keys($handlersMap);
            $findings[] = new Finding(
                category: 'ambient_protocol_conflict',
                severity: 'high',
                target: $protoId,
                plane: in_array(Plane::Buffer, array_column($handlersMap, 'plane'), true) ? Plane::Buffer : Plane::Disk,
                certainty: Certainty::Heuristic,
                source: $this->name(),
                message: sprintf(
                    'Possible competing handlers for %s (%s). Verify which controllers register at runtime.',
                    $protoId,
                    implode(', ', $handlerIds),
                ),
                evidence: [
                    'protocol' => $protoId,
                    'handlers' => $handlerIds,
                    'files' => array_values(array_filter(array_column($handlersMap, 'file'))),
                ],
                recommendedAction: 'Check controller activation and registration order before consolidating handlers.',
            );
        }

        $upstreamIncomplete = Completeness::Complete !== $model->completeness();

        return new Assessment(
            observer: $this->name(),
            completeness: $upstreamIncomplete ? Completeness::Partial : Completeness::Complete,
            findings: $findings,
            blindSpots: $upstreamIncomplete ? $model->blindSpots() : [],
        );
    }
}
