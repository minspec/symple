<?php

declare(strict_types=1);

namespace Minspec\Symple;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Loader\ArrayLoader;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node as TwigNode;
use Twig\Source as TwigSource;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Builds the sanitized Symfony semantic graph from compiled Symfony runtime
 * metadata and real PHP/Twig AST traversals (no regex source scraping).
 */
final class SymfonyGraphBuilder
{
    private const MAX_FILES = 5000;
    private const MAX_FILE_BYTES = 2 * 1024 * 1024;

    /** @internal */
    public const RENDER_METHODS = [
        'render' => true,
        'renderView' => true,
        'renderBlock' => true,
        'renderBlockView' => true,
        'renderForm' => true,
    ];

    /** @internal */
    public const ROUTE_METHODS = [
        'generateUrl' => true,
        'redirectToRoute' => true,
        'generate' => true,
    ];

    /** @internal */
    public const ROUTE_ATTRIBUTES = [
        'Symfony\\Component\\Routing\\Attribute\\Route' => true,
        'Symfony\\Component\\Routing\\Annotation\\Route' => true,
    ];

    /** @internal */
    public const TEMPLATE_ATTRIBUTES = [
        'Symfony\\Bridge\\Twig\\Attribute\\Template' => true,
    ];

    /** @internal */
    public const COMMAND_ATTRIBUTES = [
        'Symfony\\Component\\Console\\Attribute\\AsCommand' => true,
    ];

