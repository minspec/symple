<?php

declare(strict_types=1);

namespace App;

use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;

final readonly class StorefrontSource implements FactSource
{
    public function __construct(private string $store)
    {
    }

    public function name(): string
    {
        return 'storefront';
    }

    public function plane(): Plane
    {
        return Plane::Disk;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        $id = 'store:'.$this->store;

        return new Observation(
            $this->name(), $this->plane(), Completeness::Complete, $id,
            nodes: [$id => ['id' => $id, 'kind' => 'store', 'name' => $this->store]],
            facts: [new Fact($id, 'publishes', 'route:development_home', $this->plane(), Certainty::Proven, $this->name())],
        );
    }
}
