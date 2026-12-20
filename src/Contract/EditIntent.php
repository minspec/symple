<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Semantic refactoring intent passed into an EditPlanner.
 */
final readonly class EditIntent
{
    /** @param array<string, mixed> $options */
    public function __construct(
        public string $action,
        public string $from,
        public string $to,
        public array $options = [],
    ) {
    }
}
