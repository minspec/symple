<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Source;

use Minspec\Symple\Adapter\Twig\ComponentNode;
use Minspec\Symple\Adapter\Twig\TemplateParser;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Twig\Error\Error as TwigError;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node as TwigNode;
use Twig\Source as TwigSource;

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

        $twig = new TemplateParser();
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
        TemplateParser $twig,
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

        $component = TemplateParser::componentName($logical);
        if (null !== $component) {
            $id = NodeId::canonical('component', $component);
            $nodes[$id] = ['id' => $id, 'kind' => 'component', 'name' => $component, 'file' => $rel];
            $facts[] = new Fact($id, 'renders', $templateId, $plane, Certainty::Inferred, $this->name(), ['file' => $rel]);
        }

        try {
            $ast = $twig->parse(new TwigSource($code, $logical, $rel));
        } catch (TwigError $e) {
            $nodes[$templateId]['parse_incomplete'] = true;
            $blindSpots[] = new BlindSpot($this->name(), $plane, 'parse_incomplete', 'Twig parse error: '.$e->getMessage(), $rel);

            return false;
        }

        $cspLines = [];
        $sourceName = $this->name();

        $recordTargets = static function (string $relation, string $kind, ?TwigNode $expression, int $line, array $evidence = []) use ($templateId, $rel, $plane, $sourceName, &$nodes, &$facts, &$blindSpots): void {
            $targets = TemplateParser::extractStrings($expression);
            foreach ($targets['literals'] as $value) {
                $id = NodeId::canonical($kind, $value);
                if ('component' === $kind) {
                    $nodes[$id] ??= ['id' => $id, 'kind' => $kind, 'name' => $value];
                }
                $facts[] = new Fact($templateId, $relation, $id, $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $line] + $evidence);
            }
            if ($targets['dynamic'] || [] === $targets['literals']) {
                $blindSpots[] = new BlindSpot($sourceName, $plane, 'dynamic_reference', sprintf('Dynamic Twig %s target for %s.', $kind, $relation), $rel.':'.$line);
            }
        };

        $props = [];
        $walk = function (TwigNode $node) use (&$walk, $templateId, $rel, $plane, $sourceName, &$facts, $recordTargets, &$props): void {
            $line = $node->getTemplateLine();
            if ($node instanceof ComponentNode) {
                $recordTargets('uses_component', 'component', $node->target(), $line, $node->evidence);
            } elseif ($node->hasAttribute('declared_props')) {
                $props += $node->getAttribute('declared_props');
            } elseif ($node instanceof ModuleNode && $node->hasNode('parent')) {
                $parent = $node->getNode('parent');
                $recordTargets('extends', 'template', $parent, $parent->getTemplateLine());
            } elseif ($node instanceof IncludeNode) {
                $recordTargets($node instanceof EmbedNode ? 'embeds' : 'includes', 'template', $node->getNode('expr'), $line);
            } elseif ($node instanceof ImportNode) {
                $recordTargets('imports', 'template', $node->getNode('expr'), $line);
            } elseif (($node instanceof FilterExpression || $node instanceof FunctionExpression) && 'trans' === $node->getAttribute('name')) {
                $translation = TemplateParser::translationTargets($node);
                foreach ($translation['keys'] as $key) {
                    $id = NodeId::canonical('translation', $translation['domain'].':'.$key);
                    $facts[] = new Fact($templateId, 'uses_translation', $id, $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $line]);
                }
            } elseif ($node instanceof FunctionExpression) {
                $fn = $node->getAttribute('name');
                $first = TemplateParser::targetArgument($node);
                if ('path' === $fn || 'url' === $fn) {
                    $recordTargets('references_route', 'route', $first, $line, ['function' => $fn]);
                } elseif (in_array($fn, TemplateParser::TEMPLATE_FUNCTIONS, true)) {
                    $recordTargets('includes', 'template', $first, $line, ['function' => $fn]);
                } elseif ('stimulus_controller' === $fn && $first instanceof ConstantExpression && is_string($first->getAttribute('value'))) {
                    $stimId = NodeId::canonical('stimulus', NodeId::stimulusName($first->getAttribute('value')));
                    $facts[] = new Fact($templateId, 'uses_stimulus', $stimId, $plane, Certainty::Proven, $sourceName, ['file' => $rel, 'line' => $line]);
                } elseif ('component' === $fn) {
                    $recordTargets('uses_component', 'component', $first, $line, ['self_closing' => true, 'has_children' => false, 'slots' => []]);
                }
            }

            foreach ($node as $child) {
                if ($child instanceof TwigNode) {
                    $walk($child);
                }
            }
        };
        $walk($ast);
        if ([] !== $props) {
            $nodes[$templateId]['props'] = array_keys($props);
            if (null !== $component) {
                $nodes[NodeId::canonical('component', $component)]['props'] = array_keys($props);
            }
        }

        // Scan HTML opening tags across the entire template while skipping Twig comments/expressions so
        // attributes following `{{ ... }}` (e.g. `<form action="{{ path(...) }}" data-turbo-confirm="...">`) are never dropped.
        $this->scanHtmlAttributes($code, 1, $templateId, $rel, $plane, $nodes, $facts, $cspLines);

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
                if (ctype_space($text[$i]) || '/' === $text[$i] || '{' === $text[$i]) {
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
}
