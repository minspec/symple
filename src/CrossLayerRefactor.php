<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\FileMove;
use Minspec\Symple\Contract\FileWrite;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Preparation\ProjectPath;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\UnionType;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Loader\ArrayLoader;
use Twig\Node\Node as TwigNode;
use Twig\Source as TwigSource;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Zero-regex, AST-verified transactional cross-layer refactoring engine.
 *
 * Atomically plans and executes multi-language renames across:
 *   - PHP AST (nikic/php-parser exact byte spans)
 *   - Twig token stream (Twig\Environment::tokenize)
 *   - YAML configuration (Symfony\Component\Yaml parsed + re-verified)
 *   - Markdown documentation (DocsIndex CommonMark inline code-span scanner)
 *
 * Defaults to dry-run preview (`apply = false`), surfaces dynamic-edge hazards
 * from the fresh semantic graph, refuses apply when unacknowledged dynamic
 * references exist, syntax-verifies every mutated buffer before touching disk,
 * and rolls back on I/O error.
 */
final class CrossLayerRefactor
{
    public const VALID_ACTIONS = ['rename-route', 'rename-template', 'rename-parameter'];
    private const MAX_FILE_BYTES = 2 * 1024 * 1024;
    private const MAX_FILES = 5000;

    /** @internal */
    public const ROUTE_ATTRIBUTES = [
        'Symfony\\Component\\Routing\\Attribute\\Route' => true,
        'Symfony\\Component\\Routing\\Annotation\\Route' => true,
    ];

    /** @internal */
    public const TEMPLATE_ATTRIBUTES = [
        'Symfony\\Bridge\\Twig\\Attribute\\Template' => true,
        'Symfony\\UX\\TwigComponent\\Attribute\\AsTwigComponent' => true,
        'Symfony\\UX\\LiveComponent\\Attribute\\AsLiveComponent' => true,
    ];

    /** @internal */
    public const AUTOWIRE_ATTRIBUTES = [
        'Symfony\\Component\\DependencyInjection\\Attribute\\Autowire' => true,
    ];

    /** @internal */
    public const ROUTE_CALL_METHODS = [
        'generateUrl' => true,
        'redirectToRoute' => true,
        'generate' => true,
    ];

    /** @internal */
    public const RENDER_CALL_METHODS = [
        'render' => true,
        'renderView' => true,
        'renderBlock' => true,
        'renderBlockView' => true,
        'renderForm' => true,
    ];

    /** @internal */
    public const PARAM_CALL_METHODS = [
        'getParameter' => true,
        'hasParameter' => true,
    ];

    private const TWIG_TEMPLATE_TAGS = [
        'extends' => true,
        'include' => true,
        'embed' => true,
        'import' => true,
        'from' => true,
        'use' => true,
        'form_theme' => true,
    ];

    private readonly PreparationSnapshot $snapshot;
    private readonly DocsIndex $docsIndex;

    public function __construct(
        private readonly ProjectInspector $inspector = new ProjectInspector(),
        ?DocsIndex $docsIndex = null,
    ) {
        $this->snapshot = new PreparationSnapshot();
        $this->docsIndex = $docsIndex ?? new DocsIndex($inspector);
    }

