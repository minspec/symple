<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Planner;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\EditPlanner;
use Minspec\Symple\Contract\FileMove;
use Minspec\Symple\Contract\FileWrite;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\CrossLayerRefactor;
use Minspec\Symple\Engine\WorkspaceModel;

/**
 * EditPlanner adapter converting semantic cross-layer refactor intents into a
 * syntax-verified PatchPlan using receiver-typed AST analysis without touching disk.
 */
final class CrossLayerEditPlanner implements EditPlanner
{
    public function __construct(private readonly CrossLayerRefactor $refactor = new CrossLayerRefactor())
    {
    }

    public function name(): string
    {
        return 'cross_layer_ast';
    }

    public function actions(): array
    {
        return CrossLayerRefactor::VALID_ACTIONS;
    }

    public function plan(WorkspaceModel $model, WorkspaceContext $context, EditIntent $intent): PatchPlan
    {
        if (!$context->budget->consume(1)) {
            return new PatchPlan(
                intent: $intent,
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before planning refactor edits.'),
                ],
                verifiedSyntax: false,
            );
        }

        $planned = $this->refactor->planBuffers($context->root, $intent->action, [
            'from' => $intent->from,
            'to' => $intent->to,
        ]);

        $writes = [];
        foreach ($planned['prepared_files'] as $file) {
            $writes[] = new FileWrite(
                path: $file['path'],
                layer: $file['layer'],
                beforeSha256: $file['before_sha256'],
                afterContent: $file['updated'],
                edits: $file['edits'],
            );
        }

        $moves = [];
        foreach ($planned['file_moves'] as $move) {
            $moves[] = new FileMove(
                from: $move['from'],
                to: $move['to'],
                beforeSha256: $context->fileStore->sha256($move['from']),
            );
        }

        $blindSpots = [];
        foreach ($planned['dynamic_warnings'] as $warning) {
            $kind = (string) ($warning['kind'] ?? 'dynamic_reference');
            $file = (string) ($warning['file'] ?? '');
            $line = (int) ($warning['line'] ?? 0);
            $blindSpots[] = new BlindSpot(
                source: (string) ($warning['source'] ?? $this->name()),
                plane: Plane::Disk,
                kind: $kind,
                reason: (string) ($warning['reason'] ?? 'Dynamic or ambiguous expression cannot be statically rewritten.'),
                location: '' !== $file ? ($line > 0 ? $file.':'.$line : $file) : null,
                meta: $warning,
            );
        }

        // Also inherit relevant ambiguous_receiver blind spots from WorkspaceModel if not already captured.
        foreach ($model->blindSpots() as $spot) {
            if ('ambiguous_receiver' !== $spot->kind) {
                continue;
            }
            $arg = match ($intent->action) {
                'rename-route' => $spot->meta['route'] ?? $spot->meta['argument'] ?? null,
                'rename-template' => $spot->meta['template'] ?? null,
                default => null,
            };
            if ($arg !== $intent->from) {
                continue;
            }
            $already = false;
            foreach ($blindSpots as $existing) {
                if ($existing->kind === $spot->kind && $existing->location === $spot->location) {
                    $already = true;
                    break;
                }
            }
            if (!$already) {
                $blindSpots[] = $spot;
            }
        }

        return new PatchPlan(
            intent: $intent,
            writes: $writes,
            moves: $moves,
            conflicts: $planned['conflicts'],
            blindSpots: $blindSpots,
            verifiedSyntax: [] === $planned['conflicts'],
        );
    }
}
