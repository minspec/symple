<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\FileMove;
use Minspec\Symple\Contract\FileWrite;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Tests\Support\FaultInjectingFileStore;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class PatchTransactionFaultTest extends TestCase
{
    private TempWorkspace $workspace;

    /** @var array<string, string> */
    private array $initialContents = [];

    /** @var array<string, string> */
    private array $initialHashes = [];

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-tx-fault');
        $this->initialContents = [
            'src/A_First.php' => "<?php\ndeclare(strict_types=1);\n// first original\n",
            'src/B_Second.php' => "<?php\ndeclare(strict_types=1);\n// second original\n",
            'src/C_Third.php' => "<?php\ndeclare(strict_types=1);\n// third original\n",
            'templates/old.html.twig' => "<div>old template body</div>\n",
        ];
        $this->workspace->writeFiles($this->initialContents);
        $this->initialHashes = array_map(static fn (string $b): string => hash('sha256', $b), $this->initialContents);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testFaultOnSecondWriteRollsBackFirstWriteByteForByteAndClearsJournal(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failWriteOnPath('src/B_Second.php', occurrence: 1, message: 'Simulated EIO on write #2');

        $tx = new PatchTransaction($store);
        $result = $tx->commit($this->buildThreeWriteOneMovePlan());

        self::assertSame(TransactionResult::STATUS_ROLLED_BACK, $result->status);
        self::assertFalse($result->applied);
        self::assertFalse($result->recoveryPending);
        self::assertGreaterThanOrEqual(2, $store->writeCountForPath('src/A_First.php'));
        self::assertSame([], $tx->pendingJournals());
        $this->assertAllFilesMatchInitialState($store);
    }

    public function testFaultOnMoveAfterThreeWritesRollsBackAllWritesAndPreservesSourceTemplate(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failRenameOnPath('templates/old.html.twig', occurrence: 1, message: 'Simulated EXDEV on move');

        $tx = new PatchTransaction($store);
        $result = $tx->commit($this->buildThreeWriteOneMovePlan());

        self::assertSame(TransactionResult::STATUS_ROLLED_BACK, $result->status);
        self::assertFalse($result->applied);
        self::assertFalse($result->recoveryPending);
        self::assertGreaterThanOrEqual(2, $store->writeCountForPath('src/A_First.php'));
        self::assertGreaterThanOrEqual(2, $store->writeCountForPath('src/B_Second.php'));
        self::assertGreaterThanOrEqual(2, $store->writeCountForPath('src/C_Third.php'));
        self::assertSame([], $tx->pendingJournals());
        $this->assertAllFilesMatchInitialState($store);
    }

    public function testDoubleFaultPreservesJournalBlocksNewCommitsAndSurvivesMidRecoveryFaultForIdempotentRecovery(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failWriteOnPath('src/C_Third.php', occurrence: 1, message: 'Primary fault on write #3');
        $store->failWriteOnPath('src/A_First.php', occurrence: 2, message: 'Rollback restore fault on write #1');

        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();
        $failed = $tx->commit($plan);

        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $failed->status);
        self::assertFalse($failed->applied);
        self::assertTrue($failed->recoveryPending);
        self::assertNotNull($failed->journalPath);
        self::assertTrue($store->exists($failed->journalPath));
        self::assertContains($failed->journalPath, $tx->pendingJournals());
        self::assertContains('src/A_First.php', array_map(
            static fn (mixed $i): string => is_array($i) ? (string) ($i['path'] ?? '') : (string) $i,
            $failed->failedRestores,
        ));
        self::assertNotSame($this->initialHashes['src/A_First.php'], $store->sha256('src/A_First.php'));

        $store->clearFaults();
        $refusedCommit = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_REFUSED, $refusedCommit->status);
        self::assertTrue($refusedCommit->recoveryPending);

        $store->resetCounters();
        $store->failWriteOnPath('src/A_First.php', occurrence: 1, message: 'Transient disk error mid-recovery');
        $midRecovery = $tx->recover($failed->journalPath);
        self::assertNotSame(TransactionResult::STATUS_RECOVERED, $midRecovery->status);
        self::assertTrue($midRecovery->recoveryPending);
        self::assertTrue($store->exists($failed->journalPath));

        $store->clearFaults();
        $recovered = $tx->recover($failed->journalPath);
        self::assertSame(TransactionResult::STATUS_RECOVERED, $recovered->status);
        self::assertFalse($recovered->recoveryPending);
        self::assertFalse($store->exists($failed->journalPath));
        self::assertSame([], $tx->pendingJournals());
        $this->assertAllFilesMatchInitialState($store);
    }

    public function testConcurrentDiskModificationBetweenPlanAndCommitIsRefusedWithoutSideEffects(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();

        $concurrentContent = "<?php\ndeclare(strict_types=1);\n// edited concurrently by user\n";
        $this->workspace->write('src/B_Second.php', $concurrentContent);

        $result = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_REFUSED, $result->status);
        self::assertFalse($result->applied);
        self::assertSame([], $tx->pendingJournals());
        self::assertSame($this->initialHashes['src/A_First.php'], $store->sha256('src/A_First.php'));
        self::assertSame(hash('sha256', $concurrentContent), $store->sha256('src/B_Second.php'));
        self::assertFalse($store->exists('templates/new.html.twig'));
    }

    public function testCleanCommitAndBlindSpotAcknowledgementGate(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $tx = new PatchTransaction($store);
        $base = $this->buildThreeWriteOneMovePlan();
        $planWithBlindSpot = new PatchPlan(
            intent: $base->intent,
            writes: $base->writes,
            moves: $base->moves,
            conflicts: [],
            blindSpots: [new BlindSpot('php_ast', Plane::Disk, 'dynamic_reference', 'Dynamic render().', 'src/A_First.php')],
            verifiedSyntax: true,
        );
        self::assertFalse($planWithBlindSpot->isClean());

        $refused = $tx->commit($planWithBlindSpot, acknowledgeBlindSpots: false);
        self::assertSame(TransactionResult::STATUS_REFUSED, $refused->status);
        $this->assertAllFilesMatchInitialState($store);

        $committed = $tx->commit($planWithBlindSpot, acknowledgeBlindSpots: true);
        self::assertSame(TransactionResult::STATUS_COMMITTED, $committed->status);
        self::assertTrue($committed->applied);
        self::assertSame([], $tx->pendingJournals());
        $this->assertCommittedState($store);
    }

    public function testPostCommitJournalRemovalFailureMarksJournalCommittedAndAutoCleansOnFollowUp(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failRemoveOnCall(1, 'Simulated EACCES removing journal after commit');

        $tx = new PatchTransaction($store);
        $result = $tx->commit($this->buildThreeWriteOneMovePlan());

        self::assertSame(TransactionResult::STATUS_COMMITTED, $result->status);
        self::assertTrue($result->applied);
        self::assertFalse($result->recoveryPending);
        self::assertNotNull($result->journalPath);
        $journal = json_decode($store->read($result->journalPath), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('committed', $journal['state'] ?? null);
        self::assertSame([], $journal['writes'] ?? null);
        self::assertSame([], $journal['moves'] ?? null);
        $this->assertCommittedState($store);

        $store->clearFaults();
        $recovered = $tx->recover($result->journalPath);
        self::assertSame(TransactionResult::STATUS_RECOVERED, $recovered->status);
        self::assertSame([], $recovered->rolledBack);
        self::assertFalse($store->exists($result->journalPath));
        $this->assertCommittedState($store);

        // Stale committed journal is also auto-cleaned on a subsequent commit().
        $store->resetCounters();
        $store->failRemoveOnCall(1, 'Second EACCES');
        $r1 = $tx->commit(new PatchPlan(
            new EditIntent('rename-route', 'a', 'b'),
            [new FileWrite('src/A_First.php', 'php', $store->sha256('src/A_First.php'), "<?php\n// follow-up 1\n")],
            [],
            [],
            [],
            true,
        ));
        self::assertSame(TransactionResult::STATUS_COMMITTED, $r1->status);
        $store->clearFaults();
        $r2 = $tx->commit(new PatchPlan(
            new EditIntent('rename-route', 'b', 'c'),
            [new FileWrite('src/A_First.php', 'php', $store->sha256('src/A_First.php'), "<?php\n// follow-up 2\n")],
            [],
            [],
            [],
            true,
        ));
        self::assertSame(TransactionResult::STATUS_COMMITTED, $r2->status);
        self::assertSame([], $tx->pendingJournals());
        self::assertStringContainsString('follow-up 2', $store->read('src/A_First.php'));
    }

    public function testCommitFinalizationDoubleFailureAndInterveningEditNeverUndoCommittedWork(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failWriteOnCall(5, 'Simulated ENOSPC finalizing committed journal');
        $store->failRemoveOnCall(1, 'Simulated EACCES removing journal');

        $tx = new PatchTransaction($store);
        $committed = $tx->commit($this->buildThreeWriteOneMovePlan());
        self::assertSame(TransactionResult::STATUS_COMMIT_UNFINALIZED, $committed->status);
        self::assertTrue($committed->applied);
        self::assertTrue($committed->recoveryPending);
        self::assertNotNull($committed->journalPath);

        $faultedOps = array_values(array_filter(
            $store->recordedOperations(),
            static fn (array $op): bool => true === $op['faulted'] && $op['path'] === $committed->journalPath,
        ));
        self::assertSame(['writeAtomic', 'remove'], array_column($faultedOps, 'op'));
        $this->assertCommittedState($store);

        // Intervening developer edit on C before recovery -> fresh tx MUST fail closed before mutating A/B/move!
        $laterEditC = "<?php\ndeclare(strict_types=1);\n// subsequent developer edit on C\n";
        $this->workspace->write('src/C_Third.php', $laterEditC);
        $store->clearFaults();
        $freshTx = new PatchTransaction($store);
        $refused = $freshTx->recover($committed->journalPath);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $refused->status);
        self::assertSame([], $refused->rolledBack);
        self::assertStringContainsString('first updated', $store->read('src/A_First.php'));
        self::assertStringContainsString('second updated', $store->read('src/B_Second.php'));
        self::assertSame($laterEditC, $store->read('src/C_Third.php'));
        self::assertTrue($store->exists('templates/new.html.twig'));

        // Restore C to exact committed bytes -> recovery recognizes committed state and cleans journal only!
        $this->workspace->write('src/C_Third.php', "<?php\ndeclare(strict_types=1);\n// third updated\n");
        $recovered = $freshTx->recover($committed->journalPath);
        self::assertSame(TransactionResult::STATUS_RECOVERED, $recovered->status);
        self::assertSame([], $recovered->rolledBack);
        self::assertFalse($store->exists($committed->journalPath));
        $this->assertCommittedState($store);
    }

    public function testIncompleteJournalsBlockCommitsAndRecoveryWithoutTouchingFiles(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failWriteOnCall(5)->failRemoveOnCall(1);
        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();
        $result = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_COMMIT_UNFINALIZED, $result->status);
        self::assertNotNull($result->journalPath);
        $path = $result->journalPath;
        $journal = json_decode($store->read($path), true, 64, JSON_THROW_ON_ERROR);
        $store->clearFaults();

        $followUp = new PatchPlan(
            new EditIntent('rename-route', 'a', 'b'),
            [new FileWrite('src/A_First.php', 'php', $store->sha256('src/A_First.php'), "<?php\n// follow-up\n")],
        );
        $missingState = $missingHash = $missingMode = $badHash = $badBackup = $journal;
        unset($missingState['state'], $missingHash['writes'][2]['after_sha256'], $missingMode['moves'][0]['original_mode']);
        $badHash['writes'][2]['after_sha256'] = str_repeat('z', 64);
        $badBackup['writes'][2]['original_b64'] = base64_encode('wrong contents');

        foreach ([
            'missing state' => $missingState,
            'unknown state' => ['state' => 'unknown'] + $journal,
            'unscrubbed committed journal' => ['state' => 'committed'] + $journal,
            'missing write hash' => $missingHash,
            'missing original mode' => $missingMode,
            'non-hex write hash' => $badHash,
            'mismatched snapshot' => $badBackup,
            'missing rollback hash' => ['state' => 'rolling_back'] + $missingHash,
        ] as $case => $invalid) {
            $target = $plan->writes[2];
            $this->workspace->write($target->path, 'rolling_back' === ($invalid['state'] ?? null)
                ? "<?php\n// subsequent developer edit\n"
                : $target->afterContent);
            $this->workspace->writeJson($path, $invalid);
            $before = $this->workspace->snapshot();
            $blocked = $tx->commit($followUp);
            self::assertSame(TransactionResult::STATUS_REFUSED, $blocked->status, $case);
            self::assertTrue($blocked->recoveryPending, $case);
            $recovery = $tx->recover($path);
            self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $recovery->status, $case);
            self::assertTrue($recovery->recoveryPending, $case);
            self::assertStringStartsWith('Malformed', $recovery->errors[0], $case);
            self::assertSame([], $recovery->rolledBack, $case);
            self::assertSame($before, $this->workspace->snapshot(), $case);
        }

        // A valid pending journal whose changes all landed only needs cleanup.
        $this->workspace->write($plan->writes[2]->path, $plan->writes[2]->afterContent);
        $this->workspace->writeJson($path, $journal);
        self::assertSame(TransactionResult::STATUS_COMMITTED, $tx->commit($followUp)->status);
        self::assertSame([], $tx->pendingJournals());
    }

    public function testRecoveryPreservesExternalEditsToUnreachedTouchedAndHardCrashFiles(): void
    {
        // Case A: external edit on unreached C while touched A rolls back.
        $store = FaultInjectingFileStore::forRoot($this->workspace->root);
        $store->failWriteOnPath('src/B_Second.php', occurrence: 1, message: 'Primary fault on B');
        $store->failWriteOnPath('src/A_First.php', occurrence: 2, message: 'Rollback fault on A');

        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();
        $failed = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $failed->status);
        self::assertNotNull($failed->journalPath);

        $externalC = "<?php\ndeclare(strict_types=1);\n// unrelated external edit on C\n";
        $this->workspace->write('src/C_Third.php', $externalC);

        $store->clearFaults();
        self::assertSame(TransactionResult::STATUS_RECOVERED, $tx->recover($failed->journalPath)->status);
        self::assertSame($this->initialContents['src/A_First.php'], $store->read('src/A_First.php'));
        self::assertSame($externalC, $store->read('src/C_Third.php'));

        // Case B: external edit on touched A fails closed without overwriting.
        $this->workspace->write('src/C_Third.php', $this->initialContents['src/C_Third.php']);
        $store->resetCounters();
        $store->failWriteOnPath('src/B_Second.php', occurrence: 1, message: 'Primary fault on B');
        $store->failWriteOnPath('src/A_First.php', occurrence: 2, message: 'Rollback fault on A');
        $failed2 = $tx->commit($plan);
        self::assertNotNull($failed2->journalPath);

        $manualEditA = "<?php\ndeclare(strict_types=1);\n// manual developer edit on A\n";
        $this->workspace->write('src/A_First.php', $manualEditA);
        $store->clearFaults();
        $conflict = $tx->recover($failed2->journalPath);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $conflict->status);
        self::assertSame($manualEditA, $store->read('src/A_First.php'));

        // Case C: hard SIGKILL crash leaving raw pending journal + external edit on C -> stops before mutating A!
        $store->remove($failed2->journalPath);
        $afterA = "<?php\ndeclare(strict_types=1);\n// first updated\n";
        $afterC = "<?php\ndeclare(strict_types=1);\n// third updated\n";
        $this->workspace->writeFiles(['src/A_First.php' => $afterA, 'src/C_Third.php' => $externalC]);
        $rawCrashJournal = '.symple/mago/.refactor-journals/.refactor-journal-crash.json';
        $store->mkdir('.symple/mago/.refactor-journals');
        $store->writeAtomic($rawCrashJournal, json_encode([
            'schema_version' => 1,
            'tx_id' => 'crash001',
            'state' => 'pending',
            'created_at' => '2026-12-20T00:00:00+00:00',
            'writes' => [
                ['path' => 'src/A_First.php', 'original_sha256' => $this->initialHashes['src/A_First.php'], 'after_sha256' => hash('sha256', $afterA), 'original_mode' => 0644, 'original_b64' => base64_encode($this->initialContents['src/A_First.php'])],
                ['path' => 'src/C_Third.php', 'original_sha256' => $this->initialHashes['src/C_Third.php'], 'after_sha256' => hash('sha256', $afterC), 'original_mode' => 0644, 'original_b64' => base64_encode($this->initialContents['src/C_Third.php'])],
            ],
            'moves' => [],
        ], JSON_THROW_ON_ERROR)."\n");

        $crashRecover = $tx->recover($rawCrashJournal);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $crashRecover->status);
        self::assertSame([], $crashRecover->rolledBack);
        self::assertSame($afterA, $store->read('src/A_First.php'));
        self::assertSame($externalC, $store->read('src/C_Third.php'));

        // Case D: external edit on a journaled move source (`from`) after crash aborts in pre-flight BEFORE mutating companion writes!
        $externalTemplate = "{# manual developer edit on templates/old.html.twig #}\n";
        $this->workspace->write('templates/old.html.twig', $externalTemplate);
        $moveCrashJournal = '.symple/mago/.refactor-journals/.refactor-journal-move-crash.json';
        $store->writeAtomic($moveCrashJournal, json_encode([
            'schema_version' => 1,
            'tx_id' => 'movecrash001',
            'state' => 'pending',
            'created_at' => '2026-12-20T00:00:00+00:00',
            'writes' => [
                ['path' => 'src/A_First.php', 'original_sha256' => $this->initialHashes['src/A_First.php'], 'after_sha256' => hash('sha256', $afterA), 'original_mode' => 0644, 'original_b64' => base64_encode($this->initialContents['src/A_First.php'])],
            ],
            'moves' => [[
                'from' => 'templates/old.html.twig',
                'to' => 'templates/new.html.twig',
                'original_sha256' => $this->initialHashes['templates/old.html.twig'],
                'original_mode' => 0644,
                'original_b64' => base64_encode($this->initialContents['templates/old.html.twig']),
            ]],
        ], JSON_THROW_ON_ERROR)."\n");

        $moveConflict = $tx->recover($moveCrashJournal);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $moveConflict->status);
        self::assertTrue($moveConflict->recoveryPending);
        self::assertSame([], $moveConflict->rolledBack);
        self::assertSame($afterA, $store->read('src/A_First.php'));
        self::assertSame($externalTemplate, $store->read('templates/old.html.twig'));
    }

    public function testLocalFileSystemStoreRejectsSymlinkEscapesMalformedJournalsAndPreservesPosixModes(): void
    {
        $outside = $this->workspace->base.'/outside';
        mkdir($outside, 0777, true);
        $victim = $outside.'/victim.txt';
        file_put_contents($victim, "outside-secret\n");
        symlink($outside, $this->workspace->path('src/link'));

        $store = new LocalFileSystemStore($this->workspace->root);
        self::assertFalse($store->exists('src/link/victim.txt'));
        foreach ([
            static fn () => $store->remove('src/link/victim.txt'),
            static fn () => $store->rename('src/link/victim.txt', 'src/stolen.txt'),
            static fn () => $store->writeAtomic('src/link/injected.txt', 'pwned'),
        ] as $op) {
            try {
                $op();
                self::fail('Expected symlink escape to throw RuntimeException.');
            } catch (\RuntimeException) {
                self::assertFileExists($victim);
            }
        }
        self::assertFileDoesNotExist($outside.'/injected.txt');

        // Malformed journal must fail closed and never be deleted.
        $corrupt = '.symple/mago/.refactor-journal-corrupt.json';
        $store->writeAtomic($corrupt, "{}\n");
        $tx = new PatchTransaction($store);
        $res = $tx->recover($corrupt);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $res->status);
        self::assertTrue($res->recoveryPending);
        self::assertTrue($store->exists($corrupt));
        $store->remove($corrupt);

        if (DIRECTORY_SEPARATOR === '\\') {
            return;
        }

        // POSIX modes: existing 0600 & 0755 preserved, journal dir=0700 & file=0600, deleted 0600 recreated as 0600.
        $this->workspace->write('src/Secret.php', "<?php\n// secret v1\n", 0600);
        $this->workspace->write('bin/helper.php', "#!/usr/bin/env php\n<?php\n// exec v1\n", 0755);
        $store->writeAtomic('src/Secret.php', "<?php\n// secret v2\n");
        $store->writeAtomic('bin/helper.php', "#!/usr/bin/env php\n<?php\n// exec v2\n");
        clearstatcache(true);
        self::assertSame(0600, fileperms($this->workspace->path('src/Secret.php')) & 0777);
        self::assertSame(0755, fileperms($this->workspace->path('bin/helper.php')) & 0777);

        $prevUmask = umask(0022);
        try {
            $faultStore = new FaultInjectingFileStore($store);
            $faultStore->failWriteOnPath('bin/helper.php', occurrence: 1, message: 'Primary');
            $faultStore->failWriteOnPath('src/Secret.php', occurrence: 2, message: 'Rollback');
            $ftx = new PatchTransaction($faultStore);
            $failed = $ftx->commit(new PatchPlan(
                new EditIntent('rename-route', 'a', 'b'),
                [
                    new FileWrite('src/Secret.php', 'php', $store->sha256('src/Secret.php'), "<?php\n// secret v3\n"),
                    new FileWrite('bin/helper.php', 'php', $store->sha256('bin/helper.php'), "#!/usr/bin/env php\n<?php\n// exec v3\n"),
                ],
                [],
                [],
                [],
                true,
            ));
            self::assertNotNull($failed->journalPath);
            $journalAbs = $this->workspace->path($failed->journalPath);
            clearstatcache(true);
            self::assertSame(0700, fileperms(dirname($journalAbs)) & 0777);
            self::assertSame(0600, fileperms($journalAbs) & 0777);

            unlink($this->workspace->path('src/Secret.php'));
            $faultStore->clearFaults();
            self::assertSame(TransactionResult::STATUS_RECOVERED, $ftx->recover($failed->journalPath)->status);
            clearstatcache(true);
            self::assertSame(0600, fileperms($this->workspace->path('src/Secret.php')) & 0777);
        } finally {
            umask($prevUmask);
        }
    }

    private function buildThreeWriteOneMovePlan(): PatchPlan
    {
        return new PatchPlan(
            intent: new EditIntent('rename-template', 'old.html.twig', 'new.html.twig'),
            writes: [
                new FileWrite('src/A_First.php', 'php', $this->initialHashes['src/A_First.php'], "<?php\ndeclare(strict_types=1);\n// first updated\n"),
                new FileWrite('src/B_Second.php', 'php', $this->initialHashes['src/B_Second.php'], "<?php\ndeclare(strict_types=1);\n// second updated\n"),
                new FileWrite('src/C_Third.php', 'php', $this->initialHashes['src/C_Third.php'], "<?php\ndeclare(strict_types=1);\n// third updated\n"),
            ],
            moves: [new FileMove('templates/old.html.twig', 'templates/new.html.twig', $this->initialHashes['templates/old.html.twig'])],
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );
    }

    private function assertAllFilesMatchInitialState(FaultInjectingFileStore $store): void
    {
        foreach ($this->initialContents as $rel => $bytes) {
            self::assertSame($bytes, $store->read($rel), 'File bytes diverged: '.$rel);
        }
        self::assertFalse($store->exists('templates/new.html.twig'));
    }

    private function assertCommittedState(FaultInjectingFileStore $store): void
    {
        self::assertStringContainsString('first updated', $store->read('src/A_First.php'));
        self::assertStringContainsString('second updated', $store->read('src/B_Second.php'));
        self::assertStringContainsString('third updated', $store->read('src/C_Third.php'));
        self::assertFalse($store->exists('templates/old.html.twig'));
        self::assertSame($this->initialContents['templates/old.html.twig'], $store->read('templates/new.html.twig'));
    }
}
