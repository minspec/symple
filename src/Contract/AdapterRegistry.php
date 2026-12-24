<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/** One operation's ordered contributions. The host retains the file store and transaction. */
final class AdapterRegistry
{
    /** @var array<string, FactSource|Observer|EditPlanner> */
    private array $active = [];
    /** @var array<string, list<array{operation: string, owner: string}>> */
    private array $history = [];
    private string $owner = 'minspec/symple';

    /** @param list<FactSource|Observer|EditPlanner> $builtins */
    public function __construct(array $builtins)
    {
        foreach ($builtins as $adapter) {
            $this->register($adapter);
        }
        $this->owner = 'application';
    }

    public function extend(WorkspaceExtension $extension, WorkspaceContext $context): void
    {
        $previous = $this->owner;
        $this->owner = $extension::class;
        try {
            $extension->configure($this, $context);
        } finally {
            $this->owner = $previous;
        }
    }

    public function register(FactSource|Observer|EditPlanner $adapter): void
    {
        $id = self::id($adapter);
        if (isset($this->history[$id])) {
            throw new \InvalidArgumentException("Duplicate adapter $id from $this->owner. Use replace or decorate explicitly.");
        }
        $this->active[$id] = $adapter;
        $this->history[$id][] = ['operation' => 'register', 'owner' => $this->owner];
    }

    public function replace(string $id, FactSource|Observer|EditPlanner $replacement): void
    {
        $this->requireActive($id);
        if (1 !== count($this->history[$id])) {
            throw new \InvalidArgumentException("Conflicting replacement for $id from $this->owner. Replace once, before decorators.");
        }
        $this->install($id, $replacement, 'replace');
    }

    public function decorate(string $id, callable $wrap): void
    {
        $this->install($id, $wrap($this->requireActive($id)), 'decorate');
    }

    public function disable(string $id): void
    {
        $this->requireActive($id);
        unset($this->active[$id]);
        $this->history[$id][] = ['operation' => 'disable', 'owner' => $this->owner];
    }

    /** @return array<string, FactSource|Observer|EditPlanner> */
    public function active(): array
    {
        return $this->active;
    }

    /** @return array<string, list<array{operation: string, owner: string}>> */
    public function history(): array
    {
        return $this->history;
    }

    private function install(string $id, FactSource|Observer|EditPlanner $adapter, string $operation): void
    {
        if (self::id($adapter) !== $id || ($adapter instanceof FactSource && $adapter->plane() !== $this->active[$id]->plane())) {
            throw new \InvalidArgumentException("The $operation operation must preserve the port, name and source plane of $id.");
        }
        $this->active[$id] = $adapter;
        $this->history[$id][] = ['operation' => $operation, 'owner' => $this->owner];
    }

    private function requireActive(string $id): FactSource|Observer|EditPlanner
    {
        return $this->active[$id] ?? throw new \InvalidArgumentException("Unknown or disabled adapter: $id");
    }

    private static function id(FactSource|Observer|EditPlanner $adapter): string
    {
        $name = $adapter->name();
        if ('' === trim($name) || trim($name) !== $name || str_contains($name, ':')) {
            throw new \InvalidArgumentException("Invalid adapter name: $name");
        }

        return match (true) {
            $adapter instanceof FactSource => 'source:'.$name,
            $adapter instanceof Observer => 'observer:'.$name,
            $adapter instanceof EditPlanner => 'planner:'.$name,
        };
    }
}
