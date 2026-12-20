<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Tests\Support\ConfigGraph;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Independent PHP verification of the dev/conf configuration graph, declared PHP
 * obligation targets, test-kit architecture boundaries, and zero-regex policy.
 */
final class ObligationCoverageTest extends TestCase
{
    public function testConfigurationGraphIsValidAndMatchesIndex(): void
    {
        $graph = ConfigGraph::load();
        self::assertGreaterThanOrEqual(8, count($graph->nodes()));
        self::assertSame([], $graph->validate(), 'PHP ConfigGraph::validate() reported errors.');
    }

    public function testEveryDeclaredPhpObligationTargetIsDiscoverable(): void
    {
        $graph = ConfigGraph::load();
        /** @var list<array<string, mixed>> $obligations */
        $obligations = (array) $graph->ref('conf.tests.obligations#obligations');
        self::assertNotEmpty($obligations);

        $checked = 0;
        foreach ($obligations as $obligation) {
            /** @var list<string> $phpTests */
            $phpTests = (array) ($obligation['php_tests'] ?? []);
            foreach ($phpTests as $target) {
                $parts = explode('::', (string) $target, 2);
                self::assertCount(2, $parts, 'Malformed PHP obligation target: '.$target);
                [$className, $methodName] = $parts;
                self::assertTrue(class_exists($className), 'Missing PHP test class for obligation '.$obligation['id'].': '.$className);
                self::assertTrue(
                    is_subclass_of($className, TestCase::class),
                    'PHP obligation class must extend PHPUnit TestCase: '.$className,
                );
                self::assertTrue(
                    method_exists($className, $methodName),
                    sprintf('Missing PHP test method %s::%s for obligation %s.', $className, $methodName, (string) $obligation['id']),
                );
                $ref = new \ReflectionMethod($className, $methodName);
                self::assertTrue($ref->isPublic(), 'PHP obligation test method must be public: '.$target);
                ++$checked;
            }
        }

        self::assertGreaterThanOrEqual(14, $checked);
    }

    public function testPhpTestKitBoundariesAndZeroRegexPolicy(): void
    {
        $repoRoot = dirname(__DIR__, 2);
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();

        // 1. Pure independent test-kit modules must NOT import production resolvers, analyzers, or observers.
        $protectedFiles = [
            'tests/Support/ConfigGraph.php',
            'tests/Support/TestKit/ContractVerdict.php',
            'tests/Support/TestKit/OverlayContractEvaluator.php',
            'tests/Support/TestKit/CalibrationContractEvaluator.php',
            'tests/Support/TestKit/FaultWitnessRunner.php',
        ];
        $forbiddenNamespaces = [
            'Minspec\\Symple\\SymfonyGraph',
            'Minspec\\Symple\\ApplicationIntelligence',
            'Minspec\\Symple\\Engine\\',
            'Minspec\\Symple\\Adapter\\',
            'Minspec\\Symple\\ServiceResolver',
        ];
        foreach ($protectedFiles as $rel) {
            $stmts = $parser->parse((string) file_get_contents($repoRoot.'/'.$rel));
            self::assertNotNull($stmts, 'Failed to parse '.$rel);
            /** @var list<Use_> $uses */
            $uses = $finder->findInstanceOf($stmts, Use_::class);
            foreach ($uses as $useStmt) {
                foreach ($useStmt->uses as $item) {
                    $imported = $item->name->toString();
                    foreach ($forbiddenNamespaces as $forbidden) {
                        self::assertFalse(
                            $imported === rtrim($forbidden, '\\') || str_starts_with($imported, $forbidden),
                            sprintf('Independent test-kit file %s must not import %s.', $rel, $imported),
                        );
                    }
                }
            }
        }

        // 2. AST zero-regex guard across all PHP files under tests/.
        $regexViolations = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot.'/tests', \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            $stmts = $parser->parse((string) file_get_contents($file->getPathname()));
            self::assertNotNull($stmts, 'Failed to parse '.$file->getPathname());
            $hits = $finder->find($stmts, static function (Node $node): bool {
                if ($node instanceof FuncCall && $node->name instanceof Name && str_starts_with($node->name->toString(), 'preg_')) {
                    return true;
                }
                if (($node instanceof StaticCall || $node instanceof MethodCall)
                    && $node->name instanceof Identifier
                    && str_contains($node->name->toString(), 'RegularExpression')) {
                    return true;
                }

                return false;
            });
            if ([] !== $hits) {
                $rel = ltrim(substr($file->getPathname(), strlen($repoRoot)), '/');
                $lines = array_map(static fn (Node $n): int => $n->getStartLine(), $hits);
                $regexViolations[] = $rel.': lines '.implode(',', $lines);
            }
        }

        self::assertSame([], $regexViolations, "Regex usage found in PHP tests:\n".implode("\n", $regexViolations));
    }
}
