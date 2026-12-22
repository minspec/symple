<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\DocsIndex;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\Tests\Support\ConfigGraph;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class DocsIndexTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-docs', '');
        $this->workspace->writeJson('composer.json', ['name' => 'fixture/docs-app'])->writeFiles([
            'README.md' => <<<'MD'
---
title: Fixture App
---

# Fixture App

See [Architecture](docs/ARCHITECTURE.md#checkout-flow) and [Missing Anchor](docs/ARCHITECTURE.md#nope).

## Setup

Run `vendor/bin/symple prepare --trust-project-code`.

```sh
# Not a heading inside fenced code!
echo "hello"
```

### Nested Note

Keep this subsection intact when replacing Setup.

## Overview

Duplicate heading test below.

## Overview

Second overview heading gets slug `overview-1`.
MD,
            'docs/ARCHITECTURE.md' => <<<'MD'
Architecture Guide
==================

## Checkout Flow

The `route:app_checkout` endpoint delegates to `App\Controller\CheckoutController::submit`
and dispatches `App\Message\ChargeCard`.

See [Root Setup](../README.md#setup) and [Broken File](MISSING.md).

## Reference Links

Read [the setup guide][setup-ref].

[setup-ref]: ../README.md#setup
MD,
            'vendor/acme/README.md' => "# Vendor Doc\n\nShould never appear.\n",
        ]);
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testListOutlineReadSectionAndIgnoresFencedHashes(): void
    {
        $docs = new DocsIndex();

        $listed = $docs->query($this->workspace->root, 'list');
        self::assertSame(['README.md', 'docs/ARCHITECTURE.md'], array_column($listed['documents'], 'path'));

        $outline = $docs->query($this->workspace->root, 'outline', ['path' => 'README.md']);
        $slugs = array_column($outline['sections'], 'slug');
        self::assertSame(['fixture-app', 'setup', 'nested-note', 'overview', 'overview-1'], $slugs);
        self::assertNotContains('not-a-heading-inside-fenced-code', $slugs);

        $setupOwn = $docs->query($this->workspace->root, 'section', ['path' => 'README.md', 'heading' => 'setup', 'include_subsections' => false]);
        self::assertTrue($setupOwn['found']);
        self::assertStringContainsString('symple prepare', $setupOwn['section']['content']);
        self::assertStringNotContainsString('Nested Note', $setupOwn['section']['content']);

        $alias = $this->driver->run('docs', ['action' => 'read-section', 'path' => 'README.md', 'heading' => 'setup']);
        self::assertSame('invalid_input', $alias['error']['type']);

        $mateFull = $this->driver->mate('docs', ['action' => 'section', 'path' => 'README.md', 'heading' => 'setup']);
        self::assertStringContainsString('Nested Note', $mateFull['data']['section']['content']);
        $mateOwn = $this->driver->mate('docs', ['action' => 'section', 'path' => 'README.md', 'heading' => 'setup', 'includeSubsections' => false]);
        self::assertStringNotContainsString('Nested Note', $mateOwn['data']['section']['content']);
    }

    public function testSearchLinksSemanticReferencesAndTwentyKindTargetExpansion(): void
    {
        $docs = new DocsIndex();

        $search = $docs->query($this->workspace->root, 'search', ['query' => 'Checkout Flow']);
        self::assertSame('heading_exact', $search['matches'][0]['match_kind']);
        self::assertSame('docs/ARCHITECTURE.md', $search['matches'][0]['path']);

        $codeHit = $docs->query($this->workspace->root, 'search', ['query' => 'route:app_checkout']);
        self::assertSame('code_span_exact', $codeHit['matches'][0]['match_kind']);

        $broken = $docs->query($this->workspace->root, 'links', ['broken_only' => true]);
        $targets = array_column($broken['links'], 'target');
        sort($targets);
        self::assertSame(['MISSING.md', 'docs/ARCHITECTURE.md#nope'], $targets);

        // Verify all 20 semantic kinds expand from bare code spans using dev/conf/contracts/resolution.yml.
        /** @var array<string, array{target: string, bare_span: string}> $cases */
        $cases = (array) ConfigGraph::load()->ref('conf.contracts.resolution#docs_target_expansion');
        self::assertCount(20, $cases);
        self::assertEqualsCanonicalizing(SymfonyGraph::VALID_KINDS, array_keys($cases));

        $idx = 1;
        foreach ($cases as $kind => $case) {
            $this->workspace->write('docs/kinds/'.$kind.'.md', sprintf("# Entry %02d\n\nRef `%s`.\n", $idx++, $case['bare_span']));
        }
        foreach ($cases as $kind => $case) {
            $hits = $docs->referencesForTargets($this->workspace->root, [$case['target']]);
            $expectedFile = 'docs/kinds/'.$kind.'.md';
            $matching = array_values(array_filter($hits, static fn (array $h): bool => ($h['file'] ?? null) === $expectedFile));
            self::assertCount(1, $matching, sprintf('Failed to match `%s` for %s.', $case['bare_span'], $case['target']));
            self::assertContains($case['target'], $matching[0]['matched_targets']);
            self::assertContains('code_span', $matching[0]['match_kinds']);
        }
    }

    public function testReplaceInsertCommentsDuplicatesAndPathSafety(): void
    {
        $docs = new DocsIndex();

        $replaced = $docs->query($this->workspace->root, 'replace-section', [
            'path' => 'README.md',
            'heading' => 'setup',
            'body' => "Updated setup instructions.\n\nUse `symple docs`.",
            'include_subsections' => false,
        ]);
        self::assertSame(['README.md'], $replaced['changes']);
        $after = (string) file_get_contents($this->workspace->path('README.md'));
        self::assertStringContainsString('Updated setup instructions.', $after);
        self::assertStringNotContainsString('echo "hello"', $after);
        self::assertStringContainsString('### Nested Note', $after);

        $inserted = $docs->query($this->workspace->root, 'insert-section', [
            'path' => 'docs/ARCHITECTURE.md',
            'after' => 'checkout-flow',
            'heading' => 'Security Boundaries',
            'body' => 'Protected by `#[IsGranted]`.',
        ]);
        self::assertSame('security-boundaries', $inserted['slug']);
        self::assertSame(
            ['architecture-guide', 'checkout-flow', 'security-boundaries', 'reference-links'],
            array_column($docs->query($this->workspace->root, 'outline', ['path' => 'docs/ARCHITECTURE.md'])['sections'], 'slug'),
        );

        // Multiline HTML comments hide headings & links cleanly.
        $this->workspace->write('docs/COMMENTS.md', "# Comments\n\n## Visible\n\nText `<!--` ok.\n\n<!--\n## Hidden\n\n[broken](NOPE.md)\n-->\n\nStill visible.\n\n## After\n\nDone.\n");
        self::assertSame(['comments', 'visible', 'after'], array_column($docs->query($this->workspace->root, 'outline', ['path' => 'docs/COMMENTS.md'])['sections'], 'slug'));
        self::assertSame(0, $docs->query($this->workspace->root, 'links', ['path' => 'docs/COMMENTS.md', 'broken_only' => true])['broken_count']);

        // Duplicate + explicitly suffixed headings yield unique slugs & fail closed on ambiguous plain title.
        $this->workspace->write('docs/DUPS.md', "# Dups\n\n## Overview\n\nFirst.\n\n## Overview-1\n\nExplicit.\n\n## Overview\n\nSecond.\n");
        self::assertSame(['dups', 'overview', 'overview-1', 'overview-2'], array_column($docs->query($this->workspace->root, 'outline', ['path' => 'docs/DUPS.md'])['sections'], 'slug'));
        $ins1 = $docs->query($this->workspace->root, 'insert-section', ['path' => 'docs/DUPS.md', 'after' => 'overview-2', 'heading' => 'Overview', 'body' => 'Third.']);
        $ins2 = $docs->query($this->workspace->root, 'insert-section', ['path' => 'docs/DUPS.md', 'after' => $ins1['slug'], 'heading' => 'Overview-1', 'body' => 'Second-1.']);
        self::assertSame('overview-3', $ins1['slug']);
        self::assertSame('overview-1-1', $ins2['slug']);
        $docs->query($this->workspace->root, 'replace-section', ['path' => 'docs/DUPS.md', 'heading' => 'overview-3', 'body' => 'Updated third.']);
        $dupsAfter = (string) file_get_contents($this->workspace->path('docs/DUPS.md'));
        self::assertStringContainsString('First.', $dupsAfter);
        self::assertStringContainsString('Explicit.', $dupsAfter);
        self::assertStringContainsString('Updated third.', $dupsAfter);
        self::assertStringNotContainsString('Third.', $dupsAfter);

        self::assertSame('failed', $this->driver->run('docs', ['action' => 'replace-section', 'path' => 'docs/DUPS.md', 'heading' => 'Overview', 'body' => 'nope'])['status']);
        self::assertSame('failed', $this->driver->run('docs', ['action' => 'outline', 'path' => '../outside.md'])['status']);
        self::assertSame('failed', $this->driver->run('docs', ['action' => 'outline', 'path' => 'composer.json'])['status']);

        // Empty --heading / --query fallback via Operations.
        self::assertSame('setup', $this->driver->run('docs', ['action' => 'section', 'path' => 'README.md', 'heading' => '', 'query' => 'setup'])['data']['section']['slug']);
        self::assertSame(1, $this->driver->run('docs', ['action' => 'references', 'query' => '', 'heading' => 'route:app_checkout'])['data']['total']);
    }
}
