<?php

declare(strict_types=1);

namespace Minspec\Symple\Engine;

use Minspec\Symple\Contract\AdapterRegistry;
use Minspec\Symple\Contract\EditPlanner;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Contract\WorkspaceExtension;

/** Resolved operation scope. Discovery never needs to observe files or plan an edit. */
final readonly class Workspace
{
    /** @var array<string, FactSource> */
    private array $sources;
    /** @var array<string, Observer> */
    public array $observers;
    /** @var array<string, EditPlanner> */
    private array $actions;

    private array $history;

    public function __construct(public WorkspaceContext $context, AdapterRegistry $registry)
    {
        $this->history = $registry->history();
        $sources = $observers = $actions = [];
        foreach ($registry->active() as $adapter) {
            $name = $adapter->name();
            if ($adapter instanceof FactSource) {
                $sources[$name] = $adapter;
            } elseif ($adapter instanceof Observer) {
                $observers[$name] = $adapter;
            } elseif ($adapter instanceof EditPlanner) {
                $supported = $adapter->actions();
                if ([] === $supported || !array_is_list($supported)) {
                    throw new \InvalidArgumentException("Planner $name must declare a non-empty list of actions.");
                }
                foreach ($supported as $action) {
                    if (!is_string($action) || '' === $action || trim($action) !== $action || strtolower($action) !== $action || str_starts_with($action, '-') || isset($actions[$action])) {
                        throw new \InvalidArgumentException('Invalid or conflicting refactor action for planner '.$name);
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
            'extension_api' => WorkspaceExtension::API,
            'adapters' => $this->history,
            'sources' => array_map(static fn (FactSource $source): string => $source->plane()->value, $this->sources),
            'observers' => array_keys($this->observers),
            'refactor' => array_map(static fn (EditPlanner $planner): string => $planner->name(), $this->actions),
        ];
    }
}
