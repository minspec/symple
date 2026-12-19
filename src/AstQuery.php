<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\ProjectPath;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\ArrayLoader as TwigArrayLoader;
use Twig\Node\BlockNode;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\NameExpression;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node as TwigNode;
use Twig\Source as TwigSource;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Structural AST query engine across PHP, Twig, and YAML files.
 *
 * Replaces regex/grep code searches with real AST queries backed by
 * nikic/php-parser, Twig\Node, and Symfony\Component\Yaml so comments and
 * unrelated strings never produce false positives.
 */
final class AstQuery
{
    private const MAX_FILE_BYTES = 2 * 1024 * 1024;
    private const MAX_FILES = 2000;
    private const EXCLUDED_DIRS = [
        '.git',
        'vendor',
        'var',
        'node_modules',
        '.serena',
        '.phpunit.cache',
        'out',
        '_site',
    ];
    private const VALID_PHP_KINDS = [
        'class', 'interface', 'trait', 'enum', 'method', 'function',
        'attribute', 'method_call', 'static_call', 'new', 'class_const', 'string_literal',
    ];
    private const VALID_TWIG_KINDS = [
        'block', 'function', 'filter', 'extends', 'include', 'import', 'use', 'form_theme', 'component', 'variable',
    ];

    public function __construct(private readonly ProjectInspector $inspector = new ProjectInspector())
    {
    }

    /**
     * Unified dispatcher consumed by CLI (`symple ast`), Mate (`symple_ast`), and Serena (`s.ast`).
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function query(string $directory, string $language = 'php', array $options = []): array
    {
        $root = $this->inspector->root($directory);
        $lang = strtolower(trim($language));

        return match ($lang) {
            'php' => $this->queryPhp($root, $options),
            'twig' => $this->queryTwig($root, $options),
            'yaml', 'yml', 'config' => $this->queryYaml($root, $options),
            default => throw new \InvalidArgumentException('Unknown AST language. Use php, twig, or yaml.'),
        };
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function queryPhp(string $root, array $options): array
    {
        if (!class_exists(ParserFactory::class)) {
            throw new \RuntimeException('nikic/php-parser is not installed in this environment.');
        }

        $kind = strtolower(trim((string) ($options['kind'] ?? '')));
        if ('' !== $kind && !in_array($kind, self::VALID_PHP_KINDS, true)) {
            throw new \InvalidArgumentException('PHP AST kind must be one of: '.implode(', ', self::VALID_PHP_KINDS).'.');
        }
        $limit = $this->validatedLimit($options['limit'] ?? 50);
        $nameFilter = trim((string) ($options['name'] ?? ''));
        $attributeFilter = trim((string) ($options['attribute'] ?? ''));
        $extendsFilter = trim((string) ($options['extends'] ?? ''));
        $implementsFilter = trim((string) ($options['implements'] ?? ''));
        $usesTraitFilter = trim((string) ($options['uses_trait'] ?? ''));
        $callsFilter = trim((string) ($options['calls'] ?? ''));
        $instantiatesFilter = trim((string) ($options['instantiates'] ?? ''));
        $pathFilter = trim((string) ($options['path'] ?? ''));

        $files = $this->discoverFiles($root, '' !== $pathFilter ? $pathFilter : 'src', ['.php']);
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $matches = [];
        $incompleteFiles = [];

        foreach ($files as $rel) {
            $code = $this->readSafeFile($root, $rel);
            if (null === $code) {
                continue;
            }
            try {
                $ast = $parser->parse($code);
            } catch (\Throwable $e) {
                $incompleteFiles[] = ['file' => $rel, 'kind' => 'php_ast', 'reason' => $e->getMessage()];
                continue;
            }
            if (null === $ast) {
                continue;
            }

            $nameTraverser = new NodeTraverser();
            $nameTraverser->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true, 'replaceNodes' => true]));
            $ast = $nameTraverser->traverse($ast);

            $fileMatches = [];
            $visitor = new class(
                $rel,
                $kind,
                $nameFilter,
                $attributeFilter,
                $extendsFilter,
                $implementsFilter,
                $usesTraitFilter,
                $callsFilter,
                $instantiatesFilter,
                $fileMatches,
            ) extends NodeVisitorAbstract {
                /** @var list<string> */
                private array $classStack = [];
                /** @var list<string> */
                private array $methodStack = [];

