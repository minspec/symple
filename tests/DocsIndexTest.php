<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\DocsIndex;
use Minspec\Symple\Operations;
use PHPUnit\Framework\TestCase;

final class DocsIndexTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symple-docs-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/docs', 0777, true);
        mkdir($this->root.'/vendor/acme', 0777, true);

        file_put_contents($this->root.'/composer.json', json_encode([
            'name' => 'fixture/docs-app',
        ], JSON_THROW_ON_ERROR));

        file_put_contents($this->root.'/README.md', <<<'MD'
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
MD);

        file_put_contents($this->root.'/docs/ARCHITECTURE.md', <<<'MD'
Architecture Guide
==================

## Checkout Flow

The `route:app_checkout` endpoint delegates to `App\Controller\CheckoutController::submit`
and dispatches `App\Message\ChargeCard`.

See [Root Setup](../README.md#setup) and [Broken File](MISSING.md).

## Reference Links

Read [the setup guide][setup-ref].

[setup-ref]: ../README.md#setup
MD);

        // Vendor docs must be excluded automatically.
        file_put_contents($this->root.'/vendor/acme/README.md', "# Vendor Doc\n\nShould never appear.\n");
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testListOutlineReadSectionAndIgnoresFencedHashes(): void
    {
        $docs = new DocsIndex();

        $listed = $docs->query($this->root, 'list');
        self::assertSame(2, $listed['total']);
        self::assertSame(['README.md', 'docs/ARCHITECTURE.md'], array_column($listed['documents'], 'path'));

        $outline = $docs->query($this->root, 'outline', ['path' => 'README.md']);
        $slugs = array_column($outline['sections'], 'slug');
        self::assertSame(['fixture-app', 'setup', 'nested-note', 'overview', 'overview-1'], $slugs);
        self::assertNotContains('not-a-heading-inside-fenced-code', $slugs);

        $setupOwn = $docs->query($this->root, 'section', [
            'path' => 'README.md',
            'heading' => 'setup',
            'include_subsections' => false,
        ]);
        self::assertTrue($setupOwn['found']);
        self::assertStringContainsString('symple prepare', $setupOwn['section']['content']);
        self::assertStringNotContainsString('Nested Note', $setupOwn['section']['content']);

        $setupFull = $docs->query($this->root, 'section', ['path' => 'README.md#setup']);
        self::assertTrue($setupFull['found']);
        self::assertStringContainsString('Nested Note', $setupFull['section']['content']);
    }

    public function testSearchLinksAndSemanticReferencesWorkWithoutRegex(): void
    {
        $docs = new DocsIndex();

        $search = $docs->query($this->root, 'search', ['query' => 'Checkout Flow']);
        self::assertGreaterThanOrEqual(1, $search['total']);
        self::assertSame('heading_exact', $search['matches'][0]['match_kind']);
        self::assertSame('docs/ARCHITECTURE.md', $search['matches'][0]['path']);

        $codeHit = $docs->query($this->root, 'search', ['query' => 'route:app_checkout']);
        self::assertSame('code_span_exact', $codeHit['matches'][0]['match_kind']);
        self::assertSame('checkout-flow', $codeHit['matches'][0]['slug']);

        $broken = $docs->query($this->root, 'links', ['broken_only' => true]);
        self::assertSame(2, $broken['broken_count']);
        $targets = array_column($broken['links'], 'target');
        sort($targets);
        self::assertSame(['MISSING.md', 'docs/ARCHITECTURE.md#nope'], $targets);

        $refs = $docs->query($this->root, 'references', ['query' => 'route:app_checkout']);
        self::assertSame(1, $refs['total']);
        self::assertSame('docs/ARCHITECTURE.md', $refs['references'][0]['file']);
        self::assertSame('checkout-flow', $refs['references'][0]['slug']);
    }

    public function testReplaceAndInsertSectionEditMarkdownByAstWithoutLineNumbers(): void
    {
        $docs = new DocsIndex();

        $replaced = $docs->query($this->root, 'replace-section', [
            'path' => 'README.md',
            'heading' => 'setup',
            'body' => "Updated setup instructions.\n\nUse `symple docs`.",
            'include_subsections' => false,
        ]);
        self::assertSame(['README.md'], $replaced['changes']);

        $afterReplace = (string) file_get_contents($this->root.'/README.md');
        self::assertStringContainsString('Updated setup instructions.', $afterReplace);
        self::assertStringNotContainsString('echo "hello"', $afterReplace);
        // Preserves nested subsection and following sibling sections.
        self::assertStringContainsString('### Nested Note', $afterReplace);
        self::assertStringContainsString('## Overview', $afterReplace);

        $inserted = $docs->query($this->root, 'insert-section', [
            'path' => 'docs/ARCHITECTURE.md',
            'after' => 'checkout-flow',
            'heading' => 'Security Boundaries',
            'body' => 'Protected by `#[IsGranted]`.',
        ]);
        self::assertSame('security-boundaries', $inserted['slug']);
        self::assertSame(2, $inserted['level']);

        $outline = $docs->query($this->root, 'outline', ['path' => 'docs/ARCHITECTURE.md']);
        self::assertSame(
            ['architecture-guide', 'checkout-flow', 'security-boundaries', 'reference-links'],
            array_column($outline['sections'], 'slug'),
        );
    }

    public function testOperationsRejectsUnsafePathsAndNonMarkdownFiles(): void
    {
        $ops = Operations::create();
        $bad = $ops->run('docs', [
            'project_root' => $this->root,
            'action' => 'outline',
            'path' => '../outside.md',
        ]);
        self::assertSame('failed', $bad['status']);

        $nonMd = $ops->run('docs', [
            'project_root' => $this->root,
            'action' => 'outline',
            'path' => 'composer.json',
        ]);
        self::assertSame('failed', $nonMd['status']);
    }

    public function testEmptyHeadingOptionFallsBackToPositionalQueryForSectionAndReferences(): void
    {
        $ops = Operations::create();

        // Mirrors CLI `symple docs section setup --path=README.md`, where OperationCommand
        // always supplies `'heading' => ''` alongside `'query' => 'setup'`.
        $section = $ops->run('docs', [
            'project_root' => $this->root,
            'action' => 'section',
            'path' => 'README.md',
            'heading' => '',
            'query' => 'setup',
        ]);
        self::assertSame('completed', $section['status']);
        self::assertTrue($section['data']['found']);
        self::assertSame('setup', $section['data']['section']['slug']);

        // And references falls back to heading when query is an empty string.
        $refs = $ops->run('docs', [
            'project_root' => $this->root,
            'action' => 'references',
            'query' => '',
            'heading' => 'route:app_checkout',
        ]);
        self::assertSame('completed', $refs['status']);
        self::assertSame(1, $refs['data']['total']);
    }

    public function testMultilineHtmlCommentsDoNotCreateHeadingsOrCorruptSectionEdits(): void
    {
        file_put_contents($this->root.'/docs/COMMENTS.md', <<<'MD'
# Comments Guide

<!-- generated:start -->

## Visible Section

Intro text mentioning `<!--` in inline code stays active.

<!--
## Hidden ATX Heading

Hidden Setext Heading
=====================

[commented link](BROKEN.md)
-->

Still inside Visible Section.

## After Comment

Final paragraph.
MD);

        $docs = new DocsIndex();
        $outline = $docs->query($this->root, 'outline', ['path' => 'docs/COMMENTS.md']);
        $slugs = array_column($outline['sections'], 'slug');
        self::assertSame(['comments-guide', 'visible-section', 'after-comment'], $slugs);

        $broken = $docs->query($this->root, 'links', [
            'path' => 'docs/COMMENTS.md',
            'broken_only' => true,
        ]);
        self::assertSame(0, $broken['broken_count']);

        $docs->query($this->root, 'replace-section', [
            'path' => 'docs/COMMENTS.md',
            'heading' => 'visible-section',
            'body' => 'Clean replacement body.',
            'include_subsections' => false,
        ]);

        $updated = (string) file_get_contents($this->root.'/docs/COMMENTS.md');
        self::assertStringContainsString('Clean replacement body.', $updated);
        self::assertStringNotContainsString('Hidden ATX Heading', $updated);
        self::assertStringNotContainsString('Still inside Visible Section.', $updated);
        self::assertStringContainsString("## After Comment\n\nFinal paragraph.", $updated);
    }

    public function testDuplicateAndSuffixedHeadingsProduceUniqueSlugsAndEditOnlyIntendedSection(): void
    {
        file_put_contents($this->root.'/docs/DUPS.md', <<<'MD'
# Dups

## Overview

First overview body.

## Overview-1

Explicitly suffixed overview-1 body.

## Overview

Second plain overview body.
MD);

        $docs = new DocsIndex();
        $outline = $docs->query($this->root, 'outline', ['path' => 'docs/DUPS.md']);
        $slugs = array_column($outline['sections'], 'slug');
        self::assertSame(count($slugs), count(array_unique($slugs)), 'Every section slug must be unique: '.implode(', ', $slugs));
        self::assertSame(['dups', 'overview', 'overview-1', 'overview-2'], $slugs);

        // Insert another duplicate "Overview" and another "Overview-1": returned slugs MUST be unique & accurate!
        $ins1 = $docs->query($this->root, 'insert-section', [
            'path' => 'docs/DUPS.md',
            'after' => 'overview-2',
            'heading' => 'Overview',
            'body' => 'Third plain overview body.',
        ]);
        self::assertSame('overview-3', $ins1['slug']);

        $ins2 = $docs->query($this->root, 'insert-section', [
            'path' => 'docs/DUPS.md',
            'after' => $ins1['slug'],
            'heading' => 'Overview-1',
            'body' => 'Second overview-1 body.',
        ]);
        self::assertSame('overview-1-1', $ins2['slug']);

        // Replace ONLY the newly inserted `overview-3` using its returned slug; siblings stay untouched!
        $docs->query($this->root, 'replace-section', [
            'path' => 'docs/DUPS.md',
            'heading' => $ins1['slug'],
            'body' => 'Updated third plain overview body.',
        ]);
        $after = (string) file_get_contents($this->root.'/docs/DUPS.md');
        self::assertStringContainsString('First overview body.', $after);
        self::assertStringContainsString('Explicitly suffixed overview-1 body.', $after);
        self::assertStringContainsString('Second plain overview body.', $after);
        self::assertStringContainsString('Updated third plain overview body.', $after);
        self::assertStringNotContainsString('Third plain overview body.', $after);
        self::assertStringContainsString('Second overview-1 body.', $after);

        // Editing by ambiguous duplicate title ("Overview") MUST fail closed rather than editing the wrong section.
        $ops = Operations::create();
        $ambiguous = $ops->run('docs', [
            'project_root' => $this->root,
            'action' => 'replace-section',
            'path' => 'docs/DUPS.md',
            'heading' => 'Overview',
            'body' => 'Should be refused.',
        ]);
        self::assertSame('failed', $ambiguous['status']);
        self::assertSame('invalid_input', $ambiguous['error']['type']);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
