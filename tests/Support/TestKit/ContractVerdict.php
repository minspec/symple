<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

/**
 * Structured outcome of an independent behavioral contract evaluation.
 *
 * Intentionally has ZERO dependencies on Symple production code.
 */
final readonly class ContractVerdict
{
    /** @param array<string, mixed> $evidence */
    public function __construct(
        public bool $passed,
        public ?string $violationCode = null,
        public string $detail = '',
        public array $evidence = [],
    ) {
    }

    public static function pass(string $detail = '', array $evidence = []): self
    {
        return new self(true, null, $detail, $evidence);
    }

    /** @param array<string, mixed> $evidence */
    public static function fail(string $violationCode, string $detail, array $evidence = []): self
    {
        return new self(false, $violationCode, $detail, $evidence);
    }
}
