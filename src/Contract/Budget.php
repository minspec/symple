<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Shared mutable monotonic step & wall-clock budget threaded across composed adapters
 * so downstream work never resets the caller's deadline.
 */
final class Budget
{
    private readonly \Closure $clockNs;
    private readonly int $startedAtNs;
    private int $stepsUsed = 0;
    private bool $exhausted = false;

    public function __construct(
        private readonly ?int $maxSteps = null,
        private readonly ?int $maxMs = null,
        ?\Closure $clockNs = null,
    ) {
        if (null !== $this->maxSteps && $this->maxSteps < 0) {
            throw new \InvalidArgumentException('Budget maxSteps must be non-negative.');
        }
        if (null !== $this->maxMs && $this->maxMs < 0) {
            throw new \InvalidArgumentException('Budget maxMs must be non-negative.');
        }
        $this->clockNs = $clockNs ?? static fn (): int => hrtime(true);
        $this->startedAtNs = (int) ($this->clockNs)();
    }

    public function consume(int $steps = 1): bool
    {
        if ($steps < 0) {
            throw new \InvalidArgumentException('Consumed steps must be non-negative.');
        }
        if ($this->isExhausted()) {
            return false;
        }
        if (null !== $this->maxSteps && ($this->stepsUsed + $steps) > $this->maxSteps) {
            $this->exhausted = true;

            return false;
        }
        $this->stepsUsed += $steps;
        if (null !== $this->maxSteps && $this->stepsUsed >= $this->maxSteps) {
            $this->exhausted = true;
        }
        if (null !== $this->maxMs && $this->elapsedMs() >= $this->maxMs) {
            $this->exhausted = true;
        }

        return true;
    }

    public function isExhausted(): bool
    {
        if ($this->exhausted) {
            return true;
        }
        if (null !== $this->maxSteps && $this->stepsUsed >= $this->maxSteps) {
            $this->exhausted = true;

            return true;
        }
        if (null !== $this->maxMs && $this->elapsedMs() >= $this->maxMs) {
            $this->exhausted = true;

            return true;
        }

        return false;
    }

    public function remainingSteps(): ?int
    {
        if (null === $this->maxSteps) {
            return null;
        }

        return max(0, $this->maxSteps - $this->stepsUsed);
    }

    public function remainingMs(): ?int
    {
        if (null === $this->maxMs) {
            return null;
        }

        return max(0, $this->maxMs - $this->elapsedMs());
    }

    public function elapsedMs(): int
    {
        $nowNs = (int) ($this->clockNs)();
        $deltaNs = max(0, $nowNs - $this->startedAtNs);

        return intdiv($deltaNs, 1_000_000);
    }

    public function stepsUsed(): int
    {
        return $this->stepsUsed;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'max_steps' => $this->maxSteps,
            'steps_used' => $this->stepsUsed,
            'remaining_steps' => $this->remainingSteps(),
            'max_ms' => $this->maxMs,
            'elapsed_ms' => $this->elapsedMs(),
            'remaining_ms' => $this->remainingMs(),
            'exhausted' => $this->isExhausted(),
        ];
    }
}
