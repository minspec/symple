<?php

declare(strict_types=1);

namespace Minspec\Symple\Engine;

use Minspec\Symple\Contract\FileStore;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\TransactionResult;

/**
 * Durable journaled atomic transaction engine over FileStore.
 *
 * Writes a pre-commit recovery journal before mutating any target file,
 * verifies pre-edit SHA-256 hashes, refuses new commits when a recovery journal
 * is pending, preserves the journal on double-fault rollback failures, and
 * supports idempotent recover() retries.
 */
final class PatchTransaction
{
    private const JOURNAL_PREFIX = '.refactor-journal-';
    private const PRIVATE_JOURNAL_SUBDIR = '.refactor-journals';

    public function __construct(
        private readonly FileStore $fileStore,
        private readonly string $journalDirectory = '.symple/mago',
    ) {
    }

    /** @return list<string> */
    public function pendingJournals(): array
    {
        $files = $this->fileStore->listFiles([$this->journalDirectory], '.json');
        $journals = [];
        foreach ($files as $rel) {
            if (str_starts_with(basename($rel), self::JOURNAL_PREFIX)) {
                $journals[] = $rel;
            }
        }
        sort($journals, SORT_STRING);

        return $journals;
    }

    public function commit(PatchPlan $plan, bool $acknowledgeBlindSpots = false): TransactionResult
    {
        $pending = $this->pendingJournals();
        $blockingPending = [];
        foreach ($pending as $pendingPath) {
            $decoded = $this->readDecodedJournal($pendingPath);
            if (null !== $decoded && $this->isCommitted($decoded)) {
                try {
                    $this->fileStore->remove($pendingPath);
                    continue;
                } catch (\Throwable $e) {
                    return new TransactionResult(
                        status: TransactionResult::STATUS_REFUSED,
                        applied: false,
                        recoveryPending: false,
                        journalPath: $pendingPath,
                        errors: ['Refused commit: previously committed journal could not be cleaned up at '.$pendingPath.' (do not roll back): '.$e->getMessage()],
                        plan: $plan,
                    );
                }
            }
            $blockingPending[] = $pendingPath;
        }
        if ([] !== $blockingPending) {
            return new TransactionResult(
                status: TransactionResult::STATUS_REFUSED,
                applied: false,
                recoveryPending: true,
                journalPath: $blockingPending[0],
                errors: ['Refused commit: pending refactor recovery journal exists at '.$blockingPending[0].'. Run recover() first.'],
                plan: $plan,
            );
        }

        if ([] !== $plan->conflicts || !$plan->verifiedSyntax) {
            return new TransactionResult(
                status: TransactionResult::STATUS_REFUSED,
                applied: false,
                errors: ['Refused commit: plan has conflicts or failed syntax verification.'],
                plan: $plan,
            );
        }

        if ([] !== $plan->blindSpots && !$acknowledgeBlindSpots) {
            return new TransactionResult(
                status: TransactionResult::STATUS_REFUSED,
                applied: false,
                errors: ['Refused commit: plan has unacknowledged blind spots.'],
                plan: $plan,
            );
        }

        if ([] === $plan->writes && [] === $plan->moves) {
            return new TransactionResult(
                status: TransactionResult::STATUS_COMMITTED,
                applied: true,
                plan: $plan,
            );
        }

        // Pre-flight verification & snapshot capture BEFORE writing any journal or touching targets.
        $writeSnapshots = [];
        foreach ($plan->writes as $write) {
            if ($this->fileStore->isLink($write->path) || !$this->fileStore->isFile($write->path)) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: target is missing or not a regular file: '.$write->path],
                    plan: $plan,
                );
            }
            $currentSha = $this->fileStore->sha256($write->path);
            if (!hash_equals($write->beforeSha256, $currentSha)) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: file changed on disk since planning: '.$write->path],
                    plan: $plan,
                );
            }
            $originalBytes = $this->fileStore->read($write->path);
            if (!hash_equals($write->beforeSha256, hash('sha256', $originalBytes))) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: file changed on disk while snapshotting: '.$write->path],
                    plan: $plan,
                );
            }
            $writeSnapshots[] = [
                'path' => $write->path,
                'original_sha256' => $write->beforeSha256,
                'after_sha256' => hash('sha256', $write->afterContent),
                'original_mode' => $this->fileStore->mode($write->path),
                'original_b64' => base64_encode($originalBytes),
                'original_bytes' => $originalBytes,
            ];
        }

        $moveSnapshots = [];
        foreach ($plan->moves as $move) {
            if ($this->fileStore->isLink($move->from) || !$this->fileStore->isFile($move->from)) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: move source is missing or not a regular file: '.$move->from],
                    plan: $plan,
                );
            }
            if ($this->fileStore->exists($move->to) || $this->fileStore->isLink($move->to)) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: move destination already exists: '.$move->to],
                    plan: $plan,
                );
            }
            $currentSha = $this->fileStore->sha256($move->from);
            if (!hash_equals($move->beforeSha256, $currentSha)) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: move source changed on disk since planning: '.$move->from],
                    plan: $plan,
                );
            }
            $originalBytes = $this->fileStore->read($move->from);
            if (!hash_equals($move->beforeSha256, hash('sha256', $originalBytes))) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_REFUSED,
                    applied: false,
                    errors: ['Refused commit: move source changed on disk while snapshotting: '.$move->from],
                    plan: $plan,
                );
            }
            $moveSnapshots[] = [
                'from' => $move->from,
                'to' => $move->to,
                'original_sha256' => $move->beforeSha256,
                'original_mode' => $this->fileStore->mode($move->from),
                'original_b64' => base64_encode($originalBytes),
                'original_bytes' => $originalBytes,
            ];
        }

        // Write durable pre-commit journal inside a private 0700 directory BEFORE touching any target file.
        $txId = bin2hex(random_bytes(8));
        $privateDir = rtrim($this->journalDirectory, '/').'/'.self::PRIVATE_JOURNAL_SUBDIR;
        $journalPath = $privateDir.'/'.self::JOURNAL_PREFIX.$txId.'.json';
        $journalPayload = [
            'schema_version' => 1,
            'tx_id' => $txId,
            'state' => 'pending',
            'created_at' => gmdate('c'),
            'writes' => array_map(static fn (array $s): array => [
                'path' => $s['path'],
                'original_sha256' => $s['original_sha256'],
                'after_sha256' => $s['after_sha256'],
                'original_mode' => $s['original_mode'],
                'original_b64' => $s['original_b64'],
            ], $writeSnapshots),
            'moves' => array_map(static fn (array $s): array => [
                'from' => $s['from'],
                'to' => $s['to'],
                'original_sha256' => $s['original_sha256'],
                'original_mode' => $s['original_mode'],
                'original_b64' => $s['original_b64'],
            ], $moveSnapshots),
        ];

        $this->fileStore->mkdir($privateDir);
        $this->fileStore->writeAtomic(
            $journalPath,
            json_encode($journalPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );

        $appliedWrites = [];
        $appliedMoves = [];
        $changes = [];

        try {
            foreach ($plan->writes as $idx => $write) {
                $this->fileStore->writeAtomic($write->path, $write->afterContent);
                $appliedWrites[] = $writeSnapshots[$idx];
                $changes[] = $write->path;
            }
            foreach ($plan->moves as $idx => $move) {
                $dstDir = dirname($move->to);
                if ('.' !== $dstDir && '' !== $dstDir) {
                    $this->fileStore->mkdir($dstDir);
                }
                $this->fileStore->rename($move->from, $move->to);
                $appliedMoves[] = $moveSnapshots[$idx];
                $changes[] = $move->from;
                $changes[] = $move->to;
            }
        } catch (\Throwable $primaryError) {
            return $this->rollbackAfterFailure($journalPath, $journalPayload, $appliedWrites, $appliedMoves, $primaryError->getMessage(), $plan);
        }

        // All writes & moves succeeded. Atomically mark journal committed (scrubbing backups)
        // BEFORE removing it so a remove() failure can never cause recover() to undo committed work.
        $cleanupErrors = [];
        $remainingJournal = null;
        $markedCommitted = false;
        $committedPayload = [
            'schema_version' => 1,
            'tx_id' => $txId,
            'state' => 'committed',
            'committed_at' => gmdate('c'),
            'writes' => [],
            'moves' => [],
        ];
        try {
            $this->fileStore->writeAtomic(
                $journalPath,
                json_encode($committedPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
            );
            $markedCommitted = true;
        } catch (\Throwable $e) {
            $cleanupErrors[] = 'Committed changes, but failed to finalize journal '.$journalPath.': '.$e->getMessage();
        }
        try {
            $this->fileStore->remove($journalPath);
        } catch (\Throwable $e) {
            $remainingJournal = $journalPath;
            $cleanupErrors[] = 'Committed changes, but failed to remove journal '.$journalPath.': '.$e->getMessage();
        }
        $changes = array_values(array_unique($changes));
        sort($changes, SORT_STRING);

        $unfinalized = !$markedCommitted && null !== $remainingJournal;

        return new TransactionResult(
            status: $unfinalized ? TransactionResult::STATUS_COMMIT_UNFINALIZED : TransactionResult::STATUS_COMMITTED,
            applied: true,
            recoveryPending: $unfinalized,
            journalPath: $remainingJournal,
            changes: $changes,
            errors: $cleanupErrors,
            plan: $plan,
        );
    }

    /**
     * Idempotent recovery from a preserved journal file; safe to retry even if a
     * previous recovery attempt faulted halfway through.
     */
    public function recover(string $journalPath): TransactionResult
    {
        if (!$this->fileStore->isFile($journalPath)) {
            return new TransactionResult(
                status: TransactionResult::STATUS_REFUSED,
                applied: false,
                recoveryPending: false,
                journalPath: $journalPath,
                errors: ['Recovery journal not found: '.$journalPath],
            );
        }

        $journal = $this->readDecodedJournal($journalPath);
        if (null === $journal) {
            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                errors: ['Malformed or unreadable recovery journal: '.$journalPath],
            );
        }

        if ($this->isCommitted($journal)) {
            try {
                $this->fileStore->remove($journalPath);
            } catch (\Throwable $e) {
                return new TransactionResult(
                    status: TransactionResult::STATUS_ROLLBACK_FAILED,
                    applied: false,
                    recoveryPending: false,
                    journalPath: $journalPath,
                    failedRestores: [['path' => $journalPath, 'reason' => $e->getMessage()]],
                    errors: ['Failed to remove already-committed journal '.$journalPath.': '.$e->getMessage()],
                );
            }

            return new TransactionResult(
                status: TransactionResult::STATUS_RECOVERED,
                applied: false,
                recoveryPending: false,
                journalPath: null,
                rolledBack: [],
            );
        }

        $rolledBack = [];
        $failedRestores = [];
        $errors = [];

        $moves = $journal['moves'];
        $writes = $journal['writes'];

        // Pre-flight external-modification scan BEFORE mutating ANY file on disk.
        // If any journaled write or move was modified externally after commit/failure,
        // stop atomically with zero mutations so an unfinalized commit or crash journal
        // never gets half-rolled-back while leaving another file externally edited.
        foreach ($moves as $move) {
            $from = $move['from'];
            $to = $move['to'];
            $origSha = $move['original_sha256'];
            try {
                $fromExists = $this->fileStore->exists($from);
                $toExists = $this->fileStore->exists($to);
                if ($fromExists && !hash_equals($origSha, $this->fileStore->sha256($from))) {
                    $msg = 'Move source was externally modified after transaction failure; refusing to overwrite external edits: '.$from;
                    $failedRestores[] = ['path' => $from, 'reason' => $msg];
                    $errors[] = $msg;
                }
                if ($toExists && !hash_equals($origSha, $this->fileStore->sha256($to))) {
                    $msg = 'Move destination was externally modified after transaction failure; refusing to overwrite external edits: '.$to;
                    $failedRestores[] = ['path' => $to, 'reason' => $msg];
                    $errors[] = $msg;
                }
            } catch (\Throwable $e) {
                $failedRestores[] = ['path' => $from, 'reason' => $e->getMessage()];
                $errors[] = $e->getMessage();
            }
        }
        foreach ($writes as $write) {
            $path = $write['path'];
            $origSha = $write['original_sha256'];
            $afterSha = $write['after_sha256'];
            try {
                if ($this->fileStore->exists($path)) {
                    $currentSha = $this->fileStore->sha256($path);
                    if (!hash_equals($origSha, $currentSha) && !hash_equals($afterSha, $currentSha)) {
                        $msg = 'File was externally modified after transaction failure; refusing to overwrite external edits: '.$path;
                        $failedRestores[] = ['path' => $path, 'reason' => $msg];
                        $errors[] = $msg;
                    }
                }
            } catch (\Throwable $e) {
                $failedRestores[] = ['path' => $path, 'reason' => $e->getMessage()];
                $errors[] = $e->getMessage();
            }
        }
        if ([] !== $failedRestores) {
            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                rolledBack: [],
                failedRestores: $failedRestores,
                errors: $errors,
            );
        }

        foreach (array_reverse($moves) as $move) {
            $from = $move['from'];
            $to = $move['to'];
            $origSha = $move['original_sha256'];
            $origBytes = $move['original_bytes'];
            try {
                $fromExists = $this->fileStore->exists($from);
                $toExists = $this->fileStore->exists($to);
                if ($fromExists && !$toExists) {
                    if (!hash_equals($origSha, $this->fileStore->sha256($from))) {
                        $msg = 'Move source was externally modified after transaction failure; refusing to overwrite external edits: '.$from;
                        $failedRestores[] = ['path' => $from, 'reason' => $msg];
                        $errors[] = $msg;
                    }
                } elseif ($toExists && !$fromExists) {
                    if (!hash_equals($origSha, $this->fileStore->sha256($to))) {
                        $msg = 'Move destination was externally modified after transaction failure; refusing to overwrite external edits: '.$to;
                        $failedRestores[] = ['path' => $from, 'reason' => $msg];
                        $errors[] = $msg;
                    } else {
                        $this->fileStore->rename($to, $from);
                        $rolledBack[] = $from;
                    }
                } elseif ($fromExists && $toExists) {
                    if (!hash_equals($origSha, $this->fileStore->sha256($from)) || !hash_equals($origSha, $this->fileStore->sha256($to))) {
                        $msg = 'Move source or destination was externally modified; refusing to overwrite or remove external edits: '.$from;
                        $failedRestores[] = ['path' => $from, 'reason' => $msg];
                        $errors[] = $msg;
                    } else {
                        $this->fileStore->remove($to);
                    }
                } else {
                    $origMode = null === $move['original_mode'] ? null : $move['original_mode'] & 07777;
                    $this->fileStore->writeAtomic($from, $origBytes, $origMode);
                    $rolledBack[] = $from;
                }
            } catch (\Throwable $e) {
                $failedRestores[] = ['path' => $from, 'reason' => $e->getMessage()];
                $errors[] = $e->getMessage();
            }
        }

        foreach (array_reverse($writes) as $write) {
            $path = $write['path'];
            $origSha = $write['original_sha256'];
            $afterSha = $write['after_sha256'];
            $origMode = null === $write['original_mode'] ? null : $write['original_mode'] & 07777;
            $origBytes = $write['original_bytes'];
            try {
                if (!$this->fileStore->exists($path)) {
                    $this->fileStore->writeAtomic($path, $origBytes, $origMode);
                    $rolledBack[] = $path;
                } else {
                    $currentSha = $this->fileStore->sha256($path);
                    if (hash_equals($origSha, $currentSha)) {
                        // Already matches pre-transaction state; leave untouched.
                    } elseif (hash_equals($afterSha, $currentSha)) {
                        $this->fileStore->writeAtomic($path, $origBytes, $origMode);
                        $rolledBack[] = $path;
                    } else {
                        $msg = 'File was externally modified after transaction failure; refusing to overwrite external edits: '.$path;
                        $failedRestores[] = ['path' => $path, 'reason' => $msg];
                        $errors[] = $msg;
                    }
                }
            } catch (\Throwable $e) {
                $failedRestores[] = ['path' => $path, 'reason' => $e->getMessage()];
                $errors[] = $e->getMessage();
            }
        }

        // Verify EVERY journal entry now matches its pre-transaction SHA-256 before removing journal!
        if ([] === $failedRestores) {
            foreach ($writes as $write) {
                $path = $write['path'];
                $origSha = $write['original_sha256'];
                try {
                    if (!$this->fileStore->exists($path) || !hash_equals($origSha, $this->fileStore->sha256($path))) {
                        $failedRestores[] = ['path' => $path, 'reason' => 'Post-recovery SHA-256 verification failed.'];
                    }
                } catch (\Throwable $e) {
                    $failedRestores[] = ['path' => $path, 'reason' => 'Post-recovery verification error: '.$e->getMessage()];
                    $errors[] = $e->getMessage();
                }
            }
            foreach ($moves as $move) {
                $from = $move['from'];
                $to = $move['to'];
                $origSha = $move['original_sha256'];
                try {
                    if (!$this->fileStore->exists($from) || !hash_equals($origSha, $this->fileStore->sha256($from)) || $this->fileStore->exists($to)) {
                        $failedRestores[] = ['path' => $from, 'reason' => 'Post-recovery move verification failed.'];
                    }
                } catch (\Throwable $e) {
                    $failedRestores[] = ['path' => $from, 'reason' => 'Post-recovery move verification error: '.$e->getMessage()];
                    $errors[] = $e->getMessage();
                }
            }
        }

        if ([] !== $failedRestores) {
            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                rolledBack: array_values(array_unique($rolledBack)),
                failedRestores: $failedRestores,
                errors: $errors,
            );
        }

        try {
            $this->fileStore->remove($journalPath);
        } catch (\Throwable $e) {
            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                rolledBack: array_values(array_unique($rolledBack)),
                failedRestores: [['path' => $journalPath, 'reason' => $e->getMessage()]],
                errors: [$e->getMessage()],
            );
        }

        return new TransactionResult(
            status: TransactionResult::STATUS_RECOVERED,
            applied: false,
            recoveryPending: false,
            journalPath: null,
            rolledBack: array_values(array_unique($rolledBack)),
        );
    }

    /**
     * @param array<string, mixed>                                                   $journal
     * @param list<array{path: string, original_mode: ?int, original_bytes: string}> $appliedWrites
     * @param list<array{from: string, to: string}>                                 $appliedMoves
     */
    private function rollbackAfterFailure(
        string $journalPath,
        array $journal,
        array $appliedWrites,
        array $appliedMoves,
        string $primaryMessage,
        PatchPlan $plan,
    ): TransactionResult {
        $rolledBack = [];
        $failedRestores = [];
        $errors = [$primaryMessage];

        foreach (array_reverse($appliedMoves) as $move) {
            try {
                $this->fileStore->rename($move['to'], $move['from']);
                $rolledBack[] = $move['from'];
            } catch (\Throwable $e) {
                $failedRestores[] = ['path' => $move['from'], 'reason' => $e->getMessage()];
                $errors[] = $e->getMessage();
            }
        }

        foreach (array_reverse($appliedWrites) as $write) {
            try {
                $this->fileStore->writeAtomic($write['path'], $write['original_bytes'], $write['original_mode']);
                $rolledBack[] = $write['path'];
            } catch (\Throwable $e) {
                $failedRestores[] = ['path' => $write['path'], 'reason' => $e->getMessage()];
                $errors[] = $e->getMessage();
            }
        }

        if ([] !== $failedRestores) {
            // Double-fault: NEVER delete journal and NEVER swallow restore failures.
            // Best-effort narrow the journal to `state: "rolling_back"` with ONLY the actually-touched
            // writes/moves so subsequent recovery never touches unreached files or mistakes a failed
            // rollback for a committed transaction.
            try {
                $journal['state'] = 'rolling_back';
                $journal['writes'] = array_slice($journal['writes'], 0, count($appliedWrites));
                $journal['moves'] = array_slice($journal['moves'], 0, count($appliedMoves));
                $this->fileStore->writeAtomic(
                    $journalPath,
                    json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
                );
            } catch (\Throwable) {
                // Keep original pre-commit journal intact if narrowing fails.
            }

            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                rolledBack: array_values(array_unique($rolledBack)),
                failedRestores: $failedRestores,
                errors: $errors,
                plan: $plan,
            );
        }

        try {
            $this->fileStore->remove($journalPath);
        } catch (\Throwable $e) {
            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                rolledBack: array_values(array_unique($rolledBack)),
                failedRestores: [['path' => $journalPath, 'reason' => $e->getMessage()]],
                errors: [...$errors, $e->getMessage()],
                plan: $plan,
            );
        }

        return new TransactionResult(
            status: TransactionResult::STATUS_ROLLED_BACK,
            applied: false,
            recoveryPending: false,
            journalPath: null,
            rolledBack: array_values(array_unique($rolledBack)),
            errors: $errors,
            plan: $plan,
        );
    }

    /**
     * Validate every snapshot before allowing either cleanup or recovery.
     *
     * @return array{
     *     state: 'pending'|'rolling_back'|'committed',
     *     writes: list<array{path: string, original_sha256: string, after_sha256: string, original_bytes: string, original_mode: ?int}>,
     *     moves: list<array{from: string, to: string, original_sha256: string, original_bytes: string, original_mode: ?int}>
     * }|null
     */
    private function readDecodedJournal(string $journalPath): ?array
    {
        try {
            $journal = json_decode($this->fileStore->read($journalPath), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($journal)
            || 1 !== ($journal['schema_version'] ?? null)
            || !in_array($journal['state'] ?? null, ['pending', 'rolling_back', 'committed'], true)
            || !is_array($journal['writes'] ?? null) || !array_is_list($journal['writes'])
            || !is_array($journal['moves'] ?? null) || !array_is_list($journal['moves'])) {
            return null;
        }

        // Only the committed marker has its backups scrubbed.
        $empty = [] === $journal['writes'] && [] === $journal['moves'];
        if (('committed' === $journal['state']) !== $empty) {
            return null;
        }

        foreach ($journal['writes'] as $write) {
            $afterSha = $write['after_sha256'] ?? null;
            if (!is_string($write['path'] ?? null) || '' === $write['path']
                || !is_string($afterSha) || 64 !== strlen($afterSha) || 64 !== strspn($afterSha, '0123456789abcdef')) {
                return null;
            }
        }
        foreach ($journal['moves'] as $move) {
            if (!is_string($move['from'] ?? null) || '' === $move['from']
                || !is_string($move['to'] ?? null) || '' === $move['to']) {
                return null;
            }
        }
        foreach (['writes', 'moves'] as $group) {
            foreach ($journal[$group] as $index => $entry) {
                if (!is_string($entry['original_b64'] ?? null) || !is_string($entry['original_sha256'] ?? null)
                    || !array_key_exists('original_mode', $entry)
                    || (null !== $entry['original_mode'] && !is_int($entry['original_mode']))) {
                    return null;
                }
                $bytes = base64_decode($entry['original_b64'], true);
                if (false === $bytes || !hash_equals($entry['original_sha256'], hash('sha256', $bytes))) {
                    return null;
                }
                $journal[$group][$index]['original_bytes'] = $bytes;
                unset($journal[$group][$index]['original_b64']);
            }
        }

        return $journal;
    }

    /**
     * A pending journal can remain after finalization fails. Only clean it up
     * when every planned change is already on disk.
     *
     * @param array<string, mixed> $journal
     */
    private function isCommitted(array $journal): bool
    {
        if ('pending' !== $journal['state']) {
            return 'committed' === $journal['state'];
        }

        $hasMutatingEntry = false;
        foreach ($journal['writes'] as $write) {
            $path = $write['path'];
            $origSha = $write['original_sha256'];
            $afterSha = $write['after_sha256'];
            if ($origSha !== $afterSha) {
                $hasMutatingEntry = true;
            }
            try {
                if (!$this->fileStore->exists($path) || !hash_equals($afterSha, $this->fileStore->sha256($path))) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        foreach ($journal['moves'] as $move) {
            $from = $move['from'];
            $to = $move['to'];
            $origSha = $move['original_sha256'];
            $hasMutatingEntry = true;
            try {
                if ($this->fileStore->exists($from)
                    || !$this->fileStore->exists($to)
                    || !hash_equals($origSha, $this->fileStore->sha256($to))) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return $hasMutatingEntry;
    }
}
