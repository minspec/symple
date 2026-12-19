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
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Loader\ArrayLoader;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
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
 * Twig AST + Symfony UX `<twig:Component>` tag/slot + ambient HTML protocol FactSource.
 *
 * Observes Disk and Buffer planes cleanly without regex, distinguishes self-closing
 * `<twig:Alert />` from paired `<twig:Modal>` with `<twig:block name="...">` slots,
 * emits `uses_protocol -> protocol:turbo-confirm` from `data-turbo-confirm`, and
 * emits `Completeness::Unavailable` if Twig is unavailable when templates exist.
 */
final class TwigFactSource implements FactSource
{
    public function name(): string
    {
        return 'twig_ast';
    }

    public function plane(): Plane
    {
        return Plane::Disk;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        $diskFiles = $context->fileStore->listFiles(['templates'], '.twig');
        $bufferFiles = [];
        foreach ($context->bufferedPaths() as $rel) {
            if (str_starts_with($rel, 'templates/') && str_ends_with($rel, '.twig')) {
                $bufferFiles[$rel] = true;
            }
        }

        if ([] === $diskFiles && [] === $bufferFiles) {
            return new Observation($this->name(), Plane::Disk, Completeness::Complete, hash('sha256', 'empty-twig'));
        }

        if (!class_exists(TwigEnvironment::class)) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Disk,
                completeness: Completeness::Unavailable,
                freshnessToken: 'missing-twig',
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'missing_parser', 'twig/twig is not installed; Twig templates could not be parsed.'),
                ],
            );
        }

        $twig = $this->createTwigEnvironment();
        $diskNodes = [];
        $bufferNodes = [];
        $facts = [];
        $blindSpots = [];
        $hashEntries = [];
        $completeness = Completeness::Complete;

        foreach ($diskFiles as $rel) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted while parsing Twig templates.', $rel);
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
            if (!$this->parseTemplate($twig, $rel, $code, Plane::Disk, $diskNodes, $facts, $blindSpots)) {
                $completeness = Completeness::Partial;
            }
        }

        foreach (array_keys($bufferFiles) as $rel) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Buffer, 'budget_exhausted', 'Budget exhausted while parsing buffered Twig templates.', $rel);
                break;
            }
            $code = $context->buffers[$rel];
            $hashEntries['buffer:'.$rel] = hash('sha256', $code);
            if (!$this->parseTemplate($twig, $rel, $code, Plane::Buffer, $bufferNodes, $facts, $blindSpots)) {
                $completeness = Completeness::Partial;
            }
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
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     * @param list<BlindSpot>                     $blindSpots
     */
    private function parseTemplate(
        TwigEnvironment $twig,
        string $rel,
        string $code,
        Plane $plane,
        array &$nodes,
        array &$facts,
        array &$blindSpots,
    ): bool {
        $logical = str_starts_with($rel, 'templates/') ? substr($rel, strlen('templates/')) : $rel;
        $templateId = NodeId::canonical('template', $logical);

        $nodes[$templateId] = [
            'id' => $templateId,
            'kind' => 'template',
            'name' => $logical,
            'file' => $rel,
        ];

        try {
            $ast = $twig->parse($twig->tokenize(new TwigSource($code, $logical, $rel)));
        } catch (TwigError $e) {
            $nodes[$templateId]['parse_incomplete'] = true;
            $blindSpots[] = new BlindSpot($this->name(), $plane, 'parse_incomplete', 'Twig parse error: '.$e->getMessage(), $rel);

            return false;
        }

        $cspLines = [];
        $sourceName = $this->name();

        $walk = function (TwigNode $node) use (&$walk, $templateId, $rel, $plane, $sourceName, &$facts, &$blindSpots): void {
            if ($node instanceof ModuleNode) {
                if ($node->hasNode('parent')) {
                    $parent = $node->getNode('parent');
                    if ($parent instanceof ConstantExpression && is_string($parent->getAttribute('value'))) {
                        $facts[] = new Fact($templateId, 'extends', NodeId::canonical('template', $parent->getAttribute('value')), $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $parent->getTemplateLine()]);
                    }
                }
            } elseif ($node instanceof IncludeNode || $node instanceof EmbedNode) {
                if ($node->hasNode('expr')) {
                    $expr = $node->getNode('expr');
                    if ($expr instanceof ConstantExpression && is_string($expr->getAttribute('value'))) {
                        $facts[] = new Fact($templateId, 'includes', NodeId::canonical('template', $expr->getAttribute('value')), $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine()]);
                    } else {
                        $blindSpots[] = new BlindSpot($sourceName, $plane, 'dynamic_reference', 'Dynamic Twig include/embed expression.', $rel.':'.$node->getTemplateLine());
                    }
                }
            } elseif ($node instanceof ImportNode) {
                if ($node->hasNode('expr')) {
                    $expr = $node->getNode('expr');
                    if ($expr instanceof ConstantExpression && is_string($expr->getAttribute('value'))) {
                        $facts[] = new Fact($templateId, 'imports', NodeId::canonical('template', $expr->getAttribute('value')), $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine()]);
                    }
                }
            } elseif ($node instanceof FunctionExpression) {
                $fn = (string) $node->getAttribute('name');
                $args = $node->hasNode('arguments') ? iterator_to_array($node->getNode('arguments')) : [];
                $first = $args[0] ?? null;
                if ('path' === $fn || 'url' === $fn) {
                    if ($first instanceof ConstantExpression && is_string($first->getAttribute('value'))) {
                        $facts[] = new Fact($templateId, 'references_route', NodeId::canonical('route', $first->getAttribute('value')), $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine(), 'function' => $fn]);
                    } else {
                        $blindSpots[] = new BlindSpot($sourceName, $plane, 'dynamic_reference', sprintf('Dynamic Twig %s() argument.', $fn), $rel.':'.$node->getTemplateLine());
                    }
                } elseif ('stimulus_controller' === $fn && $first instanceof ConstantExpression && is_string($first->getAttribute('value'))) {
                    $stimId = NodeId::canonical('stimulus', NodeId::stimulusName($first->getAttribute('value')));
                    $facts[] = new Fact($templateId, 'uses_stimulus', $stimId, $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine()]);
                } elseif ('component' === $fn && $first instanceof ConstantExpression && is_string($first->getAttribute('value'))) {
                    $compId = NodeId::canonical('component', $first->getAttribute('value'));
                    $facts[] = new Fact($templateId, 'uses_component', $compId, $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine(), 'self_closing' => true, 'has_children' => false, 'slots' => []]);
                } elseif ('trans' === $fn && $first instanceof ConstantExpression && is_string($first->getAttribute('value'))) {
                    $domain = ($args[2] ?? null) instanceof ConstantExpression && is_string($args[2]->getAttribute('value')) ? $args[2]->getAttribute('value') : 'messages';
                    $facts[] = new Fact($templateId, 'uses_translation', NodeId::canonical('translation', $domain.':'.$first->getAttribute('value')), $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine()]);
                }
            } elseif ($node instanceof FilterExpression) {
                $filterName = $node->hasAttribute('name') ? (string) $node->getAttribute('name') : ($node->hasNode('filter') ? (string) $node->getNode('filter')->getAttribute('value') : '');
                if ('trans' === $filterName && $node->hasNode('node')) {
                    $target = $node->getNode('node');
                    if ($target instanceof ConstantExpression && is_string($target->getAttribute('value'))) {
                        $facts[] = new Fact($templateId, 'uses_translation', NodeId::canonical('translation', 'messages:'.$target->getAttribute('value')), $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $node->getTemplateLine()]);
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

        // Scan HTML opening tags across the entire template while skipping Twig comments/expressions so
        // attributes following `{{ ... }}` (e.g. `<form action="{{ path(...) }}" data-turbo-confirm="...">`) are never dropped.
        $this->scanHtmlAttributes($code, 1, $templateId, $rel, $plane, $nodes, $facts, $cspLines);

        // Parse Symfony UX `<twig:Component ... />` and paired `<twig:Component>...<twig:block name="...">...</twig:Component>` tags deterministically.
        $this->extractUxTwigComponents($code, $templateId, $rel, $plane, $nodes, $facts);

        if ([] !== $cspLines) {
            $nodes[$templateId]['csp_inline_styles'] = array_values(array_unique($cspLines));
        }

        return true;
    }

    /**
     * Deterministic scanner for HTML attributes inside Twig TextNodes (data-controller,
     * data-turbo-confirm, inline style=) with zero regex.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     * @param list<int>                           $cspLines
     */
    private function scanHtmlAttributes(
        string $text,
        int $baseLine,
        string $templateId,
        string $rel,
        Plane $plane,
        array &$nodes,
        array &$facts,
        array &$cspLines,
    ): void {
        $len = strlen($text);
        $line = $baseLine;
        $i = 0;

        while ($i < $len) {
            $ch = $text[$i];
            if ("\n" === $ch) {
                ++$line;
                ++$i;
                continue;
            }
            // Skip Twig comments `{# ... #}` and top-level Twig expressions `{{ ... }}` / `{% ... %}`.
            if ('{' === $ch && $i + 1 < $len && in_array($text[$i + 1], ['#', '{', '%'], true)) {
                $closer = '#' === $text[$i + 1] ? '#}' : ('{' === $text[$i + 1] ? '}}' : '%}');
                $end = strpos($text, $closer, $i + 2);
                if (false === $end) {
                    break;
                }
                $line += substr_count($text, "\n", $i, $end - $i + 2);
                $i = $end + 2;
                continue;
            }
            if ('<' !== $ch || $i + 1 >= $len || '/' === $text[$i + 1] || '!' === $text[$i + 1]) {
                ++$i;
                continue;
            }

            // Inside an HTML opening tag: scan attribute=value pairs until '>' while skipping Twig delimiters.
            ++$i;
            while ($i < $len && '>' !== $text[$i]) {
                if ("\n" === $text[$i]) {
                    ++$line;
                    ++$i;
                    continue;
                }
                if ('{' === $text[$i] && $i + 1 < $len && in_array($text[$i + 1], ['#', '{', '%'], true)) {
                    $closer = '#' === $text[$i + 1] ? '#}' : ('{' === $text[$i + 1] ? '}}' : '%}');
                    $end = strpos($text, $closer, $i + 2);
                    if (false === $end) {
                        $i = $len;
                        break;
                    }
                    $line += substr_count($text, "\n", $i, $end - $i + 2);
                    $i = $end + 2;
                    continue;
                }
                if (ctype_space($text[$i]) || '/' === $text[$i]) {
                    ++$i;
                    continue;
                }
                // Skip tag name at start or read attribute name.
                $attrStart = $i;
                while ($i < $len && !ctype_space($text[$i]) && '=' !== $text[$i] && '>' !== $text[$i] && '/' !== $text[$i] && '{' !== $text[$i]) {
                    ++$i;
                }
                $attrName = strtolower(substr($text, $attrStart, $i - $attrStart));
                while ($i < $len && ctype_space($text[$i])) {
                    if ("\n" === $text[$i]) {
                        ++$line;
                    }
                    ++$i;
                }
                $attrVal = null;
                if ($i < $len && '=' === $text[$i]) {
                    ++$i;
                    while ($i < $len && ctype_space($text[$i])) {
                        if ("\n" === $text[$i]) {
                            ++$line;
                        }
                        ++$i;
                    }
                    if ($i < $len && ('"' === $text[$i] || "'" === $text[$i])) {
                        $quote = $text[$i];
                        ++$i;
                        $valStart = $i;
                        while ($i < $len && $text[$i] !== $quote) {
                            if ('{' === $text[$i] && $i + 1 < $len && in_array($text[$i + 1], ['#', '{', '%'], true)) {
                                $closer = '#' === $text[$i + 1] ? '#}' : ('{' === $text[$i + 1] ? '}}' : '%}');
                                $end = strpos($text, $closer, $i + 2);
                                if (false === $end) {
                                    $i = $len;
                                    break;
                                }
                                $line += substr_count($text, "\n", $i, $end - $i + 2);
                                $i = $end + 2;
                                continue;
                            }
                            if ("\n" === $text[$i]) {
                                ++$line;
                            }
                            ++$i;
                        }
                        $attrVal = substr($text, $valStart, $i - $valStart);
                        if ($i < $len && $text[$i] === $quote) {
                            ++$i;
                        }
                    } else {
                        $valStart = $i;
                        while ($i < $len && !ctype_space($text[$i]) && '>' !== $text[$i]) {
                            ++$i;
                        }
                        $attrVal = substr($text, $valStart, $i - $valStart);
                    }
                }

                if ('data-controller' === $attrName && null !== $attrVal) {
                    foreach (explode(' ', trim($attrVal)) as $token) {
                        $token = trim($token);
                        if ('' === $token) {
                            continue;
                        }
                        $stimId = NodeId::canonical('stimulus', NodeId::stimulusName($token));
                        $facts[] = new Fact($templateId, 'uses_stimulus', $stimId, $plane, Certainty::Proven, $this->name(), ['file' => $rel, 'line' => $line, 'attribute' => 'data-controller']);
                    }
                } elseif ('data-turbo-confirm' === $attrName) {
                    $protoId = NodeId::canonical('protocol', 'turbo-confirm');
                    $nodes[$protoId] = ['id' => $protoId, 'kind' => 'protocol', 'name' => 'turbo-confirm'];
                    $facts[] = new Fact($templateId, 'uses_protocol', $protoId, $plane, Certainty::Proven, $this->name(), ['file' => $rel, 'line' => $line, 'attribute' => 'data-turbo-confirm']);
                } elseif ('style' === $attrName && null !== $attrVal && '' !== trim($attrVal)) {
                    $cspLines[] = $line;
                }
            }
            if ($i < $len && '>' === $text[$i]) {
                ++$i;
            }
        }
    }

    /**
     * Deterministic stack-based scanner for Symfony UX `<twig:Component ... />` and
     * paired `<twig:Component>...<twig:block name="slot">...</twig:block>...</twig:Component>`.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     */
    private function extractUxTwigComponents(
        string $code,
        string $templateId,
        string $rel,
        Plane $plane,
        array &$nodes,
        array &$facts,
    ): void {
        $len = strlen($code);
        $line = 1;
        $i = 0;
        /** @var list<array{name: string, line: int, slots: list<string>, bodyStart: int}> $stack */
        $stack = [];

        while ($i < $len) {
            if ("\n" === $code[$i]) {
                ++$line;
                ++$i;
                continue;
            }
            // Skip Twig comments `{# ... #}`.
            if ('{' === $code[$i] && $i + 1 < $len && '#' === $code[$i + 1]) {
                $endComment = strpos($code, '#}', $i + 2);
                if (false === $endComment) {
                    break;
                }
                $line += substr_count($code, "\n", $i, $endComment - $i + 2);
                $i = $endComment + 2;
                continue;
            }

            if (str_starts_with(substr($code, $i, 6), '<twig:')) {
                $tagLine = $line;
                $nameStart = $i + 6;
                $p = $nameStart;
                while ($p < $len && (ctype_alnum($code[$p]) || '_' === $code[$p] || ':' === $code[$p] || '-' === $code[$p])) {
                    ++$p;
                }
                $tagName = substr($code, $nameStart, $p - $nameStart);

                // Scan to closing '>' while honoring quoted attribute values.
                $attrChunkStart = $p;
                $inQuote = null;
                while ($p < $len) {
                    $c = $code[$p];
                    if ("\n" === $c) {
                        ++$line;
                    }
                    if (null !== $inQuote) {
                        if ($c === $inQuote) {
                            $inQuote = null;
                        }
                    } elseif ('"' === $c || "'" === $c) {
                        $inQuote = $c;
                    } elseif ('>' === $c) {
                        break;
                    }
                    ++$p;
                }
                if ($p >= $len) {
                    break;
                }
                $attrChunk = substr($code, $attrChunkStart, $p - $attrChunkStart);
                $trimmedAttrs = rtrim($attrChunk);
                $selfClosing = str_ends_with($trimmedAttrs, '/');
                $afterTagPos = $p + 1;

                if ('block' === strtolower($tagName)) {
                    $slotName = $this->extractNamedAttribute($attrChunk, 'name');
                    if (null !== $slotName && '' !== $slotName && [] !== $stack) {
                        $topIdx = count($stack) - 1;
                        $stack[$topIdx]['slots'][] = $slotName;
                    }
                } elseif ('' !== $tagName) {
                    $compId = NodeId::canonical('component', $tagName);
                    $nodes[$compId] = ['id' => $compId, 'kind' => 'component', 'name' => $tagName];
                    if ($selfClosing) {
                        $facts[] = new Fact(
                            subject: $templateId,
                            relation: 'uses_component',
                            object: $compId,
                            plane: $plane,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                            evidence: [
                                'file' => $rel,
                                'line' => $tagLine,
                                'self_closing' => true,
                                'has_children' => false,
                                'slots' => [],
                            ],
                        );
                    } else {
                        $stack[] = [
                            'name' => $tagName,
                            'line' => $tagLine,
                            'slots' => [],
                            'bodyStart' => $afterTagPos,
                        ];
                    }
                }

                $i = $afterTagPos;
                continue;
            }

            if (str_starts_with(substr($code, $i, 7), '</twig:')) {
                $nameStart = $i + 7;
                $p = $nameStart;
                while ($p < $len && (ctype_alnum($code[$p]) || '_' === $code[$p] || ':' === $code[$p] || '-' === $code[$p])) {
                    ++$p;
                }
                $closeName = substr($code, $nameStart, $p - $nameStart);
                $gt = strpos($code, '>', $p);
                if (false === $gt) {
                    break;
                }
                $line += substr_count($code, "\n", $i, $gt - $i + 1);

                if ('block' !== strtolower($closeName) && [] !== $stack) {
                    for ($idx = count($stack) - 1; $idx >= 0; --$idx) {
                        if ($stack[$idx]['name'] === $closeName) {
                            $opened = $stack[$idx];
                            array_splice($stack, $idx);
                            $bodyRaw = substr($code, $opened['bodyStart'], $i - $opened['bodyStart']);
                            $hasChildren = '' !== trim($bodyRaw);
                            $slots = array_values(array_unique($opened['slots']));
                            sort($slots, SORT_STRING);
                            $compId = NodeId::canonical('component', $opened['name']);
                            $facts[] = new Fact(
                                subject: $templateId,
                                relation: 'uses_component',
                                object: $compId,
                                plane: $plane,
                                certainty: Certainty::Proven,
                                source: $this->name(),
                                evidence: [
                                    'file' => $rel,
                                    'line' => $opened['line'],
                                    'self_closing' => false,
                                    'has_children' => $hasChildren,
                                    'slots' => $slots,
                                ],
                            );
                            break;
                        }
                    }
                }

                $i = $gt + 1;
                continue;
            }

            ++$i;
        }
    }

    private function extractNamedAttribute(string $attrs, string $target): ?string
    {
        $len = strlen($attrs);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && (ctype_space($attrs[$i]) || '/' === $attrs[$i])) {
                ++$i;
            }
            $start = $i;
            while ($i < $len && !ctype_space($attrs[$i]) && '=' !== $attrs[$i] && '/' !== $attrs[$i]) {
                ++$i;
            }
            $name = strtolower(substr($attrs, $start, $i - $start));
            while ($i < $len && ctype_space($attrs[$i])) {
                ++$i;
            }
            if ($i < $len && '=' === $attrs[$i]) {
                ++$i;
                while ($i < $len && ctype_space($attrs[$i])) {
                    ++$i;
                }
                if ($i < $len && ('"' === $attrs[$i] || "'" === $attrs[$i])) {
                    $q = $attrs[$i];
                    ++$i;
                    $vStart = $i;
                    while ($i < $len && $attrs[$i] !== $q) {
                        ++$i;
                    }
                    $val = substr($attrs, $vStart, $i - $vStart);
                    if ($i < $len) {
                        ++$i;
                    }
                    if ($name === strtolower($target)) {
                        return $val;
                    }
                }
            }
        }

        return null;
    }

    private function createTwigEnvironment(): TwigEnvironment
    {
        $twig = new TwigEnvironment(new ArrayLoader([]), ['autoescape' => false]);
        $twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));

        $makeBlock = static fn (string $tag): AbstractTokenParser => new class ($tag) extends AbstractTokenParser {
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

        $makeInline = static fn (string $tag): AbstractTokenParser => new class ($tag) extends AbstractTokenParser {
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

        foreach (['trans', 'stopwatch', 'component'] as $tag) {
            $twig->addTokenParser($makeBlock($tag));
        }
        foreach (['form_theme', 'trans_default_domain', 'props'] as $tag) {
            $twig->addTokenParser($makeInline($tag));
        }

        return $twig;
    }
}