    /**
     * Plan AST-verified edits and moves in memory without touching disk.
     * Shared by CrossLayerEditPlanner and execute().
     *
     * @param array<string, mixed> $options
     *
     * @return array{
     *     root: string,
     *     state_dir: string,
     *     action: string,
     *     from: string,
     *     to: string,
     *     prepared_files: array<string, array<string, mixed>>,
     *     file_moves: list<array{from: string, to: string}>,
     *     edits_by_layer: array<string, int>,
     *     total_edits: int,
     *     dynamic_warnings: list<array<string, mixed>>,
     *     conflicts: list<array<string, mixed>>,
     * }
     */
    public function planBuffers(string $directory, string $action, array $options = []): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, self::VALID_ACTIONS, true)) {
            throw new \InvalidArgumentException('Refactor action must be one of: '.implode(', ', self::VALID_ACTIONS).'.');
        }

        $from = trim((string) ($options['from'] ?? ''));
        $to = trim((string) ($options['to'] ?? ''));
        $this->validateIdentifiers($action, $from, $to);

        $root = $this->inspector->root($directory);
        $layout = $this->snapshot->layout($root);
        $paths = PreparationSnapshot::pathsFor($layout['state_dir']);

        $dynamicWarnings = $this->collectGraphDynamicWarnings($root, $paths['graph'], $action);
        $conflicts = [];
        $fileMoves = [];

        if ('rename-template' === $action) {
            $sourceTemplate = 'templates/'.$from;
            $targetTemplate = 'templates/'.$to;
            $sourcePathError = $this->checkContainedNoSymlinkPath($root, $sourceTemplate);
            $targetPathError = $this->checkContainedNoSymlinkPath($root, $targetTemplate);
            if (null !== $sourcePathError) {
                $conflicts[] = [
                    'path' => $sourceTemplate,
                    'reason' => $sourcePathError,
                ];
            }
            if (null !== $targetPathError) {
                $conflicts[] = [
                    'path' => $targetTemplate,
                    'reason' => $targetPathError,
                ];
            }
            if (null === $sourcePathError && null === $targetPathError && is_file($root.'/'.$sourceTemplate) && !is_link($root.'/'.$sourceTemplate)) {
                if (file_exists($root.'/'.$targetTemplate) || is_link($root.'/'.$targetTemplate)) {
                    $conflicts[] = [
                        'path' => $targetTemplate,
                        'reason' => sprintf('Destination template %s already exists.', $targetTemplate),
                    ];
                } else {
                    $fileMoves[] = ['from' => $sourceTemplate, 'to' => $targetTemplate];
                }
            }
        }

        /** @var array<string, array{path: string, layer: string, original: string, edits: list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>}> $plan */
        $plan = [];

        $this->planPhpEdits($root, $action, $from, $to, $plan, $conflicts, $dynamicWarnings);
        $this->planTwigEdits($root, $action, $from, $to, $plan, $conflicts, $dynamicWarnings);
        $this->planYamlEdits($root, $action, $from, $to, $plan, $conflicts);
        $this->planMarkdownEdits($root, $action, $from, $to, $plan);

        ksort($plan, SORT_STRING);
        $preparedFiles = [];
        $editsByLayer = ['php' => 0, 'twig' => 0, 'yaml' => 0, 'markdown' => 0];
        $totalEdits = 0;

        foreach ($plan as $rel => $filePlan) {
            if ([] === $filePlan['edits']) {
                continue;
            }
            $edits = $this->deduplicateAndValidateSpans($rel, $filePlan['edits'], $conflicts);
            if ([] === $edits) {
                continue;
            }
            $updated = $this->applySpans($filePlan['original'], $edits);
            if ($updated === $filePlan['original']) {
                continue;
            }

            $syntaxError = $this->verifySyntax($filePlan['layer'], $rel, $updated);
            if (null !== $syntaxError) {
                $conflicts[] = [
                    'path' => $rel,
                    'reason' => 'Post-edit syntax verification failed: '.$syntaxError,
                ];
                continue;
            }

            $editsByLayer[$filePlan['layer']] = ($editsByLayer[$filePlan['layer']] ?? 0) + count($edits);
            $totalEdits += count($edits);
            $preparedFiles[$rel] = [
                'path' => $rel,
                'layer' => $filePlan['layer'],
                'original' => $filePlan['original'],
                'updated' => $updated,
                'before_sha256' => hash('sha256', $filePlan['original']),
                'after_sha256' => hash('sha256', $updated),
                'edits' => array_map(static fn (array $e): array => [
                    'line' => $e['line'],
                    'kind' => $e['kind'],
                    'before' => $e['before'],
                    'after' => $e['after'],
                ], $edits),
            ];
        }

        return [
            'root' => $root,
            'state_dir' => $layout['state_dir'],
            'action' => $action,
            'from' => $from,
            'to' => $to,
            'prepared_files' => $preparedFiles,
            'file_moves' => $fileMoves,
            'edits_by_layer' => $editsByLayer,
            'total_edits' => $totalEdits,
            'dynamic_warnings' => $this->deduplicateWarnings($dynamicWarnings),
            'conflicts' => $conflicts,
        ];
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
        $planned = $this->planBuffers($directory, $action, $options);

        $root = $planned['root'];
        $stateDir = $planned['state_dir'];
        $action = $planned['action'];
        $from = $planned['from'];
        $to = $planned['to'];
        $preparedFiles = $planned['prepared_files'];
        $fileMoves = $planned['file_moves'];
        $editsByLayer = $planned['edits_by_layer'];
        $totalEdits = $planned['total_edits'];
        $dynamicWarnings = $planned['dynamic_warnings'];
        $conflicts = $planned['conflicts'];

        $publicFiles = array_values(array_map(static fn (array $f): array => [
            'path' => $f['path'],
            'layer' => $f['layer'],
            'before_sha256' => $f['before_sha256'],
            'after_sha256' => $f['after_sha256'],
            'edits_count' => count($f['edits']),
            'edits' => $f['edits'],
        ], $preparedFiles));

        $basePayload = [
            'action' => $action,
            'from' => $from,
            'to' => $to,
            'applied' => false,
            'preview' => !$apply,
            'verified_syntax' => [] === $conflicts,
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

        if ([] === $preparedFiles && [] === $fileMoves) {
            return [
                'status' => 'completed',
                'summary' => sprintf('No AST-verified occurrences of %s found for %s; no files modified.', $from, $action),
                'applied' => true,
                'preview' => false,
            ] + $basePayload;
        }

        // Durable journaled transactional commit via PatchTransaction + LocalFileSystemStore.
        $fileStore = new LocalFileSystemStore($root);
        $writes = [];
        foreach ($preparedFiles as $file) {
            $writes[] = new FileWrite(
                path: $file['path'],
                layer: $file['layer'],
                beforeSha256: $file['before_sha256'],
                afterContent: $file['updated'],
                edits: $file['edits'],
            );
        }
        $moves = [];
        foreach ($fileMoves as $move) {
            $moves[] = new FileMove(
                from: $move['from'],
                to: $move['to'],
                beforeSha256: $fileStore->sha256($move['from']),
            );
        }

        $patchPlan = new PatchPlan(
            intent: new EditIntent($action, $from, $to),
            writes: $writes,
            moves: $moves,
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );
        $journalDir = PreparationSnapshot::pathsFor($stateDir)['directory'];
        $txResult = (new PatchTransaction($fileStore, $journalDir))->commit($patchPlan, acknowledgeBlindSpots: true);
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

    private function validateIdentifiers(string $action, string $from, string $to): void
    {
        if ('' === $from || '' === $to) {
            throw new \InvalidArgumentException($action.' requires non-empty `from` and `to` identifiers.');
        }
        if ($from === $to) {
            throw new \InvalidArgumentException('`from` and `to` identifiers must differ.');
        }
        foreach ([$from, $to] as $value) {
            if (strpbrk($value, "\r\n\t\0") !== false) {
                throw new \InvalidArgumentException('Identifiers must not contain whitespace control characters.');
            }
        }
        if ('rename-template' === $action) {
            ProjectPath::relative($from);
            ProjectPath::relative($to);
        } elseif ('rename-parameter' === $action) {
            if (str_contains($from, '%') || str_contains($to, '%')) {
                throw new \InvalidArgumentException('Parameter names must not include surrounding % delimiters.');
            }
        }
    }

    /**
     * Check that every existing segment from $root down to $relative (inclusive) is a regular
     * non-symlink path contained within the canonical project root. Returns an error message on violation.
     */
    private function checkContainedNoSymlinkPath(string $root, string $relative): ?string
    {
        try {
            $cleanRel = ProjectPath::relative($relative);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $canonicalRoot = realpath($root);
        if (false === $canonicalRoot) {
            return 'Project root could not be resolved.';
        }

        $current = $canonicalRoot;
        foreach (explode('/', $cleanRel) as $segment) {
            $current .= '/'.$segment;
            if (is_link($current)) {
                return sprintf('Refusing to traverse or modify symbolic link path: %s.', $cleanRel);
            }
            if (file_exists($current)) {
                $resolved = realpath($current);
                if (false === $resolved || !str_starts_with($resolved, $canonicalRoot.'/')) {
                    return sprintf('Refusing path escaping project root: %s.', $cleanRel);
                }
            }
        }

        return null;
    }

    private function assertContainedNoSymlinkPath(string $root, string $relative): void
    {
        $error = $this->checkContainedNoSymlinkPath($root, $relative);
        if (null !== $error) {
            throw new \RuntimeException($error);
        }
    }

    /** @return list<array<string, mixed>> */
    private function collectGraphDynamicWarnings(string $root, string $graphRel, string $action): array
    {
        $relevantKinds = match ($action) {
            'rename-route' => ['references_route' => true],
            'rename-template' => [
                'renders' => true,
                'extends' => true,
                'includes' => true,
                'imports' => true,
                'uses_template' => true,
                'uses_form_theme' => true,
            ],
            'rename-parameter' => ['references_parameter' => true],
            default => [],
        };

        $readiness = $this->snapshot->readiness($root);
        if (!$readiness['enabled'] || !$readiness['fresh']) {
            return [];
        }
        $graphPath = $root.'/'.$graphRel;
        if (!is_file($graphPath) || is_link($graphPath)) {
            return [];
        }
        try {
            $graph = json_decode((string) file_get_contents($graphPath), true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }
        if (!is_array($graph['dynamic_edges'] ?? null)) {
            return [];
        }

        $warnings = [];
        foreach ($graph['dynamic_edges'] as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $kind = (string) ($edge['kind'] ?? '');
            if (!isset($relevantKinds[$kind])) {
                continue;
            }
            $warnings[] = [
                'source' => 'semantic_graph',
                'kind' => $kind,
                'from' => (string) ($edge['from'] ?? ''),
                'file' => (string) ($edge['file'] ?? ''),
                'line' => (int) ($edge['line'] ?? 0),
                'reason' => sprintf('Dynamic %s expression in %s:%d cannot be statically rewritten.', $kind, (string) ($edge['file'] ?? ''), (int) ($edge['line'] ?? 0)),
            ];
        }

        return $warnings;
    }

    /**
     * @param array<string, array{path: string, layer: string, original: string, edits: list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>}> $plan
     * @param list<array<string, mixed>> $conflicts
     * @param list<array<string, mixed>> $dynamicWarnings
     */
    private function planPhpEdits(
        string $root,
        string $action,
        string $from,
        string $to,
        array &$plan,
        array &$conflicts,
        array &$dynamicWarnings,
    ): void {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $files = $this->collectFiles($root, ['src', 'tests', 'config'], '.php');

        // Pass 1: parse all PHP files once with NameResolver and collect full class-parent ancestry
        // so multi-level controller hierarchies (`Child -> BaseController -> AbstractController`)
        // resolve accurately across files and external unknown base classes fail closed.
        /** @var array<string, array{code: string, ast: array<Node>}> $parsedFiles */
        $parsedFiles = [];
        /** @var array<string, ?string> $classParents */
        $classParents = [];

        foreach ($files as $rel => $abs) {
            $code = file_get_contents($abs);
            if (false === $code || '' === $code) {
                continue;
            }
            try {
                $ast = $parser->parse($code);
            } catch (\Throwable) {
                continue;
            }
            if (!is_array($ast)) {
                continue;
            }
            $resolver = new NodeTraverser();
            $resolver->addVisitor(new NameResolver());
            $resolvedAst = $resolver->traverse($ast);
            $parsedFiles[$rel] = ['code' => $code, 'ast' => $resolvedAst];
            PhpAstFactSource::collectClassParents($resolvedAst, $classParents);
        }

        // Pass 2: plan receiver-typed edits using the resolved cross-file inheritance graph.
        foreach ($parsedFiles as $rel => $entry) {
            $code = $entry['code'];
            $ast = $entry['ast'];

            $fileEdits = [];
            $fileConflicts = [];
            $fileDynamics = [];

            $traverser = new NodeTraverser();
            $traverser->addVisitor(new class($rel, $code, $action, $from, $to, $classParents, $fileEdits, $fileConflicts, $fileDynamics) extends NodeVisitorAbstract {
                private ?string $classRoutePrefix = null;
                private ?string $currentClass = null;
                /** @var array<string, string> */
                private array $propertyTypes = [];
                /** @var array<string, string> */
                private array $localTypes = [];

                /**
                 * @param array<string, ?string>                                                                   $classParents
                 * @param list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> $edits
                 * @param list<array<string, mixed>>                                                               $conflicts
                 * @param list<array<string, mixed>>                                                               $dynamics
                 */
                public function __construct(
                    private readonly string $rel,
                    private readonly string $code,
                    private readonly string $action,
                    private readonly string $from,
                    private readonly string $to,
                    private readonly array $classParents,
                    private array &$edits,
                    private array &$conflicts,
                    private array &$dynamics,
                ) {
                }

                public function enterNode(Node $node): null
                {
                    if ($node instanceof Class_) {
                        if (null === $node->name) {
                            return null;
                        }
                        $this->classRoutePrefix = null;
                        $this->propertyTypes = [];
                        $this->currentClass = isset($node->namespacedName) ? ltrim($node->namespacedName->toString(), '\\') : (null !== $node->name ? $node->name->toString() : null);
                        foreach ($node->getProperties() as $prop) {
                            $t = $this->resolveTypeString($prop->type);
                            foreach ($prop->props as $p) {
                                $this->propertyTypes[$p->name->toString()] = $t;
                            }
                        }
                        foreach ($node->attrGroups as $group) {
                            $prefix = $this->extractRouteNameAttr($group);
                            if (null !== $prefix) {
                                $this->classRoutePrefix = $prefix->value;
                            }
                        }
                        if ('rename-template' === $this->action) {
                            $this->inspectTemplateAttributes($node->attrGroups);
                        }

                        return null;
                    }

                    if ($node instanceof ClassMethod) {
                        $methodName = $node->name->toString();
                        $this->localTypes = null !== $this->currentClass ? ['this' => $this->currentClass] : [];
                        foreach ($node->params as $param) {
                            if ($param->var instanceof Variable && is_string($param->var->name)) {
                                $t = $this->resolveTypeString($param->type);
                                $this->localTypes[$param->var->name] = $t;
                                if ('__construct' === $methodName && 0 !== $param->flags) {
                                    $this->propertyTypes[$param->var->name] = $t;
                                }
                            }
                        }
                        if ('rename-route' === $this->action) {
                            $this->inspectMethodRouteAttributes($node->attrGroups);
                        } elseif ('rename-template' === $this->action) {
                            $this->inspectTemplateAttributes($node->attrGroups);
                        }
                        if ('rename-parameter' === $this->action) {
                            foreach ($node->params as $param) {
                                $this->inspectAutowireAttributes($param->attrGroups);
                            }
                        }

                        return null;
                    }

                    if ($node instanceof Assign && $node->var instanceof Variable && is_string($node->var->name)) {
                        if ($node->expr instanceof New_ && $node->expr->class instanceof Name) {
                            $this->localTypes[$node->var->name] = ltrim($node->expr->class->toString(), '\\');
                        }
                    }

                    if ($node instanceof Node\Stmt\Property && 'rename-parameter' === $this->action) {
                        $this->inspectAutowireAttributes($node->attrGroups);

                        return null;
                    }

                    if ($node instanceof MethodCall && $node->name instanceof Identifier) {
                        $methodName = $node->name->toString();
                        if ('rename-route' === $this->action && isset(CrossLayerRefactor::ROUTE_CALL_METHODS[$methodName])) {
                            $arg = $this->firstArgOrNamed($node->getArgs(), ['name', 'route']);
                            if (null !== $arg) {
                                $recvType = $this->inferReceiverType($node->var);
                                $isAmbiguous = null === $recvType || isset(PhpAstFactSource::AMBIGUOUS_TYPES[$recvType]);

                                if ('generate' === $methodName) {
                                    $isRouter = null !== $recvType && isset(PhpAstFactSource::ROUTER_TYPES[$recvType]);
                                    if ($isRouter) {
                                        if ($arg->value instanceof String_) {
                                            if ($arg->value->value === $this->from) {
                                                $this->recordStringReplace($arg->value, $this->to, 'php_route_call');
                                            }
                                        } else {
                                            $this->dynamics[] = [
                                                'source' => 'php_ast',
                                                'kind' => 'references_route',
                                                'from' => $this->rel,
                                                'file' => $this->rel,
                                                'line' => $node->getStartLine(),
                                                'reason' => sprintf('Dynamic route expression in %s::generate() at %s:%d.', $recvType, $this->rel, $node->getStartLine()),
                                            ];
                                        }
                                    } elseif ($isAmbiguous && $arg->value instanceof String_ && $arg->value->value === $this->from) {
                                        $this->dynamics[] = [
                                            'source' => 'php_ast',
                                            'kind' => 'ambiguous_receiver',
                                            'from' => $this->rel,
                                            'file' => $this->rel,
                                            'line' => $node->getStartLine(),
                                            'receiver_type' => $recvType ?: 'unknown',
                                            'method' => 'generate',
                                            'argument' => $this->from,
                                            'reason' => sprintf('Ambiguous untyped/object receiver on ->generate(%s) at %s:%d; refusing silent rewrite.', var_export($this->from, true), $this->rel, $node->getStartLine()),
                                        ];
                                    }
                                } else {
                                    $ancestry = PhpAstFactSource::classifyControllerAncestry($recvType, $this->classParents);
                                    $isController = 'controller' === $ancestry;
                                    $isAmbiguousController = 'unknown' === $ancestry;
                                    if ($arg->value instanceof String_) {
                                        if ($arg->value->value === $this->from) {
                                            if ($isController) {
                                                $this->recordStringReplace($arg->value, $this->to, 'php_route_call');
                                            } elseif ($isAmbiguousController) {
                                                $this->dynamics[] = [
                                                    'source' => 'php_ast',
                                                    'kind' => 'ambiguous_receiver',
                                                    'from' => $this->rel,
                                                    'file' => $this->rel,
                                                    'line' => $node->getStartLine(),
                                                    'receiver_type' => $recvType ?: 'unknown',
                                                    'method' => $methodName,
                                                    'argument' => $this->from,
                                                    'reason' => sprintf('Ambiguous receiver (%s) on ->%s(%s) at %s:%d; refusing silent rewrite.', $recvType ?: 'unknown', $methodName, var_export($this->from, true), $this->rel, $node->getStartLine()),
                                                ];
                                            }
                                        }
                                    } elseif ($isController) {
                                        $this->dynamics[] = [
                                            'source' => 'php_ast',
                                            'kind' => 'references_route',
                                            'from' => $this->rel,
                                            'file' => $this->rel,
                                            'line' => $node->getStartLine(),
                                            'reason' => sprintf('Dynamic route expression in %s() at %s:%d.', $methodName, $this->rel, $node->getStartLine()),
                                        ];
                                    }
                                }
                            }
                        } elseif ('rename-template' === $this->action && isset(CrossLayerRefactor::RENDER_CALL_METHODS[$methodName])) {
                            $arg = $this->firstArgOrNamed($node->getArgs(), ['view', 'name', 'template']);
                            if (null !== $arg) {
                                $recvType = $this->inferReceiverType($node->var);
                                $isTwig = null !== $recvType && isset(PhpAstFactSource::TWIG_TYPES[$recvType]);
                                $ancestry = $isTwig ? 'controller' : PhpAstFactSource::classifyControllerAncestry($recvType, $this->classParents);
                                $isTwigOrController = $isTwig || 'controller' === $ancestry;
                                $isAmbiguousReceiver = !$isTwig && 'unknown' === $ancestry;
                                if ($arg->value instanceof String_) {
                                    if ($arg->value->value === $this->from) {
                                        if ($isTwigOrController) {
                                            $this->recordStringReplace($arg->value, $this->to, 'php_template_call');
                                        } elseif ($isAmbiguousReceiver) {
                                            $this->dynamics[] = [
                                                'source' => 'php_ast',
                                                'kind' => 'ambiguous_receiver',
                                                'from' => $this->rel,
                                                'file' => $this->rel,
                                                'line' => $node->getStartLine(),
                                                'receiver_type' => $recvType ?: 'unknown',
                                                'method' => $methodName,
                                                'argument' => $this->from,
                                                'reason' => sprintf('Ambiguous receiver (%s) on ->%s(%s) at %s:%d; refusing silent template rewrite.', $recvType ?: 'unknown', $methodName, var_export($this->from, true), $this->rel, $node->getStartLine()),
                                            ];
                                        }
                                    }
                                } elseif ($isTwigOrController) {
                                    $this->dynamics[] = [
                                        'source' => 'php_ast',
                                        'kind' => 'renders',
                                        'from' => $this->rel,
                                        'file' => $this->rel,
                                        'line' => $node->getStartLine(),
                                        'reason' => sprintf('Dynamic template expression in %s() at %s:%d.', $methodName, $this->rel, $node->getStartLine()),
                                    ];
                                }
                            }
                        } elseif ('rename-parameter' === $this->action && isset(CrossLayerRefactor::PARAM_CALL_METHODS[$methodName])) {
                            $arg = $this->firstArgOrNamed($node->getArgs(), ['name']);
                            if (null !== $arg) {
                                $recvType = $this->inferReceiverType($node->var);
                                $isParamBag = null !== $recvType && isset(PhpAstFactSource::PARAM_BAG_TYPES[$recvType]);
                                $ancestry = $isParamBag ? 'controller' : PhpAstFactSource::classifyControllerAncestry($recvType, $this->classParents);
                                $isParamOwner = $isParamBag || 'controller' === $ancestry;
                                $isAmbiguousReceiver = !$isParamBag && 'unknown' === $ancestry;
                                if ($arg->value instanceof String_) {
                                    if ($arg->value->value === $this->from) {
                                        if ($isParamOwner) {
                                            $this->recordStringReplace($arg->value, $this->to, 'php_parameter_call');
                                        } elseif ($isAmbiguousReceiver) {
                                            $this->dynamics[] = [
                                                'source' => 'php_ast',
                                                'kind' => 'ambiguous_receiver',
                                                'from' => $this->rel,
                                                'file' => $this->rel,
                                                'line' => $node->getStartLine(),
                                                'receiver_type' => $recvType ?: 'unknown',
                                                'method' => $methodName,
                                                'argument' => $this->from,
                                                'reason' => sprintf('Ambiguous receiver (%s) on ->%s(%s) at %s:%d; refusing silent rewrite.', $recvType ?: 'unknown', $methodName, var_export($this->from, true), $this->rel, $node->getStartLine()),
                                            ];
                                        }
                                    }
                                } elseif ($isParamOwner) {
                                    $this->dynamics[] = [
                                        'source' => 'php_ast',
                                        'kind' => 'references_parameter',
                                        'from' => $this->rel,
                                        'file' => $this->rel,
                                        'line' => $node->getStartLine(),
                                        'reason' => sprintf('Dynamic parameter expression in %s() at %s:%d.', $methodName, $this->rel, $node->getStartLine()),
                                    ];
                                }
                            }
                        }

                        return null;
                    }

                    if ($node instanceof FuncCall && 'rename-parameter' === $this->action && $node->name instanceof Name) {
                        $fn = strtolower($node->name->getLast());
                        if ('param' === $fn) {
                            $arg = $this->firstArgOrNamed($node->getArgs(), ['name']);
                            if (null !== $arg && $arg->value instanceof String_ && $arg->value->value === $this->from) {
                                $this->recordStringReplace($arg->value, $this->to, 'php_di_param_helper');
                            }
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node): null
                {
                    if ($node instanceof ClassMethod) {
                        $this->localTypes = [];
                    } elseif ($node instanceof Class_) {
                        $this->classRoutePrefix = null;
                        $this->currentClass = null;
                        $this->propertyTypes = [];
                    }

                    return null;
                }

                private function inferReceiverType(Node\Expr $expr): ?string
                {
                    if ($expr instanceof Variable && is_string($expr->name)) {
                        return $this->localTypes[$expr->name] ?? null;
                    }
                    if ($expr instanceof PropertyFetch && $expr->var instanceof Variable && 'this' === $expr->var->name && $expr->name instanceof Identifier) {
                        return $this->propertyTypes[$expr->name->toString()] ?? null;
                    }
                    if ($expr instanceof New_ && $expr->class instanceof Name) {
                        return ltrim($expr->class->toString(), '\\');
                    }

                    return null;
                }

                private function resolveTypeString(?Node $type): string
                {
                    if ($type instanceof NullableType) {
                        return $this->resolveTypeString($type->type);
                    }
                    if ($type instanceof Name) {
                        return ltrim($type->toString(), '\\');
                    }
                    if ($type instanceof Identifier) {
                        return strtolower($type->toString());
                    }
                    if ($type instanceof UnionType || $type instanceof IntersectionType) {
                        foreach ($type->types as $sub) {
                            $resolved = $this->resolveTypeString($sub);
                            if ('' !== $resolved && 'null' !== $resolved) {
                                return $resolved;
                            }
                        }
                    }

                    return '';
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectMethodRouteAttributes(array $groups): void
                {
                    foreach ($groups as $group) {
                        $nameNode = $this->extractRouteNameAttr($group);
                        if (null === $nameNode) {
                            continue;
                        }
                        $prefix = $this->classRoutePrefix ?? '';
                        $effective = $prefix.$nameNode->value;
                        if ($effective !== $this->from) {
                            continue;
                        }
                        if ('' === $prefix) {
                            $this->recordStringReplace($nameNode, $this->to, 'php_route_attribute');
                        } elseif (str_starts_with($this->to, $prefix)) {
                            $newSuffix = substr($this->to, strlen($prefix));
                            $this->recordStringReplace($nameNode, $newSuffix, 'php_route_attribute_prefixed');
                        } else {
                            $this->conflicts[] = [
                                'path' => $this->rel,
                                'line' => $nameNode->getStartLine(),
                                'reason' => sprintf(
                                    'Route %s inherits class-level #[Route(name: %s)] prefix; cannot rename to %s without altering the class prefix.',
                                    $this->from,
                                    var_export($prefix, true),
                                    $this->to,
                                ),
                            ];
                        }
                    }
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectTemplateAttributes(array $groups): void
                {
                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $fqcn = ltrim($attr->name->toString(), '\\');
                            if (!isset(CrossLayerRefactor::TEMPLATE_ATTRIBUTES[$fqcn])) {
                                continue;
                            }
                            $isComponent = str_contains($fqcn, 'Component');
                            $arg = $isComponent
                                ? $this->namedArg($attr->args, 'template')
                                : $this->firstArgOrNamed($attr->args, ['template']);
                            if (null !== $arg && $arg->value instanceof String_ && $arg->value->value === $this->from) {
                                $this->recordStringReplace($arg->value, $this->to, 'php_template_attribute');
                            }
                        }
                    }
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectAutowireAttributes(array $groups): void
                {
                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $fqcn = ltrim($attr->name->toString(), '\\');
                            if (!isset(CrossLayerRefactor::AUTOWIRE_ATTRIBUTES[$fqcn])) {
                                continue;
                            }
                            $paramArg = $this->namedArg($attr->args, 'param');
                            if (null !== $paramArg && $paramArg->value instanceof String_ && $paramArg->value->value === $this->from) {
                                $this->recordStringReplace($paramArg->value, $this->to, 'php_autowire_param');
                            }
                            $valueArg = $this->firstArgOrNamed($attr->args, ['value']);
                            if (null !== $valueArg && $valueArg->value instanceof String_) {
                                $needle = '%'.$this->from.'%';
                                if (str_contains($valueArg->value->value, $needle)) {
                                    $replaced = str_replace($needle, '%'.$this->to.'%', $valueArg->value->value);
                                    $this->recordStringReplace($valueArg->value, $replaced, 'php_autowire_value');
                                }
                            }
                        }
                    }
                }

                private function extractRouteNameAttr(AttributeGroup $group): ?String_
                {
                    foreach ($group->attrs as $attr) {
                        $fqcn = ltrim($attr->name->toString(), '\\');
                        if (!isset(CrossLayerRefactor::ROUTE_ATTRIBUTES[$fqcn])) {
                            continue;
                        }
                        $arg = $this->namedArg($attr->args, 'name');
                        if (null !== $arg && $arg->value instanceof String_) {
                            return $arg->value;
                        }
                        if (isset($attr->args[1]) && null === $attr->args[1]->name && $attr->args[1]->value instanceof String_) {
                            return $attr->args[1]->value;
                        }
                    }

                    return null;
                }

                /** @param list<Arg> $args */
                private function namedArg(array $args, string $name): ?Arg
                {
                    foreach ($args as $arg) {
                        if (null !== $arg->name && $arg->name->toString() === $name) {
                            return $arg;
                        }
                    }

                    return null;
                }

                /**
                 * @param list<Arg>    $args
                 * @param list<string> $names
                 */
                private function firstArgOrNamed(array $args, array $names): ?Arg
                {
                    foreach ($names as $name) {
                        $found = $this->namedArg($args, $name);
                        if (null !== $found) {
                            return $found;
                        }
                    }
                    if (isset($args[0]) && null === $args[0]->name) {
                        return $args[0];
                    }

                    return null;
                }

                private function recordStringReplace(String_ $node, string $newValue, string $kind): void
                {
                    $start = $node->getStartFilePos();
                    $end = $node->getEndFilePos();
                    if ($start < 0 || $end < $start) {
                        return;
                    }
                    $length = $end - $start + 1;
                    $before = substr($this->code, $start, $length);
                    $quote = str_starts_with($before, '"') ? '"' : "'";
                    $after = $quote === '"'
                        ? '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $newValue).'"'
                        : "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $newValue)."'";
                    if ($before === $after) {
                        return;
                    }
                    $this->edits[] = [
                        'start' => $start,
                        'end' => $end + 1,
                        'line' => $node->getStartLine(),
                        'kind' => $kind,
                        'before' => $before,
                        'after' => $after,
                    ];
                }
            });
            $traverser->traverse($ast);

            foreach ($fileConflicts as $c) {
                $conflicts[] = $c;
            }
            foreach ($fileDynamics as $d) {
                $dynamicWarnings[] = $d;
            }
            if ([] !== $fileEdits) {
                $plan[$rel] = [
                    'path' => $rel,
                    'layer' => 'php',
                    'original' => $code,
                    'edits' => $fileEdits,
                ];
            }
        }
    }

    /**
     * Token-stream-verified Twig edits (zero regex).
     *
     * @param array<string, array{path: string, layer: string, original: string, edits: list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>}> $plan
     * @param list<array<string, mixed>> $conflicts
     * @param list<array<string, mixed>> $dynamicWarnings
     */
    private function planTwigEdits(
        string $root,
        string $action,
        string $from,
        string $to,
        array &$plan,
        array &$conflicts,
        array &$dynamicWarnings,
    ): void {
        if ('rename-parameter' === $action) {
            return;
        }
        $twig = $this->createTwigEnvironment();
        $files = $this->collectFiles($root, ['templates'], '.twig');

        foreach ($files as $rel => $abs) {
            $code = file_get_contents($abs);
            if (false === $code || '' === $code) {
                continue;
            }
            try {
                $twig->tokenize(new TwigSource($code, $rel, $rel));
            } catch (TwigError) {
                continue;
            }

            $fileEdits = $this->scanTwigEdits($code, $rel, $action, $from, $to, $dynamicWarnings);
            if ([] !== $fileEdits) {
                $plan[$rel] = [
                    'path' => $rel,
                    'layer' => 'twig',
                    'original' => $code,
                    'edits' => $fileEdits,
                ];
            }
        }
    }

    /**
     * Full-file delimiter-aware Twig token scanner with exact byte offsets.
     *
     * Handles multiline expressions/tags, multiline `{# ... #}` comments, `{% verbatim %}` blocks,
     * and expression-scoped tag/function matching so unrelated literals (e.g. `with {label: ...}`
     * or second function arguments) are never rewritten.
     *
     * @param list<array<string, mixed>> $dynamicWarnings
     *
     * @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>
     */
    private function scanTwigEdits(
        string $code,
        string $rel,
        string $action,
        string $from,
        string $to,
        array &$dynamicWarnings,
    ): array {
        $edits = [];
        $blocks = $this->lexTwigBlocks($code);

        foreach ($blocks as $block) {
            $blockKind = $block['kind'];
            $tokens = $block['tokens'];
            $count = count($tokens);
            if (0 === $count) {
                continue;
            }

            if ('rename-route' === $action) {
                for ($i = 0; $i < $count; ++$i) {
                    $tok = $tokens[$i];
                    if ('name' !== $tok['type'] || !in_array($tok['value'], ['path', 'url'], true)) {
                        continue;
                    }
                    $prev = $i > 0 ? $tokens[$i - 1] : null;
                    if (null !== $prev && 'punct' === $prev['type'] && '.' === $prev['value']) {
                        continue;
                    }
                    $open = $tokens[$i + 1] ?? null;
                    $first = $tokens[$i + 2] ?? null;
                    if (null === $open || 'punct' !== $open['type'] || '(' !== $open['value'] || null === $first) {
                        continue;
                    }
                    if ('string' === $first['type']) {
                        if ($first['decoded'] === $from) {
                            $edits[] = $this->makeTwigStringEdit($code, $first, $to, 'twig_route_'.$tok['value']);
                        }
                    } else {
                        $dynamicWarnings[] = [
                            'source' => 'twig_tokens',
                            'kind' => 'references_route',
                            'from' => $rel,
                            'file' => $rel,
                            'line' => $first['line'],
                            'reason' => sprintf('Dynamic route argument in Twig %s() at %s:%d.', $tok['value'], $rel, $first['line']),
                        ];
                    }
                }
            } elseif ('rename-template' === $action) {
                // 1. Tag references: {% extends/include/embed/import/from/use/form_theme ... %}
                if ('block' === $blockKind && 'name' === $tokens[0]['type'] && isset(self::TWIG_TEMPLATE_TAGS[$tokens[0]['value']])) {
                    $tagName = $tokens[0]['value'];
                    $sawString = false;
                    $parenDepth = 0;
                    $braceDepth = 0;
                    $bracketIsSubscript = [];

                    for ($j = 1; $j < $count; ++$j) {
                        $t = $tokens[$j];
                        if ('punct' === $t['type']) {
                            if ('(' === $t['value']) {
                                ++$parenDepth;
                            } elseif (')' === $t['value']) {
                                $parenDepth = max(0, $parenDepth - 1);
                            } elseif ('{' === $t['value']) {
                                ++$braceDepth;
                            } elseif ('}' === $t['value']) {
                                $braceDepth = max(0, $braceDepth - 1);
                            } elseif ('[' === $t['value']) {
                                $prev = $tokens[$j - 1];
                                $isSubscript = ('name' === $prev['type'] && !in_array($prev['value'], ['with', 'include', 'extends', 'embed', 'import', 'from', 'use', 'form_theme'], true))
                                    || ('punct' === $prev['type'] && in_array($prev['value'], [')', ']'], true));
                                $bracketIsSubscript[] = $isSubscript;
                            } elseif (']' === $t['value']) {
                                array_pop($bracketIsSubscript);
                            }
                            continue;
                        }

                        $inSubscript = in_array(true, $bracketIsSubscript, true);
                        $atTopExpr = 0 === $braceDepth && !$inSubscript
                            && (0 === $parenDepth || (1 === $parenDepth && 'punct' === ($tokens[1]['type'] ?? '') && '(' === ($tokens[1]['value'] ?? '')));

                        if ('name' === $t['type'] && 0 === $parenDepth && 0 === $braceDepth && [] === $bracketIsSubscript) {
                            if ('form_theme' === $tagName) {
                                if ('only' === $t['value']) {
                                    break;
                                }
                            } elseif (in_array($t['value'], ['with', 'only', 'as', 'import', 'ignore', 'missing'], true)) {
                                break;
                            }
                            continue;
                        }

                        if ('string' === $t['type'] && $atTopExpr) {
                            $sawString = true;
                            if ($t['decoded'] === $from) {
                                $edits[] = $this->makeTwigStringEdit($code, $t, $to, 'twig_tag_'.$tagName);
                            }
                        }
                    }

                    if (!$sawString && in_array($tagName, ['extends', 'include', 'embed'], true)) {
                        $dynamicWarnings[] = [
                            'source' => 'twig_tokens',
                            'kind' => 'extends' === $tagName ? 'extends' : 'includes',
                            'from' => $rel,
                            'file' => $rel,
                            'line' => $tokens[0]['line'],
                            'reason' => sprintf('Dynamic Twig {%% %s %%} target at %s:%d.', $tagName, $rel, $tokens[0]['line']),
                        ];
                    }
                }

                // 2. Function calls: {{ include('...') }} or {% set x = include('...') %}
                $startIdx = ('block' === $blockKind && 'name' === $tokens[0]['type'] && 'include' === $tokens[0]['value']) ? 1 : 0;
                for ($i = $startIdx; $i < $count; ++$i) {
                    $tok = $tokens[$i];
                    if ('name' !== $tok['type'] || 'include' !== $tok['value']) {
                        continue;
                    }
                    $prev = $i > 0 ? $tokens[$i - 1] : null;
                    if (null !== $prev && 'punct' === $prev['type'] && '.' === $prev['value']) {
                        continue;
                    }
                    $open = $tokens[$i + 1] ?? null;
                    $first = $tokens[$i + 2] ?? null;
                    if (null === $open || 'punct' !== $open['type'] || '(' !== $open['value'] || null === $first) {
                        continue;
                    }
                    if ('string' === $first['type']) {
                        if ($first['decoded'] === $from) {
                            $edits[] = $this->makeTwigStringEdit($code, $first, $to, 'twig_include_function');
                        }
                    } else {
                        $dynamicWarnings[] = [
                            'source' => 'twig_tokens',
                            'kind' => 'includes',
                            'from' => $rel,
                            'file' => $rel,
                            'line' => $first['line'],
                            'reason' => sprintf('Dynamic Twig include() argument at %s:%d.', $rel, $first['line']),
                        ];
                    }
                }
            }
        }

        return $edits;
    }

    /**
     * @param array{type: string, value: string, decoded: string, quote: string, start: int, end: int, line: int} $token
     *
     * @return array{start: int, end: int, line: int, kind: string, before: string, after: string}
     */
    private function makeTwigStringEdit(string $code, array $token, string $to, string $kind): array
    {
        $quote = $token['quote'];
        $before = substr($code, $token['start'], $token['end'] - $token['start']);
        $after = $quote.str_replace(['\\', $quote], ['\\\\', '\\'.$quote], $to).$quote;

        return [
            'start' => $token['start'],
            'end' => $token['end'],
            'line' => $token['line'],
            'kind' => $kind,
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * Deterministically lex all Twig `{{ ... }}` and `{% ... %}` blocks across a full file with exact byte offsets.
     *
     * @return list<array{kind: string, tokens: list<array{type: string, value: string, decoded: string, quote: string, start: int, end: int, line: int}>}>
     */
    private function lexTwigBlocks(string $code): array
    {
        $blocks = [];
        $len = strlen($code);
        $i = 0;
        $line = 1;
        $inVerbatim = false;

        while ($i < $len) {
            $nextOpen = strpos($code, '{', $i);
            if (false === $nextOpen || $nextOpen + 1 >= $len) {
                break;
            }
            $line += substr_count($code, "\n", $i, $nextOpen - $i);
            $i = $nextOpen;
            $two = substr($code, $i, 2);

            if ('{#' === $two) {
                if ($inVerbatim) {
                    ++$i;
                    continue;
                }
                $commentEnd = strpos($code, '#}', $i + 2);
                if (false === $commentEnd) {
                    break;
                }
                $line += substr_count($code, "\n", $i, ($commentEnd + 2) - $i);
                $i = $commentEnd + 2;
                continue;
            }

            if ('{{' !== $two && '{%' !== $two) {
                ++$i;
                continue;
            }

            $blockKind = '{{' === $two ? 'var' : 'block';
            $closeDelim = '{{' === $two ? '}}' : '%}';
            $i += 2;
            if ($i < $len && ('-' === $code[$i] || '~' === $code[$i])) {
                ++$i;
            }

            $tokens = [];
            while ($i < $len) {
                $ch = $code[$i];
                if (" " === $ch || "\t" === $ch || "\r" === $ch || "\n" === $ch) {
                    if ("\n" === $ch) {
                        ++$line;
                    }
                    ++$i;
                    continue;
                }
                if (('-' === $ch || '~' === $ch) && $i + 2 < $len && substr($code, $i + 1, 2) === $closeDelim) {
                    $i += 3;
                    break;
                }
                if ($i + 1 < $len && substr($code, $i, 2) === $closeDelim) {
                    $i += 2;
                    break;
                }

                if ("'" === $ch || '"' === $ch) {
                    $quote = $ch;
                    $start = $i;
                    $tokLine = $line;
                    ++$i;
                    $decoded = '';
                    $closed = false;
                    $interpolated = false;
                    while ($i < $len) {
                        $c = $code[$i];
                        if ("\n" === $c) {
                            ++$line;
                        }
                        if ('\\' === $c && $i + 1 < $len) {
                            if ("\n" === $code[$i + 1]) {
                                ++$line;
                            }
                            $decoded .= $code[$i + 1];
                            $i += 2;
                            continue;
                        }
                        if ('"' === $quote && '#' === $c && $i + 1 < $len && '{' === $code[$i + 1]) {
                            $interpolated = true;
                            $i += 2;
                            $interpDepth = 1;
                            while ($i < $len && $interpDepth > 0) {
                                $ic = $code[$i];
                                if ("\n" === $ic) {
                                    ++$line;
                                } elseif ('{' === $ic) {
                                    ++$interpDepth;
                                } elseif ('}' === $ic) {
                                    --$interpDepth;
                                } elseif ("'" === $ic || '"' === $ic) {
                                    $iq = $ic;
                                    ++$i;
                                    while ($i < $len) {
                                        if ("\n" === $code[$i]) {
                                            ++$line;
                                        }
                                        if ('\\' === $code[$i] && $i + 1 < $len) {
                                            $i += 2;
                                            continue;
                                        }
                                        if ($code[$i] === $iq) {
                                            break;
                                        }
                                        ++$i;
                                    }
                                }
                                ++$i;
                            }
                            continue;
                        }
                        if ($c === $quote) {
                            $closed = true;
                            ++$i;
                            break;
                        }
                        $decoded .= $c;
                        ++$i;
                    }
                    if ($closed) {
                        $tokens[] = [
                            'type' => $interpolated ? 'interpolated_string' : 'string',
                            'value' => substr($code, $start, $i - $start),
                            'decoded' => $decoded,
                            'quote' => $quote,
                            'start' => $start,
                            'end' => $i,
                            'line' => $tokLine,
                        ];
                    }
                    continue;
                }

                if (ctype_alpha($ch) || '_' === $ch) {
                    $start = $i;
                    $tokLine = $line;
                    ++$i;
                    while ($i < $len && (ctype_alnum($code[$i]) || '_' === $code[$i])) {
                        ++$i;
                    }
                    $val = substr($code, $start, $i - $start);
                    $tokens[] = [
                        'type' => 'name',
                        'value' => $val,
                        'decoded' => $val,
                        'quote' => '',
                        'start' => $start,
                        'end' => $i,
                        'line' => $tokLine,
                    ];
                    continue;
                }

                if (ctype_digit($ch)) {
                    $start = $i;
                    $tokLine = $line;
                    ++$i;
                    while ($i < $len && (ctype_digit($code[$i]) || '.' === $code[$i])) {
                        ++$i;
                    }
                    $val = substr($code, $start, $i - $start);
                    $tokens[] = [
                        'type' => 'number',
                        'value' => $val,
                        'decoded' => $val,
                        'quote' => '',
                        'start' => $start,
                        'end' => $i,
                        'line' => $tokLine,
                    ];
                    continue;
                }

                $tokens[] = [
                    'type' => 'punct',
                    'value' => $ch,
                    'decoded' => $ch,
                    'quote' => '',
                    'start' => $i,
                    'end' => $i + 1,
                    'line' => $line,
                ];
                ++$i;
            }

            if ($inVerbatim) {
                if ('block' === $blockKind && 'name' === ($tokens[0]['type'] ?? '') && 'endverbatim' === ($tokens[0]['value'] ?? '')) {
                    $inVerbatim = false;
                }
                continue;
            }
            if ('block' === $blockKind && 'name' === ($tokens[0]['type'] ?? '') && 'verbatim' === ($tokens[0]['value'] ?? '')) {
                $inVerbatim = true;
                continue;
            }

            $blocks[] = ['kind' => $blockKind, 'tokens' => $tokens];
        }

        return $blocks;
    }

    /**
     * YAML-parsed & verified config edits (routes, form_themes, parameters, %param% interpolations).
     *
     * @param array<string, array{path: string, layer: string, original: string, edits: list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>}> $plan
     * @param list<array<string, mixed>> $conflicts
     */
    private function planYamlEdits(
        string $root,
        string $action,
        string $from,
        string $to,
        array &$plan,
        array &$conflicts,
    ): void {
        $files = array_merge(
            $this->collectFiles($root, ['config'], '.yaml'),
            $this->collectFiles($root, ['config'], '.yml'),
        );
        ksort($files, SORT_STRING);

        foreach ($files as $rel => $abs) {
            if ('config/secrets' === $rel || str_starts_with($rel, 'config/secrets/')) {
                continue;
            }
            $code = file_get_contents($abs);
            if (false === $code || '' === $code) {
                continue;
            }
            try {
                $parsed = Yaml::parse($code);
            } catch (\Throwable) {
                continue;
            }
            if (!is_array($parsed)) {
                continue;
            }

            $fileEdits = [];
            if ('rename-route' === $action && $this->isRoutesYaml($rel)) {
                if (array_key_exists($from, $parsed)) {
                    $fileEdits = array_merge($fileEdits, $this->locateYamlTopLevelKeyEdit($code, $from, $to, 'yaml_route_key'));
                }
            } elseif ('rename-template' === $action) {
                if ($this->yamlHasTwigFormTheme($parsed, $from)) {
                    $fileEdits = array_merge($fileEdits, $this->locateYamlFormThemeEdits($code, $from, $to));
                }
            } elseif ('rename-parameter' === $action) {
                if (is_array($parsed['parameters'] ?? null) && array_key_exists($from, $parsed['parameters'])) {
                    $fileEdits = array_merge($fileEdits, $this->locateYamlParametersKeyEdit($code, $from, $to));
                }
                if ($this->yamlContainsSubstring($parsed, '%'.$from.'%')) {
                    $fileEdits = array_merge($fileEdits, $this->locateYamlInterpolationEdits($code, $from, $to));
                }
            }

            if ([] !== $fileEdits) {
                $plan[$rel] = [
                    'path' => $rel,
                    'layer' => 'yaml',
                    'original' => $code,
                    'edits' => $fileEdits,
                ];
            }
        }
    }

    /**
     * CommonMark inline code-span refactoring across project Markdown docs (never touches prose, links, or fenced blocks).
     *
     * @param array<string, array{path: string, layer: string, original: string, edits: list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>}> $plan
     */
    private function planMarkdownEdits(
        string $root,
        string $action,
        string $from,
        string $to,
        array &$plan,
    ): void {
        $list = $this->docsIndex->query($root, 'list');
        $docs = is_array($list['documents'] ?? null) ? $list['documents'] : [];

        $hasDistinctSeparator = str_contains($from, '_') || str_contains($from, '.') || str_contains($from, '-') || str_contains($from, '/');
        $exactMap = match ($action) {
            'rename-route' => array_filter([
                'route:'.$from => 'route:'.$to,
                $from => $hasDistinctSeparator ? $to : null,
            ], static fn (?string $v): bool => null !== $v),
            'rename-template' => [
                'template:'.$from => 'template:'.$to,
                'templates/'.$from => 'templates/'.$to,
                $from => $to,
            ],
            'rename-parameter' => array_filter([
                'parameter:'.$from => 'parameter:'.$to,
                '%'.$from.'%' => '%'.$to.'%',
                $from => $hasDistinctSeparator ? $to : null,
            ], static fn (?string $v): bool => null !== $v),
            default => [],
        };

        foreach ($docs as $doc) {
            $rel = is_array($doc) ? (string) ($doc['path'] ?? '') : '';
            if ('' === $rel) {
                continue;
            }
            $abs = $root.'/'.$rel;
            if (is_link($abs) || !is_file($abs) || !is_readable($abs)) {
                continue;
            }
            $raw = file_get_contents($abs);
            if (false === $raw || '' === $raw) {
                continue;
            }

            $fileEdits = $this->scanMarkdownCodeSpanEdits($raw, $exactMap);
            if ([] !== $fileEdits) {
                $plan[$rel] = [
                    'path' => $rel,
                    'layer' => 'markdown',
                    'original' => $raw,
                    'edits' => $fileEdits,
                ];
            }
        }
    }

    /**
     * Pure deterministic CommonMark fence-aware backtick code-span scanner (zero regex).
     *
     * @param array<string, string> $exactMap
     *
     * @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>
     */
    private function scanMarkdownCodeSpanEdits(string $raw, array $exactMap): array
    {
        $lineOffsets = $this->lineByteOffsets($raw);
        $edits = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;

        foreach ($lineOffsets as $lineNo => [$start, $end]) {
            $line = substr($raw, $start, $end - $start);
            $trimmed = ltrim($line, ' ');
            $leadingSpaces = strlen($line) - strlen($trimmed);

            if ($inFence) {
                if ($leadingSpaces <= 3 && '' !== $trimmed && $trimmed[0] === $fenceChar) {
                    $run = strspn($trimmed, $fenceChar);
                    if ($run >= $fenceLen && '' === trim(substr($trimmed, $run))) {
                        $inFence = false;
                        $fenceChar = '';
                        $fenceLen = 0;
                    }
                }
                continue;
            }

            if ($leadingSpaces <= 3 && (str_starts_with($trimmed, '```') || str_starts_with($trimmed, '~~~'))) {
                $ch = $trimmed[0];
                $run = strspn($trimmed, $ch);
                if ('`' !== $ch || !str_contains(substr($trimmed, $run), '`')) {
                    $inFence = true;
                    $fenceChar = $ch;
                    $fenceLen = $run;
                    continue;
                }
            }

            // Scan inline code spans on this line.
            $len = strlen($line);
            $i = 0;
            while ($i < $len) {
                if ('`' !== $line[$i]) {
                    ++$i;
                    continue;
                }
                $tickCount = strspn($line, '`', $i);
                $opener = str_repeat('`', $tickCount);
                $contentStart = $i + $tickCount;
                $closePos = strpos($line, $opener, $contentStart);
                if (false === $closePos) {
                    $i = $contentStart;
                    continue;
                }
                // Ensure exact backtick run length on closer.
                while (false !== $closePos && ($closePos + $tickCount < $len && '`' === $line[$closePos + $tickCount])) {
                    $closePos = strpos($line, $opener, $closePos + strspn($line, '`', $closePos));
                }
                if (false === $closePos) {
                    $i = $contentStart;
                    continue;
                }
                $span = substr($line, $contentStart, $closePos - $contentStart);
                $inner = trim($span);
                if (isset($exactMap[$inner])) {
                    $replacement = $exactMap[$inner];
                    $edits[] = [
                        'start' => $start + $i,
                        'end' => $start + $closePos + $tickCount,
                        'line' => $lineNo,
                        'kind' => 'markdown_code_span',
                        'before' => $opener.$span.$opener,
                        'after' => $opener.$replacement.$opener,
                    ];
                }
                $i = $closePos + $tickCount;
            }
        }

        return $edits;
    }


    /** @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> */
    private function locateYamlTopLevelKeyEdit(string $code, string $from, string $to, string $kind): array
    {
        $edits = [];
        foreach ($this->lineByteOffsets($code) as $lineNo => [$start, $end]) {
            $line = substr($code, $start, $end - $start);
            if ('' === $line || ' ' === $line[0] || "\t" === $line[0] || '#' === $line[0]) {
                continue;
            }
            $matched = $this->matchYamlMappingKey($line, $from, $to);
            if (null !== $matched) {
                $edits[] = [
                    'start' => $start + $matched['offset'],
                    'end' => $start + $matched['offset'] + $matched['length'],
                    'line' => $lineNo,
                    'kind' => $kind,
                    'before' => $matched['before'],
                    'after' => $matched['after'],
                ];
            }
        }

        return $edits;
    }


    /** @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> */
    private function locateYamlParametersKeyEdit(string $code, string $from, string $to): array
    {
        $edits = [];
        $inParameters = false;
        $paramIndent = null;

        foreach ($this->lineByteOffsets($code) as $lineNo => [$start, $end]) {
            $line = substr($code, $start, $end - $start);
            $trimmed = ltrim($line, ' ');
            if ('' === $trimmed || '#' === $trimmed[0]) {
                continue;
            }
            $indent = strlen($line) - strlen($trimmed);
            if (0 === $indent) {
                $inParameters = str_starts_with($trimmed, 'parameters:') && (strlen($trimmed) === 11 || ' ' === $trimmed[11] || '#' === $trimmed[11]);
                $paramIndent = null;
                continue;
            }
            if (!$inParameters) {
                continue;
            }
            $paramIndent ??= $indent;
            if ($indent !== $paramIndent) {
                continue;
            }
            $matched = $this->matchYamlMappingKey($trimmed, $from, $to);
            if (null !== $matched) {
                $edits[] = [
                    'start' => $start + $indent + $matched['offset'],
                    'end' => $start + $indent + $matched['offset'] + $matched['length'],
                    'line' => $lineNo,
                    'kind' => 'yaml_parameter_key',
                    'before' => $matched['before'],
                    'after' => $matched['after'],
                ];
            }
        }

        return $edits;
    }


    /**
     * Restrict template scalar edits strictly to `twig.form_themes` (top-level or under `when@<env>:`).
     *
     * @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>
     */
    private function locateYamlFormThemeEdits(string $code, string $from, string $to): array
    {
        $edits = [];
        $inWhen = false;
        $whenChildIndent = null;
        $inTwig = false;
        $twigIndent = -1;
        $twigChildIndent = null;
        $inFormThemes = false;
        $formThemesIndent = -1;
        $inFlowSeq = false;

        foreach ($this->lineByteOffsets($code) as $lineNo => [$start, $end]) {
            $line = substr($code, $start, $end - $start);
            $trimmed = ltrim($line, ' ');
            if ('' === $trimmed || '#' === $trimmed[0]) {
                continue;
            }
            $indent = strlen($line) - strlen($trimmed);

            if ($inFormThemes && $inFlowSeq) {
                $closed = $this->scanYamlFlowSequenceLine($line, $start, $lineNo, $from, $to, 'yaml_form_theme', $edits, 0);
                if ($closed) {
                    $inFlowSeq = false;
                    $inFormThemes = false;
                }
                continue;
            }

            if ($inFormThemes && $indent <= $formThemesIndent) {
                $inFormThemes = false;
                $formThemesIndent = -1;
            }
            if ($inTwig && $indent <= $twigIndent) {
                $inTwig = false;
                $twigIndent = -1;
                $twigChildIndent = null;
            }
            if ($inWhen && 0 === $indent) {
                $inWhen = false;
                $whenChildIndent = null;
            }

            if ($inFormThemes) {
                $this->scanYamlBlockSequenceItem($line, $start, $indent, $lineNo, $from, $to, 'yaml_form_theme', $edits);
                continue;
            }

            if (0 === $indent) {
                if (null !== $this->matchYamlMappingKey($trimmed, 'twig', 'twig')) {
                    $inTwig = true;
                    $twigIndent = 0;
                    $twigChildIndent = null;
                } elseif (str_starts_with($trimmed, 'when@') && str_contains($trimmed, ':')) {
                    $inWhen = true;
                    $whenChildIndent = null;
                }
                continue;
            }

            if ($inWhen && !$inTwig) {
                $whenChildIndent ??= $indent;
                if ($indent === $whenChildIndent && null !== $this->matchYamlMappingKey($trimmed, 'twig', 'twig')) {
                    $inTwig = true;
                    $twigIndent = $indent;
                    $twigChildIndent = null;
                }
                continue;
            }

            if (!$inTwig) {
                continue;
            }

            $twigChildIndent ??= $indent;
            if ($indent !== $twigChildIndent) {
                continue;
            }
            $matched = $this->matchYamlMappingKey($trimmed, 'form_themes', 'form_themes');
            if (null === $matched) {
                continue;
            }

            $afterColonOffset = $indent + $matched['offset'] + $matched['length'] + 1;
            $rest = ltrim(substr($line, $afterColonOffset), " \t");
            $restOffset = strlen($line) - strlen($rest);
            if ('' === $rest || '#' === $rest[0]) {
                $inFormThemes = true;
                $formThemesIndent = $indent;
                $inFlowSeq = false;
            } elseif ('[' === $rest[0]) {
                $closed = $this->scanYamlFlowSequenceLine($line, $start, $lineNo, $from, $to, 'yaml_form_theme', $edits, $restOffset + 1);
                if (!$closed) {
                    $inFormThemes = true;
                    $formThemesIndent = $indent;
                    $inFlowSeq = true;
                }
            }
        }

        return $edits;
    }

    /**
     * Scan a single YAML block sequence item (`- 'foo'` / `- "foo"` / `- foo`) for an exact scalar match.
     *
     * @param list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> $edits
     */
    private function scanYamlBlockSequenceItem(
        string $line,
        int $lineStart,
        int $indent,
        int $lineNo,
        string $from,
        string $to,
        string $kind,
        array &$edits,
    ): void {
        $trimmed = substr($line, $indent);
        if (!str_starts_with($trimmed, '- ') && !str_starts_with($trimmed, "-\t")) {
            return;
        }
        $pos = $indent + 1;
        $len = strlen($line);
        while ($pos < $len && (' ' === $line[$pos] || "\t" === $line[$pos])) {
            ++$pos;
        }
        if ($pos >= $len || '#' === $line[$pos]) {
            return;
        }
        $ch = $line[$pos];
        if ("'" === $ch || '"' === $ch) {
            $endQuote = $this->findYamlClosingQuote($line, $pos);
            if (null === $endQuote) {
                return;
            }
            $rawQuoted = substr($line, $pos, $endQuote - $pos + 1);
            $decoded = $this->decodeYamlQuotedScalar($rawQuoted);
            if ($decoded === $from) {
                $edits[] = [
                    'start' => $lineStart + $pos,
                    'end' => $lineStart + $endQuote + 1,
                    'line' => $lineNo,
                    'kind' => $kind,
                    'before' => $rawQuoted,
                    'after' => $this->encodeYamlQuotedScalar($to, $ch),
                ];
            }

            return;
        }

        // Unquoted scalar up to optional inline comment (` #...`).
        $valEnd = $len;
        for ($i = $pos; $i < $len; ++$i) {
            if ('#' === $line[$i] && $i > $pos && (' ' === $line[$i - 1] || "\t" === $line[$i - 1])) {
                $valEnd = $i;
                break;
            }
        }
        while ($valEnd > $pos && (' ' === $line[$valEnd - 1] || "\t" === $line[$valEnd - 1])) {
            --$valEnd;
        }
        $scalar = substr($line, $pos, $valEnd - $pos);
        if ($scalar === $from) {
            $edits[] = [
                'start' => $lineStart + $pos,
                'end' => $lineStart + $valEnd,
                'line' => $lineNo,
                'kind' => $kind,
                'before' => $scalar,
                'after' => $to,
            ];
        }
    }

    /**
     * Scan items inside a YAML flow sequence (`['a.html.twig', b.html.twig]`). Returns true once closing `]` is seen.
     *
     * @param list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> $edits
     */
    private function scanYamlFlowSequenceLine(
        string $line,
        int $lineStart,
        int $lineNo,
        string $from,
        string $to,
        string $kind,
        array &$edits,
        int $offset,
    ): bool {
        $len = strlen($line);
        $i = $offset;
        while ($i < $len) {
            $ch = $line[$i];
            if (' ' === $ch || "\t" === $ch || ',' === $ch) {
                ++$i;
                continue;
            }
            if ('#' === $ch) {
                return false;
            }
            if (']' === $ch) {
                return true;
            }
            if ("'" === $ch || '"' === $ch) {
                $endQuote = $this->findYamlClosingQuote($line, $i);
                if (null === $endQuote) {
                    return false;
                }
                $rawQuoted = substr($line, $i, $endQuote - $i + 1);
                if ($this->decodeYamlQuotedScalar($rawQuoted) === $from) {
                    $edits[] = [
                        'start' => $lineStart + $i,
                        'end' => $lineStart + $endQuote + 1,
                        'line' => $lineNo,
                        'kind' => $kind,
                        'before' => $rawQuoted,
                        'after' => $this->encodeYamlQuotedScalar($to, $ch),
                    ];
                }
                $i = $endQuote + 1;
                continue;
            }

            $startItem = $i;
            while ($i < $len && ',' !== $line[$i] && ']' !== $line[$i] && '#' !== $line[$i]) {
                ++$i;
            }
            $itemEnd = $i;
            while ($itemEnd > $startItem && (' ' === $line[$itemEnd - 1] || "\t" === $line[$itemEnd - 1])) {
                --$itemEnd;
            }
            $scalar = substr($line, $startItem, $itemEnd - $startItem);
            if ($scalar === $from) {
                $edits[] = [
                    'start' => $lineStart + $startItem,
                    'end' => $lineStart + $itemEnd,
                    'line' => $lineNo,
                    'kind' => $kind,
                    'before' => $scalar,
                    'after' => $to,
                ];
            }
        }

        return false;
    }

    private function findYamlClosingQuote(string $line, int $openOffset): ?int
    {
        $quote = $line[$openOffset];
        $len = strlen($line);
        $i = $openOffset + 1;
        while ($i < $len) {
            if ("'" === $quote) {
                if ("'" === $line[$i]) {
                    if ($i + 1 < $len && "'" === $line[$i + 1]) {
                        $i += 2;
                        continue;
                    }

                    return $i;
                }
            } else {
                if ('\\' === $line[$i] && $i + 1 < $len) {
                    $i += 2;
                    continue;
                }
                if ('"' === $line[$i]) {
                    return $i;
                }
            }
            ++$i;
        }

        return null;
    }

    private function decodeYamlQuotedScalar(string $raw): string
    {
        $quote = $raw[0];
        $inner = substr($raw, 1, -1);
        if ("'" === $quote) {
            return str_replace("''", "'", $inner);
        }

        return stripcslashes($inner);
    }

    private function encodeYamlQuotedScalar(string $value, string $quote): string
    {
        if ("'" === $quote) {
            return "'".str_replace("'", "''", $value)."'";
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /** @param array<mixed> $parsed */
    private function yamlHasTwigFormTheme(array $parsed, string $needle): bool
    {
        if ($this->yamlContainsString($parsed['twig']['form_themes'] ?? null, $needle)) {
            return true;
        }
        foreach ($parsed as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'when@') && is_array($value)
                && $this->yamlContainsString($value['twig']['form_themes'] ?? null, $needle)) {
                return true;
            }
        }

        return false;
    }


    /** @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> */
    private function locateYamlInterpolationEdits(string $code, string $from, string $to): array
    {
        $needle = '%'.$from.'%';
        $replacement = '%'.$to.'%';
        $edits = [];

        foreach ($this->lineByteOffsets($code) as $lineNo => [$start, $end]) {
            $line = substr($code, $start, $end - $start);
            $trimmed = ltrim($line, ' ');
            if ('' === $trimmed || '#' === $trimmed[0]) {
                continue;
            }
            $offset = 0;
            while (false !== ($pos = strpos($line, $needle, $offset))) {
                $edits[] = [
                    'start' => $start + $pos,
                    'end' => $start + $pos + strlen($needle),
                    'line' => $lineNo,
                    'kind' => 'yaml_parameter_reference',
                    'before' => $needle,
                    'after' => $replacement,
                ];
                $offset = $pos + strlen($needle);
            }
        }

        return $edits;
    }


    /** @return array{offset: int, length: int, before: string, after: string}|null */
    private function matchYamlMappingKey(string $trimmedLine, string $from, string $to): ?array
    {
        foreach ([
            [$from, $to],
            ["'".$from."'", "'".$to."'"],
            ['"'.$from.'"', '"'.$to.'"'],
        ] as [$before, $after]) {
            $prefix = $before.':';
            if (str_starts_with($trimmedLine, $prefix)) {
                $afterColon = substr($trimmedLine, strlen($prefix));
                if ('' === $afterColon || ' ' === $afterColon[0] || "\t" === $afterColon[0] || '#' === $afterColon[0]) {
                    return [
                        'offset' => 0,
                        'length' => strlen($before),
                        'before' => $before,
                        'after' => $after,
                    ];
                }
            }
        }

        return null;
    }

    private function isRoutesYaml(string $rel): bool
    {
        return 'config/routes.yaml' === $rel
            || 'config/routes.yml' === $rel
            || str_starts_with($rel, 'config/routes/');
    }

    private function yamlContainsString(mixed $value, string $needle): bool
    {
        if (is_string($value)) {
            return $value === $needle;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->yamlContainsString($item, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function yamlContainsSubstring(mixed $value, string $needle): bool
    {
        if (is_string($value)) {
            return str_contains($value, $needle);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->yamlContainsSubstring($item, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> $edits
     * @param list<array<string, mixed>> $conflicts
     *
     * @return list<array{start: int, end: int, line: int, kind: string, before: string, after: string}>
     */
    private function deduplicateAndValidateSpans(string $rel, array $edits, array &$conflicts): array
    {
        usort($edits, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $unique = [];
        $prevEnd = -1;
        foreach ($edits as $edit) {
            if ([] !== $unique) {
                $last = end($unique);
                if ($last['start'] === $edit['start'] && $last['end'] === $edit['end'] && $last['after'] === $edit['after']) {
                    continue;
                }
            }
            if ($edit['start'] < $prevEnd) {
                $conflicts[] = [
                    'path' => $rel,
                    'line' => $edit['line'],
                    'reason' => sprintf('Overlapping AST edit spans detected at line %d.', $edit['line']),
                ];

                return [];
            }
            $prevEnd = $edit['end'];
            $unique[] = $edit;
        }

        return $unique;
    }

    /**
     * Apply byte-range replacements from end to start so earlier offsets remain exact.
     *
     * @param list<array{start: int, end: int, line: int, kind: string, before: string, after: string}> $edits
     */
    private function applySpans(string $original, array $edits): string
    {
        $buffer = $original;
        foreach (array_reverse($edits) as $edit) {
            $length = $edit['end'] - $edit['start'];
            $buffer = substr_replace($buffer, $edit['after'], $edit['start'], $length);
        }

        return $buffer;
    }

    private function verifySyntax(string $layer, string $rel, string $content): ?string
    {
        try {
            if ('php' === $layer) {
                $parser = (new ParserFactory())->createForNewestSupportedVersion();
                $parser->parse($content);
            } elseif ('twig' === $layer) {
                $twig = $this->createTwigEnvironment();
                $twig->parse($twig->tokenize(new TwigSource($content, $rel, $rel)));
            } elseif ('yaml' === $layer) {
                Yaml::parse($content);
            }

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    private function createTwigEnvironment(): TwigEnvironment
    {
        $twig = new TwigEnvironment(new ArrayLoader([]), ['autoescape' => false]);
        $twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));

        $makeBlockTag = static fn (string $tag): AbstractTokenParser => new class($tag) extends AbstractTokenParser {
            public function __construct(private readonly string $tag)
            {
            }

            public function parse(Token $token): TwigNode
            {
                $stream = $this->parser->getStream();
                while (!$stream->test(Token::BLOCK_END_TYPE)) {
                    $stream->next();
                }
                $stream->expect(Token::BLOCK_END_TYPE);
                $body = $this->parser->subparse(fn (Token $t): bool => $t->test('end'.$this->tag), true);
                while (!$stream->test(Token::BLOCK_END_TYPE)) {
                    $stream->next();
                }
                $stream->expect(Token::BLOCK_END_TYPE);

                return $body;
            }

            public function getTag(): string
            {
                return $this->tag;
            }
        };

        $makeInlineTag = static fn (string $tag): AbstractTokenParser => new class($tag) extends AbstractTokenParser {
            public function __construct(private readonly string $tag)
            {
            }

            public function parse(Token $token): TwigNode
            {
                $stream = $this->parser->getStream();
                while (!$stream->test(Token::BLOCK_END_TYPE)) {
                    $stream->next();
                }
                $stream->expect(Token::BLOCK_END_TYPE);

                return new TwigNode();
            }

            public function getTag(): string
            {
                return $this->tag;
            }
        };

        foreach (['trans', 'stopwatch', 'component'] as $blockTag) {
            $twig->addTokenParser($makeBlockTag($blockTag));
        }
        foreach (['form_theme', 'trans_default_domain', 'props'] as $inlineTag) {
            $twig->addTokenParser($makeInlineTag($inlineTag));
        }

        return $twig;
    }

    /**
     * Map 1-based line numbers to `[startByte, endByte]` excluding trailing newline characters.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function lineByteOffsets(string $content): array
    {
        $offsets = [];
        $len = strlen($content);
        $lineNo = 1;
        $pos = 0;

        while ($pos <= $len) {
            $nl = strpos($content, "\n", $pos);
            if (false === $nl) {
                $end = $len;
                if ($end > $pos && "\r" === $content[$end - 1]) {
                    --$end;
                }
                $offsets[$lineNo] = [$pos, $end];
                break;
            }
            $end = $nl;
            if ($end > $pos && "\r" === $content[$end - 1]) {
                --$end;
            }
            $offsets[$lineNo] = [$pos, $end];
            ++$lineNo;
            $pos = $nl + 1;
        }

        return $offsets;
    }

    /**
     * @param list<string> $directories
     *
     * @return array<string, string> relative => absolute
     */
    private function collectFiles(string $root, array $directories, string $suffix): array
    {
        $found = [];
        foreach ($directories as $dir) {
            $base = $root.'/'.$dir;
            if (!is_dir($base) || is_link($base)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($iterator as $entry) {
                if (count($found) >= self::MAX_FILES) {
                    break 2;
                }
                if (!$entry instanceof \SplFileInfo || $entry->isLink() || !$entry->isFile()) {
                    continue;
                }
                $path = $entry->getPathname();
                if (!str_ends_with($path, $suffix)) {
                    continue;
                }
                $canonical = realpath($path);
                if (false === $canonical || !str_starts_with($canonical, $root.'/')) {
                    continue;
                }
                $size = filesize($canonical);
                if (false === $size || $size > self::MAX_FILE_BYTES) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($canonical, strlen($root) + 1));
                $found[$rel] = $canonical;
            }
        }
        ksort($found, SORT_STRING);

        return $found;
    }

    /**
     * @param list<array<string, mixed>> $warnings
     *
     * @return list<array<string, mixed>>
     */
    private function deduplicateWarnings(array $warnings): array
    {
        $seen = [];
        $out = [];
        foreach ($warnings as $w) {
            $key = sprintf('%s|%s|%d', (string) ($w['kind'] ?? ''), (string) ($w['file'] ?? ''), (int) ($w['line'] ?? 0));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $w;
        }

        return $out;
    }
}
