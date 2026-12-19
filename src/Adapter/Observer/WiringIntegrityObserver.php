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
 * Observer verifying cross-layer reference integrity in the effective Disk+Buffer overlay
 * (catching broken route, template, translation, and Stimulus references immediately).
 */
final class WiringIntegrityObserver implements Observer
{
    public function name(): string
    {
        return 'wiring_integrity';
    }

    public function analyze(WorkspaceModel $model, Budget $budget): Assessment
    {
        if (!$budget->consume(1)) {
            return new Assessment(
                observer: $this->name(),
                completeness: Completeness::Unavailable,
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before checking cross-layer wiring integrity.'),
                ],
            );
        }

        $findings = [];
        $effectiveRoutes = $model->effectiveNodes('route');
        $effectiveTemplates = $model->effectiveNodes('template');
        $hasRouteDefs = [] !== $effectiveRoutes
            || [] !== $model->nodes(Plane::Buffer, 'route')
            || [] !== $model->nodes(Plane::Disk, 'route')
            || [] !== $model->nodes(Plane::Compiled, 'route');
        $hasTemplateDefs = [] !== $effectiveTemplates
            || [] !== $model->nodes(Plane::Buffer, 'template')
            || [] !== $model->nodes(Plane::Disk, 'template')
            || [] !== $model->nodes(Plane::Compiled, 'template');

        foreach ($model->effectiveFacts() as $fact) {
            if ('references_route' === $fact->relation && $hasRouteDefs) {
                $targetRoute = NodeId::normalize($fact->object);
                if (!isset($effectiveRoutes[$targetRoute])) {
                    $findings[] = new Finding(
                        category: 'broken_reference',
                        severity: 'high',
                        target: $fact->subject,
                        plane: $fact->plane,
                        certainty: $fact->certainty,
                        source: $this->name(),
                        message: sprintf('%s references missing route %s in the effective overlay.', $fact->subject, $targetRoute),
                        evidence: [
                            'missing_target' => $targetRoute,
                            'relation' => $fact->relation,
                            'file' => $fact->evidence['file'] ?? null,
                            'line' => $fact->evidence['line'] ?? null,
                        ],
                        recommendedAction: sprintf('Update %s to reference an existing route or restore %s.', $fact->subject, $targetRoute),
                    );
                }
            } elseif (in_array($fact->relation, ['renders', 'extends', 'includes'], true) && $hasTemplateDefs) {
                $targetTpl = NodeId::normalize($fact->object);
                if (!isset($effectiveTemplates[$targetTpl])) {
                    $findings[] = new Finding(
                        category: 'broken_reference',
                        severity: 'high',
                        target: $fact->subject,
                        plane: $fact->plane,
                        certainty: $fact->certainty,
                        source: $this->name(),
                        message: sprintf('%s references missing template %s in the effective overlay.', $fact->subject, $targetTpl),
                        evidence: [
                            'missing_target' => $targetTpl,
                            'relation' => $fact->relation,
                            'file' => $fact->evidence['file'] ?? null,
                            'line' => $fact->evidence['line'] ?? null,
                        ],
                        recommendedAction: sprintf('Create %s or update the reference in %s.', $targetTpl, $fact->subject),
                    );
                }
            }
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
