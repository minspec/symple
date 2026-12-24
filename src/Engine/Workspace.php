<?php

declare(strict_types=1);

namespace Minspec\Symple\Engine;

use Minspec\Symple\Contract\EditPlanner;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\WorkspaceContext;

/** Resolved operation scope. Discovery never needs to observe files or plan an edit. */
final readonly class Workspace
{
    /** @var array<string, FactSource> */
    private array $sources;
    /** @var array<string, Observer> */
    public array $observers;
    /** @var array<string, EditPlanner> */
    private array $actions;

    /** @param iterable<FactSource|Observer|EditPlanner> $adapters */
    public function __construct(public WorkspaceContext $context, iterable $adapters)
    {
        $sources = $observers = $actions = $seen = [];
        foreach ($adapters as $adapter) {
            $name = $adapter->name();
            $port = match (true) {
                $adapter instanceof FactSource => 'source',
                $adapter instanceof Observer => 'observer',
                $adapter instanceof EditPlanner => 'planner',
            };
            if ('' === trim($name) || isset($seen[$port][$name])) {
                throw new \InvalidArgumentException("Invalid or duplicate $port name: $name");
            }
            $seen[$port][$name] = true;
            if ($adapter instanceof FactSource) {
                $sources[$name] = $adapter;
            } elseif ($adapter instanceof Observer) {
                $observers[$name] = $adapter;
            } elseif ($adapter instanceof EditPlanner) {
                foreach ($adapter->actions() as $action) {
                    if (isset($actions[$action]) || '' === trim($action)) {
                        throw new \InvalidArgumentException('Invalid or conflicting refactor action: '.$action);
                    }
                    $actions[$action] = $adapter;
                }
            }
        }
        $this->sources = $sources;
        $this->observers = $observers;
        $this->actions = $actions;
    }

    public function model(): WorkspaceModel
    {
        return WorkspaceModel::compose($this->context, $this->sources);
    }

    public function planner(string $action): EditPlanner
    {
        return $this->actions[$action] ?? throw new \InvalidArgumentException('Refactor action must be one of: '.implode(', ', array_keys($this->actions)).'.');
    }

    public function observer(string $name): Observer
    {
        return $this->observers[$name] ?? throw new \InvalidArgumentException('Inactive observer: '.$name);
    }

    /** @return array<string, mixed> */
    public function capabilities(): array
    {
        return [
            'sources' => array_map(static fn (FactSource $source): string => $source->plane()->value, $this->sources),
            'observers' => array_keys($this->observers),
            'refactor' => array_map(static fn (EditPlanner $planner): string => $planner->name(), $this->actions),
        ];
    }
}