                /** @param list<array<string, mixed>> $matches */
                public function __construct(
                    private readonly string $file,
                    private readonly string $kind,
                    private readonly string $nameFilter,
                    private readonly string $attributeFilter,
                    private readonly string $extendsFilter,
                    private readonly string $implementsFilter,
                    private readonly string $usesTraitFilter,
                    private readonly string $callsFilter,
                    private readonly string $instantiatesFilter,
                    private array &$matches,
                ) {
                }

                public function enterNode(Node $node): null
                {
                    if ($node instanceof Node\Stmt\ClassLike) {
                        $fqcn = null !== $node->namespacedName ? ltrim($node->namespacedName->toString(), '\\') : '';
                        $this->classStack[] = $fqcn;
                        if ('' !== $fqcn) {
                            $this->inspectClassLike($node, $fqcn);
                        }
                        return null;
                    }

                    if ($node instanceof Node\Stmt\ClassMethod) {
                        $owner = $this->currentClass();
                        $methodName = $node->name->toString();
                        $symbol = '' !== $owner ? $owner.'::'.$methodName : $methodName;
                        $this->methodStack[] = $symbol;
                        $this->inspectCallable($node, 'method', $symbol, $methodName);
                        return null;
                    }

                    if ($node instanceof Node\Stmt\Function_) {
                        $fnName = null !== $node->namespacedName ? ltrim($node->namespacedName->toString(), '\\') : $node->name->toString();
                        $this->methodStack[] = $fnName;
                        $this->inspectCallable($node, 'function', $fnName, $node->name->toString());
                        return null;
                    }

                    if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
                        $callee = $node->name->toString();
                        if ($this->wantsCall('method_call', $callee)) {
                            $this->record('method_call', $callee, $node->getStartLine(), [
                                'owner' => $this->currentOwner(),
                                'callee' => $callee,
                            ]);
                        }
                        return null;
                    }

                    if ($node instanceof Node\Expr\StaticCall && $node->name instanceof Node\Identifier) {
                        $cls = $node->class instanceof Node\Name ? ltrim($node->class->toString(), '\\') : null;
                        $callee = $node->name->toString();
                        $full = null !== $cls ? $cls.'::'.$callee : $callee;
                        if ($this->wantsCall('static_call', $full) || $this->wantsCall('static_call', $callee)) {
                            $this->record('static_call', $full, $node->getStartLine(), [
                                'owner' => $this->currentOwner(),
                                'class' => $cls,
                                'callee' => $callee,
                            ]);
                        }
                        return null;
                    }

