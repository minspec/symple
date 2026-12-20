<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Source;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\DocsIndex;

/**
 * Live CommonMark AST FactSource across Disk and Buffer Markdown documents.
 */
final class MarkdownDocsFactSource implements FactSource
{
    public function __construct(private readonly DocsIndex $docsIndex = new DocsIndex())
    {
    }

    public function name(): string
    {
        return 'markdown_docs';
    }

    public function plane(): Plane
    {
        return Plane::Disk;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        if (!$context->budget->consume(1)) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Disk,
                completeness: Completeness::Unavailable,
                freshnessToken: 'budget-exhausted',
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before scanning Markdown docs.'),
                ],
            );
        }

        $diskNodes = [];
        $bufferNodes = [];
        $facts = [];
        $hashes = [];

        $listed = $this->docsIndex->query($context->root, 'list');
        foreach ((array) ($listed['documents'] ?? []) as $doc) {
            $rel = is_array($doc) ? (string) ($doc['path'] ?? '') : '';
            if ('' === $rel) {
                continue;
            }
            $parsed = $this->docsIndex->parseFile($context->root, $rel);
            if (null === $parsed) {
                continue;
            }
            $hashes['disk:'.$rel] = hash('sha256', implode("\n", $parsed['lines']));
            $this->emitDocNodes($rel, $parsed, Plane::Disk, $diskNodes, $facts);
        }

        foreach ($context->bufferedPaths() as $rel) {
            if (!str_ends_with(strtolower($rel), '.md')) {
                continue;
            }
            $raw = $context->buffers[$rel];
            $parsed = $this->docsIndex->parseMarkdown($rel, $raw);
            $hashes['buffer:'.$rel] = hash('sha256', $raw);
            $this->emitDocNodes($rel, $parsed, Plane::Buffer, $bufferNodes, $facts);
        }

        ksort($hashes, SORT_STRING);
        $meta = [];
        if ([] !== $bufferNodes) {
            $meta['plane_nodes'] = [Plane::Buffer->value => $bufferNodes];
        }

        return new Observation(
            source: $this->name(),
            plane: Plane::Disk,
            completeness: Completeness::Complete,
            freshnessToken: hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR)),
            nodes: $diskNodes,
            facts: $facts,
            meta: $meta,
        );
    }

    /**
     * @param array<string, mixed>                $parsed
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     */
    private function emitDocNodes(string $rel, array $parsed, Plane $plane, array &$nodes, array &$facts): void
    {
        foreach ((array) ($parsed['sections'] ?? []) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $slug = (string) ($section['slug'] ?? '');
            $docId = 'doc:'.$rel.'#'.$slug;
            $nodes[$docId] = [
                'id' => $docId,
                'kind' => 'doc',
                'name' => $rel.'#'.$slug,
                'file' => $rel,
                'title' => (string) ($section['title'] ?? ''),
                'start_line' => (int) ($section['start_line'] ?? 1),
            ];
            foreach ((array) ($section['code_spans'] ?? []) as $span) {
                if (!is_string($span)) {
                    continue;
                }
                $parsedId = NodeId::parse($span);
                if (null !== $parsedId) {
                    $facts[] = new Fact(
                        subject: $docId,
                        relation: 'documents',
                        object: NodeId::canonical($parsedId['kind'], $parsedId['name']),
                        plane: $plane,
                        certainty: Certainty::Proven,
                        source: $this->name(),
                        evidence: ['file' => $rel, 'line' => (int) ($section['start_line'] ?? 1)],
                    );
                }
            }
        }
    }
}
