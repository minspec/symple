<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Twig;

use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Node;

/** A component invocation in the analysis tree, never compiled or rendered. */
final class ComponentNode extends Node
{
    /**
     * @param array<string, Node> $children
     * @param array{self_closing: bool, has_children: bool, slots: list<string>} $evidence
     */
    public function __construct(?AbstractExpression $name, int $line, array $children, public readonly array $evidence)
    {
        if (null !== $name) {
            $children['name'] = $name;
        }
        parent::__construct($children, [], $line);
    }

    /** Dynamic HTML attributes may have no standalone Twig expression. */
    public function target(): ?Node
    {
        return $this->hasNode('name') ? $this->getNode('name') : null;
    }
}
