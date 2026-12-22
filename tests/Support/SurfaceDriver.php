<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use PHPUnit\Framework\Assert;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Reusable multi-surface driver exercising Operations, CLI, and Mate adapters
 * through one consistent interface across all Symple operations.
 */
final class SurfaceDriver
{
    public readonly Operations $operations;

    public function __construct(
        private readonly string $projectRoot,
        ?Operations $operations = null,
    ) {
        $this->operations = $operations ?? Operations::create();
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function run(string $operation, array $arguments = []): array
    {
        return $this->operations->run($operation, ['project_root' => $this->projectRoot] + $arguments);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function cli(string $operation, array $input = []): array
    {
        $tester = new CommandTester((new Application($this->operations))->find($operation));
        $code = $tester->execute(['--project-root' => $this->projectRoot, '--format' => 'json'] + $input);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);
        Assert::assertSame($operation, $decoded['operation'] ?? null);

        return [$code, $decoded];
    }

    /**
     * @param array<int|string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function mate(string $method, array $arguments = []): array
    {
        $capabilities = new Capabilities($this->operations, $this->projectRoot);
        /** @var string $raw */
        $raw = $capabilities->{$method}(...$arguments);
        $decoded = ResponseEncoder::decode($raw);
        Assert::assertIsArray($decoded['untrusted_data'] ?? null);

        return $decoded['untrusted_data'];
    }

    /**
     * Execute an operation through both CLI and Mate and assert identical envelopes
     * (modulo volatile wall-clock millisecond counters).
     *
     * @param array<string, mixed>     $cliInput
     * @param array<int|string, mixed> $mateArgs
     *
     * @return array{code: int, cli: array<string, mixed>, mate: array<string, mixed>}
     */
    public function assertCliMateParity(
        string $cliOperation,
        array $cliInput,
        string $mateMethod,
        array $mateArgs = [],
        ?int $expectedExitCode = null,
    ): array {
        [$code, $cli] = $this->cli($cliOperation, $cliInput);
        if (null !== $expectedExitCode) {
            Assert::assertSame($expectedExitCode, $code, json_encode($cli));
        }
        $mate = $this->mate($mateMethod, $mateArgs);
        Assert::assertSame(
            self::stripVolatileTimings($cli),
            self::stripVolatileTimings($mate),
            sprintf('CLI (%s) and Mate (%s) payloads diverged.', $cliOperation, $mateMethod),
        );

        return ['code' => $code, 'cli' => $cli, 'mate' => $mate];
    }

    public static function stripVolatileTimings(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $normalized = [];
        foreach ($value as $k => $v) {
            if ('elapsed_ms' === $k || 'remaining_ms' === $k) {
                $normalized[$k] = '<clock>';
                continue;
            }
            $normalized[$k] = self::stripVolatileTimings($v);
        }

        return $normalized;
    }
}
