<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

use Minspec\Symple\Tests\Support\ConfigGraph;

/**
 * Independent evaluator for multi-plane overlay drift contracts defined in
 * dev/conf/contracts/multi_plane.yml.
 *
 * Hard boundary: ZERO imports from Symple production analyzers, observers, or resolvers.
 */
final class OverlayContractEvaluator
{
    /**
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>|null $spec
     */
    public function evaluate(array $payload, ?array $spec = null): ContractVerdict
    {
        $spec ??= (array) ConfigGraph::load()->ref('conf.contracts.multi_plane#overlay_drift');
        $findings = $payload['findings'] ?? null;
        if (!is_array($findings) || [] === $findings) {
            return ContractVerdict::fail(
                'MISSING_OVERLAY_FINDING',
                'Overlay payload contains no structured public findings.',
                ['findings_count' => is_array($findings) ? count($findings) : null],
            );
        }

        foreach ((array) ($spec['expected_findings'] ?? []) as $expected) {
            if (!is_array($expected)) {
                continue;
            }
            $category = (string) ($expected['category'] ?? '');
            $target = (string) ($expected['target'] ?? '');
            $expectedPlanes = is_array($expected['planes'] ?? null) ? $expected['planes'] : null;
            $expectedChange = isset($expected['change']) ? (string) $expected['change'] : null;
            $expectedMissing = isset($expected['missing_target']) ? (string) $expected['missing_target'] : null;

            $sameCategory = array_values(array_filter(
                $findings,
                static fn (mixed $item): bool => is_array($item) && ($item['category'] ?? null) === $category,
            ));
            if ([] === $sameCategory) {
                return ContractVerdict::fail(
                    'MISSING_OVERLAY_FINDING',
                    sprintf('Overlay payload missing any finding in category %s.', $category),
                    ['expected' => $expected],
                );
            }

            $matched = false;
            foreach ($sameCategory as $item) {
                if (($item['target'] ?? null) !== $target) {
                    continue;
                }
                $evidence = is_array($item['evidence'] ?? null) ? $item['evidence'] : [];
                if (null !== $expectedPlanes) {
                    $actualPlanes = $evidence['planes'] ?? null;
                    if (!is_array($actualPlanes)) {
                        continue;
                    }
                    $planesMatch = true;
                    foreach ($expectedPlanes as $plane) {
                        if (!in_array($plane, $actualPlanes, true)) {
                            $planesMatch = false;
                            break;
                        }
                    }
                    if (!$planesMatch) {
                        continue;
                    }
                }
                if (null !== $expectedChange && ($evidence['change'] ?? null) !== $expectedChange) {
                    continue;
                }
                if (null !== $expectedMissing && ($evidence['missing_target'] ?? null) !== $expectedMissing) {
                    continue;
                }
                $matched = true;
                break;
            }

            if (!$matched) {
                return ContractVerdict::fail(
                    'WRONG_OVERLAY_TARGET_OR_PLANES',
                    sprintf('No structured finding matched target=%s in category=%s.', $target, $category),
                    ['expected' => $expected, 'category_findings' => $sameCategory],
                );
            }
        }

        return ContractVerdict::pass('All structured overlay drift findings verified.');
    }
}
