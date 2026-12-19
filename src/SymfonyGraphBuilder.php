<?php

declare(strict_types=1);

namespace Minspec\Symple;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Loader\ArrayLoader;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node as TwigNode;
use Twig\Node\TextNode;
use Twig\Source as TwigSource;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Builds the sanitized Symfony semantic graph from compiled Symfony runtime
 * metadata, pure PHP/Twig AST traversals, and YAML config parsing (no regex
 * source scraping). Records unparseable files and dynamic expressions explicitly
 * so incomplete static coverage is never disguised as complete.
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
    public const CONTROLLER_ROUTE_METHODS = [
        'generateUrl' => true,
        'redirectToRoute' => true,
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
    public const ROUTER_TYPES = [
        'Symfony\\Component\\Routing\\RouterInterface' => true,
        'Symfony\\Component\\Routing\\Generator\\UrlGeneratorInterface' => true,
        'Symfony\\Component\\Routing\\Router' => true,
        'Symfony\\Component\\Routing\\Generator\\UrlGenerator' => true,
    ];

    /** @internal */
    public const EVENT_DISPATCHER_TYPES = [
        'Psr\\EventDispatcher\\EventDispatcherInterface' => true,
        'Symfony\\Contracts\\EventDispatcher\\EventDispatcherInterface' => true,
        'Symfony\\Component\\EventDispatcher\\EventDispatcherInterface' => true,
        'Symfony\\Component\\EventDispatcher\\EventDispatcher' => true,
    ];

    /** @internal */
    public const MESSAGE_BUS_TYPES = [
        'Symfony\\Component\\Messenger\\MessageBusInterface' => true,
        'Symfony\\Component\\Messenger\\MessageBus' => true,
        'Symfony\\Component\\Messenger\\RoutableMessageBus' => true,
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

    /** @internal */
    public const ORM_ENTITY_ATTRIBUTES = [
        'Doctrine\\ORM\\Mapping\\Entity' => 'entity',
        'Doctrine\\ORM\\Mapping\\Embeddable' => 'embeddable',
        'Doctrine\\ORM\\Mapping\\MappedSuperclass' => 'mapped_superclass',
    ];

    /** @internal */
    public const ORM_TABLE_ATTRIBUTES = [
        'Doctrine\\ORM\\Mapping\\Table' => true,
    ];

    /** @internal */
    public const ORM_RELATION_ATTRIBUTES = [
        'Doctrine\\ORM\\Mapping\\ManyToOne' => 'many_to_one',
        'Doctrine\\ORM\\Mapping\\OneToMany' => 'one_to_many',
        'Doctrine\\ORM\\Mapping\\OneToOne' => 'one_to_one',
        'Doctrine\\ORM\\Mapping\\ManyToMany' => 'many_to_many',
    ];

    /** @internal */
    public const SECURITY_ATTRIBUTES = [
        'Symfony\\Component\\Security\\Http\\Attribute\\IsGranted' => true,
    ];

    /** @internal */
    public const COMPONENT_ATTRIBUTES = [
        'Symfony\\UX\\TwigComponent\\Attribute\\AsTwigComponent' => false,
        'Symfony\\UX\\LiveComponent\\Attribute\\AsLiveComponent' => true,
    ];

    /** @internal */
    public const AUTOWIRE_ATTRIBUTES = [
        'Symfony\\Component\\DependencyInjection\\Attribute\\Autowire' => true,
    ];

    /** @internal */
    public const FORM_BASES = [
        'Symfony\\Component\\Form\\AbstractType' => true,
        'Symfony\\Component\\Form\\FormTypeInterface' => true,
    ];

    /** @internal */
    public const FORM_FACTORY_TYPES = [
        'Symfony\\Component\\Form\\FormFactoryInterface' => true,
        'Symfony\\Component\\Form\\FormFactory' => true,
    ];

    /** @internal */
    public const TRANSLATOR_TYPES = [
        'Symfony\\Contracts\\Translation\\TranslatorInterface' => true,
        'Symfony\\Component\\Translation\\Translator' => true,
        'Symfony\\Bundle\\FrameworkBundle\\Translation\\Translator' => true,
    ];

    /**
     * @param array<string, mixed>      $containerReference
     * @param array<string, mixed>|null $routes
     * @param array<string, mixed>|null $events
     * @param array<string, mixed>|null $messenger
     * @param array<string, mixed>|null $twigDebug
     *
     * @return array<string, mixed>
     */
    public function build(
        string $root,
        array $containerReference,
        ?array $routes = null,
        ?array $events = null,
        ?array $messenger = null,
        ?array $twigDebug = null,
    ): array {
        $canonicalRoot = realpath($root);
        if (false === $canonicalRoot || !is_dir($canonicalRoot)) {
            throw new \InvalidArgumentException('Project root does not exist.');
        }

        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = [];
        /** @var array<string, array<string, mixed>> $edges */
        $edges = [];
        /** @var list<array<string, mixed>> $incompleteFiles */
        $incompleteFiles = [];
        /** @var array<string, array<string, mixed>> $dynamicEdges */
        $dynamicEdges = [];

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

        $addIncomplete = static function (string $file, string $kind, string $reason) use (&$incompleteFiles): void {
            $incompleteFiles[] = ['file' => $file, 'kind' => $kind, 'reason' => $reason];
        };

        $addDynamic = static function (string $from, string $kind, string $file, int $line) use (&$dynamicEdges): void {
            $entry = ['from' => $from, 'kind' => $kind, 'file' => $file, 'line' => $line];
            $sig = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dynamicEdges[$sig] = $entry;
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

        /** @var array<string, string> $interfaceToConcreteClass */
        $interfaceToConcreteClass = [];
        foreach ($aliases as $aliasId => $targetId) {
            if (!is_string($aliasId) || !is_string($targetId)) {
                continue;
            }
            $resolvedId = $resolveAlias($aliasId);
            $resolvedClass = null !== $resolvedId && is_string($definitions[$resolvedId]['class'] ?? null)
                ? ltrim($definitions[$resolvedId]['class'], '\\')
                : null;
            if (null !== $resolvedClass && '' !== $resolvedClass && ltrim($aliasId, '\\') !== $resolvedClass) {
                $interfaceToConcreteClass[ltrim($aliasId, '\\')] = $resolvedClass;
            }
        }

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
        $knownRoutes = [];
        $knownControllers = [];
        $knownEvents = [];
        $knownMessages = [];
        $routerCaptured = is_array($routes);
        if (is_array($routes)) {
            foreach ($routes as $routeName => $routeInfo) {
                if (!is_string($routeName) || '' === $routeName || !is_array($routeInfo)) {
                    continue;
                }
                $knownRoutes[$routeName] = true;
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
                    $controllerClass = explode('::', $controllerSymbol, 2)[0];
                    $knownControllers[$controllerClass] = true;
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

        // 5. Pure PHP AST extraction (two-pass: NameResolver then stack-based typed visitor).
        $phpAstCaptured = false;
        if (class_exists(ParserFactory::class)) {
            $phpAstCaptured = true;
            $this->extractPhpAst(
                $canonicalRoot,
                $nodes,
                $addNode,
                $addEdge,
                $addIncomplete,
                $addDynamic,
                $knownRoutes,
                $knownControllers,
                $knownEvents,
                $knownMessages,
                $interfaceToConcreteClass,
                $definitions,
                $aliases,
            );
        }

        // 6. Pure Twig AST extraction (respecting debug:twig loader_paths + Symfony tags).
        $twigAstCaptured = false;
        $twigRoots = $this->twigLoaderRoots($canonicalRoot, $twigDebug);
        if (class_exists(TwigEnvironment::class) && [] !== $twigRoots) {
            $twigAstCaptured = true;
            $this->extractTwigAst($canonicalRoot, $twigRoots, $addNode, $addEdge, $addIncomplete, $addDynamic);
        }

        // 7. Parsed YAML config nodes, parameters, security firewalls, workflows, and provenance (skips config/secrets/).
        $yamlCaptured = false;
        if (class_exists(Yaml::class) && is_dir($canonicalRoot.'/config')) {
            $yamlCaptured = true;
            $this->extractYamlConfig($canonicalRoot, $nodes, $addNode, $addEdge, $addIncomplete);
        }

        // 8. Declared env var keys from `.env` template ONLY (keys only, NEVER values or .env.local!).
        $this->annotateEnvVarDeclarations($canonicalRoot, $nodes, $addNode);

        // 9. Translation catalog YAML definitions (`translations/*.yaml`, `*.yml`).
        $translationsCaptured = false;
        if (class_exists(Yaml::class) && is_dir($canonicalRoot.'/translations')) {
            $translationsCaptured = true;
            $this->extractTranslations($canonicalRoot, $addNode, $addIncomplete);
        }

        // 10. Stimulus & UX Synapse controllers (`assets/controllers/**/*_controller.{js,ts}`).
        $stimulusCaptured = $this->extractStimulusControllers($canonicalRoot, $addNode);

        // 11. PHPUnit test coverage topology (`tests/**/*.php` via nikic/php-parser).
        $testsCaptured = false;
        if (class_exists(ParserFactory::class) && is_dir($canonicalRoot.'/tests')) {
            $testsCaptured = true;
            $this->extractTestTopology($canonicalRoot, $nodes, $addNode, $addEdge, $addIncomplete);
        }

        ksort($nodes, SORT_STRING);
        $sortedEdges = array_values($edges);
        usort($sortedEdges, static function (array $left, array $right): int {
            return [$left['from'], $left['kind'], $left['to'], $left['meta']['line'] ?? -1, $left['meta']['position'] ?? -1]
                <=> [$right['from'], $right['kind'], $right['to'], $right['meta']['line'] ?? -1, $right['meta']['position'] ?? -1];
        });
        usort($incompleteFiles, static fn (array $a, array $b): int => [$a['file'], $a['kind']] <=> [$b['file'], $b['kind']]);
        $sortedDynamic = array_values($dynamicEdges);
        usort($sortedDynamic, static fn (array $a, array $b): int => [$a['from'], $a['kind'], $a['file'], $a['line']] <=> [$b['from'], $b['kind'], $b['file'], $b['line']]);

        return [
            'schema_version' => '1',
            'environment' => 'dev',
            'graph_complete' => [] === $incompleteFiles,
            'nodes' => $nodes,
            'edges' => $sortedEdges,
            'incomplete_files' => $incompleteFiles,
            'dynamic_edges' => $sortedDynamic,
            'sources' => [
                'container' => true,
                'router' => $routerCaptured,
                'event_dispatcher' => $eventsCaptured,
                'messenger' => $messengerCaptured,
                'php_ast' => $phpAstCaptured,
                'twig_ast' => $twigAstCaptured,
                'yaml_config' => $yamlCaptured,
                'translations' => $translationsCaptured,
                'stimulus' => $stimulusCaptured,
                'tests_ast' => $testsCaptured,
            ],
        ];
    }

    /**
     * @param array<string, array<string, mixed>>                           $nodes
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     * @param callable(string, string, string): void                        $addIncomplete
     * @param callable(string, string, string, int): void                   $addDynamic
     * @param array<string, true>                                           $knownRoutes
     * @param array<string, true>                                           $knownControllers
     * @param array<string, true>                                           $knownEvents
     * @param array<string, true>                                           $knownMessages
     * @param array<string, string>                                         $interfaceToConcreteClass
     * @param array<string, array<string, mixed>>                           $definitions
     * @param array<string, string>                                         $aliases
     */
    private function extractPhpAst(
        string $root,
        array &$nodes,
        callable $addNode,
        callable $addEdge,
        callable $addIncomplete,
        callable $addDynamic,
        array $knownRoutes,
        array $knownControllers,
        array $knownEvents,
        array $knownMessages,
        array $interfaceToConcreteClass,
        array $definitions,
        array $aliases,
    ): void {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $sourceDirs = $this->phpSourceDirectories($root);
        $files = $this->collectFiles($root, $sourceDirs, '.php');

        /** @var array<string, list<Node\Stmt>> $parsedAsts */
        $parsedAsts = [];
        /** @var array<string, true> $projectClasses */
        $projectClasses = [];
        /** @var array<string, array<string, true>> $projectClassMethods */
        $projectClassMethods = [];
        /** @var array<string, string> $classExtends */
        $classExtends = [];

        // Pass 1: parse, resolve all names to FQCN, and index project classes/methods/inheritance.
        foreach ($files as $relativePath => $absolutePath) {
            $code = file_get_contents($absolutePath);
            if (false === $code) {
                $addIncomplete($relativePath, 'php', 'Unable to read PHP file.');
                continue;
            }
            try {
                $ast = $parser->parse($code);
            } catch (\Throwable $error) {
                $addIncomplete($relativePath, 'php', $error->getMessage());
                continue;
            }
            if (null === $ast) {
                continue;
            }
            $resolver = new NodeTraverser();
            $resolver->addVisitor(new NameResolver());
            $resolvedAst = $resolver->traverse($ast);
            $parsedAsts[$relativePath] = $resolvedAst;

            $indexer = new NodeTraverser();
            $indexer->addVisitor(new class($projectClasses, $projectClassMethods, $classExtends) extends NodeVisitorAbstract {
                /** @var list<?string> */
                private array $classStack = [];

                /**
                 * @param array<string, true>                $projectClasses
                 * @param array<string, array<string, true>> $projectClassMethods
                 * @param array<string, string>              $classExtends
                 */
                public function __construct(
                    private array &$projectClasses,
                    private array &$projectClassMethods,
                    private array &$classExtends,
                ) {
                }

                public function enterNode(Node $node): null
                {
                    if ($node instanceof ClassLike) {
                        $fqcn = $node->namespacedName instanceof Name ? $node->namespacedName->toString() : null;
                        $this->classStack[] = $fqcn;
                        if (null !== $fqcn) {
                            $this->projectClasses[$fqcn] = true;
                            if ($node instanceof Class_ && $node->extends instanceof Name) {
                                $this->classExtends[$fqcn] = $node->extends->toString();
                            }
                        }
                    } elseif ($node instanceof ClassMethod) {
                        $current = $this->classStack[count($this->classStack) - 1] ?? null;
                        if (null !== $current) {
                            $this->projectClassMethods[$current][$node->name->toString()] = true;
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node): null
                {
                    if ($node instanceof ClassLike) {
                        array_pop($this->classStack);
                    }

                    return null;
                }
            });
            $indexer->traverse($resolvedAst);
        }

        // Precompute which project classes inherit AbstractController (even through multi-level base controllers).
        $controllerClasses = $knownControllers;
        foreach (array_keys($projectClasses) as $cls) {
            $cur = $cls;
            $seen = [$cur => true];
            while (isset($classExtends[$cur])) {
                $parent = $classExtends[$cur];
                if (isset(self::CONTROLLER_BASES[$parent]) || isset($controllerClasses[$parent])) {
                    $controllerClasses[$cls] = true;
                    break;
                }
                if (isset($seen[$parent])) {
                    break;
                }
                $seen[$parent] = true;
                $cur = $parent;
            }
        }

        // Pass 2: stack-based typed AST visitor emitting symbols, attributes, traits, typed calls, and framework edges.
        foreach ($parsedAsts as $relativePath => $ast) {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new class(
                $relativePath,
                $addNode,
                $addEdge,
                $addDynamic,
                $knownRoutes,
                $controllerClasses,
                $knownEvents,
                $knownMessages,
                $projectClasses,
                $projectClassMethods,
                $interfaceToConcreteClass,
                $definitions,
                $aliases,
            ) extends NodeVisitorAbstract {
                /** @var list<?string> */
                private array $classStack = [];
                /** @var list<?string> */
                private array $methodStack = [];
                /** @var list<string> */
                private array $routePrefixStack = [];
                /** @var list<array<string, string>> */
                private array $propertyTypesStack = [];
                /** @var list<array<string, true>> */
                private array $readonlyPropsStack = [];
                /** @var list<bool> */
                private array $classReadonlyStack = [];
                /** @var list<array<string, list<array{method: string, line: int}>>> */
                private array $mutatedPropsStack = [];
                /** @var list<array<string, string>> */
                private array $localTypesStack = [];

                /**
                 * @param callable(string, string, string, array<string, mixed>=): void $addNode
                 * @param callable(string, string, string, array<string, mixed>=): void $addEdge
                 * @param callable(string, string, string, int): void                   $addDynamic
                 * @param array<string, true>                                           $knownRoutes
                 * @param array<string, true>                                           $controllerClasses
                 * @param array<string, true>                                           $knownEvents
                 * @param array<string, true>                                           $knownMessages
                 * @param array<string, true>                                           $projectClasses
                 * @param array<string, array<string, true>>                            $projectClassMethods
                 * @param array<string, string>                                         $interfaceToConcreteClass
                 * @param array<string, array<string, mixed>>                           $definitions
                 * @param array<string, string>                                         $aliases
                 */
                public function __construct(
                    private readonly string $file,
                    private $addNode,
                    private $addEdge,
                    private $addDynamic,
                    private readonly array $knownRoutes,
                    private readonly array $controllerClasses,
                    private readonly array $knownEvents,
                    private readonly array $knownMessages,
                    private readonly array $projectClasses,
                    private readonly array $projectClassMethods,
                    private readonly array $interfaceToConcreteClass,
                    private readonly array $definitions,
                    private readonly array $aliases,
                ) {
                }

                public function enterNode(Node $node): null
                {
                    if ($node instanceof ClassLike) {
                        $fqcn = $node->namespacedName instanceof Name ? $node->namespacedName->toString() : null;
                        $this->classStack[] = $fqcn;
                        $this->methodStack[] = null;
                        $propTypes = $this->collectClassPropertyTypes($node);
                        $this->propertyTypesStack[] = $propTypes;
                        $this->readonlyPropsStack[] = $this->collectReadonlyProperties($node);
                        $this->classReadonlyStack[] = $node instanceof Class_ && $node->isReadonly();
                        $this->mutatedPropsStack[] = [];

                        $routePrefix = '';
                        if (null !== $fqcn) {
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
                                $isForm = false;
                                if ($node->extends instanceof Name) {
                                    $parent = $node->extends->toString();
                                    ($this->addNode)('symbol:'.$parent, 'symbol', $parent);
                                    ($this->addEdge)($symId, 'symbol:'.$parent, 'extends');
                                    if (isset(SymfonyGraphBuilder::FORM_BASES[$parent])) {
                                        $isForm = true;
                                    }
                                }
                                foreach ($node->implements as $iface) {
                                    $ifaceName = $iface->toString();
                                    ($this->addNode)('symbol:'.$ifaceName, 'symbol', $ifaceName);
                                    ($this->addEdge)($symId, 'symbol:'.$ifaceName, 'implements');
                                    if (isset(SymfonyGraphBuilder::FORM_BASES[$ifaceName])) {
                                        $isForm = true;
                                    }
                                }
                                if ($isForm) {
                                    $formId = 'form:'.$fqcn;
                                    ($this->addNode)($formId, 'form', $fqcn, ['file' => $this->file]);
                                    ($this->addEdge)($formId, $symId, 'implemented_by');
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

                            $isInvokable = isset($this->projectClassMethods[$fqcn]['__invoke']);
                            if ($isInvokable) {
                                ($this->addNode)('symbol:'.$fqcn.'::__invoke', 'symbol', $fqcn.'::__invoke');
                                ($this->addEdge)($symId, 'symbol:'.$fqcn.'::__invoke', 'invokes');
                            }

                            $routePrefix = $this->inspectClassAttributes($node->attrGroups, $symId, $fqcn, $isInvokable);
                            $this->inspectClassProperties($node, $fqcn);
                        }
                        $this->routePrefixStack[] = $routePrefix;

                        return null;
                    }

                    if ($node instanceof TraitUse) {
                        $currentClass = $this->currentClass();
                        if (null !== $currentClass) {
                            foreach ($node->traits as $trait) {
                                $traitName = $trait->toString();
                                ($this->addNode)('symbol:'.$traitName, 'symbol', $traitName);
                                ($this->addEdge)('symbol:'.$currentClass, 'symbol:'.$traitName, 'uses_trait');
                            }
                        }

                        return null;
                    }

                    if ($node instanceof ClassMethod) {
                        $currentClass = $this->currentClass();
                        $methodName = null !== $currentClass ? $node->name->toString() : null;
                        $this->methodStack[] = $methodName;
                        $locals = [];
                        foreach ($node->params as $param) {
                            if ($param->var instanceof Variable && is_string($param->var->name)) {
                                $type = $this->extractNamedType($param->type);
                                if (null !== $type) {
                                    $locals[$param->var->name] = $type;
                                }
                            }
                            if (null !== $currentClass) {
                                $this->inspectAutowireParamAttributes($param->attrGroups, 'symbol:'.$currentClass);
                            }
                        }
                        $this->localTypesStack[] = $locals;

                        if (null !== $currentClass && null !== $methodName) {
                            $memberName = $currentClass.'::'.$methodName;
                            $memberId = 'symbol:'.$memberName;
                            $visibility = $node->isPublic() ? 'public' : ($node->isProtected() ? 'protected' : 'private');
                            ($this->addNode)($memberId, 'symbol', $memberName, [
                                'symbol_kind' => 'method',
                                'class' => $currentClass,
                                'method' => $methodName,
                                'visibility' => $visibility,
                                'is_static' => $node->isStatic(),
                                'file' => $this->file,
                                'start_line' => $node->getStartLine(),
                                'end_line' => $node->getEndLine(),
                            ]);
                            ($this->addEdge)($memberId, 'symbol:'.$currentClass, 'member_of');
                            $this->inspectMethodAttributes($node->attrGroups, $memberId, $this->currentRoutePrefix());
                        }

                        return null;
                    }

                    if ($node instanceof Assign) {
                        if ($node->var instanceof Variable && is_string($node->var->name)) {
                            if ([] !== $this->localTypesStack && $node->expr instanceof New_ && $node->expr->class instanceof Name) {
                                $this->localTypesStack[count($this->localTypesStack) - 1][$node->var->name] = $node->expr->class->toString();
                            }
                        } else {
                            $this->recordPropertyMutation($node->var, $node->getStartLine());
                        }

                        return null;
                    }

                    if ($node instanceof AssignOp || $node instanceof PreInc || $node instanceof PostInc || $node instanceof PreDec || $node instanceof PostDec) {
                        $this->recordPropertyMutation($node->var, $node->getStartLine());

                        return null;
                    }

                    if ($node instanceof MethodCall && $node->name instanceof Identifier) {
                        $currentClass = $this->currentClass();
                        if (null === $currentClass) {
                            return null;
                        }
                        $currentMethod = $this->currentMethod();
                        $ownerId = null !== $currentMethod
                            ? 'symbol:'.$currentClass.'::'.$currentMethod
                            : 'symbol:'.$currentClass;
                        $method = $node->name->toString();
                        $args = array_values(array_filter($node->args, static fn (mixed $arg): bool => $arg instanceof Arg));
                        $receiverType = $this->resolveReceiverType($node);

                        // 1. Typed PHP method call edge bridged through compiled DI when target is a project/service type.
                        if (null !== $receiverType
                            && $receiverType !== $currentClass
                            && (isset($this->projectClasses[$receiverType]) || isset($this->definitions[$receiverType]) || isset($this->aliases[$receiverType]))) {
                            $targetMember = $receiverType.'::'.$method;
                            ($this->addNode)('symbol:'.$targetMember, 'symbol', $targetMember);
                            ($this->addEdge)($ownerId, 'symbol:'.$targetMember, 'calls', [
                                'file' => $this->file,
                                'line' => $node->getStartLine(),
                            ]);
                            $concreteClass = $this->interfaceToConcreteClass[$receiverType] ?? null;
                            if (null !== $concreteClass && isset($this->projectClassMethods[$concreteClass][$method])) {
                                $concreteMember = $concreteClass.'::'.$method;
                                ($this->addNode)('symbol:'.$concreteMember, 'symbol', $concreteMember);
                                ($this->addEdge)('symbol:'.$targetMember, 'symbol:'.$concreteMember, 'implemented_by');
                            }
                        }

                        if ([] === $args) {
                            return null;
                        }

                        // 2. Typed Twig / Controller render calls.
                        if (isset(SymfonyGraphBuilder::RENDER_METHODS[$method]) && $this->isRenderReceiver($receiverType, $currentClass)) {
                            $template = $this->literalArg($args, 0, 'view');
                            if (null !== $template && '' !== $template) {
                                ($this->addNode)('template:'.$template, 'template', $template);
                                ($this->addEdge)($ownerId, 'template:'.$template, 'renders', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            } elseif ($this->hasArg($args, 0, 'view')) {
                                ($this->addDynamic)($ownerId, 'renders', $this->file, $node->getStartLine());
                            }

                            return null;
                        }

                        // 3. Typed Controller / Router route-generation calls (prevents phantom routes on unrelated generate()).
                        if ($this->isRouteGenerationCall($method, $receiverType, $currentClass)) {
                            $route = $this->literalArg($args, 0, 'route') ?? $this->literalArg($args, 0, 'name');
                            if (null !== $route && '' !== $route) {
                                ($this->addNode)('route:'.$route, 'route', $route);
                                ($this->addEdge)($ownerId, 'route:'.$route, 'references_route', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            } elseif ($this->hasArg($args, 0, 'route') || $this->hasArg($args, 0, 'name')) {
                                ($this->addDynamic)($ownerId, 'references_route', $this->file, $node->getStartLine());
                            }

                            return null;
                        }

                        // 4. Form creation (`$this->createForm(FooType::class)` / `$formFactory->create(FooType::class)`) and `setDefaults(['data_class' => ...])`.
                        if (('createForm' === $method && $receiverType === $currentClass && isset($this->controllerClasses[$currentClass]))
                            || ('create' === $method && null !== $receiverType && isset(SymfonyGraphBuilder::FORM_FACTORY_TYPES[$receiverType]))) {
                            $formType = $this->literalArg($args, 0, 'type');
                            if (null !== $formType && '' !== $formType) {
                                $formId = 'form:'.ltrim($formType, '\\');
                                ($this->addNode)($formId, 'form', ltrim($formType, '\\'));
                                ($this->addEdge)($ownerId, $formId, 'uses_form', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            }
                        } elseif ('setDefaults' === $method && isset($args[0]) && $args[0]->value instanceof Node\Expr\Array_) {
                            foreach ($args[0]->value->items as $item) {
                                if (null !== $item && $item->key instanceof String_ && 'data_class' === $item->key->value) {
                                    $dataClass = $this->exprToLiteral($item->value);
                                    if (null !== $dataClass && '' !== $dataClass) {
                                        $normData = ltrim($dataClass, '\\');
                                        $formId = 'form:'.$currentClass;
                                        ($this->addNode)($formId, 'form', $currentClass, ['data_class' => $normData]);
                                        ($this->addNode)('symbol:'.$normData, 'symbol', $normData);
                                        ($this->addEdge)($formId, 'symbol:'.$normData, 'binds_entity', [
                                            'file' => $this->file,
                                            'line' => $node->getStartLine(),
                                        ]);
                                    }
                                }
                            }
                        }

                        // 4b. TranslatorInterface::trans('key', ..., 'domain').
                        if ('trans' === $method && null !== $receiverType && isset(SymfonyGraphBuilder::TRANSLATOR_TYPES[$receiverType])) {
                            $key = $this->literalArg($args, 0, 'id');
                            if (null !== $key && '' !== $key) {
                                $domain = $this->literalArg($args, 2, 'domain') ?? 'messages';
                                $trId = 'translation:'.$domain.':'.$key;
                                ($this->addNode)($trId, 'translation', $domain.':'.$key, ['domain' => $domain, 'key' => $key]);
                                ($this->addEdge)($ownerId, $trId, 'uses_translation', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            }
                        }

                        // 5. Typed Event Dispatcher / Message Bus dispatch calls (including variable-held objects).
                        if ('dispatch' === $method) {
                            $eventName = $this->literalArg($args, 1, 'eventName');
                            if (null !== $eventName && '' !== $eventName) {
                                ($this->addNode)('event:'.$eventName, 'event', $eventName);
                                ($this->addEdge)($ownerId, 'event:'.$eventName, 'dispatches_event', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);

                                return null;
                            }
                            $payloadType = $this->extractDispatchedObjectType($args[0]->value);
                            if (null === $payloadType) {
                                if ($this->isEventDispatcherType($receiverType)) {
                                    ($this->addDynamic)($ownerId, 'dispatches_event', $this->file, $node->getStartLine());
                                } elseif ($this->isMessageBusType($receiverType)) {
                                    ($this->addDynamic)($ownerId, 'dispatches_message', $this->file, $node->getStartLine());
                                }

                                return null;
                            }
                            if ($this->isMessageBusType($receiverType) || isset($this->knownMessages[$payloadType])) {
                                ($this->addNode)('message:'.$payloadType, 'message', $payloadType);
                                ($this->addEdge)($ownerId, 'message:'.$payloadType, 'dispatches_message', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            } elseif ($this->isEventDispatcherType($receiverType) || isset($this->knownEvents[$payloadType])) {
                                ($this->addNode)('event:'.$payloadType, 'event', $payloadType);
                                ($this->addEdge)($ownerId, 'event:'.$payloadType, 'dispatches_event', [
                                    'file' => $this->file,
                                    'line' => $node->getStartLine(),
                                ]);
                            }
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node): null
                {
                    if ($node instanceof ClassMethod) {
                        array_pop($this->methodStack);
                        array_pop($this->localTypesStack);
                    } elseif ($node instanceof ClassLike) {
                        $closingClass = array_pop($this->classStack);
                        array_pop($this->methodStack);
                        array_pop($this->routePrefixStack);
                        array_pop($this->propertyTypesStack);
                        array_pop($this->readonlyPropsStack);
                        array_pop($this->classReadonlyStack);
                        $mutated = array_pop($this->mutatedPropsStack) ?? [];
                        if (null !== $closingClass && [] !== $mutated) {
                            ksort($mutated, SORT_STRING);
                            ($this->addNode)('symbol:'.$closingClass, 'symbol', $closingClass, [
                                'mutated_properties' => $mutated,
                            ]);
                        }
                    }

                    return null;
                }

                /** @return array<string, true> */
                private function collectReadonlyProperties(ClassLike $class): array
                {
                    $ro = [];
                    foreach ($class->stmts as $stmt) {
                        if ($stmt instanceof Property && $stmt->isReadonly()) {
                            foreach ($stmt->props as $prop) {
                                $ro[$prop->name->toString()] = true;
                            }
                        } elseif ($stmt instanceof ClassMethod && '__construct' === strtolower($stmt->name->toString())) {
                            foreach ($stmt->params as $param) {
                                if (0 !== ($param->flags & Class_::MODIFIER_READONLY) && $param->var instanceof Variable && is_string($param->var->name)) {
                                    $ro[$param->var->name] = true;
                                }
                            }
                        }
                    }

                    return $ro;
                }

                private function recordPropertyMutation(Node\Expr $target, int $line): void
                {
                    $currentMethod = $this->currentMethod();
                    if (null === $currentMethod || '__construct' === strtolower($currentMethod)) {
                        return;
                    }
                    if ([] === $this->classReadonlyStack || true === $this->classReadonlyStack[count($this->classReadonlyStack) - 1]) {
                        return;
                    }
                    while ($target instanceof ArrayDimFetch) {
                        $target = $target->var;
                    }
                    if (!$target instanceof PropertyFetch
                        || !$target->var instanceof Variable
                        || 'this' !== $target->var->name
                        || !$target->name instanceof Identifier) {
                        return;
                    }
                    $propName = $target->name->toString();
                    $ro = $this->readonlyPropsStack[count($this->readonlyPropsStack) - 1] ?? [];
                    if (isset($ro[$propName])) {
                        return;
                    }
                    $idx = count($this->mutatedPropsStack) - 1;
                    $this->mutatedPropsStack[$idx][$propName][] = ['method' => $currentMethod, 'line' => $line];
                }

                private function currentClass(): ?string
                {
                    return [] === $this->classStack ? null : $this->classStack[count($this->classStack) - 1];
                }

                private function currentMethod(): ?string
                {
                    return [] === $this->methodStack ? null : $this->methodStack[count($this->methodStack) - 1];
                }

                private function currentRoutePrefix(): string
                {
                    return [] === $this->routePrefixStack ? '' : $this->routePrefixStack[count($this->routePrefixStack) - 1];
                }

                /** @return array<string, string> */
                private function collectClassPropertyTypes(ClassLike $class): array
                {
                    $types = [];
                    foreach ($class->stmts as $stmt) {
                        if ($stmt instanceof Property) {
                            $type = $this->extractNamedType($stmt->type);
                            if (null !== $type) {
                                foreach ($stmt->props as $prop) {
                                    $types[$prop->name->toString()] = $type;
                                }
                            }
                        } elseif ($stmt instanceof ClassMethod && '__construct' === strtolower($stmt->name->toString())) {
                            foreach ($stmt->params as $param) {
                                if (0 !== $param->flags && $param->var instanceof Variable && is_string($param->var->name)) {
                                    $type = $this->extractNamedType($param->type);
                                    if (null !== $type) {
                                        $types[$param->var->name] = $type;
                                    }
                                }
                            }
                        }
                    }

                    return $types;
                }

                private function extractNamedType(?Node $type): ?string
                {
                    if ($type instanceof NullableType) {
                        $type = $type->type;
                    }
                    if ($type instanceof Name) {
                        return ltrim($type->toString(), '\\');
                    }

                    return null;
                }

                private function resolveReceiverType(MethodCall $call): ?string
                {
                    if ($call->var instanceof Variable && is_string($call->var->name)) {
                        if ('this' === $call->var->name) {
                            return $this->currentClass();
                        }
                        $locals = [] === $this->localTypesStack ? [] : $this->localTypesStack[count($this->localTypesStack) - 1];

                        return $locals[$call->var->name] ?? null;
                    }
                    if ($call->var instanceof PropertyFetch
                        && $call->var->var instanceof Variable
                        && 'this' === $call->var->var->name
                        && $call->var->name instanceof Identifier) {
                        $props = [] === $this->propertyTypesStack ? [] : $this->propertyTypesStack[count($this->propertyTypesStack) - 1];

                        return $props[$call->var->name->toString()] ?? null;
                    }

                    return null;
                }

                private function extractDispatchedObjectType(Node\Expr $expr): ?string
                {
                    if ($expr instanceof New_ && $expr->class instanceof Name) {
                        return ltrim($expr->class->toString(), '\\');
                    }
                    if ($expr instanceof Variable && is_string($expr->name)) {
                        $locals = [] === $this->localTypesStack ? [] : $this->localTypesStack[count($this->localTypesStack) - 1];

                        return $locals[$expr->name] ?? null;
                    }

                    return null;
                }

                private function isRenderReceiver(?string $receiverType, string $currentClass): bool
                {
                    if (null === $receiverType) {
                        return false;
                    }
                    if (isset(SymfonyGraphBuilder::TWIG_TYPES[$receiverType])) {
                        return true;
                    }
                    $concrete = $this->interfaceToConcreteClass[$receiverType] ?? $receiverType;
                    if (isset(SymfonyGraphBuilder::TWIG_TYPES[$concrete])) {
                        return true;
                    }

                    return $receiverType === $currentClass && isset($this->controllerClasses[$currentClass]);
                }

                private function isRouteGenerationCall(string $method, ?string $receiverType, string $currentClass): bool
                {
                    if (isset(SymfonyGraphBuilder::CONTROLLER_ROUTE_METHODS[$method])) {
                        if ($receiverType === $currentClass && isset($this->controllerClasses[$currentClass])) {
                            return true;
                        }

                        return null !== $receiverType && isset($this->controllerClasses[$receiverType]);
                    }
                    if ('generate' === $method && null !== $receiverType) {
                        $concrete = $this->interfaceToConcreteClass[$receiverType] ?? $receiverType;

                        return isset(SymfonyGraphBuilder::ROUTER_TYPES[$receiverType])
                            || isset(SymfonyGraphBuilder::ROUTER_TYPES[$concrete]);
                    }

                    return false;
                }

                private function isEventDispatcherType(?string $receiverType): bool
                {
                    if (null === $receiverType) {
                        return false;
                    }
                    $concrete = $this->interfaceToConcreteClass[$receiverType] ?? $receiverType;

                    return isset(SymfonyGraphBuilder::EVENT_DISPATCHER_TYPES[$receiverType])
                        || isset(SymfonyGraphBuilder::EVENT_DISPATCHER_TYPES[$concrete]);
                }

                private function isMessageBusType(?string $receiverType): bool
                {
                    if (null === $receiverType) {
                        return false;
                    }
                    $concrete = $this->interfaceToConcreteClass[$receiverType] ?? $receiverType;

                    return isset(SymfonyGraphBuilder::MESSAGE_BUS_TYPES[$receiverType])
                        || isset(SymfonyGraphBuilder::MESSAGE_BUS_TYPES[$concrete]);
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectClassAttributes(array $groups, string $ownerId, string $fqcn, bool $isInvokable): string
                {
                    $routePrefix = '';
                    $entityKind = null;
                    $entityRepo = null;
                    $entityTable = null;

                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $attrName = ltrim($attr->name->toString(), '\\');
                            ($this->addNode)('attribute:'.$attrName, 'attribute', $attrName);
                            ($this->addEdge)($ownerId, 'attribute:'.$attrName, 'has_attribute', [
                                'file' => $this->file,
                                'line' => $attr->getStartLine(),
                            ]);

                            $args = $attr->args;
                            if (isset(SymfonyGraphBuilder::ROUTE_ATTRIBUTES[$attrName])) {
                                $routeName = $this->literalArg($args, -1, 'name');
                                if (null !== $routeName && '' !== $routeName) {
                                    if ($isInvokable) {
                                        $targetOwner = 'symbol:'.$fqcn.'::__invoke';
                                        ($this->addNode)('route:'.$routeName, 'route', $routeName);
                                        ($this->addEdge)($targetOwner, 'route:'.$routeName, 'declares_route', [
                                            'file' => $this->file,
                                            'line' => $attr->getStartLine(),
                                        ]);
                                    } else {
                                        $routePrefix = $routeName;
                                    }
                                }
                            } elseif (isset(SymfonyGraphBuilder::TEMPLATE_ATTRIBUTES[$attrName])) {
                                $tpl = $this->literalArg($args, 0, 'template');
                                if (null !== $tpl && '' !== $tpl) {
                                    $targetOwner = $isInvokable ? 'symbol:'.$fqcn.'::__invoke' : $ownerId;
                                    ($this->addNode)('template:'.$tpl, 'template', $tpl);
                                    ($this->addEdge)($targetOwner, 'template:'.$tpl, 'renders', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::COMMAND_ATTRIBUTES[$attrName])) {
                                $cmd = $this->literalArg($args, 0, 'name');
                                if (null !== $cmd && '' !== $cmd) {
                                    ($this->addNode)('command:'.$cmd, 'command', $cmd);
                                    ($this->addEdge)('command:'.$cmd, $ownerId, 'handled_by', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::ORM_ENTITY_ATTRIBUTES[$attrName])) {
                                $entityKind = SymfonyGraphBuilder::ORM_ENTITY_ATTRIBUTES[$attrName];
                                $repo = $this->literalArg($args, 0, 'repositoryClass');
                                if (null !== $repo && '' !== $repo) {
                                    $entityRepo = ltrim($repo, '\\');
                                }
                            } elseif (isset(SymfonyGraphBuilder::ORM_TABLE_ATTRIBUTES[$attrName])) {
                                $tbl = $this->literalArg($args, 0, 'name');
                                if (null !== $tbl && '' !== $tbl) {
                                    $entityTable = $tbl;
                                }
                            } elseif (isset(SymfonyGraphBuilder::SECURITY_ATTRIBUTES[$attrName])) {
                                $perm = $this->literalArg($args, 0, 'attribute');
                                if (null !== $perm && '' !== $perm) {
                                    ($this->addNode)('permission:'.$perm, 'permission', $perm);
                                    ($this->addEdge)($ownerId, 'permission:'.$perm, 'requires_permission', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::COMPONENT_ATTRIBUTES[$attrName])) {
                                $isLive = SymfonyGraphBuilder::COMPONENT_ATTRIBUTES[$attrName];
                                $short = false !== ($pos = strrpos($fqcn, '\\')) ? substr($fqcn, $pos + 1) : $fqcn;
                                $compName = $this->literalArg($args, 0, 'name') ?? $short;
                                $compId = 'component:'.$compName;
                                ($this->addNode)($compId, 'component', $compName, [
                                    'live' => $isLive,
                                    'class' => $fqcn,
                                    'file' => $this->file,
                                ]);
                                ($this->addEdge)($compId, $ownerId, 'implemented_by');
                                $tpl = $this->literalArg($args, 1, 'template');
                                if (null !== $tpl && '' !== $tpl) {
                                    ($this->addNode)('template:'.$tpl, 'template', $tpl);
                                    ($this->addEdge)($compId, 'template:'.$tpl, 'renders', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            }
                        }
                    }

                    if (null !== $entityKind) {
                        $entityId = 'entity:'.$fqcn;
                        $fields = ['orm_kind' => $entityKind, 'file' => $this->file];
                        if (null !== $entityTable) {
                            $fields['table'] = $entityTable;
                        }
                        if (null !== $entityRepo) {
                            $fields['repository'] = $entityRepo;
                        }
                        ($this->addNode)($entityId, 'entity', $fqcn, $fields);
                        ($this->addEdge)($entityId, $ownerId, 'implemented_by');
                        if (null !== $entityRepo) {
                            ($this->addNode)('symbol:'.$entityRepo, 'symbol', $entityRepo);
                            ($this->addEdge)($entityId, 'symbol:'.$entityRepo, 'managed_by');
                        }
                    }

                    return $routePrefix;
                }

                private function inspectClassProperties(ClassLike $node, string $fqcn): void
                {
                    foreach ($node->stmts as $stmt) {
                        if (!$stmt instanceof Property) {
                            continue;
                        }
                        $propName = isset($stmt->props[0]) ? $stmt->props[0]->name->toString() : null;
                        $propType = $this->extractNamedType($stmt->type);
                        $this->inspectAutowireParamAttributes($stmt->attrGroups, 'symbol:'.$fqcn);

                        foreach ($stmt->attrGroups as $group) {
                            foreach ($group->attrs as $attr) {
                                $attrName = ltrim($attr->name->toString(), '\\');
                                if (!isset(SymfonyGraphBuilder::ORM_RELATION_ATTRIBUTES[$attrName])) {
                                    continue;
                                }
                                $relation = SymfonyGraphBuilder::ORM_RELATION_ATTRIBUTES[$attrName];
                                $target = $this->literalArg($attr->args, 0, 'targetEntity') ?? $propType;
                                if (null === $target || '' === $target) {
                                    continue;
                                }
                                $normTarget = ltrim($target, '\\');
                                $fromEntity = 'entity:'.$fqcn;
                                $toEntity = 'entity:'.$normTarget;
                                ($this->addNode)($fromEntity, 'entity', $fqcn, ['file' => $this->file]);
                                ($this->addNode)($toEntity, 'entity', $normTarget);
                                $meta = [
                                    'relation' => $relation,
                                    'file' => $this->file,
                                    'line' => $attr->getStartLine(),
                                ];
                                if (null !== $propName) {
                                    $meta['property'] = $propName;
                                }
                                $mappedBy = $this->literalArg($attr->args, -1, 'mappedBy');
                                if (null !== $mappedBy && '' !== $mappedBy) {
                                    $meta['mapped_by'] = $mappedBy;
                                }
                                $inversedBy = $this->literalArg($attr->args, -1, 'inversedBy');
                                if (null !== $inversedBy && '' !== $inversedBy) {
                                    $meta['inversed_by'] = $inversedBy;
                                }
                                ($this->addEdge)($fromEntity, $toEntity, 'relates_to', $meta);
                            }
                        }
                    }
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectAutowireParamAttributes(array $groups, string $ownerId): void
                {
                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $attrName = ltrim($attr->name->toString(), '\\');
                            if (!isset(SymfonyGraphBuilder::AUTOWIRE_ATTRIBUTES[$attrName])) {
                                continue;
                            }
                            $param = $this->literalArg($attr->args, -1, 'param');
                            if (null !== $param && '' !== $param) {
                                $paramName = trim($param, '%');
                                ($this->addNode)('parameter:'.$paramName, 'parameter', $paramName);
                                ($this->addEdge)($ownerId, 'parameter:'.$paramName, 'uses_parameter', [
                                    'file' => $this->file,
                                    'line' => $attr->getStartLine(),
                                ]);
                            }
                            $env = $this->literalArg($attr->args, -1, 'env');
                            if (null !== $env && '' !== $env) {
                                $envName = trim($env);
                                ($this->addNode)('env_var:'.$envName, 'env_var', $envName);
                                ($this->addEdge)($ownerId, 'env_var:'.$envName, 'uses_env_var', [
                                    'file' => $this->file,
                                    'line' => $attr->getStartLine(),
                                ]);
                            }
                        }
                    }
                }

                /** @param list<AttributeGroup> $groups */
                private function inspectMethodAttributes(array $groups, string $ownerId, string $routePrefix): void
                {
                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $attrName = ltrim($attr->name->toString(), '\\');
                            ($this->addNode)('attribute:'.$attrName, 'attribute', $attrName);
                            ($this->addEdge)($ownerId, 'attribute:'.$attrName, 'has_attribute', [
                                'file' => $this->file,
                                'line' => $attr->getStartLine(),
                            ]);

                            $args = $attr->args;
                            if (isset(SymfonyGraphBuilder::ROUTE_ATTRIBUTES[$attrName])) {
                                $routeName = $this->literalArg($args, -1, 'name');
                                if (null !== $routeName && '' !== $routeName) {
                                    $fullRoute = $routePrefix.$routeName;
                                    ($this->addNode)('route:'.$fullRoute, 'route', $fullRoute);
                                    ($this->addEdge)($ownerId, 'route:'.$fullRoute, 'declares_route', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::TEMPLATE_ATTRIBUTES[$attrName])) {
                                $tpl = $this->literalArg($args, 0, 'template');
                                if (null !== $tpl && '' !== $tpl) {
                                    ($this->addNode)('template:'.$tpl, 'template', $tpl);
                                    ($this->addEdge)($ownerId, 'template:'.$tpl, 'renders', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            } elseif (isset(SymfonyGraphBuilder::SECURITY_ATTRIBUTES[$attrName])) {
                                $perm = $this->literalArg($args, 0, 'attribute');
                                if (null !== $perm && '' !== $perm) {
                                    ($this->addNode)('permission:'.$perm, 'permission', $perm);
                                    ($this->addEdge)($ownerId, 'permission:'.$perm, 'requires_permission', [
                                        'file' => $this->file,
                                        'line' => $attr->getStartLine(),
                                    ]);
                                }
                            }
                        }
                    }
                }

                /** @param list<Arg> $args */
                private function hasArg(array $args, int $positionalIndex, string $named): bool
                {
                    foreach ($args as $arg) {
                        if ($arg->name instanceof Identifier && $arg->name->toString() === $named) {
                            return true;
                        }
                    }

                    return $positionalIndex >= 0 && isset($args[$positionalIndex]) && null === $args[$positionalIndex]->name;
                }

                /** @param list<Arg> $args */
                private function literalArg(array $args, int $positionalIndex, string $named): ?string
                {
                    foreach ($args as $arg) {
                        if ($arg->name instanceof Identifier && $arg->name->toString() === $named) {
                            return $this->exprToLiteral($arg->value);
                        }
                    }
                    if ($positionalIndex >= 0 && isset($args[$positionalIndex]) && null === $args[$positionalIndex]->name) {
                        return $this->exprToLiteral($args[$positionalIndex]->value);
                    }

                    return null;
                }

                private function exprToLiteral(Node\Expr $expr): ?string
                {
                    if ($expr instanceof String_) {
                        return $expr->value;
                    }
                    if ($expr instanceof ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier) {
                        $cls = ltrim($expr->class->toString(), '\\');
                        $const = $expr->name->toString();

                        return 'class' === strtolower($const) ? $cls : $cls.'::'.$const;
                    }

                    return null;
                }
            });
            $traverser->traverse($ast);
        }

        // Bridge invokable route targets: if a route handled_by points to `symbol:FooController` and `symbol:FooController::__invoke` exists,
        // `symbol:FooController --invokes--> symbol:FooController::__invoke` was already added above, ensuring uninterrupted traversal.
        unset($nodes);
    }

    /**
     * @param array<string, mixed>|null $twigDebug
     *
     * @return list<array{prefix: string, dir: string}>
     */
    private function twigLoaderRoots(string $root, ?array $twigDebug): array
    {
        $roots = [];
        if (is_array($twigDebug) && is_array($twigDebug['loader_paths'] ?? null)) {
            foreach ($twigDebug['loader_paths'] as $namespace => $paths) {
                if (!is_string($namespace) || str_starts_with($namespace, '@!') || !is_array($paths)) {
                    continue;
                }
                $prefix = '(None)' === $namespace ? '' : $namespace.'/';
                foreach ($paths as $dir) {
                    if (!is_string($dir) || '' === $dir) {
                        continue;
                    }
                    $norm = trim(str_replace('\\', '/', $dir), '/');
                    while (str_starts_with($norm, './')) {
                        $norm = substr($norm, 2);
                    }
                    if ('' === $norm || str_starts_with($norm, 'vendor/') || 'vendor' === $norm || str_contains($norm, '..')) {
                        continue;
                    }
                    if (is_dir($root.'/'.$norm) && !is_link($root.'/'.$norm)) {
                        $roots[$prefix.'|'.$norm] = ['prefix' => $prefix, 'dir' => $norm];
                    }
                }
            }
        }
        if ([] === $roots && is_dir($root.'/templates') && !is_link($root.'/templates')) {
            $roots['|templates'] = ['prefix' => '', 'dir' => 'templates'];
        }
        ksort($roots, SORT_STRING);

        return array_values($roots);
    }

    /**
     * @param list<array{prefix: string, dir: string}>                      $twigRoots
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     * @param callable(string, string, string): void                        $addIncomplete
     * @param callable(string, string, string, int): void                   $addDynamic
     */
    private function extractTwigAst(
        string $root,
        array $twigRoots,
        callable $addNode,
        callable $addEdge,
        callable $addIncomplete,
        callable $addDynamic,
    ): void {
        /** @var list<array{template: string, line: int}> $collectedFormThemes */
        $collectedFormThemes = [];

        $twig = new TwigEnvironment(new ArrayLoader([]));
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

        $twig->addTokenParser($makeBlockTag('trans'));
        $twig->addTokenParser($makeBlockTag('stopwatch'));
        $twig->addTokenParser(new class($collectedFormThemes) extends AbstractTokenParser {
            /** @param list<array{template: string, line: int}> $collected */
            public function __construct(private array &$collected)
            {
            }

            public function parse(Token $token): TwigNode
            {
                $stream = $this->parser->getStream();
                $line = $token->getLine();
                while (!$stream->test(Token::BLOCK_END_TYPE)) {
                    $tok = $stream->next();
                    if ($tok->test(Token::STRING_TYPE)) {
                        $val = $tok->getValue();
                        if (is_string($val) && '' !== $val) {
                            $this->collected[] = ['template' => $val, 'line' => $line];
                        }
                    }
                }
                $stream->expect(Token::BLOCK_END_TYPE);

                return new TwigNode();
            }

            public function getTag(): string
            {
                return 'form_theme';
            }
        });
        $twig->addTokenParser(new class extends AbstractTokenParser {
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
                return 'trans_default_domain';
            }
        });

        foreach ($twigRoots as $entry) {
            $prefix = $entry['prefix'];
            $dir = $entry['dir'];
            $files = $this->collectFiles($root, [$dir], '.twig');
            foreach ($files as $relativePath => $absolutePath) {
                $dirPrefix = $dir.'/';
                $inner = str_starts_with($relativePath, $dirPrefix)
                    ? substr($relativePath, strlen($dirPrefix))
                    : $relativePath;
                $logicalName = $prefix.$inner;
                $templateId = 'template:'.$logicalName;
                $code = file_get_contents($absolutePath);
                if (false === $code) {
                    $addIncomplete($relativePath, 'twig', 'Unable to read Twig template.');
                    continue;
                }

                $collectedFormThemes = [];
                try {
                    $ast = $twig->parse($twig->tokenize(new TwigSource($code, $logicalName, $relativePath)));
                } catch (TwigError $error) {
                    $addIncomplete($relativePath, 'twig', $error->getMessage());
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

                foreach ($collectedFormThemes as $theme) {
                    $addNode('template:'.$theme['template'], 'template', $theme['template']);
                    $addEdge($templateId, 'template:'.$theme['template'], 'uses_form_theme', [
                        'file' => $relativePath,
                        'line' => $theme['line'],
                    ]);
                }

                if ($ast->hasNode('traits')) {
                    foreach ($ast->getNode('traits') as $traitNode) {
                        if ($traitNode instanceof TwigNode && $traitNode->hasNode('template')) {
                            $extracted = $this->extractTwigStrings($traitNode->getNode('template'));
                            foreach ($extracted['literals'] as $target) {
                                $addNode('template:'.$target, 'template', $target);
                                $addEdge($templateId, 'template:'.$target, 'uses_template', [
                                    'file' => $relativePath,
                                    'line' => $traitNode->getTemplateLine(),
                                ]);
                            }
                            if ($extracted['dynamic']) {
                                $addDynamic($templateId, 'uses_template', $relativePath, $traitNode->getTemplateLine());
                            }
                        }
                    }
                }

                $extractStrings = fn (TwigNode $expr): array => $this->extractTwigStrings($expr);
                $cspLines = [];
                $walk = function (TwigNode $node) use (&$walk, &$cspLines, $templateId, $relativePath, $addNode, $addEdge, $addDynamic, $extractStrings): void {
                    if ($node instanceof ModuleNode && $node->hasNode('parent')) {
                        $extracted = $extractStrings($node->getNode('parent'));
                        foreach ($extracted['literals'] as $parentName) {
                            $addNode('template:'.$parentName, 'template', $parentName);
                            $addEdge($templateId, 'template:'.$parentName, 'extends', [
                                'file' => $relativePath,
                                'line' => $node->getTemplateLine(),
                            ]);
                        }
                        if ($extracted['dynamic']) {
                            $addDynamic($templateId, 'extends', $relativePath, $node->getTemplateLine());
                        }
                    } elseif ($node instanceof EmbedNode && $node->hasAttribute('name') && is_string($node->getAttribute('name'))) {
                        $target = $node->getAttribute('name');
                        $addNode('template:'.$target, 'template', $target);
                        $addEdge($templateId, 'template:'.$target, 'embeds', [
                            'file' => $relativePath,
                            'line' => $node->getTemplateLine(),
                        ]);
                    } elseif ($node instanceof IncludeNode && $node->hasNode('expr')) {
                        $extracted = $extractStrings($node->getNode('expr'));
                        foreach ($extracted['literals'] as $target) {
                            $addNode('template:'.$target, 'template', $target);
                            $addEdge($templateId, 'template:'.$target, 'includes', [
                                'file' => $relativePath,
                                'line' => $node->getTemplateLine(),
                            ]);
                        }
                        if ($extracted['dynamic']) {
                            $addDynamic($templateId, 'includes', $relativePath, $node->getTemplateLine());
                        }
                    } elseif ($node instanceof ImportNode && $node->hasNode('expr')) {
                        $extracted = $extractStrings($node->getNode('expr'));
                        foreach ($extracted['literals'] as $target) {
                            $addNode('template:'.$target, 'template', $target);
                            $addEdge($templateId, 'template:'.$target, 'imports', [
                                'file' => $relativePath,
                                'line' => $node->getTemplateLine(),
                            ]);
                        }
                        if ($extracted['dynamic']) {
                            $addDynamic($templateId, 'imports', $relativePath, $node->getTemplateLine());
                        }
                    } elseif ($node instanceof FunctionExpression) {
                        $fnName = $node->getAttribute('name');
                        if (is_string($fnName) && in_array($fnName, ['path', 'url', 'include', 'source', 'component', 'stimulus_controller', 'trans'], true) && $node->hasNode('arguments')) {
                            $targetArg = null;
                            foreach ($node->getNode('arguments') as $argKey => $argNode) {
                                if (('path' === $fnName || 'url' === $fnName || 'component' === $fnName) && 'name' === $argKey) {
                                    $targetArg = $argNode;
                                    break;
                                }
                                if (null === $targetArg) {
                                    $targetArg = $argNode;
                                }
                            }
                            if ($targetArg instanceof TwigNode) {
                                $extracted = $extractStrings($targetArg);
                                $isRoute = 'path' === $fnName || 'url' === $fnName;
                                $isComponent = 'component' === $fnName;
                                $isStimulus = 'stimulus_controller' === $fnName;
                                $isTrans = 'trans' === $fnName;
                                foreach ($extracted['literals'] as $val) {
                                    if ($isRoute) {
                                        $addNode('route:'.$val, 'route', $val);
                                        $addEdge($templateId, 'route:'.$val, 'references_route', [
                                            'file' => $relativePath,
                                            'line' => $node->getTemplateLine(),
                                        ]);
                                    } elseif ($isComponent) {
                                        $addNode('component:'.$val, 'component', $val);
                                        $addEdge($templateId, 'component:'.$val, 'uses_component', [
                                            'file' => $relativePath,
                                            'line' => $node->getTemplateLine(),
                                        ]);
                                    } elseif ($isStimulus) {
                                        $ctrlName = $this->normalizeStimulusName($val);
                                        $addNode('stimulus:'.$ctrlName, 'stimulus', $ctrlName);
                                        $addEdge($templateId, 'stimulus:'.$ctrlName, 'uses_stimulus', [
                                            'file' => $relativePath,
                                            'line' => $node->getTemplateLine(),
                                        ]);
                                    } elseif ($isTrans) {
                                        $trId = 'translation:messages:'.$val;
                                        $addNode($trId, 'translation', 'messages:'.$val, ['domain' => 'messages', 'key' => $val]);
                                        $addEdge($templateId, $trId, 'uses_translation', [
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
                                if ($extracted['dynamic'] && !$isStimulus && !$isTrans) {
                                    $edgeKind = $isRoute ? 'references_route' : ($isComponent ? 'uses_component' : 'includes');
                                    $addDynamic($templateId, $edgeKind, $relativePath, $node->getTemplateLine());
                                }
                            }
                        }
                    } elseif ($node instanceof FilterExpression) {
                        $filterName = $node->hasAttribute('name') ? (string) $node->getAttribute('name') : '';
                        if ('' === $filterName && $node->hasNode('filter')) {
                            $f = $node->getNode('filter');
                            if ($f instanceof ConstantExpression && is_string($f->getAttribute('value'))) {
                                $filterName = $f->getAttribute('value');
                            }
                        }
                        if ('trans' === $filterName && $node->hasNode('node')) {
                            $targetExpr = $node->getNode('node');
                            if ($targetExpr instanceof ConstantExpression && is_string($targetExpr->getAttribute('value')) && '' !== $targetExpr->getAttribute('value')) {
                                $key = $targetExpr->getAttribute('value');
                                $domain = 'messages';
                                if ($node->hasNode('arguments')) {
                                    $argIdx = 0;
                                    foreach ($node->getNode('arguments') as $argKey => $argNode) {
                                        if (('domain' === $argKey || 1 === $argIdx) && $argNode instanceof ConstantExpression && is_string($argNode->getAttribute('value')) && '' !== $argNode->getAttribute('value')) {
                                            $domain = $argNode->getAttribute('value');
                                            break;
                                        }
                                        ++$argIdx;
                                    }
                                }
                                $trId = 'translation:'.$domain.':'.$key;
                                $addNode($trId, 'translation', $domain.':'.$key, ['domain' => $domain, 'key' => $key]);
                                $addEdge($templateId, $trId, 'uses_translation', [
                                    'file' => $relativePath,
                                    'line' => $node->getTemplateLine(),
                                ]);
                            }
                        }
                    } elseif ($node instanceof TextNode) {
                        $text = (string) $node->getAttribute('data');
                        $baseLine = $node->getTemplateLine();
                        foreach ($this->extractHtmlDataControllers($text) as $ctrl) {
                            $ctrlName = $this->normalizeStimulusName($ctrl);
                            $addNode('stimulus:'.$ctrlName, 'stimulus', $ctrlName);
                            $addEdge($templateId, 'stimulus:'.$ctrlName, 'uses_stimulus', [
                                'file' => $relativePath,
                                'line' => $baseLine,
                            ]);
                        }
                        $styleLines = $this->detectInlineStyleLines($text, $baseLine);
                        if ([] !== $styleLines) {
                            $cspLines = array_merge($cspLines, $styleLines);
                        }
                    }

                    foreach ($node as $child) {
                        if ($child instanceof TwigNode) {
                            $walk($child);
                        }
                    }
                };
                $walk($ast);
                if ([] !== $cspLines) {
                    $cspLines = array_values(array_unique($cspLines));
                    sort($cspLines);
                    $addNode($templateId, 'template', $logicalName, ['csp_inline_styles' => $cspLines]);
                }
            }
        }
    }

    /**
     * Recursively extract static string targets from Twig AST expressions
     * (constants, ternaries, arrays) and report whether any branch is dynamic.
     *
     * @return array{literals: list<string>, dynamic: bool}
     */
    private function extractTwigStrings(TwigNode $expr): array
    {
        if ($expr instanceof ConstantExpression) {
            $val = $expr->getAttribute('value');

            return is_string($val) && '' !== $val
                ? ['literals' => [$val], 'dynamic' => false]
                : ['literals' => [], 'dynamic' => false];
        }
        if ($expr instanceof ConditionalTernary) {
            $literals = [];
            $dynamic = false;
            foreach (['left', 'right', 'expr2', 'expr3'] as $branch) {
                if ($expr->hasNode($branch)) {
                    $sub = $this->extractTwigStrings($expr->getNode($branch));
                    $literals = array_merge($literals, $sub['literals']);
                    $dynamic = $dynamic || $sub['dynamic'];
                }
            }

            return ['literals' => array_values(array_unique($literals)), 'dynamic' => $dynamic];
        }
        if ($expr instanceof ArrayExpression) {
            $literals = [];
            $dynamic = false;
            foreach ($expr->getKeyValuePairs() as $pair) {
                if (isset($pair['value']) && $pair['value'] instanceof TwigNode) {
                    $sub = $this->extractTwigStrings($pair['value']);
                    $literals = array_merge($literals, $sub['literals']);
                    $dynamic = $dynamic || $sub['dynamic'];
                }
            }

            return ['literals' => array_values(array_unique($literals)), 'dynamic' => $dynamic];
        }

        return ['literals' => [], 'dynamic' => true];
    }

    /**
     * Extract structured YAML configuration nodes, parameter definitions, and
     * config provenance edges using Symfony's YAML parser (no regex; skips config/secrets/).
     *
     * @param array<string, array<string, mixed>>                           $nodes
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     * @param callable(string, string, string): void                        $addIncomplete
     */
    private function extractYamlConfig(string $root, array &$nodes, callable $addNode, callable $addEdge, callable $addIncomplete): void
    {
        $yamlFiles = array_merge(
            $this->collectFiles($root, ['config'], '.yaml'),
            $this->collectFiles($root, ['config'], '.yml'),
        );
        ksort($yamlFiles, SORT_STRING);

        foreach ($yamlFiles as $relativePath => $absolutePath) {
            if (str_starts_with($relativePath, 'config/secrets/')) {
                continue;
            }
            try {
                $parsed = Yaml::parseFile($absolutePath);
            } catch (\Throwable $error) {
                $addIncomplete($relativePath, 'yaml', $error->getMessage());
                continue;
            }
            if (!is_array($parsed)) {
                continue;
            }

            $isRoutesFile = 'config/routes.yaml' === $relativePath
                || 'config/routes.yml' === $relativePath
                || str_starts_with($relativePath, 'config/routes/');

            if ($isRoutesFile) {
                $cfgId = 'config:'.$relativePath.'#routes';
                $routeKeys = array_values(array_filter(array_keys($parsed), static fn (mixed $k): bool => is_string($k) && '' !== $k));
                sort($routeKeys, SORT_STRING);
                $addNode($cfgId, 'config', $relativePath.'#routes', [
                    'file' => $relativePath,
                    'extension' => 'routes',
                    'keys' => $routeKeys,
                ]);
                foreach ($parsed as $key => $value) {
                    if (!is_string($key) || '' === $key || str_starts_with($key, 'when@') || !is_array($value)) {
                        continue;
                    }
                    $routeId = 'route:'.$key;
                    if (isset($nodes[$routeId]) || isset($value['path']) || isset($value['controller'])) {
                        $addNode($routeId, 'route', $key, ['config_file' => $relativePath]);
                        $addEdge($cfgId, $routeId, 'configures', ['file' => $relativePath]);
                    }
                }
                continue;
            }

            foreach ($parsed as $extKey => $extVal) {
                if (!is_string($extKey) || '' === $extKey || !is_array($extVal)) {
                    continue;
                }
                $cfgName = $relativePath.'#'.$extKey;
                $cfgId = 'config:'.$cfgName;
                $subKeys = array_values(array_filter(array_keys($extVal), static fn (mixed $k): bool => is_string($k) && '' !== $k));
                sort($subKeys, SORT_STRING);
                $meta = [
                    'file' => $relativePath,
                    'extension' => $extKey,
                    'keys' => $subKeys,
                ];
                if ('security' === $extKey && is_array($extVal['firewalls'] ?? null)) {
                    $firewalls = array_values(array_filter(array_keys($extVal['firewalls']), 'is_string'));
                    sort($firewalls, SORT_STRING);
                    $meta['firewalls'] = $firewalls;
                }
                $addNode($cfgId, 'config', $cfgName, $meta);

                if ('parameters' === $extKey) {
                    foreach ($extVal as $paramName => $_) {
                        if (!is_string($paramName) || '' === $paramName) {
                            continue;
                        }
                        $paramId = 'parameter:'.$paramName;
                        $addNode($paramId, 'parameter', $paramName, ['config_file' => $relativePath]);
                        $addEdge($cfgId, $paramId, 'defines_parameter', ['file' => $relativePath]);
                    }
                }

                if ('services' === $extKey) {
                    foreach ($extVal as $serviceKey => $_) {
                        if (!is_string($serviceKey) || '' === $serviceKey || str_starts_with($serviceKey, '_') || str_ends_with($serviceKey, '\\')) {
                            continue;
                        }
                        $normService = ltrim($serviceKey, '\\');
                        $serviceId = 'service:'.$normService;
                        if (isset($nodes[$serviceId])) {
                            $addNode($serviceId, 'service', $normService, ['config_file' => $relativePath]);
                            $addEdge($cfgId, $serviceId, 'configures', ['file' => $relativePath]);
                        }
                    }
                }

                if ('framework' === $extKey && is_array($extVal['messenger']['routing'] ?? null)) {
                    foreach ($extVal['messenger']['routing'] as $msgClass => $_) {
                        if (!is_string($msgClass) || '' === $msgClass) {
                            continue;
                        }
                        $normMsg = ltrim($msgClass, '\\');
                        $msgId = 'message:'.$normMsg;
                        $addNode($msgId, 'message', $normMsg, ['config_file' => $relativePath]);
                        $addEdge($cfgId, $msgId, 'configures', ['file' => $relativePath]);
                    }
                }

                if ('framework' === $extKey && is_array($extVal['workflows'] ?? null)) {
                    foreach ($extVal['workflows'] as $wfName => $wfCfg) {
                        if (!is_string($wfName) || '' === $wfName || !is_array($wfCfg)) {
                            continue;
                        }
                        $places = [];
                        if (is_array($wfCfg['places'] ?? null)) {
                            foreach ($wfCfg['places'] as $pk => $pv) {
                                $places[] = is_string($pk) ? $pk : (is_string($pv) ? $pv : '');
                            }
                        }
                        $places = array_values(array_filter($places, static fn (string $v): bool => '' !== $v));
                        $transitions = is_array($wfCfg['transitions'] ?? null)
                            ? array_values(array_filter(array_keys($wfCfg['transitions']), 'is_string'))
                            : [];
                        $supports = array_values(array_filter(
                            array_map(static fn (mixed $v): string => is_string($v) ? ltrim($v, '\\') : '', (array) ($wfCfg['supports'] ?? [])),
                            static fn (string $v): bool => '' !== $v,
                        ));
                        $wfId = 'workflow:'.$wfName;
                        $addNode($wfId, 'workflow', $wfName, [
                            'file' => $relativePath,
                            'workflow_type' => is_string($wfCfg['type'] ?? null) ? $wfCfg['type'] : 'state_machine',
                            'places' => $places,
                            'transitions' => $transitions,
                            'supports' => $supports,
                        ]);
                        $addEdge($cfgId, $wfId, 'configures', ['file' => $relativePath]);
                        foreach ($supports as $supportedClass) {
                            $targetId = isset($nodes['entity:'.$supportedClass]) ? 'entity:'.$supportedClass : 'symbol:'.$supportedClass;
                            $addNode($targetId, str_starts_with($targetId, 'entity:') ? 'entity' : 'symbol', $supportedClass);
                            $addEdge($wfId, $targetId, 'governs_entity', ['file' => $relativePath]);
                        }
                    }
                }

                if ('security' === $extKey) {
                    $this->extractSecurityTopology($relativePath, $cfgId, $extVal, $nodes, $addNode, $addEdge);
                }

                // Collect referenced `%env(...)%` variable names ONLY (never secret values!).
                foreach ($this->extractEnvVarNamesFromYaml($extVal) as $envName) {
                    $envId = 'env_var:'.$envName;
                    $addNode($envId, 'env_var', $envName);
                    $addEdge($cfgId, $envId, 'uses_env_var', ['file' => $relativePath]);
                }
            }
        }
    }

    /**
     * @param array<string, mixed>                                          $security
     * @param array<string, array<string, mixed>>                           $nodes
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     */
    private function extractSecurityTopology(
        string $relativePath,
        string $cfgId,
        array $security,
        array &$nodes,
        callable $addNode,
        callable $addEdge,
    ): void {
        $firewalls = [];
        if (is_array($security['firewalls'] ?? null)) {
            foreach ($security['firewalls'] as $fwName => $fwCfg) {
                if (!is_string($fwName) || '' === $fwName || !is_array($fwCfg)) {
                    continue;
                }
                $pattern = is_string($fwCfg['pattern'] ?? null) ? $fwCfg['pattern'] : null;
                $enabled = !array_key_exists('security', $fwCfg) || false !== $fwCfg['security'];
                $stateless = true === ($fwCfg['stateless'] ?? false);
                $fwId = 'firewall:'.$fwName;
                $addNode($fwId, 'firewall', $fwName, [
                    'file' => $relativePath,
                    'pattern' => $pattern,
                    'security' => $enabled,
                    'stateless' => $stateless,
                ]);
                $addEdge($cfgId, $fwId, 'configures', ['file' => $relativePath]);
                $firewalls[] = ['id' => $fwId, 'pattern' => $pattern, 'security' => $enabled];
            }
        }

        $accessRules = [];
        if (is_array($security['access_control'] ?? null)) {
            foreach ($security['access_control'] as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $roles = array_values(array_filter(array_map('strval', (array) ($rule['roles'] ?? []))));
                $methods = array_values(array_filter(array_map(static fn (mixed $m): string => strtoupper((string) $m), (array) ($rule['methods'] ?? []))));
                $accessRules[] = [
                    'path' => is_string($rule['path'] ?? null) ? $rule['path'] : null,
                    'roles' => $roles,
                    'methods' => $methods,
                ];
            }
        }

        foreach ($nodes as $nodeId => $node) {
            if (($node['kind'] ?? null) !== 'route' || !is_string($node['path'] ?? null)) {
                continue;
            }
            $routePath = $node['path'];
            $routeMethods = is_array($node['methods'] ?? null) ? array_map('strtoupper', $node['methods']) : [];
            foreach ($firewalls as $fw) {
                if ($this->securityPathMatches($fw['pattern'], $routePath)) {
                    $addEdge($nodeId, $fw['id'], 'governed_by_firewall', ['file' => $relativePath]);
                    break;
                }
            }
            foreach ($accessRules as $rule) {
                if (!$this->securityPathMatches($rule['path'], $routePath)) {
                    continue;
                }
                if ([] !== $rule['methods'] && [] !== $routeMethods && [] === array_intersect($rule['methods'], $routeMethods)) {
                    continue;
                }
                $addNode($nodeId, 'route', (string) $node['name'], ['access_control_roles' => $rule['roles']]);
                break;
            }
        }
    }

    private function securityPathMatches(?string $pattern, string $routePath): bool
    {
        if (null === $pattern || '' === $pattern || '^/' === $pattern || '/' === $pattern) {
            return true;
        }
        $clean = ltrim($pattern, '^');
        if (str_starts_with($clean, '/')) {
            // Simple prefix match before any regex metacharacter to avoid running untrusted regexes.
            $prefix = '';
            $len = strlen($clean);
            for ($i = 0; $i < $len; ++$i) {
                $ch = $clean[$i];
                if (str_contains('([*+?{|$\\', $ch)) {
                    break;
                }
                $prefix .= $ch;
            }
            if ('' !== $prefix && str_starts_with($routePath, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function extractEnvVarNamesFromYaml(mixed $value): array
    {
        $names = [];
        $walk = static function (mixed $node) use (&$walk, &$names): void {
            if (is_array($node)) {
                foreach ($node as $v) {
                    $walk($v);
                }

                return;
            }
            if (!is_string($node) || !str_contains($node, '%env(')) {
                return;
            }
            $offset = 0;
            while (false !== ($pos = strpos($node, '%env(', $offset))) {
                $end = strpos($node, ')%', $pos + 5);
                if (false === $end) {
                    break;
                }
                $inner = substr($node, $pos + 5, $end - $pos - 5);
                $parts = explode(':', $inner);
                $candidate = trim((string) end($parts));
                if ('' !== $candidate && ctype_alpha($candidate[0]) && strspn($candidate, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_') === strlen($candidate)) {
                    $names[$candidate] = true;
                }
                $offset = $end + 2;
            }
        };
        $walk($value);
        $list = array_keys($names);
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * Read ONLY declared key names from the non-secret `.env` template (NEVER values or `.env.local`).
     *
     * @param array<string, array<string, mixed>>                           $nodes
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     */
    private function annotateEnvVarDeclarations(string $root, array &$nodes, callable $addNode): void
    {
        $envFile = $root.'/.env';
        $declared = [];
        if (is_file($envFile) && !is_link($envFile) && is_readable($envFile) && (int) filesize($envFile) <= 256 * 1024) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $trimmed = ltrim($line);
                    if ('' === $trimmed || str_starts_with($trimmed, '#')) {
                        continue;
                    }
                    if (str_starts_with($trimmed, 'export ')) {
                        $trimmed = ltrim(substr($trimmed, 7));
                    }
                    $eq = strpos($trimmed, '=');
                    if (false === $eq || $eq < 1) {
                        continue;
                    }
                    $key = trim(substr($trimmed, 0, $eq));
                    if ('' !== $key && strspn($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_') === strlen($key)) {
                        $declared[$key] = true;
                    }
                }
            }
        }

        foreach ($nodes as $nodeId => $node) {
            if (($node['kind'] ?? null) !== 'env_var') {
                continue;
            }
            $name = (string) ($node['name'] ?? '');
            $addNode($nodeId, 'env_var', $name, ['declared_in_env' => isset($declared[$name])]);
        }
    }

    /**
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string): void                        $addIncomplete
     */
    private function extractTranslations(string $root, callable $addNode, callable $addIncomplete): void
    {
        $files = array_merge(
            $this->collectFiles($root, ['translations'], '.yaml'),
            $this->collectFiles($root, ['translations'], '.yml'),
        );
        ksort($files, SORT_STRING);

        foreach ($files as $relativePath => $absolutePath) {
            $base = basename($relativePath);
            $parts = explode('.', $base);
            $domain = count($parts) >= 3 ? $parts[0] : 'messages';
            $locale = count($parts) >= 3 ? $parts[1] : null;
            if (str_contains($domain, '+')) {
                $domain = explode('+', $domain, 2)[0];
            }
            try {
                $parsed = Yaml::parseFile($absolutePath);
            } catch (\Throwable $e) {
                $addIncomplete($relativePath, 'translation_yaml', $e->getMessage());
                continue;
            }
            if (!is_array($parsed)) {
                continue;
            }
            $keys = [];
            $flatten = static function (array $arr, string $prefix) use (&$flatten, &$keys): void {
                foreach ($arr as $k => $v) {
                    $full = '' === $prefix ? (string) $k : $prefix.'.'.(string) $k;
                    if (is_array($v) && !array_is_list($v)) {
                        $flatten($v, $full);
                    } else {
                        $keys[] = $full;
                    }
                }
            };
            $flatten($parsed, '');
            foreach ($keys as $key) {
                $trId = 'translation:'.$domain.':'.$key;
                $addNode($trId, 'translation', $domain.':'.$key, [
                    'domain' => $domain,
                    'key' => $key,
                    'defined' => true,
                    'file' => $relativePath,
                    'locale' => $locale,
                ]);
            }
        }
    }

    /**
     * Scan Stimulus & UX Synapse controllers (`assets/controllers/**\/*_controller.{js,ts}`).
     *
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     */
    private function extractStimulusControllers(string $root, callable $addNode): bool
    {
        $dir = $root.'/assets/controllers';
        if (!is_dir($dir) || is_link($dir)) {
            return false;
        }
        $files = array_merge(
            $this->collectFiles($root, ['assets/controllers'], '.js'),
            $this->collectFiles($root, ['assets/controllers'], '.ts'),
        );
        ksort($files, SORT_STRING);
        $found = false;
        foreach ($files as $relativePath => $absolutePath) {
            $base = basename($relativePath);
            $stem = str_ends_with($base, '.ts') ? substr($base, 0, -3) : substr($base, 0, -3);
            if (!str_ends_with($stem, '_controller') && !str_ends_with($stem, '-controller')) {
                continue;
            }
            $found = true;
            $relInner = substr($relativePath, strlen('assets/controllers/'));
            $relNoExt = substr($relInner, 0, -3);
            $relNoSuffix = str_ends_with($relNoExt, '_controller')
                ? substr($relNoExt, 0, -11)
                : substr($relNoExt, 0, -11);
            $ctrlName = $this->normalizeStimulusName($relNoSuffix);
            $content = (string) file_get_contents($absolutePath);
            $isSynapse = str_contains($content, 'TypedController') || str_contains($content, 'WatchedController');
            $addNode('stimulus:'.$ctrlName, 'stimulus', $ctrlName, [
                'file' => $relativePath,
                'defined' => true,
                'synapse' => $isSynapse,
            ]);
        }

        return $found;
    }

    private function normalizeStimulusName(string $raw): string
    {
        $clean = trim(str_replace(['/', '_'], ['--', '-'], $raw), '-');

        return strtolower($clean);
    }

    /** @return list<string> */
    private function extractHtmlDataControllers(string $html): array
    {
        $found = [];
        $lower = strtolower($html);
        $offset = 0;
        while (false !== ($pos = strpos($lower, 'data-controller=', $offset))) {
            $cursor = $pos + 16;
            if ($cursor >= strlen($html)) {
                break;
            }
            $quote = $html[$cursor];
            if ('"' !== $quote && "'" !== $quote) {
                $offset = $cursor;
                continue;
            }
            $end = strpos($html, $quote, $cursor + 1);
            if (false === $end) {
                break;
            }
            $val = trim(substr($html, $cursor + 1, $end - $cursor - 1));
            foreach (explode(' ', str_replace(["\t", "\n", "\r"], ' ', $val)) as $tok) {
                $tok = trim($tok);
                if ('' !== $tok) {
                    $found[$tok] = true;
                }
            }
            $offset = $end + 1;
        }

        return array_keys($found);
    }

    /** @return list<int> */
    private function detectInlineStyleLines(string $html, int $baseLine): array
    {
        $lines = [];
        foreach (explode("\n", $html) as $idx => $line) {
            $lower = strtolower($line);
            $pos = strpos($lower, 'style=');
            if (false !== $pos) {
                $prev = $pos > 0 ? $lower[$pos - 1] : ' ';
                if (' ' === $prev || "\t" === $prev) {
                    $lines[] = $baseLine + $idx;
                }
            }
        }

        return $lines;
    }

    /**
     * Parse PHPUnit tests (`tests/**\/*.php`) via nikic/php-parser and link each
     * test class to the application symbols, entities, routes, commands, and
     * messages it covers (`tests_target`).
     *
     * @param array<string, array<string, mixed>>                           $nodes
     * @param callable(string, string, string, array<string, mixed>=): void $addNode
     * @param callable(string, string, string, array<string, mixed>=): void $addEdge
     * @param callable(string, string, string): void                        $addIncomplete
     */
    private function extractTestTopology(
        string $root,
        array &$nodes,
        callable $addNode,
        callable $addEdge,
        callable $addIncomplete,
    ): void {
        $files = $this->collectFiles($root, ['tests'], '.php');
        if ([] === $files) {
            return;
        }

        $knownSymbols = [];
        $routeByPath = [];
        $knownRouteNames = [];
        $knownCommands = [];
        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            $name = (string) ($node['name'] ?? '');
            if ('symbol' === $kind && !str_contains($name, '::')) {
                $knownSymbols[$name] = $id;
            } elseif ('route' === $kind) {
                $knownRouteNames[$name] = $id;
                if (is_string($node['path'] ?? null) && '' !== $node['path']) {
                    $routeByPath[$node['path']] = $id;
                }
            } elseif ('command' === $kind) {
                $knownCommands[$name] = $id;
            }
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        foreach ($files as $relativePath => $absolutePath) {
            $code = file_get_contents($absolutePath);
            if (false === $code) {
                continue;
            }
            try {
                $ast = $parser->parse($code);
            } catch (\Throwable $e) {
                $addIncomplete($relativePath, 'test_php', $e->getMessage());
                continue;
            }
            if (null === $ast) {
                continue;
            }
            $resolver = new NodeTraverser();
            $resolver->addVisitor(new NameResolver());
            $ast = $resolver->traverse($ast);

            $testClasses = [];
            $referencedSymbols = [];
            $referencedStrings = [];

            $traverser = new NodeTraverser();
            $traverser->addVisitor(new class($testClasses, $referencedSymbols, $referencedStrings) extends NodeVisitorAbstract {
                /** @var list<?string> */
                private array $classStack = [];

                /**
                 * @param array<string, list<string>> $testClasses
                 * @param array<string, true>         $referencedSymbols
                 * @param array<string, true>         $referencedStrings
                 */
                public function __construct(
                    private array &$testClasses,
                    private array &$referencedSymbols,
                    private array &$referencedStrings,
                ) {
                }

                public function enterNode(Node $node): null
                {
                    if ($node instanceof Class_) {
                        $fqcn = $node->namespacedName instanceof Name ? ltrim($node->namespacedName->toString(), '\\') : null;
                        $this->classStack[] = $fqcn;
                        if (null !== $fqcn && str_ends_with($fqcn, 'Test')) {
                            $this->testClasses[$fqcn] ??= [];
                        }
                    } elseif ($node instanceof ClassMethod) {
                        $cur = $this->classStack[count($this->classStack) - 1] ?? null;
                        $m = $node->name->toString();
                        if (null !== $cur && isset($this->testClasses[$cur]) && str_starts_with(strtolower($m), 'test')) {
                            $this->testClasses[$cur][] = $m;
                        }
                    } elseif ($node instanceof Name) {
                        $fq = ltrim($node->toString(), '\\');
                        if (str_contains($fq, '\\')) {
                            $this->referencedSymbols[$fq] = true;
                        }
                    } elseif ($node instanceof String_) {
                        $val = $node->value;
                        if ('' !== $val && strlen($val) <= 120) {
                            $this->referencedStrings[$val] = true;
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node): null
                {
                    if ($node instanceof Class_) {
                        array_pop($this->classStack);
                    }

                    return null;
                }
            });
            $traverser->traverse($ast);

            foreach ($testClasses as $testFqcn => $methods) {
                sort($methods, SORT_STRING);
                $testId = 'test:'.$testFqcn;
                $addNode($testId, 'test', $testFqcn, [
                    'file' => $relativePath,
                    'test_methods' => $methods,
                ]);

                foreach (array_keys($referencedSymbols) as $sym) {
                    if ($sym === $testFqcn) {
                        continue;
                    }
                    if (isset($knownSymbols[$sym])) {
                        $addEdge($testId, 'symbol:'.$sym, 'tests_target', ['file' => $relativePath]);
                    }
                    if (isset($nodes['service:'.$sym])) {
                        $addEdge($testId, 'service:'.$sym, 'tests_target', ['file' => $relativePath]);
                    }
                    if (isset($nodes['entity:'.$sym])) {
                        $addEdge($testId, 'entity:'.$sym, 'tests_target', ['file' => $relativePath]);
                    }
                    if (isset($nodes['message:'.$sym])) {
                        $addEdge($testId, 'message:'.$sym, 'tests_target', ['file' => $relativePath]);
                    }
                }
                foreach (array_keys($referencedStrings) as $str) {
                    if (isset($knownRouteNames[$str])) {
                        $addEdge($testId, $knownRouteNames[$str], 'tests_target', ['file' => $relativePath]);
                    } elseif (isset($routeByPath[$str])) {
                        $addEdge($testId, $routeByPath[$str], 'tests_target', ['file' => $relativePath]);
                    } elseif (isset($knownCommands[$str])) {
                        $addEdge($testId, $knownCommands[$str], 'tests_target', ['file' => $relativePath]);
                    }
                }
            }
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
