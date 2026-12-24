<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Preparation\PreparationSnapshot;

final readonly class RefactorOperation
{
    public function __construct(private ProjectInspector $inspector, private WorkspaceFactory $workspaces)
    {
    }

    /**
     * Unified dispatcher consumed by CLI (`symple refactor`), Mate (`symple_refactor`),
     * and Serena (`s.intel.rename_*`).
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function execute(string $directory, string $action, array $options = []): array
    {
        $apply = true === ($options['apply'] ?? false);
        $acknowledgeDynamic = true === ($options['acknowledge_dynamic'] ?? false);
        $root = $this->inspector->root($directory);
        $config = $this->workspaces->configuration($root);
        $workspace = $this->workspaces->open($root, $config, trustProjectCode: true === ($options['trust_project_code'] ?? false));
        $action = strtolower(trim($action));
        $from = trim((string) ($options['from'] ?? ''));
        $to = trim((string) ($options['to'] ?? ''));
        $intent = new EditIntent($action, $from, $to);
        $planner = $workspace->planner($action);
        $plan = $planner->plan($workspace->model(), $workspace->context, $intent);
        if ($plan->intent != $intent) {
            throw new \LogicException('The planner returned a plan for a different intent.');
        }

        $payload = $plan->toArray();
        $publicFiles = $payload['writes'];
        $fileMoves = $payload['moves'];
        $editsByLayer = ['php' => 0, 'twig' => 0, 'yaml' => 0, 'markdown' => 0];
        foreach ($publicFiles as $file) {
            $layer = $file['layer'];
            $editsByLayer[$layer] = ($editsByLayer[$layer] ?? 0) + $file['edits_count'];
        }
        $totalEdits = array_sum($editsByLayer);
        $dynamicWarnings = array_map(
            static fn (BlindSpot $spot): array => ['kind' => $spot->kind] + $spot->meta + $spot->toArray(),
            $plan->blindSpots,
        );
        $conflicts = $plan->conflicts;
        if (!$plan->verifiedSyntax && [] === $conflicts) {
            $conflicts[] = ['reason' => 'The planner could not verify syntax.'];
        }

        $basePayload = [
            'action' => $action,
            'planner' => $planner->name(),
            'from' => $from,
            'to' => $to,
            'applied' => false,
            'preview' => !$apply,
            'verified_syntax' => $plan->verifiedSyntax,
            'files_affected' => count($publicFiles),
            'edits_count' => $totalEdits,
            'edits_by_layer' => $editsByLayer,
            'file_moves' => $fileMoves,
            'files' => $publicFiles,
            'dynamic_warnings' => $dynamicWarnings,
            'conflicts' => $conflicts,
            'changes' => [],
        ];

        if ([] !== $conflicts) {
            return [
                'status' => 'incomplete',
                'summary' => sprintf(
                    'Refused %s (%s -> %s): %d conflict(s) detected; no files were modified.',
                    $action,
                    $from,
                    $to,
                    count($conflicts),
                ),
            ] + $basePayload;
        }

        if (!$apply) {
            return [
                'status' => 'completed',
                'summary' => sprintf(
                    'Preview %s (%s -> %s): %d edit(s) across %d file(s), %d file move(s), %d dynamic warning(s). Pass --apply to execute.',
                    $action,
                    $from,
                    $to,
                    $totalEdits,
                    count($publicFiles),
                    count($fileMoves),
                    count($dynamicWarnings),
                ),
            ] + $basePayload;
        }

        if ([] !== $dynamicWarnings && !$acknowledgeDynamic) {
            return [
                'status' => 'incomplete',
                'summary' => sprintf(
                    'Refused to apply %s (%s -> %s): %d dynamic or ambiguous reference(s) cannot be safely rewritten. Review dynamic_warnings and pass --acknowledge-dynamic to apply.',
                    $action,
                    $from,
                    $to,
                    count($dynamicWarnings),
                ),
                'requires_dynamic_acknowledgement' => true,
            ] + $basePayload;
        }

        if ([] === $publicFiles && [] === $fileMoves) {
            return [
                'status' => 'completed',
                'summary' => sprintf('No AST-verified occurrences of %s found for %s; no files modified.', $from, $action),
                'applied' => true,
                'preview' => false,
            ] + $basePayload;
        }

        $journalDir = PreparationSnapshot::pathsFor($config->stateDir)['directory'];
        $transaction = new PatchTransaction($workspace->context->fileStore, $journalDir);
        $txResult = $transaction->commit($plan, acknowledgeBlindSpots: $acknowledgeDynamic);
        $isUnfinalized = TransactionResult::STATUS_COMMIT_UNFINALIZED === $txResult->status;
        if (TransactionResult::STATUS_COMMITTED !== $txResult->status && !$isUnfinalized) {
            throw new \RuntimeException(implode('; ', $txResult->errors) ?: 'Transactional refactor commit failed.');
        }

        $nextSteps = [
            'Run vendor/bin/symple prepare --trust-project-code to refresh the compiled Symfony graph and record the evolution delta.',
            'Run impacted PHPUnit / functional tests to verify runtime behavior.',
        ];
        if (null !== $txResult->journalPath) {
            $nextSteps[] = $isUnfinalized
                ? 'Unfinalized journal remains at '.$txResult->journalPath.': do not edit refactored targets until you verify committed files and remove or recover the journal.'
                : 'Remove committed transaction journal '.$txResult->journalPath.' (or run PatchTransaction::recover() for cleanup-only removal).';
        }

        $resultPayload = [
            'status' => $isUnfinalized ? 'incomplete' : 'completed',
            'summary' => sprintf(
                'Applied %s (%s -> %s): %d AST-verified edit(s) across %d file(s) and %d file move(s).%s',
                $action,
                $from,
                $to,
                $totalEdits,
                count($publicFiles),
                count($fileMoves),
                [] !== $txResult->errors ? ' Warning: '.implode('; ', $txResult->errors) : '',
            ),
            'applied' => true,
            'preview' => false,
            'recovery_pending' => $txResult->recoveryPending,
            'changes' => $txResult->changes,
            'warnings' => $txResult->errors,
            'next_steps' => $nextSteps,
        ];
        if (null !== $txResult->journalPath) {
            $resultPayload['journal_path'] = $txResult->journalPath;
        }

        return $resultPayload + $basePayload;
    }
}
