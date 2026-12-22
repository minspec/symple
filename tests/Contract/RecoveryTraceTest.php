<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Tests\Support\FaultInjectingFileStore;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class RecoveryTraceTest extends TestCase
{
    private const JOURNAL = '.symple/mago/.refactor-journals/.refactor-journal-0123456789abcdef.json';
    private const FILES = [
        'first' => 'a.txt',
        'second' => 'b.txt',
        'source' => 'source.txt',
        'destination' => 'destination.txt',
    ];
    private const ORIGINAL = [
        'first' => 'old-a',
        'second' => 'old-b',
        'source' => 'template',
        'destination' => null,
    ];

    public function testRecoveryTracesMatchTheContract(): void
    {
        // Keep one restorable companion write in every case. Vary the other
        // write and both move endpoints independently, including coexisting edits.
        $traces = [];
        $endpoints = [null, 'template', 'external'];
        foreach (['old-b', 'new-b', 'external'] as $second) {
            foreach ($endpoints as $source) {
                foreach ($endpoints as $destination) {
                    $traces[] = self::observeRecovery(sprintf('case-%02d', count($traces) + 1), [
                        'first' => 'new-a',
                        'second' => $second,
                        'source' => $source,
                        'destination' => $destination,
                    ]);
                }
            }
        }

        // Retain every observation even if an oracle rejects the first conflict.
        $path = getenv('SYMPLE_ANTT_TRACE');
        if (false !== $path) {
            self::export($path, $traces);
        }
        self::assertCount(27, $traces);
        foreach ($traces as $trace) {
            self::assertRecovery($trace);
        }
    }

    public function testRecorderIncludesDirectoryCreationAndFailedAttempts(): void
    {
        $workspace = TempWorkspace::create('symple-recorder');
        try {
            $store = FaultInjectingFileStore::forRoot($workspace->root);
            $store->mkdir('files');
            $this->expectException(\RuntimeException::class);
            try {
                $store->rename('missing.txt', 'files/target.txt');
            } finally {
                self::assertSame([
                    ['op' => 'mkdir', 'path' => 'files', 'faulted' => false],
                    ['op' => 'rename', 'path' => 'missing.txt', 'to' => 'files/target.txt', 'faulted' => true],
                ], $store->recordedOperations());
            }
        } finally {
            $workspace->cleanup();
        }
    }

    /**
     * @param array<string, ?string> $files
     *
     * @return array<string, mixed>
     */
    private static function observeRecovery(string $id, array $files): array
    {
        $workspace = TempWorkspace::create('symple-recovery');
        try {
            foreach (self::FILES as $key => $path) {
                if (null !== $files[$key]) {
                    $workspace->write($path, $files[$key], 0644);
                }
            }
            $disk = new LocalFileSystemStore($workspace->root);
            $journal = self::pendingJournal();
            $disk->writeAtomic(self::JOURNAL, $journal);
            $before = self::snapshot($workspace);
            self::assertSame($files + ['journal' => hash('sha256', $journal)], $before, $id);

            // Only recover() receives the observing decorator.
            $store = new FaultInjectingFileStore($disk);
            $result = (new PatchTransaction($store))->recover(self::JOURNAL);

            return [
                'id' => $id,
                'before' => $before,
                'after' => self::snapshot($workspace),
                'status' => $result->status,
                'applied' => $result->applied,
                'recovery_pending' => $result->recoveryPending,
                'journal_path' => $result->journalPath,
                'rolled_back' => $result->rolledBack,
                'failed_paths' => array_column($result->failedRestores, 'path'),
                'operations' => $store->recordedOperations(),
            ];
        } finally {
            $workspace->cleanup();
        }
    }

    /** @return array<string, ?string> */
    private static function snapshot(TempWorkspace $workspace): array
    {
        clearstatcache();
        $state = [];
        foreach (self::FILES + ['journal' => self::JOURNAL] as $key => $path) {
            $absolute = $workspace->path($path);
            self::assertFalse(is_link($absolute), $path);
            $state[$key] = null;
            if (file_exists($absolute)) {
                $bytes = file_get_contents($absolute);
                self::assertIsString($bytes, $path);
                $state[$key] = 'journal' === $key ? hash('sha256', $bytes) : $bytes;
            }
        }

        return $state;
    }

    /** @param array<string, mixed> $trace */
    private static function assertRecovery(array $trace): void
    {
        $id = $trace['id'];
        $before = $trace['before'];
        $conflicts = [];
        foreach (self::FILES as $key => $path) {
            if ('external' === $before[$key]) {
                $conflicts[] = $path;
            }
        }
        self::assertFalse($trace['applied'], $id);
        self::assertEqualsCanonicalizing($conflicts, $trace['failed_paths'], $id);
        self::assertSame([] !== $conflicts, $trace['recovery_pending'], $id);
        if ([] !== $conflicts) {
            self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $trace['status'], $id);
            self::assertSame(self::JOURNAL, $trace['journal_path'], $id);
            self::assertSame([], $trace['rolled_back'], $id);
            self::assertSame($before, $trace['after'], $id);
            self::assertSame([], $trace['operations'], 'Conflicted recovery must not attempt any mutation ('.$id.')');

            return;
        }

        self::assertSame(TransactionResult::STATUS_RECOVERED, $trace['status'], $id);
        self::assertNull($trace['journal_path'], $id);
        $cleanupOnly = 'new-b' === $before['second'] && null === $before['source'] && 'template' === $before['destination'];
        $expected = $cleanupOnly ? $before : self::ORIGINAL;
        $expected['journal'] = null;
        self::assertSame($expected, $trace['after'], $id);

        $restored = [];
        foreach (['first', 'second', 'source'] as $key) {
            if ($expected[$key] !== $before[$key]) {
                $restored[] = self::FILES[$key];
            }
        }
        self::assertEqualsCanonicalizing($restored, $trace['rolled_back'], $id);
        $operations = $trace['operations'];
        self::assertSame(['op' => 'remove', 'path' => self::JOURNAL, 'faulted' => false], array_pop($operations), $id);
        self::assertSame($cleanupOnly, [] === $operations, $id);
    }

    private static function pendingJournal(): string
    {
        $writes = [];
        foreach (['first' => 'new-a', 'second' => 'new-b'] as $key => $after) {
            $writes[] = [
                'path' => self::FILES[$key],
                'original_sha256' => hash('sha256', self::ORIGINAL[$key]),
                'after_sha256' => hash('sha256', $after),
                'original_mode' => 0644,
                'original_b64' => base64_encode(self::ORIGINAL[$key]),
            ];
        }

        return json_encode([
            'schema_version' => 1,
            'tx_id' => '0123456789abcdef',
            'state' => 'pending',
            'created_at' => '2026-01-01T00:00:00+00:00',
            'writes' => $writes,
            'moves' => [[
                'from' => self::FILES['source'],
                'to' => self::FILES['destination'],
                'original_sha256' => hash('sha256', self::ORIGINAL['source']),
                'original_mode' => 0644,
                'original_b64' => base64_encode(self::ORIGINAL['source']),
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** @param list<array<string, mixed>> $traces */
    private static function export(string $path, array $traces): void
    {
        $absolute = str_starts_with($path, '/') || ('\\' === DIRECTORY_SEPARATOR && ':\\' === substr($path, 1, 2));
        self::assertTrue($absolute, 'SYMPLE_ANTT_TRACE requires an absolute path.');
        $bytes = json_encode($traces, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $handle = fopen($path, 'xb');
        self::assertIsResource($handle, 'SYMPLE_ANTT_TRACE requires a new file.');
        try {
            self::assertSame(strlen($bytes), fwrite($handle, $bytes));
        } finally {
            fclose($handle);
        }
    }
}