    /**
     * @param array<string, mixed>      $containerReference
     * @param array<string, mixed>|null $routes
     * @param array<string, mixed>|null $events
     * @param array<string, mixed>|null $messenger
     *
     * @return array<string, mixed>
     */
    public function build(
        string $root,
        array $containerReference,
        ?array $routes = null,
        ?array $events = null,
        ?array $messenger = null,
    ): array {
        $canonicalRoot = realpath($root);
        if (false === $canonicalRoot || !is_dir($canonicalRoot)) {
            throw new \InvalidArgumentException('Project root does not exist.');
        }

        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = [];
        /** @var array<string, array<string, mixed>> $edges */
        $edges = [];

        $addNode = static function (string $id, string $kind, string $name, array $fields = []) use (&$nodes): void {
            if (!isset($nodes[$id])) {
                $nodes[$id] = array_merge(['id' => $id, 'kind' => $kind, 'name' => $name], $fields);

                return;
            }
            foreach ($fields as $key => $value) {
                if (null === $value || ([] === $value && isset($nodes[$id][$key]) && [] !== $nodes[$id][$key])) {
                    continue;
                }
                $nodes[$id][$key] = $value;
            }
        };

        $addEdge = static function (string $from, string $to, string $kind, array $meta = []) use (&$edges): void {
            ksort($meta, SORT_STRING);
            $edge = ['from' => $from, 'to' => $to, 'kind' => $kind];
            if ([] !== $meta) {
                $edge['meta'] = $meta;
            }
            $signature = json_encode($edge, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $edges[$signature] = $edge;
        };

        /** @var array<string, array<string, mixed>> $definitions */
        $definitions = is_array($containerReference['definitions'] ?? null) ? $containerReference['definitions'] : [];
        /** @var array<string, string> $aliases */
        $aliases = is_array($containerReference['aliases'] ?? null) ? $containerReference['aliases'] : [];

        $resolveAlias = static function (string $id) use ($definitions, $aliases): ?string {
            $current = $id;
            $seen = [$id => true];
            while (!isset($definitions[$current]) && isset($aliases[$current])) {
                $next = $aliases[$current];
                if (isset($seen[$next])) {
                    return null;
                }
                $seen[$next] = true;
                $current = $next;
            }

            return isset($definitions[$current]) ? $current : null;
        };

        // 1. Compiled DI Container graph.
        foreach ($definitions as $serviceId => $defn) {
            if (!is_string($serviceId) || '' === $serviceId || !is_array($defn)) {
                continue;
            }
            $class = is_string($defn['class'] ?? null) && '' !== $defn['class'] ? ltrim($defn['class'], '\\') : null;
            $tags = is_array($defn['tags'] ?? null) && !array_is_list($defn['tags']) ? $defn['tags'] : [];
            $serviceNodeId = 'service:'.$serviceId;
            $addNode($serviceNodeId, 'service', $serviceId, [
                'class' => $class,
                'alias' => false,
                'tags' => [] === $tags ? new \stdClass() : $tags,
            ]);

            if (null !== $class) {
                $symbolNodeId = 'symbol:'.$class;
                $addNode($symbolNodeId, 'symbol', $class);
                $addEdge($serviceNodeId, $symbolNodeId, 'implemented_by');
            }

            if (is_array($defn['arguments'] ?? null)) {
                foreach ($defn['arguments'] as $position => $depId) {
                    if (!is_string($depId) || '' === $depId) {
                        continue;
                    }
                    $depNodeId = 'service:'.$depId;
                    if (!isset($nodes[$depNodeId])) {
                        $addNode($depNodeId, 'service', $depId);
                    }
                    $addEdge($serviceNodeId, $depNodeId, 'injects', ['position' => (int) $position]);
                }
            }

            if (isset($tags['console.command']) && is_array($tags['console.command'])) {
                foreach ($tags['console.command'] as $attrs) {
                    $cmdName = is_array($attrs) && is_string($attrs['command'] ?? null) ? $attrs['command'] : null;
                    if (null !== $cmdName && '' !== $cmdName) {
                        $cmdNodeId = 'command:'.$cmdName;
                        $addNode($cmdNodeId, 'command', $cmdName);
                        $targetNode = null !== $class ? 'symbol:'.$class : $serviceNodeId;
                        $addEdge($cmdNodeId, $targetNode, 'handled_by');
                    }
                }
            }
        }

        foreach ($aliases as $aliasId => $targetId) {
            if (!is_string($aliasId) || '' === $aliasId || !is_string($targetId) || '' === $targetId) {
                continue;
            }
            $resolvedId = $resolveAlias($aliasId);
            $resolvedClass = null !== $resolvedId && is_string($definitions[$resolvedId]['class'] ?? null)
                ? ltrim($definitions[$resolvedId]['class'], '\\')
                : null;
            $aliasNodeId = 'service:'.$aliasId;
            $targetNodeId = 'service:'.$targetId;
            if (!isset($nodes[$targetNodeId])) {
                $addNode($targetNodeId, 'service', $targetId);
            }
            $addNode($aliasNodeId, 'service', $aliasId, [
                'class' => $resolvedClass,
                'alias' => true,
                'alias_target' => $targetNodeId,
                'tags' => new \stdClass(),
            ]);
            $addEdge($aliasNodeId, $targetNodeId, 'aliases');
        }

        // 2. Compiled Router graph (optional for non-HTTP / pure CLI Symfony apps).
        $knownEvents = [];
        $knownMessages = [];
        $routerCaptured = is_array($routes);
        if (is_array($routes)) {
            foreach ($routes as $routeName => $routeInfo) {
                if (!is_string($routeName) || '' === $routeName || !is_array($routeInfo)) {
                    continue;
                }
                $methods = $this->splitRouteList($routeInfo['method'] ?? null);
                $schemes = $this->splitRouteList($routeInfo['scheme'] ?? null);
                $host = is_string($routeInfo['host'] ?? null) && 'ANY' !== $routeInfo['host'] && '' !== $routeInfo['host']
                    ? $routeInfo['host']
                    : null;
                $controllerRaw = is_array($routeInfo['defaults'] ?? null) && is_string($routeInfo['defaults']['_controller'] ?? null)
                    ? $routeInfo['defaults']['_controller']
                    : null;
                $controllerSymbol = null !== $controllerRaw ? $this->normalizeControllerSymbol($controllerRaw, $definitions, $resolveAlias) : null;

                $routeNodeId = 'route:'.$routeName;
                $addNode($routeNodeId, 'route', $routeName, [
                    'path' => is_string($routeInfo['path'] ?? null) ? $routeInfo['path'] : null,
                    'methods' => $methods,
                    'host' => $host,
                    'schemes' => $schemes,
                    'controller' => $controllerSymbol ?? $controllerRaw,
                ]);
                if (null !== $controllerSymbol) {
                    $symNodeId = 'symbol:'.$controllerSymbol;
                    $addNode($symNodeId, 'symbol', $controllerSymbol);
                    $addEdge($routeNodeId, $symNodeId, 'handled_by');
                }
            }
        }

        // 3. Compiled Event Dispatcher graph.
        $eventsCaptured = is_array($events);
        if (is_array($events)) {
            foreach ($events as $eventName => $listeners) {
                if (!is_string($eventName) || '' === $eventName || !is_array($listeners)) {
                    continue;
                }
                $knownEvents[$eventName] = true;
                $eventNodeId = 'event:'.$eventName;
                $addNode($eventNodeId, 'event', $eventName);
                foreach ($listeners as $listener) {
                    if (!is_array($listener) || !is_string($listener['class'] ?? null) || '' === $listener['class']) {
                        continue;
                    }
                    $listenerClass = ltrim($listener['class'], '\\');
                    $listenerMethod = is_string($listener['name'] ?? null) && '' !== $listener['name'] ? $listener['name'] : null;
                    $symbolName = null !== $listenerMethod ? $listenerClass.'::'.$listenerMethod : $listenerClass;
                    $symNodeId = 'symbol:'.$symbolName;
                    $addNode($symNodeId, 'symbol', $symbolName);
                    $addEdge($symNodeId, $eventNodeId, 'listens_to', [
                        'priority' => (int) ($listener['priority'] ?? 0),
                    ]);
                }
            }
        }

        // 4. Compiled Messenger graph (optional when symfony/messenger is installed).
        $messengerCaptured = is_array($messenger);
        if (is_array($messenger)) {
            foreach ($messenger as $busOrMessage => $entries) {
                if (!is_array($entries)) {
                    continue;
                }
                $messageMap = isset($entries['messages']) && is_array($entries['messages'])
                    ? $entries['messages']
                    : (is_string($busOrMessage) && str_contains($busOrMessage, '\\') ? [$busOrMessage => $entries] : []);
                foreach ($messageMap as $messageClass => $handlers) {
                    if (!is_string($messageClass) || '' === $messageClass || !is_array($handlers)) {
                        continue;
                    }
                    $normMessage = ltrim($messageClass, '\\');
                    $knownMessages[$normMessage] = true;
                    $msgNodeId = 'message:'.$normMessage;
                    $addNode($msgNodeId, 'message', $normMessage);
                    foreach ($handlers as $handler) {
                        $handlerName = is_string($handler)
                            ? $handler
                            : (is_array($handler) && is_string($handler['handler'] ?? null) ? $handler['handler'] : null);
                        if (null === $handlerName || '' === $handlerName) {
                            continue;
                        }
                        $normHandler = ltrim(explode(' ', trim($handlerName), 2)[0], '\\');
                        $symNodeId = 'symbol:'.$normHandler;
                        $addNode($symNodeId, 'symbol', $normHandler);
                        $addEdge($symNodeId, $msgNodeId, 'handles_message');
                    }
                }
            }
        }

        // 5. Pure PHP AST extraction (nikic/php-parser + NameResolver).
        $phpAstCaptured = false;
        if (class_exists(ParserFactory::class)) {
            $phpAstCaptured = true;
            $this->extractPhpAst($canonicalRoot, $addNode, $addEdge, $knownEvents, $knownMessages);
        }

        // 6. Pure Twig AST extraction (Twig\Environment + Twig\Node\Node traversal).
        $twigAstCaptured = false;
        if (class_exists(TwigEnvironment::class) && is_dir($canonicalRoot.'/templates')) {
            $twigAstCaptured = true;
            $this->extractTwigAst($canonicalRoot, $addNode, $addEdge);
        }

        ksort($nodes, SORT_STRING);
        $sortedEdges = array_values($edges);
        usort($sortedEdges, static function (array $left, array $right): int {
            return [$left['from'], $left['kind'], $left['to'], $left['meta']['line'] ?? -1, $left['meta']['position'] ?? -1]
                <=> [$right['from'], $right['kind'], $right['to'], $right['meta']['line'] ?? -1, $right['meta']['position'] ?? -1];
        });

        return [
            'schema_version' => '1',
            'environment' => 'dev',
            'nodes' => $nodes,
            'edges' => $sortedEdges,
            'sources' => [
                'container' => true,
                'router' => $routerCaptured,
                'event_dispatcher' => $eventsCaptured,
                'messenger' => $messengerCaptured,
                'php_ast' => $phpAstCaptured,
                'twig_ast' => $twigAstCaptured,
            ],
        ];
    }

    /**
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     * @param array<string, true>                                           $knownEvents
     * @param array<string, true>                                           $knownMessages
     */
    private function extractPhpAst(
        string $root,
        callable $addNode,
        callable $addEdge,
        array $knownEvents,
        array $knownMessages,
    ): void {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $sourceDirs = $this->phpSourceDirectories($root);
        $files = $this->collectFiles($root, $sourceDirs, '.php');

        foreach ($files as $relativePath => $absolutePath) {
            $code = file_get_contents($absolutePath);
            if (false === $code) {
                continue;
            }
            try {
                $ast = $parser->parse($code);
            } catch (\Throwable) {
                continue;
            }
            if (null === $ast) {
                continue;
            }

            $nameResolver = new NodeTraverser();
            $nameResolver->addVisitor(new NameResolver());
            $ast = $nameResolver->traverse($ast);

            $traverser = new NodeTraverser();
            $traverser->addVisitor(new class($relativePath, $addNode, $addEdge, $knownEvents, $knownMessages) extends NodeVisitorAbstract {
                private ?string $currentClass = null;
                private ?string $currentMethod = null;

                /**
                 * @param callable(string, string, string, array<string, mixed>=): void $addNode
                 * @param callable(string, string, string, array<string, mixed>=): void $addEdge
                 * @param array<string, true>                                           $knownEvents
                 * @param array<string, true>                                           $knownMessages
                 */
                public function __construct(
                    private readonly string $file,
                    private $addNode,
                    private $addEdge,
                    private readonly array $knownEvents,
                    private readonly array $knownMessages,
                ) {
                }

                public function enterNode(Node $node): null
                {
                    if ($node instanceof ClassLike && $node->namespacedName instanceof Name) {
                        $fqcn = $node->namespacedName->toString();
                        $this->currentClass = $fqcn;
                        $kind = match (true) {
                            $node instanceof Interface_ => 'interface',
                            $node instanceof Trait_ => 'trait',
                            $node instanceof Enum_ => 'enum',
                            default => 'class',
                        };
                        $symId = 'symbol:'.$fqcn;
                        ($this->addNode)($symId, 'symbol', $fqcn, [
                            'symbol_kind' => $kind,
                            'file' => $this->file,
                            'start_line' => $node->getStartLine(),
                            'end_line' => $node->getEndLine(),
                        ]);

                        if ($node instanceof Class_) {
                            if ($node->extends instanceof Name) {
                                $parent = $node->extends->toString();
                                ($this->addNode)('symbol:'.$parent, 'symbol', $parent);
                                ($this->addEdge)($symId, 'symbol:'.$parent, 'extends');
                            }
                            foreach ($node->implements as $iface) {
                                $ifaceName = $iface->toString();
                                ($this->addNode)('symbol:'.$ifaceName, 'symbol', $ifaceName);
                                ($this->addEdge)($symId, 'symbol:'.$ifaceName, 'implements');
                            }
                        } elseif ($node instanceof Interface_) {
                            foreach ($node->extends as $parentIface) {
                                $parentName = $parentIface->toString();
                                ($this->addNode)('symbol:'.$parentName, 'symbol', $parentName);
                                ($this->addEdge)($symId, 'symbol:'.$parentName, 'extends');
                            }
                        } elseif ($node instanceof Enum_) {
                            foreach ($node->implements as $iface) {
                                $ifaceName = $iface->toString();
                                ($this->addNode)('symbol:'.$ifaceName, 'symbol', $ifaceName);
                                ($this->addEdge)($symId, 'symbol:'.$ifaceName, 'implements');
                            }
                        }

                        $this->inspectAttributes($node->attrGroups, $symId);

                        return null;
                    }

                    if ($node instanceof ClassMethod && null !== $this->currentClass) {
                        $methodName = $node->name->toString();
                        $this->currentMethod = $methodName;
                        $memberName = $this->currentClass.'::'.$methodName;
                        $memberId = 'symbol:'.$memberName;
                        ($this->addNode)($memberId, 'symbol', $memberName, [
                            'symbol_kind' => 'method',
                            'class' => $this->currentClass,
                            'method' => $methodName,
                            'file' => $this->file,
                            'start_line' => $node->getStartLine(),
                            'end_line' => $node->getEndLine(),
                        ]);
                        ($this->addEdge)($memberId, 'symbol:'.$this->currentClass, 'member_of');
                        $this->inspectAttributes($node->attrGroups, $memberId);

                        return null;
                    }

                    if ($node instanceof MethodCall && null !== $this->currentClass && $node->name instanceof Identifier) {
                        $ownerId = null !== $this->currentMethod
                            ? 'symbol:'.$this->currentClass.'::'.$this->currentMethod
                            : 'symbol:'.$this->currentClass;
                        $method = $node->name->toString();
                        $args = array_values(array_filter($node->args, static fn (mixed $arg): bool => $arg instanceof Arg));
                        if ([] === $args) {
                            return null;
                        }

                        if (isset(SymfonyGraphBuilder::RENDER_METHODS[$method])) {
                            $template = $this->stringArg($args, 0, 'view');
                            if (null !== $template && '' !== $template) {
                                $tplId = 'template:'.$template;
                                ($this->addNode)($tplId, 'template', $template);
                                ($this->addEdge)($ownerId, $tplId, 'renders', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            }
                        } elseif (isset(SymfonyGraphBuilder::ROUTE_METHODS[$method])) {
                            $route = $this->stringArg($args, 0, 'route');
                            if (null !== $route && '' !== $route) {
                                $routeId = 'route:'.$route;
                                ($this->addNode)($routeId, 'route', $route);
                                ($this->addEdge)($ownerId, $routeId, 'references_route', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            }
                        } elseif ('dispatch' === $method) {
                            $eventName = $this->stringArg($args, 1, 'eventName');
                            if (null !== $eventName && '' !== $eventName) {
                                ($this->addNode)('event:'.$eventName, 'event', $eventName);
                                ($this->addEdge)($ownerId, 'event:'.$eventName, 'dispatches_event', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            } elseif ($args[0]->value instanceof New_ && $args[0]->value->class instanceof Name) {
                                $dispatchedClass = $args[0]->value->class->toString();
                                $receiverHint = $this->receiverName($node);
                                if (isset($this->knownMessages[$dispatchedClass])
                                    || (null !== $receiverHint && str_contains(strtolower($receiverHint), 'bus'))) {
                                    ($this->addNode)('message:'.$dispatchedClass, 'message', $dispatchedClass);
                                    ($this->addEdge)($ownerId, 'message:'.$dispatchedClass, 'dispatches_message', [
                                        'file' => $this->file,
                                        'line' => $node->getStartLine(),
                                    ]);
                                } elseif (isset($this->knownEvents[$dispatchedClass])
                                    || (null !== $receiverHint && str_contains(strtolower($receiverHint), 'dispatch'))) {
                                    ($this->addNode)('event:'.$dispatchedClass, 'event', $dispatchedClass);
                                    ($this->addEdge)($ownerId, 'event:'.$dispatchedClass, 'dispatches_event', [
                                        'file' => $this->file,
                                        'line' => $node->getStartLine(),
                                    ]);
                                }
                            }
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node): null
                {
                    if ($node instanceof ClassMethod) {
                        $this->currentMethod = null;
                    } elseif ($node instanceof ClassLike) {
                        $this->currentClass = null;
                        $this->currentMethod = null;
                    }

                    return null;
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectAttributes(array $groups, string $ownerId): void
                {
                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $attrName = $attr->name->toString();
                            $args = $attr->args;
                            if (isset(SymfonyGraphBuilder::ROUTE_ATTRIBUTES[$attrName])) {
                                $routeName = $this->stringArg($args, -1, 'name');
                                if (null !== $routeName && '' !== $routeName) {
                                    ($this->addNode)('route:'.$routeName, 'route', $routeName);
                                    ($this->addEdge)($ownerId, 'route:'.$routeName, 'declares_route', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::TEMPLATE_ATTRIBUTES[$attrName])) {
                                $tpl = $this->stringArg($args, 0, 'template');
                                if (null !== $tpl && '' !== $tpl) {
                                    ($this->addNode)('template:'.$tpl, 'template', $tpl);
                                    ($this->addEdge)($ownerId, 'template:'.$tpl, 'renders', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::COMMAND_ATTRIBUTES[$attrName])) {
                                $cmd = $this->stringArg($args, 0, 'name');
                                if (null !== $cmd && '' !== $cmd) {
                                    ($this->addNode)('command:'.$cmd, 'command', $cmd);
                                    ($this->addEdge)('command:'.$cmd, $ownerId, 'handled_by', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            }
                        }
                    }
                }

                /** @param list<Arg> $args */
                private function stringArg(array $args, int $positionalIndex, string $named): ?string
                {
                    foreach ($args as $arg) {
                        if ($arg->name instanceof Identifier && $arg->name->toString() === $named && $arg->value instanceof String_) {
                            return $arg->value->value;
                        }
                    }
                    if ($positionalIndex >= 0 && isset($args[$positionalIndex])
                        && null === $args[$positionalIndex]->name
                        && $args[$positionalIndex]->value instanceof String_) {
                        return $args[$positionalIndex]->value->value;
                    }

                    return null;
                }

                private function receiverName(MethodCall $call): ?string
                {
                    if ($call->var instanceof Variable && is_string($call->var->name)) {
                        return $call->var->name;
                    }
                    if ($call->var instanceof Node\Expr\PropertyFetch && $call->var->name instanceof Identifier) {
                        return $call->var->name->toString();
                    }

                    return null;
                }
            });
            $traverser->traverse($ast);
        }
    }

    /**
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     */
    private function extractTwigAst(string $root, callable $addNode, callable $addEdge): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([]));
        $twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));

        $files = $this->collectFiles($root, ['templates'], '.twig');
        foreach ($files as $relativePath => $absolutePath) {
            $logicalName = str_starts_with($relativePath, 'templates/')
                ? substr($relativePath, strlen('templates/'))
                : $relativePath;
            $templateId = 'template:'.$logicalName;
            $code = file_get_contents($absolutePath);
            if (false === $code) {
                continue;
            }

            try {
                $ast = $twig->parse($twig->tokenize(new TwigSource($code, $logicalName, $relativePath)));
            } catch (TwigError) {
                $addNode($templateId, 'template', $logicalName, [
                    'file' => $relativePath,
                    'parse_incomplete' => true,
                ]);
                continue;
            }

            $blocks = [];
            if ($ast->hasNode('blocks')) {
                foreach ($ast->getNode('blocks') as $blockName => $_) {
                    if (is_string($blockName)) {
                        $blocks[] = $blockName;
                    }
                }
                sort($blocks, SORT_STRING);
            }

            $addNode($templateId, 'template', $logicalName, [
                'file' => $relativePath,
                'blocks' => $blocks,
            ]);

            $walk = static function (TwigNode $node) use (&$walk, $templateId, $relativePath, $addNode, $addEdge): void {
                if ($node instanceof ModuleNode && $node->hasNode('parent')) {
                    $parent = $node->getNode('parent');
                    if ($parent instanceof ConstantExpression && is_string($parent->getAttribute('value'))) {
                        $parentName = $parent->getAttribute('value');
                        $addNode('template:'.$parentName, 'template', $parentName);
                        $addEdge($templateId, 'template:'.$parentName, 'extends', [
                            'file' => $relativePath,
                            'line' => $node->getTemplateLine(),
                        ]);
                    }
                } elseif ($node instanceof EmbedNode && $node->hasAttribute('name') && is_string($node->getAttribute('name'))) {
                    $target = $node->getAttribute('name');
                    $addNode('template:'.$target, 'template', $target);
                    $addEdge($templateId, 'template:'.$target, 'embeds', [
                        'file' => $relativePath,
                        'line' => $node->getTemplateLine(),
                    ]);
                } elseif ($node instanceof IncludeNode && $node->hasNode('expr')) {
                    $expr = $node->getNode('expr');
                    if ($expr instanceof ConstantExpression && is_string($expr->getAttribute('value'))) {
                        $target = $expr->getAttribute('value');
                        $addNode('template:'.$target, 'template', $target);
                        $addEdge($templateId, 'template:'.$target, 'includes', [
                            'file' => $relativePath,
                            'line' => $node->getTemplateLine(),
                        ]);
                    }
                } elseif ($node instanceof ImportNode && $node->hasNode('expr')) {
                    $expr = $node->getNode('expr');
                    if ($expr instanceof ConstantExpression && is_string($expr->getAttribute('value'))) {
                        $target = $expr->getAttribute('value');
                        $addNode('template:'.$target, 'template', $target);
                        $addEdge($templateId, 'template:'.$target, 'imports', [
                            'file' => $relativePath,
                            'line' => $node->getTemplateLine(),
                        ]);
                    }
                } elseif ($node instanceof \Twig\Node\Expression\FunctionExpression) {
                    $fnName = $node->getAttribute('name');
                    if (is_string($fnName) && in_array($fnName, ['path', 'url', 'include', 'source'], true) && $node->hasNode('arguments')) {
                        foreach ($node->getNode('arguments') as $arg) {
                            if ($arg instanceof ConstantExpression && is_string($arg->getAttribute('value')) && '' !== $arg->getAttribute('value')) {
                                $val = $arg->getAttribute('value');
                                if ('path' === $fnName || 'url' === $fnName) {
                                    $addNode('route:'.$val, 'route', $val);
                                    $addEdge($templateId, 'route:'.$val, 'references_route', [
                                        'file' => $relativePath,
                                        'line' => $node->getTemplateLine(),
                                    ]);
                                } else {
                                    $addNode('template:'.$val, 'template', $val);
                                    $addEdge($templateId, 'template:'.$val, 'includes', [
                                        'file' => $relativePath,
                                        'line' => $node->getTemplateLine(),
                                    ]);
                                }
                            }
                            break;
                        }
                    }
                }

                foreach ($node as $child) {
                    if ($child instanceof TwigNode) {
                        $walk($child);
                    }
                }
            };
            $walk($ast);
        }
    }

    /** @return list<string> */
    private function splitRouteList(mixed $raw): array
    {
        if (!is_string($raw) || '' === $raw || 'ANY' === strtoupper($raw)) {
            return [];
        }
        $parts = array_values(array_filter(array_map('trim', explode('|', $raw)), static fn (string $v): bool => '' !== $v && 'ANY' !== strtoupper($v)));
        sort($parts, SORT_STRING);

        return array_values(array_unique($parts));
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     * @param callable(string): ?string           $resolveAlias
     */
    private function normalizeControllerSymbol(string $controller, array $definitions, callable $resolveAlias): ?string
    {
        $trimmed = ltrim(trim($controller), '\\');
        if ('' === $trimmed) {
            return null;
        }
        if (str_contains($trimmed, '::')) {
            [$owner, $method] = explode('::', $trimmed, 2);
            $resolvedOwner = $this->resolveControllerOwner($owner, $definitions, $resolveAlias);

            return '' !== $method ? $resolvedOwner.'::'.$method : $resolvedOwner;
        }
        if (str_contains($trimmed, ':')) {
            [$owner, $method] = explode(':', $trimmed, 2);
            if (!str_contains($method, ':')) {
                $resolvedOwner = $this->resolveControllerOwner($owner, $definitions, $resolveAlias);

                return '' !== $method ? $resolvedOwner.'::'.$method : $resolvedOwner;
            }
        }

        return $this->resolveControllerOwner($trimmed, $definitions, $resolveAlias);
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     * @param callable(string): ?string           $resolveAlias
     */
    private function resolveControllerOwner(string $owner, array $definitions, callable $resolveAlias): string
    {
        $normalized = ltrim($owner, '\\');
        $resolvedId = $resolveAlias($normalized);
        if (null !== $resolvedId && is_string($definitions[$resolvedId]['class'] ?? null) && '' !== $definitions[$resolvedId]['class']) {
            return ltrim($definitions[$resolvedId]['class'], '\\');
        }

        return $normalized;
    }

    /** @return list<string> */
    private function phpSourceDirectories(string $root): array
    {
        $dirs = ['src'];
        $composerPath = $root.'/composer.json';
        if (is_file($composerPath) && !is_link($composerPath)) {
            try {
                $composer = json_decode((string) file_get_contents($composerPath), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($composer)) {
                    foreach (['psr-4', 'psr-0'] as $kind) {
                        foreach (($composer['autoload'][$kind] ?? []) as $entries) {
                            foreach ((array) $entries as $entry) {
                                if (!is_string($entry)) {
                                    continue;
                                }
                                $clean = trim(str_replace('\\', '/', $entry), '/');
                                while (str_starts_with($clean, './')) {
                                    $clean = substr($clean, 2);
                                }
                                if ('' !== $clean && !str_contains($clean, '..') && !str_starts_with($clean, 'vendor')) {
                                    $dirs[] = $clean;
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        return array_values(array_unique($dirs));
    }

    /**
     * @param list<string> $directories
     *
     * @return array<string, string> relative POSIX path => absolute canonical path
     */
    private function collectFiles(string $root, array $directories, string $suffix): array
    {
        $files = [];
        foreach ($directories as $dir) {
            $base = $root.'/'.$dir;
            if (!is_dir($base) || is_link($base)) {
                continue;
            }
            $canonicalBase = realpath($base);
            if (false === $canonicalBase || !str_starts_with($canonicalBase, $root.'/')) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($canonicalBase, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $item) {
                if (count($files) >= self::MAX_FILES) {
                    break 2;
                }
                if (!$item instanceof \SplFileInfo || !$item->isFile() || $item->isLink()) {
                    continue;
                }
                if (!str_ends_with(strtolower($item->getFilename()), $suffix)) {
                    continue;
                }
                $size = $item->getSize();
                if (false === $size || $size > self::MAX_FILE_BYTES) {
                    continue;
                }
                $canonical = realpath($item->getPathname());
                if (false === $canonical || !str_starts_with($canonical, $root.'/')) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($canonical, strlen($root) + 1));
                $files[$relative] = $canonical;
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
