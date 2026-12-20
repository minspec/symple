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
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\UnionType;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * Receiver-typed PHP AST FactSource observing both Disk and unsaved Buffer planes.
 *
 * - Resolves receiver types for `generate()` (`UrlGeneratorInterface`/`RouterInterface`
 *   -> Proven route ref; known non-router class -> ignored; `object`/`mixed`/untyped
 *   -> BlindSpot(kind: 'ambiguous_receiver')).
 * - Distinguishes `mentions_only` (e.g. `class_exists(Foo::class)`) vs `exercises`
 *   (instantiation, method/static call, or HTTP client request) test coverage strength.
 * - Keeps Disk and Buffer planes cleanly separated when unsaved buffers exist.
 */
final class PhpAstFactSource implements FactSource
{
    /** @internal */
    public const ROUTER_TYPES = [
        'Symfony\\Component\\Routing\\RouterInterface' => true,
        'Symfony\\Component\\Routing\\Generator\\UrlGeneratorInterface' => true,
        'Symfony\\Component\\Routing\\Router' => true,
        'Symfony\\Component\\Routing\\Generator\\UrlGenerator' => true,
    ];

    /** @internal */
    public const CONTROLLER_BASES = [
        'Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController' => true,
    ];

    /** @internal */
    public const TWIG_TYPES = [
        'Twig\\Environment' => true,
    ];

    /** @internal */
    public const PARAM_BAG_TYPES = [
        'Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBagInterface' => true,
        'Symfony\\Component\\DependencyInjection\\ParameterBag\\ContainerBagInterface' => true,
        'Symfony\\Component\\DependencyInjection\\ContainerInterface' => true,
        'Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController' => true,
    ];

    /** @internal */
    public const ROUTE_ATTRIBUTES = [
        'Symfony\\Component\\Routing\\Attribute\\Route' => true,
        'Symfony\\Component\\Routing\\Annotation\\Route' => true,
    ];

    /** @internal */
    public const IS_GRANTED_ATTRIBUTES = [
        'Symfony\\Component\\Security\\Http\\Attribute\\IsGranted' => true,
    ];

    /** @internal */
    public const RENDER_METHODS = [
        'render' => true,
        'renderView' => true,
        'renderBlock' => true,
        'renderBlockView' => true,
        'renderForm' => true,
    ];

    /** @internal */
    public const AMBIGUOUS_TYPES = [
        'object' => true,
        'mixed' => true,
        '' => true,
    ];

    public function name(): string
    {
        return 'php_ast';
    }