                    if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
                        $cls = ltrim($node->class->toString(), '\\');
                        if (
                            ('new' === $this->kind || '' !== $this->instantiatesFilter)
                            && ('' === $this->instantiatesFilter || self::matchesSymbol($cls, $this->instantiatesFilter))
                            && ('' === $this->nameFilter || self::matchesSymbol($cls, $this->nameFilter))
                            && $this->hasNoClassOnlyFilters()
                        ) {
                            $this->record('new', $cls, $node->getStartLine(), [
                                'owner' => $this->currentOwner(),
                                'class' => $cls,
                            ]);
                        }
                        return null;
                    }

                    if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
                        if ('class_const' === $this->kind && $this->hasNoClassOnlyFilters()) {
                            $full = ltrim($node->class->toString(), '\\').'::'.$node->name->toString();
                            if ('' === $this->nameFilter || str_contains(strtolower($full), strtolower($this->nameFilter))) {
                                $this->record('class_const', $full, $node->getStartLine(), [
                                    'owner' => $this->currentOwner(),
                                ]);
                            }
                        }
                        return null;
                    }

                    if ($node instanceof Node\Scalar\String_ && 'string_literal' === $this->kind && $this->hasNoClassOnlyFilters()) {
                        $val = $node->value;
                        if ('' === $this->nameFilter || str_contains(strtolower($val), strtolower($this->nameFilter))) {
                            $this->record('string_literal', $val, $node->getStartLine(), [
                                'owner' => $this->currentOwner(),
                                'value' => strlen($val) > 200 ? substr($val, 0, 197).'...' : $val,
                            ]);
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node): null
                {
                    if ($node instanceof Node\Stmt\ClassLike) {
                        array_pop($this->classStack);
                    } elseif ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
                        array_pop($this->methodStack);
                    }

                    return null;
                }

                private function inspectClassLike(Node\Stmt\ClassLike $node, string $fqcn): void
                {
                    $declKind = match (true) {
                        $node instanceof Node\Stmt\Interface_ => 'interface',
                        $node instanceof Node\Stmt\Trait_ => 'trait',
                        $node instanceof Node\Stmt\Enum_ => 'enum',
                        default => 'class',
                    };
                    $extends = [];
                    $implements = [];
                    $traits = [];
                    if ($node instanceof Node\Stmt\Class_) {
                        if (null !== $node->extends) {
                            $extends[] = ltrim($node->extends->toString(), '\\');
                        }
                        foreach ($node->implements as $iface) {
                            $implements[] = ltrim($iface->toString(), '\\');
                        }
                    } elseif ($node instanceof Node\Stmt\Interface_) {
                        foreach ($node->extends as $parent) {
                            $extends[] = ltrim($parent->toString(), '\\');
                        }
                    } elseif ($node instanceof Node\Stmt\Enum_) {
                        foreach ($node->implements as $iface) {
                            $implements[] = ltrim($iface->toString(), '\\');
                        }
                    }
                    foreach ($node->stmts as $stmt) {
                        if ($stmt instanceof Node\Stmt\TraitUse) {
                            foreach ($stmt->traits as $t) {
                                $traits[] = ltrim($t->toString(), '\\');
                            }
                        }
                    }
                    $attrs = self::extractAttributes($node->attrGroups);

                    if ('attribute' === $this->kind) {
                        $this->emitAttributeMatches($attrs, $fqcn);
                        return;
                    }
                    if ('' !== $this->callsFilter || '' !== $this->instantiatesFilter) {
                        return;
                    }
                    if ('' !== $this->kind && $this->kind !== $declKind) {
                        return;
                    }
                    if ('' !== $this->nameFilter && !self::matchesSymbol($fqcn, $this->nameFilter)) {
                        return;
                    }
                    if ('' !== $this->extendsFilter && !self::anySymbolMatches($extends, $this->extendsFilter)) {
                        return;
                    }
                    if ('' !== $this->implementsFilter && !self::anySymbolMatches($implements, $this->implementsFilter)) {
                        return;
                    }
                    if ('' !== $this->usesTraitFilter && !self::anySymbolMatches($traits, $this->usesTraitFilter)) {
                        return;
                    }
                    if ('' !== $this->attributeFilter && !self::anyAttributeMatches($attrs, $this->attributeFilter)) {
                        return;
                    }

                    $this->record($declKind, $fqcn, $node->getStartLine(), [
                        'extends' => $extends,
                        'implements' => $implements,
                        'traits' => $traits,
                        'attributes' => array_map(static fn (array $a): string => $a['name'], $attrs),
                    ]);
                }

                private function inspectCallable(Node\Stmt\ClassMethod|Node\Stmt\Function_ $node, string $declKind, string $symbol, string $shortName): void
                {
                    $attrs = self::extractAttributes($node->attrGroups);
                    if ('attribute' === $this->kind) {
                        $this->emitAttributeMatches($attrs, $symbol);
                        return;
                    }
                    if ('' !== $this->extendsFilter || '' !== $this->implementsFilter || '' !== $this->usesTraitFilter || '' !== $this->callsFilter || '' !== $this->instantiatesFilter) {
                        return;
                    }
                    if ('' !== $this->kind && $this->kind !== $declKind) {
                        return;
                    }
                    if ('' === $this->kind && '' === $this->attributeFilter && '' === $this->nameFilter) {
                        return;
                    }
                    if ('' !== $this->nameFilter && !str_contains(strtolower($symbol), strtolower($this->nameFilter)) && !str_contains(strtolower($shortName), strtolower($this->nameFilter))) {
                        return;
                    }
                    if ('' !== $this->attributeFilter && !self::anyAttributeMatches($attrs, $this->attributeFilter)) {
                        return;
                    }
                    $this->record($declKind, $symbol, $node->getStartLine(), [
                        'owner' => $this->currentClass() ?: null,
                        'attributes' => array_map(static fn (array $a): string => $a['name'], $attrs),
                    ]);
                }

                /** @param list<array{name: string, line: int, args: array<int|string, mixed>}> $attrs */
                private function emitAttributeMatches(array $attrs, string $target): void
                {
                    foreach ($attrs as $attr) {
                        if ('' !== $this->attributeFilter && !self::matchesSymbol($attr['name'], $this->attributeFilter)) {
                            continue;
                        }
                        if ('' !== $this->nameFilter && !self::matchesSymbol($attr['name'], $this->nameFilter) && !str_contains(strtolower($target), strtolower($this->nameFilter))) {
                            continue;
                        }
                        $this->record('attribute', $attr['name'], $attr['line'], [
                            'target' => $target,
                            'arguments' => $attr['args'],
                        ]);
                    }
                }

                private function wantsCall(string $callKind, string $callee): bool
                {
                    if (!$this->hasNoClassOnlyFilters() || '' !== $this->instantiatesFilter) {
                        return false;
                    }
                    if ('' !== $this->kind && $this->kind !== $callKind) {
                        return false;
                    }
                    if ('' === $this->kind && '' === $this->callsFilter) {
                        return false;
                    }
                    if ('' !== $this->callsFilter && !str_contains(strtolower($callee), strtolower($this->callsFilter))) {
                        return false;
                    }
                    if ('' !== $this->nameFilter && !str_contains(strtolower($callee), strtolower($this->nameFilter))) {
                        return false;
                    }

                    return true;
                }

                private function hasNoClassOnlyFilters(): bool
                {
                    return '' === $this->extendsFilter && '' === $this->implementsFilter && '' === $this->usesTraitFilter && '' === $this->attributeFilter;
                }

                private function currentClass(): string
                {
                    for ($i = count($this->classStack) - 1; $i >= 0; --$i) {
                        if ('' !== $this->classStack[$i]) {
                            return $this->classStack[$i];
                        }
                    }

                    return '';
                }

                private function currentOwner(): ?string
                {
                    if ([] !== $this->methodStack) {
                        return end($this->methodStack);
                    }
                    $cls = $this->currentClass();

                    return '' !== $cls ? $cls : null;
                }

                /** @param array<string, mixed> $meta */
                private function record(string $kind, string $name, int $line, array $meta): void
                {
                    $this->matches[] = [
                        'file' => $this->file,
                        'line' => $line,
                        'kind' => $kind,
                        'name' => $name,
                    ] + $meta;
                }

                /**
                 * @param list<Node\AttributeGroup> $groups
                 *
                 * @return list<array{name: string, line: int, args: array<int|string, mixed>}>
                 */
                private static function extractAttributes(array $groups): array
                {
                    $out = [];
                    foreach ($groups as $group) {
                        foreach ($group->attrs as $attr) {
                            $args = [];
                            foreach ($attr->args as $idx => $arg) {
                                $key = null !== $arg->name ? $arg->name->toString() : $idx;
                                $args[$key] = self::literalPreview($arg->value);
                            }
                            $out[] = [
                                'name' => ltrim($attr->name->toString(), '\\'),
                                'line' => $attr->getStartLine(),
                                'args' => $args,
                            ];
                        }
                    }

                    return $out;
                }

                private static function literalPreview(Node\Expr $expr): mixed
                {
                    if ($expr instanceof Node\Scalar\String_) {
                        return $expr->value;
                    }
                    if ($expr instanceof Node\Scalar\Int_ || $expr instanceof Node\Scalar\Float_) {
                        return $expr->value;
                    }
                    if ($expr instanceof Node\Expr\ConstFetch) {
                        $name = strtolower($expr->name->toString());
                        return match ($name) {
                            'true' => true,
                            'false' => false,
                            'null' => null,
                            default => $expr->name->toString(),
                        };
                    }
                    if ($expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier) {
                        $cls = ltrim($expr->class->toString(), '\\');
                        return 'class' === strtolower($expr->name->toString()) ? $cls : $cls.'::'.$expr->name->toString();
                    }
                    if ($expr instanceof Node\Expr\Array_) {
                        $vals = [];
                        foreach ($expr->items as $item) {
                            if (null !== $item) {
                                $vals[] = self::literalPreview($item->value);
                            }
                        }
                        return $vals;
                    }

                    return '<expr>';
                }

                private static function matchesSymbol(string $fqcn, string $filter): bool
                {
                    $norm = ltrim(strtolower($fqcn), '\\');
                    $needle = ltrim(strtolower($filter), '\\');
                    if ($norm === $needle || str_contains($norm, $needle)) {
                        return true;
                    }
                    $pos = strrpos($norm, '\\');

                    return false !== $pos && substr($norm, $pos + 1) === $needle;
                }

                /** @param list<string> $symbols */
                private static function anySymbolMatches(array $symbols, string $filter): bool
                {
                    foreach ($symbols as $sym) {
                        if (self::matchesSymbol($sym, $filter)) {
                            return true;
                        }
                    }

                    return false;
                }

                /** @param list<array{name: string, line: int, args: array<int|string, mixed>}> $attrs */
                private static function anyAttributeMatches(array $attrs, string $filter): bool
                {
                    foreach ($attrs as $attr) {
                        if (self::matchesSymbol($attr['name'], $filter)) {
                            return true;
                        }
                    }

                    return false;
                }
            };

            $queryTraverser = new NodeTraverser();
            $queryTraverser->addVisitor($visitor);
            $queryTraverser->traverse($ast);
            foreach ($fileMatches as $m) {
                $matches[] = $m;
            }
        }

        usort($matches, static fn (array $a, array $b): int => [$a['file'], $a['line'], $a['kind'], $a['name']] <=> [$b['file'], $b['line'], $b['kind'], $b['name']]);
        $total = count($matches);
        $sliced = array_slice($matches, 0, $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Found %d PHP AST match(es) across %d file(s).', $total, count($files)),
            'language' => 'php',
            'complete' => [] === $incompleteFiles,
            'files_scanned' => count($files),
            'incomplete_files' => $incompleteFiles,
            'total' => $total,
            'truncated' => $total > count($sliced),
            'matches' => $sliced,
        ];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function queryTwig(string $root, array $options): array
    {
        if (!class_exists(TwigEnvironment::class)) {
            return [
                'status' => 'completed',
                'summary' => 'Twig is not installed in this Symfony application.',
                'language' => 'twig',
                'complete' => true,
                'files_scanned' => 0,
                'incomplete_files' => [],
                'total' => 0,
                'truncated' => false,
                'matches' => [],
            ];
        }

        $kind = strtolower(trim((string) ($options['kind'] ?? '')));
        if ('' !== $kind && !in_array($kind, self::VALID_TWIG_KINDS, true)) {
            throw new \InvalidArgumentException('Twig AST kind must be one of: '.implode(', ', self::VALID_TWIG_KINDS).'.');
        }
        $limit = $this->validatedLimit($options['limit'] ?? 50);
        $nameFilter = strtolower(trim((string) ($options['name'] ?? '')));
        $pathFilter = trim((string) ($options['path'] ?? ''));

        $files = $this->discoverFiles($root, '' !== $pathFilter ? $pathFilter : 'templates', ['.twig']);
        $twig = new TwigEnvironment(new TwigArrayLoader([]), ['autoescape' => false]);
        $twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));
        foreach (['trans', 'stopwatch', 'form_theme', 'trans_default_domain'] as $tag) {
            $twig->addTokenParser($this->createPermissiveTwigTagParser($tag));
        }

        $matches = [];
        $incompleteFiles = [];
        foreach ($files as $rel) {
            $source = $this->readSafeFile($root, $rel);
            if (null === $source) {
                continue;
            }
            try {
                $ast = $twig->parse($twig->tokenize(new TwigSource($source, $rel)));
            } catch (\Throwable $e) {
                $incompleteFiles[] = ['file' => $rel, 'kind' => 'twig_ast', 'reason' => $e->getMessage()];
                continue;
            }
            $this->walkTwigNode($ast, $rel, $kind, $nameFilter, $matches);
        }

        usort($matches, static fn (array $a, array $b): int => [$a['file'], $a['line'], $a['kind'], $a['name']] <=> [$b['file'], $b['line'], $b['kind'], $b['name']]);
        $total = count($matches);
        $sliced = array_slice($matches, 0, $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Found %d Twig AST match(es) across %d template(s).', $total, count($files)),
            'language' => 'twig',
            'complete' => [] === $incompleteFiles,
            'files_scanned' => count($files),
            'incomplete_files' => $incompleteFiles,
            'total' => $total,
            'truncated' => $total > count($sliced),
            'matches' => $sliced,
        ];
    }

    /**
     * @param list<array<string, mixed>> $matches
     */
    private function walkTwigNode(TwigNode $node, string $file, string $kindFilter, string $nameFilter, array &$matches): void
    {
        $emit = static function (string $k, string $name, int $line, array $extra = []) use ($file, $kindFilter, $nameFilter, &$matches): void {
            if ('' !== $kindFilter && $kindFilter !== $k) {
                return;
            }
            if ('' !== $nameFilter && !str_contains(strtolower($name), $nameFilter)) {
                return;
            }
            $matches[] = ['file' => $file, 'line' => $line, 'kind' => $k, 'name' => $name] + $extra;
        };

        if ($node instanceof ModuleNode) {
            if ($node->hasNode('parent')) {
                $parent = $node->getNode('parent');
                if ($parent instanceof ConstantExpression && is_string($parent->getAttribute('value'))) {
                    $emit('extends', $parent->getAttribute('value'), $parent->getTemplateLine());
                }
            }
            if ($node->hasNode('traits')) {
                foreach ($node->getNode('traits') as $trait) {
                    if ($trait instanceof TwigNode && $trait->hasNode('template')) {
                        $tpl = $trait->getNode('template');
                        if ($tpl instanceof ConstantExpression && is_string($tpl->getAttribute('value'))) {
                            $emit('use', $tpl->getAttribute('value'), $tpl->getTemplateLine());
                        }
                    }
                }
            }
        } elseif ($node instanceof BlockNode) {
            $emit('block', (string) $node->getAttribute('name'), $node->getTemplateLine());
        } elseif ($node instanceof IncludeNode && $node->hasNode('expr')) {
            $expr = $node->getNode('expr');
            if ($expr instanceof ConstantExpression && is_string($expr->getAttribute('value'))) {
                $emit('include', $expr->getAttribute('value'), $node->getTemplateLine());
            }
        } elseif ($node instanceof ImportNode && $node->hasNode('expr')) {
            $expr = $node->getNode('expr');
            if ($expr instanceof ConstantExpression && is_string($expr->getAttribute('value'))) {
                $emit('import', $expr->getAttribute('value'), $node->getTemplateLine());
            }
        } elseif ($node instanceof FunctionExpression) {
            $fnName = (string) $node->getAttribute('name');
            $firstArg = $this->firstTwigStringArg($node);
            if ('component' === $fnName && null !== $firstArg) {
                $emit('component', $firstArg, $node->getTemplateLine());
            }
            $emit('function', $fnName, $node->getTemplateLine(), null !== $firstArg ? ['first_arg' => $firstArg] : []);
        } elseif ($node instanceof FilterExpression) {
            $filterName = $node->hasAttribute('name') ? (string) $node->getAttribute('name') : null;
            if (null === $filterName && $node->hasNode('filter')) {
                $f = $node->getNode('filter');
                if ($f instanceof ConstantExpression && is_string($f->getAttribute('value'))) {
                    $filterName = $f->getAttribute('value');
                }
            }
            if (null !== $filterName && '' !== $filterName) {
                $emit('filter', $filterName, $node->getTemplateLine());
            }
        } elseif ($node instanceof NameExpression) {
            $emit('variable', (string) $node->getAttribute('name'), $node->getTemplateLine());
        } elseif ($node->hasAttribute('symple_tag') && 'form_theme' === $node->getAttribute('symple_tag')) {
            foreach ((array) $node->getAttribute('strings') as $tpl) {
                if (is_string($tpl) && '' !== $tpl) {
                    $emit('form_theme', $tpl, $node->getTemplateLine());
                }
            }
        }

        foreach ($node as $child) {
            if ($child instanceof TwigNode) {
                $this->walkTwigNode($child, $file, $kindFilter, $nameFilter, $matches);
            }
        }
    }

    private function firstTwigStringArg(FunctionExpression $node): ?string
    {
        if (!$node->hasNode('arguments')) {
            return null;
        }
        foreach ($node->getNode('arguments') as $arg) {
            if ($arg instanceof ConstantExpression && is_string($arg->getAttribute('value'))) {
                return $arg->getAttribute('value');
            }
            break;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function queryYaml(string $root, array $options): array
    {
        $limit = $this->validatedLimit($options['limit'] ?? 50);
        $keyFilter = trim((string) ($options['key_path'] ?? $options['name'] ?? ''));
        $valueFilter = strtolower(trim((string) ($options['value'] ?? '')));
        $pathFilter = trim((string) ($options['path'] ?? ''));

        $files = $this->discoverFiles($root, '' !== $pathFilter ? $pathFilter : 'config', ['.yaml', '.yml'], excludeSecrets: true);
        $matches = [];
        $incompleteFiles = [];

        foreach ($files as $rel) {
            $content = $this->readSafeFile($root, $rel);
            if (null === $content) {
                continue;
            }
            try {
                $parsed = Yaml::parse($content);
            } catch (\Throwable $e) {
                $incompleteFiles[] = ['file' => $rel, 'kind' => 'yaml', 'reason' => $e->getMessage()];
                continue;
            }
            if (!is_array($parsed)) {
                continue;
            }
            $this->walkYamlTree($parsed, $rel, '', $keyFilter, $valueFilter, $matches);
        }

        usort($matches, static fn (array $a, array $b): int => [$a['file'], $a['key_path']] <=> [$b['file'], $b['key_path']]);
        $total = count($matches);
        $sliced = array_slice($matches, 0, $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Found %d YAML config match(es) across %d file(s).', $total, count($files)),
            'language' => 'yaml',
            'complete' => [] === $incompleteFiles,
            'files_scanned' => count($files),
            'incomplete_files' => $incompleteFiles,
            'total' => $total,
            'truncated' => $total > count($sliced),
            'matches' => $sliced,
        ];
    }

    /**
     * @param array<int|string, mixed>   $tree
     * @param list<array<string, mixed>> $matches
     */
    private function walkYamlTree(array $tree, string $file, string $prefix, string $keyFilter, string $valueFilter, array &$matches): void
    {
        foreach ($tree as $key => $val) {
            $segment = (string) $key;
            $keyPath = '' === $prefix ? $segment : $prefix.'.'.$segment;
            $isAssoc = is_array($val) && [] !== $val && !array_is_list($val);

            $keyOk = '' === $keyFilter || $this->matchesDotPath($keyPath, $keyFilter);
            $valPreview = $this->yamlValuePreview($val);
            $valOk = '' === $valueFilter || str_contains(strtolower($valPreview), $valueFilter);

            if ($keyOk && $valOk) {
                // Avoid emitting noisy container nodes when filtering by value.
                if ('' === $valueFilter || !$isAssoc) {
                    $matches[] = [
                        'file' => $file,
                        'key_path' => $keyPath,
                        'value_type' => $isAssoc ? 'mapping' : (is_array($val) ? 'list' : get_debug_type($val)),
                        'preview' => $valPreview,
                    ];
                }
            }

            if ($isAssoc) {
                $this->walkYamlTree($val, $file, $keyPath, $keyFilter, $valueFilter, $matches);
            }
        }
    }

    private function matchesDotPath(string $keyPath, string $pattern): bool
    {
        $lp = strtolower($keyPath);
        $lpat = strtolower($pattern);
        if (!str_contains($lpat, '*')) {
            return $lp === $lpat || str_starts_with($lp, $lpat.'.') || str_contains($lp, $lpat);
        }
        $pSegs = explode('.', $lp);
        $patSegs = explode('.', $lpat);
        if (count($patSegs) > count($pSegs)) {
            return false;
        }
        foreach ($patSegs as $idx => $seg) {
            if ('*' === $seg) {
                continue;
            }
            if ($pSegs[$idx] !== $seg) {
                return false;
            }
        }

        return true;
    }

    private function yamlValuePreview(mixed $value): string
    {
        if (null === $value) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return strlen($value) > 160 ? substr($value, 0, 157).'...' : $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
                $text = false === $encoded ? '[...]' : $encoded;
                return strlen($text) > 160 ? substr($text, 0, 157).'...' : $text;
            }
            $keys = array_slice(array_map('strval', array_keys($value)), 0, 8);
            return '{'.implode(', ', $keys).(count($value) > 8 ? ', ...' : '').'}';
        }

        return '<value>';
    }

    private function createPermissiveTwigTagParser(string $tag): AbstractTokenParser
    {
        return new class($tag) extends AbstractTokenParser {
            public function __construct(private readonly string $tag)
            {
            }

            public function parse(Token $token): TwigNode
            {
                $stream = $this->parser->getStream();
                $strings = [];
                while (!$stream->test(Token::BLOCK_END_TYPE)) {
                    $cur = $stream->next();
                    if ($cur->test(Token::STRING_TYPE)) {
                        $strings[] = (string) $cur->getValue();
                    }
                }
                $stream->expect(Token::BLOCK_END_TYPE);
                if (in_array($this->tag, ['trans', 'stopwatch'], true)) {
                    $endTag = 'end'.$this->tag;
                    $body = $this->parser->subparse(static fn (Token $t): bool => $t->test($endTag), true);
                    while (!$stream->test(Token::BLOCK_END_TYPE)) {
                        $stream->next();
                    }
                    $stream->expect(Token::BLOCK_END_TYPE);

                    return new TwigNode(['body' => $body], ['symple_tag' => $this->tag, 'strings' => $strings], $token->getLine());
                }

                return new TwigNode([], ['symple_tag' => $this->tag, 'strings' => $strings], $token->getLine());
            }

            public function getTag(): string
            {
                return $this->tag;
            }
        };
    }

    private function validatedLimit(mixed $raw): int
    {
        $limit = is_int($raw) ? $raw : (int) $raw;
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('AST query limit must be between 1 and 200.');
        }

        return $limit;
    }

    /**
     * @param list<string> $suffixes
     *
     * @return list<string>
     */
    private function discoverFiles(string $root, string $scope, array $suffixes, bool $excludeSecrets = false): array
    {
        $trimmed = trim($scope);
        while (str_starts_with($trimmed, './')) {
            $trimmed = substr($trimmed, 2);
        }
        $relScope = '' === $trimmed || '.' === $trimmed ? '' : ProjectPath::relative($trimmed);
        $base = '' === $relScope ? $root : $root.'/'.$relScope;
        if (!file_exists($base) || is_link($base)) {
            return [];
        }
        $canonical = realpath($base);
        if (false === $canonical || ($canonical !== $root && !str_starts_with($canonical, rtrim($root, '/').'/'))) {
            throw new \InvalidArgumentException('AST scope escapes the project root: '.$scope);
        }
        if (is_file($base)) {
            if ($this->isExcludedPath($relScope, $excludeSecrets)) {
                throw new \InvalidArgumentException('Excluded path cannot be queried via symple ast: '.$relScope);
            }

            return $this->matchesSuffix($relScope, $suffixes) ? [$relScope] : [];
        }

        $files = [];
        $queue = [$relScope];
        while ([] !== $queue && count($files) < self::MAX_FILES) {
            $dir = array_shift($queue);
            $fullDir = '' === $dir ? $root : $root.'/'.$dir;
            $entries = @scandir($fullDir);
            if (false === $entries) {
                continue;
            }
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                $rel = '' === $dir ? $entry : $dir.'/'.$entry;
                if ($this->isExcludedPath($rel, $excludeSecrets)) {
                    continue;
                }
                $full = $root.'/'.$rel;
                if (is_link($full)) {
                    continue;
                }
                if (is_dir($full)) {
                    $queue[] = $rel;
                    continue;
                }
                if (is_file($full) && $this->matchesSuffix($entry, $suffixes)) {
                    $files[] = $rel;
                    if (count($files) >= self::MAX_FILES) {
                        break;
                    }
                }
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    private function isExcludedPath(string $rel, bool $excludeSecrets): bool
    {
        $parts = explode('/', $rel);
        foreach ($parts as $part) {
            if (in_array($part, self::EXCLUDED_DIRS, true) || str_starts_with($part, '.env')) {
                return true;
            }
        }
        if ($excludeSecrets && ('config/secrets' === $rel || str_starts_with($rel, 'config/secrets/'))) {
            return true;
        }

        return false;
    }

    /** @param list<string> $suffixes */
    private function matchesSuffix(string $name, array $suffixes): bool
    {
        $lower = strtolower($name);
        foreach ($suffixes as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function readSafeFile(string $root, string $rel): ?string
    {
        $full = $root.'/'.$rel;
        if (is_link($full) || !is_file($full) || !is_readable($full)) {
            return null;
        }
        $size = filesize($full);
        if (false === $size || $size > self::MAX_FILE_BYTES) {
            return null;
        }
        $content = file_get_contents($full);

        return false === $content ? null : $content;
    }
}