    public function plane(): Plane
    {
        return Plane::Disk;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $diskNodes = [];
        $bufferNodes = [];
        $facts = [];
        $blindSpots = [];
        $hashEntries = [];
        $completeness = Completeness::Complete;

        $diskFiles = $context->fileStore->listFiles(['src', 'tests'], '.php');
        $bufferFiles = [];
        foreach ($context->bufferedPaths() as $rel) {
            if (str_ends_with($rel, '.php') && (str_starts_with($rel, 'src/') || str_starts_with($rel, 'tests/'))) {
                $bufferFiles[$rel] = true;
            }
        }

        // 1. Parse Disk PHP files once with NameResolver and collect full class-parent map
        //    so multi-level controller inheritance (Child -> BaseController -> AbstractController)
        //    resolves accurately across files.
        /** @var array<string, array<Node>> $diskAsts */
        $diskAsts = [];
        /** @var array<string, ?string> $diskClassParents */
        $diskClassParents = [];

        foreach ($diskFiles as $rel) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted while parsing PHP disk files.', $rel);
                break;
            }
            try {
                $code = $context->fileStore->read($rel);
            } catch (\Throwable $e) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'read_error', $e->getMessage(), $rel);
                continue;
            }
            $hashEntries['disk:'.$rel] = hash('sha256', $code);
            $ast = $this->parseAndResolve($parser, $rel, $code, Plane::Disk, $blindSpots);
            if (null === $ast) {
                $completeness = Completeness::Partial;
                continue;
            }
            $diskAsts[$rel] = $ast;
            self::collectClassParents($ast, $diskClassParents);
        }

        foreach ($diskAsts as $rel => $ast) {
            $this->analyzeResolvedAst($ast, $rel, Plane::Disk, $diskClassParents, $diskNodes, $facts, $blindSpots);
        }

        // 2. Observe unsaved Buffer files cleanly onto Plane::Buffer (without erasing Plane::Disk),
        //    overlaying buffer-declared class inheritance onto disk class parents.
        /** @var array<string, array<Node>> $bufferAsts */
        $bufferAsts = [];
        $bufferClassParents = $diskClassParents;

        foreach (array_keys($bufferFiles) as $rel) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Buffer, 'budget_exhausted', 'Budget exhausted while parsing buffered PHP files.', $rel);
                break;
            }
            $code = $context->buffers[$rel];
            $hashEntries['buffer:'.$rel] = hash('sha256', $code);
            $ast = $this->parseAndResolve($parser, $rel, $code, Plane::Buffer, $blindSpots);
            if (null === $ast) {
                $completeness = Completeness::Partial;
                continue;
            }
            $bufferAsts[$rel] = $ast;
            self::collectClassParents($ast, $bufferClassParents);
        }

        foreach ($bufferAsts as $rel => $ast) {
            $this->analyzeResolvedAst($ast, $rel, Plane::Buffer, $bufferClassParents, $bufferNodes, $facts, $blindSpots);
        }

        ksort($hashEntries, SORT_STRING);
        $meta = [];
        if ([] !== $bufferNodes) {
            $meta['plane_nodes'] = [Plane::Buffer->value => $bufferNodes];
        }

        return new Observation(
            source: $this->name(),
            plane: Plane::Disk,
            completeness: $completeness,
            freshnessToken: hash('sha256', json_encode($hashEntries, JSON_THROW_ON_ERROR)),
            nodes: $diskNodes,
            facts: $facts,
            blindSpots: $blindSpots,
            meta: $meta,
        );
    }

    /**
     * Collect `FQCN => parent FQCN|null` from a NameResolver-resolved PHP AST.
     *
     * @param array<Node>            $ast
     * @param array<string, ?string> $classParents
     */
    public static function collectClassParents(array $ast, array &$classParents): void
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class ($classParents) extends NodeVisitorAbstract {
            /** @param array<string, ?string> $classParents */
            public function __construct(private array &$classParents)
            {
            }

            public function enterNode(Node $node): null
            {
                if ($node instanceof Class_ && null !== $node->name) {
                    $fqcn = isset($node->namespacedName)
                        ? ltrim($node->namespacedName->toString(), '\\')
                        : $node->name->toString();
                    if ('' !== $fqcn) {
                        $this->classParents[$fqcn] = null !== $node->extends
                            ? ltrim($node->extends->toString(), '\\')
                            : null;
                    }
                }

                return null;
            }
        });
        $traverser->traverse($ast);
    }

    /**
     * Classify whether a PHP class FQCN inherits from a Symfony controller base.
     *
     * Returns:
     * - `'controller'`: `$fqcn` is or transitively extends a known `CONTROLLER_BASES` class.
     * - `'non_controller'`: `$fqcn` has a complete known ancestor chain terminating with no parent.
     * - `'unknown'`: `$fqcn` is ambiguous/null or its ancestor chain reaches an unindexed external class.
     *
     * @param array<string, ?string> $classParents
     */
    public static function classifyControllerAncestry(?string $fqcn, array $classParents): string
    {
        if (null === $fqcn || '' === $fqcn || isset(self::AMBIGUOUS_TYPES[$fqcn])) {
            return 'unknown';
        }
        $current = ltrim($fqcn, '\\');
        $visited = [];
        while ('' !== $current) {
            if (isset(self::CONTROLLER_BASES[$current])) {
                return 'controller';
            }
            if (isset($visited[$current])) {
                return 'non_controller';
            }
            $visited[$current] = true;
            if (!array_key_exists($current, $classParents)) {
                return 'unknown';
            }
            $parent = $classParents[$current];
            if (null === $parent || '' === $parent) {
                return 'non_controller';
            }
            $current = $parent;
        }

        return 'non_controller';
    }

    /**
     * @param list<BlindSpot> $blindSpots
     *
     * @return array<Node>|null
     */
    private function parseAndResolve(
        \PhpParser\Parser $parser,
        string $rel,
        string $code,
        Plane $plane,
        array &$blindSpots,
    ): ?array {
        try {
            $ast = $parser->parse($code);
        } catch (\Throwable $e) {
            $blindSpots[] = new BlindSpot($this->name(), $plane, 'parse_incomplete', 'PHP parse error: '.$e->getMessage(), $rel);

            return null;
        }
        if (!is_array($ast)) {
            return [];
        }
        $resolver = new NodeTraverser();
        $resolver->addVisitor(new NameResolver());

        return $resolver->traverse($ast);
    }

    /**
     * @param array<Node>                         $ast
     * @param array<string, ?string>              $classParents
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     * @param list<BlindSpot>                     $blindSpots
     */
    private function analyzeResolvedAst(
        array $ast,
        string $rel,
        Plane $plane,
        array $classParents,
        array &$nodes,
        array &$facts,
        array &$blindSpots,
    ): void {
        $isTestFile = str_starts_with($rel, 'tests/');
        $sourceName = $this->name();

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class ($rel, $plane, $isTestFile, $sourceName, $classParents, $nodes, $facts, $blindSpots) extends NodeVisitorAbstract {
            private ?string $currentClass = null;
            private int $anonymousClassDepth = 0;
            private bool $currentClassIsReadonly = false;
            private string $classRoutePrefix = '';
            private string $classPathPrefix = '';
            /** @var list<string> */
            private array $classPermissions = [];
            /** @var array<string, string> propName => resolved type or '' */
            private array $propertyTypes = [];
            /** @var array<string, list<array{method: string, line: int}>> */
            private array $mutatedProperties = [];

            private ?string $currentMethod = null;
            /** @var array<string, string> varName => resolved type or '' */
            private array $localTypes = [];

            // Test coverage tracking per test class: targetFqcn => 'mentions_only' | 'exercises'
            /** @var array<string, string> */
            private array $testTargets = [];

            /**
             * @param array<string, ?string>              $classParents
             * @param array<string, array<string, mixed>> $nodes
             * @param list<Fact>                          $facts
             * @param list<BlindSpot>                     $blindSpots
             */
            public function __construct(
                private readonly string $file,
                private readonly Plane $plane,
                private readonly bool $isTestFile,
                private readonly string $sourceName,
                private readonly array $classParents,
                private array &$nodes,
                private array &$facts,
                private array &$blindSpots,
            ) {
            }

            public function enterNode(Node $node): null
            {
                if ($node instanceof Class_ && null === $node->name) {
                    ++$this->anonymousClassDepth;

                    return null;
                }
                if ($this->anonymousClassDepth > 0) {
                    return null;
                }
                if ($node instanceof Class_ || $node instanceof Interface_ || $node instanceof Trait_) {
                    $fqcn = isset($node->namespacedName) ? ltrim($node->namespacedName->toString(), '\\') : (string) $node->name;
                    if ('' === $fqcn) {
                        return null;
                    }
                    $this->currentClass = $fqcn;
                    $this->propertyTypes = [];
                    $this->mutatedProperties = [];
                    $this->classRoutePrefix = '';
                    $this->classPathPrefix = '';
                    $this->classPermissions = [];
                    $this->currentClassIsReadonly = $node instanceof Class_ && $node->isReadonly();
                    $this->testTargets = [];

                    if ($this->isTestFile) {
                        $testId = NodeId::canonical('test', $fqcn);
                        $this->nodes[$testId] = [
                            'id' => $testId,
                            'kind' => 'test',
                            'name' => $fqcn,
                            'file' => $this->file,
                            'start_line' => $node->getStartLine(),
                        ];
                    } else {
                        $symId = NodeId::canonical('symbol', $fqcn);
                        $this->nodes[$symId] = [
                            'id' => $symId,
                            'kind' => 'symbol',
                            'name' => $fqcn,
                            'file' => $this->file,
                            'start_line' => $node->getStartLine(),
                            'readonly' => $this->currentClassIsReadonly,
                        ];
                    }

                    if ($node instanceof Class_) {
                        foreach ($node->attrGroups as $group) {
                            $route = $this->extractRouteAttr($group);
                            if (null !== $route) {
                                $this->classRoutePrefix = $route['name'] ?? '';
                                $this->classPathPrefix = $route['path'] ?? '';
                            }
                            foreach ($this->extractPermissions($group) as $perm) {
                                $this->classPermissions[] = $perm;
                            }
                        }
                        foreach ($node->getProperties() as $prop) {
                            $type = $this->resolveTypeString($prop->type);
                            foreach ($prop->props as $p) {
                                $this->propertyTypes[$p->name->toString()] = $type;
                            }
                        }
                    }

                    return null;
                }

                if ($node instanceof ClassMethod && null !== $this->currentClass) {
                    $methodName = $node->name->toString();
                    $this->currentMethod = $methodName;
                    $this->localTypes = ['this' => $this->currentClass];

                    foreach ($node->params as $param) {
                        if ($param->var instanceof Variable && is_string($param->var->name)) {
                            $type = $this->resolveTypeString($param->type);
                            $this->localTypes[$param->var->name] = $type;
                            if ('__construct' === $methodName && 0 !== $param->flags) {
                                $this->propertyTypes[$param->var->name] = $type;
                            }
                        }
                    }

                    if (!$this->isTestFile) {
                        $methodSymId = NodeId::canonical('symbol', $this->currentClass.'::'.$methodName);
                        $this->nodes[$methodSymId] = [
                            'id' => $methodSymId,
                            'kind' => 'symbol',
                            'name' => $this->currentClass.'::'.$methodName,
                            'class' => $this->currentClass,
                            'file' => $this->file,
                            'start_line' => $node->getStartLine(),
                        ];

                        $methodPermissions = $this->classPermissions;
                        foreach ($node->attrGroups as $group) {
                            foreach ($this->extractPermissions($group) as $perm) {
                                $methodPermissions[] = $perm;
                            }
                        }
                        $methodPermissions = array_values(array_unique($methodPermissions));

                        foreach ($node->attrGroups as $group) {
                            $route = $this->extractRouteAttr($group);
                            if (null === $route || null === $route['name'] || '' === $route['name']) {
                                continue;
                            }
                            $fullRouteName = $this->classRoutePrefix.$route['name'];
                            $fullPath = $this->joinRoutePaths($this->classPathPrefix, $route['path'] ?? '');
                            $routeId = NodeId::canonical('route', $fullRouteName);
                            $this->nodes[$routeId] = [
                                'id' => $routeId,
                                'kind' => 'route',
                                'name' => $fullRouteName,
                                'path' => $fullPath,
                                'methods' => $route['methods'],
                                'controller' => $this->currentClass.'::'.$methodName,
                                'file' => $this->file,
                                'start_line' => $node->getStartLine(),
                            ];
                            $this->facts[] = new Fact($routeId, 'handled_by', $methodSymId, $this->plane, Certainty::Proven, $this->sourceName, ['file' => $this->file, 'line' => $node->getStartLine()]);
                            $this->facts[] = new Fact($methodSymId, 'declares_route', $routeId, $this->plane, Certainty::Proven, $this->sourceName, ['file' => $this->file, 'line' => $node->getStartLine()]);
                            foreach ($methodPermissions as $perm) {
                                $permId = NodeId::canonical('permission', $perm);
                                $this->nodes[$permId] = ['id' => $permId, 'kind' => 'permission', 'name' => $perm];
                                $this->facts[] = new Fact($routeId, 'requires_permission', $permId, $this->plane, Certainty::Proven, $this->sourceName, ['file' => $this->file, 'line' => $node->getStartLine()]);
                                $this->facts[] = new Fact($methodSymId, 'requires_permission', $permId, $this->plane, Certainty::Proven, $this->sourceName, ['file' => $this->file, 'line' => $node->getStartLine()]);
                            }
                        }
                    }

                    return null;
                }

                if (null === $this->currentClass || null === $this->currentMethod) {
                    return null;
                }

                // Track local variable type assignments: `$x = new Foo();`
                if ($node instanceof Assign && $node->var instanceof Variable && is_string($node->var->name)) {
                    if ($node->expr instanceof New_ && $node->expr->class instanceof Name) {
                        $cls = ltrim($node->expr->class->toString(), '\\');
                        $this->localTypes[$node->var->name] = $cls;
                    }
                }

                // Track stateful property mutations on non-readonly services outside __construct().
                if (!$this->isTestFile && !$this->currentClassIsReadonly && '__construct' !== $this->currentMethod) {
                    $mutated = $this->extractThisPropertyMutation($node);
                    if (null !== $mutated) {
                        $this->mutatedProperties[$mutated][] = ['method' => $this->currentMethod, 'line' => $node->getStartLine()];
                    }
                }

                // Test coverage evidence strength: `mentions_only` vs `exercises`.
                if ($this->isTestFile) {
                    if ($node instanceof ClassConstFetch && $node->class instanceof Name && $node->name instanceof Identifier && 'class' === strtolower($node->name->toString())) {
                        $target = ltrim($node->class->toString(), '\\');
                        if ($this->isAppSymbol($target)) {
                            $this->recordTestTarget($target, 'mentions_only');
                        }
                    } elseif ($node instanceof New_ && $node->class instanceof Name) {
                        $target = ltrim($node->class->toString(), '\\');
                        if ($this->isAppSymbol($target)) {
                            $this->recordTestTarget($target, 'exercises');
                        }
                    } elseif ($node instanceof StaticCall && $node->class instanceof Name) {
                        $target = ltrim($node->class->toString(), '\\');
                        if ($this->isAppSymbol($target)) {
                            $this->recordTestTarget($target, 'exercises');
                        }
                    } elseif ($node instanceof MethodCall) {
                        $recvType = $this->inferReceiverType($node->var);
                        if (null !== $recvType && $this->isAppSymbol($recvType)) {
                            $this->recordTestTarget($recvType, 'exercises');
                        }
                    }
                }

                // Method calls: receiver-typed route generation, template rendering, etc.
                if ($node instanceof MethodCall && $node->name instanceof Identifier) {
                    $method = $node->name->toString();
                    $ownerId = $this->isTestFile
                        ? NodeId::canonical('test', $this->currentClass)
                        : NodeId::canonical('symbol', $this->currentClass.'::'.$this->currentMethod);

                    if ('generateUrl' === $method || 'redirectToRoute' === $method) {
                        $recvType = $this->inferReceiverType($node->var);
                        $ancestry = PhpAstFactSource::classifyControllerAncestry($recvType, $this->classParents);
                        $isValidReceiver = 'controller' === $ancestry;
                        $isAmbiguousReceiver = 'unknown' === $ancestry;
                        $arg = $this->firstArgOrNamed($node->getArgs(), ['route', 'name']);

                        if (null !== $arg) {
                            if ($arg->value instanceof String_) {
                                if ($isValidReceiver) {
                                    $routeId = NodeId::canonical('route', $arg->value->value);
                                    $this->facts[] = new Fact($ownerId, 'references_route', $routeId, $this->plane, Certainty::Proven, $this->sourceName, [
                                        'file' => $this->file,
                                        'line' => $node->getStartLine(),
                                        'method' => $method,
                                        'receiver_type' => $recvType ?? $this->currentClass,
                                    ]);
                                } elseif ($isAmbiguousReceiver) {
                                    $this->blindSpots[] = new BlindSpot(
                                        source: $this->sourceName,
                                        plane: $this->plane,
                                        kind: 'ambiguous_receiver',
                                        reason: sprintf('Cannot prove receiver type for %s(%s) at %s:%d.', $method, var_export($arg->value->value, true), $this->file, $node->getStartLine()),
                                        location: $this->file.':'.$node->getStartLine(),
                                        meta: ['file' => $this->file, 'line' => $node->getStartLine(), 'method' => $method, 'route' => $arg->value->value, 'receiver_type' => $recvType ?? 'unknown', 'class' => $this->currentClass],
                                    );
                                }
                            } elseif ($isValidReceiver) {
                                $this->blindSpots[] = new BlindSpot(
                                    source: $this->sourceName,
                                    plane: $this->plane,
                                    kind: 'dynamic_reference',
                                    reason: sprintf('Dynamic route expression in %s() at %s:%d.', $method, $this->file, $node->getStartLine()),
                                    location: $this->file.':'.$node->getStartLine(),
                                    meta: ['file' => $this->file, 'line' => $node->getStartLine(), 'method' => $method],
                                );
                            }
                        }
                    } elseif ('generate' === $method) {
                        $recvType = $this->inferReceiverType($node->var);
                        $arg = $this->firstArgOrNamed($node->getArgs(), ['name', 'route']);
                        if (null !== $arg) {
                            if (null !== $recvType && isset(PhpAstFactSource::ROUTER_TYPES[$recvType])) {
                                if ($arg->value instanceof String_) {
                                    $routeId = NodeId::canonical('route', $arg->value->value);
                                    $this->facts[] = new Fact($ownerId, 'references_route', $routeId, $this->plane, Certainty::Proven, $this->sourceName, [
                                        'file' => $this->file,
                                        'line' => $node->getStartLine(),
                                        'method' => 'generate',
                                        'receiver_type' => $recvType,
                                    ]);
                                } else {
                                    $this->blindSpots[] = new BlindSpot(
                                        source: $this->sourceName,
                                        plane: $this->plane,
                                        kind: 'dynamic_reference',
                                        reason: sprintf('Dynamic route argument in %s::generate() at %s:%d.', $recvType, $this->file, $node->getStartLine()),
                                        location: $this->file.':'.$node->getStartLine(),
                                        meta: ['file' => $this->file, 'line' => $node->getStartLine(), 'method' => 'generate', 'receiver_type' => $recvType],
                                    );
                                }
                            } elseif (null === $recvType || isset(PhpAstFactSource::AMBIGUOUS_TYPES[$recvType])) {
                                if ($arg->value instanceof String_) {
                                    $this->blindSpots[] = new BlindSpot(
                                        source: $this->sourceName,
                                        plane: $this->plane,
                                        kind: 'ambiguous_receiver',
                                        reason: sprintf('Untyped or generic `%s` receiver on ->generate(%s) at %s:%d cannot be proved to be a Symfony router.', $recvType ?: 'unknown', var_export($arg->value->value, true), $this->file, $node->getStartLine()),
                                        location: $this->file.':'.$node->getStartLine(),
                                        meta: ['file' => $this->file, 'line' => $node->getStartLine(), 'method' => 'generate', 'argument' => $arg->value->value, 'receiver_type' => $recvType ?: 'unknown', 'class' => $this->currentClass],
                                    );
                                }
                            }
                            // Known non-router receiver (e.g. ReportGenerator): intentionally ignored!
                        }
                    } elseif (isset(PhpAstFactSource::RENDER_METHODS[$method])) {
                        $recvType = $this->inferReceiverType($node->var);
                        $isTwig = null !== $recvType && isset(PhpAstFactSource::TWIG_TYPES[$recvType]);
                        $ancestry = $isTwig ? 'controller' : PhpAstFactSource::classifyControllerAncestry($recvType, $this->classParents);
                        $isTwigOrController = $isTwig || 'controller' === $ancestry;
                        $isAmbiguousReceiver = !$isTwig && 'unknown' === $ancestry;
                        $arg = $this->firstArgOrNamed($node->getArgs(), ['view', 'name', 'template']);
                        if (null !== $arg) {
                            if ($arg->value instanceof String_) {
                                if ($isTwigOrController) {
                                    $tplId = NodeId::canonical('template', $arg->value->value);
                                    $this->facts[] = new Fact($ownerId, 'renders', $tplId, $this->plane, Certainty::Proven, $this->sourceName, [
                                        'file' => $this->file,
                                        'line' => $node->getStartLine(),
                                        'method' => $method,
                                    ]);
                                } elseif ($isAmbiguousReceiver) {
                                    $this->blindSpots[] = new BlindSpot(
                                        source: $this->sourceName,
                                        plane: $this->plane,
                                        kind: 'ambiguous_receiver',
                                        reason: sprintf('Cannot prove receiver type for %s(%s) at %s:%d.', $method, var_export($arg->value->value, true), $this->file, $node->getStartLine()),
                                        location: $this->file.':'.$node->getStartLine(),
                                        meta: ['file' => $this->file, 'line' => $node->getStartLine(), 'method' => $method, 'template' => $arg->value->value, 'receiver_type' => $recvType ?? 'unknown', 'class' => $this->currentClass],
                                    );
                                }
                            } elseif ($isTwigOrController) {
                                $this->blindSpots[] = new BlindSpot(
                                    source: $this->sourceName,
                                    plane: $this->plane,
                                    kind: 'dynamic_reference',
                                    reason: sprintf('Dynamic template argument in %s() at %s:%d.', $method, $this->file, $node->getStartLine()),
                                    location: $this->file.':'.$node->getStartLine(),
                                    meta: ['file' => $this->file, 'line' => $node->getStartLine(), 'method' => $method],
                                );
                            }
                        }
                    }
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof Class_ && null === $node->name) {
                    $this->anonymousClassDepth = max(0, $this->anonymousClassDepth - 1);

                    return null;
                }
                if ($this->anonymousClassDepth > 0) {
                    return null;
                }
                if ($node instanceof ClassMethod) {
                    $this->currentMethod = null;
                    $this->localTypes = [];
                } elseif (($node instanceof Class_ && null !== $node->name) || $node instanceof Interface_ || $node instanceof Trait_) {
                    if (null !== $this->currentClass) {
                        if ($this->isTestFile) {
                            $testId = NodeId::canonical('test', $this->currentClass);
                            foreach ($this->testTargets as $targetFqcn => $strength) {
                                $targetId = NodeId::canonical('symbol', $targetFqcn);
                                $this->facts[] = new Fact(
                                    subject: $testId,
                                    relation: 'tests_target',
                                    object: $targetId,
                                    plane: $this->plane,
                                    certainty: 'exercises' === $strength ? Certainty::Proven : Certainty::Inferred,
                                    source: $this->sourceName,
                                    evidence: [
                                        'file' => $this->file,
                                        'strength' => $strength,
                                    ],
                                );
                            }
                        } elseif ([] !== $this->mutatedProperties) {
                            $symId = NodeId::canonical('symbol', $this->currentClass);
                            if (isset($this->nodes[$symId])) {
                                $this->nodes[$symId]['mutated_properties'] = $this->mutatedProperties;
                            }
                        }
                    }
                    $this->currentClass = null;
                    $this->propertyTypes = [];
                    $this->mutatedProperties = [];
                    $this->testTargets = [];
                }

                return null;
            }

            private function isAppSymbol(string $fqcn): bool
            {
                return str_starts_with($fqcn, 'App\\') && !str_starts_with($fqcn, 'App\\Tests\\');
            }

            private function recordTestTarget(string $targetFqcn, string $strength): void
            {
                $existing = $this->testTargets[$targetFqcn] ?? null;
                if ('exercises' === $existing) {
                    return;
                }
                $this->testTargets[$targetFqcn] = $strength;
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

            private function extractThisPropertyMutation(Node $node): ?string
            {
                $target = null;
                if ($node instanceof Assign || $node instanceof AssignOp) {
                    $target = $node->var;
                } elseif ($node instanceof PostInc || $node instanceof PostDec || $node instanceof PreInc || $node instanceof PreDec) {
                    $target = $node->var;
                }
                while ($target instanceof ArrayDimFetch) {
                    $target = $target->var;
                }
                if ($target instanceof PropertyFetch && $target->var instanceof Variable && 'this' === $target->var->name && $target->name instanceof Identifier) {
                    return $target->name->toString();
                }

                return null;
            }

            /** @return array{path: ?string, name: ?string, methods: list<string>}|null */
            private function extractRouteAttr(AttributeGroup $group): ?array
            {
                foreach ($group->attrs as $attr) {
                    $fqcn = ltrim($attr->name->toString(), '\\');
                    if (!isset(PhpAstFactSource::ROUTE_ATTRIBUTES[$fqcn])) {
                        continue;
                    }
                    $path = null;
                    $name = null;
                    $methods = [];

                    $pathArg = $this->firstArgOrNamed($attr->args, ['path']);
                    if (null !== $pathArg && $pathArg->value instanceof String_) {
                        $path = $pathArg->value->value;
                    }
                    $nameArg = $this->namedArg($attr->args, 'name') ?? (isset($attr->args[1]) && null === $attr->args[1]->name ? $attr->args[1] : null);
                    if (null !== $nameArg && $nameArg->value instanceof String_) {
                        $name = $nameArg->value->value;
                    }
                    $methodsArg = $this->namedArg($attr->args, 'methods');
                    if (null !== $methodsArg) {
                        if ($methodsArg->value instanceof String_) {
                            $methods[] = strtoupper($methodsArg->value->value);
                        } elseif ($methodsArg->value instanceof Array_) {
                            foreach ($methodsArg->value->items as $item) {
                                if ($item->value instanceof String_) {
                                    $methods[] = strtoupper($item->value->value);
                                }
                            }
                        }
                    }

                    return ['path' => $path, 'name' => $name, 'methods' => $methods];
                }

                return null;
            }

            /** @return list<string> */
            private function extractPermissions(AttributeGroup $group): array
            {
                $perms = [];
                foreach ($group->attrs as $attr) {
                    $fqcn = ltrim($attr->name->toString(), '\\');
                    if (!isset(PhpAstFactSource::IS_GRANTED_ATTRIBUTES[$fqcn])) {
                        continue;
                    }
                    $arg = $this->firstArgOrNamed($attr->args, ['attribute']);
                    if (null !== $arg && $arg->value instanceof String_) {
                        $perms[] = $arg->value->value;
                    }
                }

                return $perms;
            }

            private function joinRoutePaths(string $prefix, string $path): string
            {
                if ('' === $prefix) {
                    return $path;
                }
                if ('' === $path) {
                    return $prefix;
                }

                return rtrim($prefix, '/').'/'.ltrim($path, '/');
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
        });
        $traverser->traverse($ast);
    }
}
