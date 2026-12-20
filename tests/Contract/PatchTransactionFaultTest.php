<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\FileMove;
use Minspec\Symple\Contract\FileWrite;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Engine\PatchTransaction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PatchTransactionFaultTest extends TestCase
{
    private string $directory;
    private string $root;

    /** @var array<string, string> */
    private array $initialContents = [];

    /** @var array<string, string> */
    private array $initialHashes = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-tx-fault-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);

        $this->initialContents = [
            'src/A_First.php' => "<?php\ndeclare(strict_types=1);\n// first original\n",
            'src/B_Second.php' => "<?php\ndeclare(strict_types=1);\n// second original\n",
            'src/C_Third.php' => "<?php\ndeclare(strict_types=1);\n// third original\n",
            'templates/old.html.twig' => "<div>old template body</div>\n",
        ];
        $this->initialHashes = [];
        foreach ($this->initialContents as $rel => $bytes) {
            $abs = $this->root.'/'.$rel;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $bytes);
            $this->initialHashes[$rel] = hash('sha256', $bytes);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testFaultOnSecondWriteRollsBackFirstWriteByteForByteAndClearsJournal(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->root);
        $store->failWriteOnPath('src/B_Second.php', occurrence: 1, message: 'Simulated EIO on write #2');

        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();

        $result = $tx->commit($plan);

        self::assertSame(TransactionResult::STATUS_ROLLED_BACK, $result->status);
        self::assertFalse($result->applied);
        self::assertFalse($result->recoveryPending);
        self::assertGreaterThanOrEqual(2, $store->writeCountForPath('src/A_First.php'), 'Write #1 must have been written and then rolled back.');
        self::assertSame([], $tx->pendingJournals());
        $this->assertAllFilesMatchInitialState($store);
    }

    public function testFaultOnMoveAfterThreeWritesRollsBackAllWritesAndPreservesSourceTemplate(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->root);
        $store->failRenameOnPath('templates/old.html.twig', occurrence: 1, message: 'Simulated EXDEV on move');

        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();

        $result = $tx->commit($plan);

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
        $store = FaultInjectingFileStore::forRoot($this->root);
        // Fault #1: fail during write #3 (after writes #1 and #2 succeeded).
        $store->failWriteOnPath('src/C_Third.php', occurrence: 1, message: 'Primary fault on write #3');
        // Fault #2: fail while rolling back write #1 (its 2nd writeAtomic call).
        $store->failWriteOnPath('src/A_First.php', occurrence: 2, message: 'Rollback restore fault on write #1');

        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();

        $failed = $tx->commit($plan);

        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $failed->status);
        self::assertFalse($failed->applied);
        self::assertTrue($failed->recoveryPending);
        self::assertNotNull($failed->journalPath);
        self::assertTrue($store->exists($failed->journalPath), 'Journal must be preserved on disk when rollback fails.');
        self::assertContains($failed->journalPath, $tx->pendingJournals());

        $failedPaths = array_map(
            static fn (mixed $item): string => is_array($item) ? (string) ($item['path'] ?? '') : (string) $item,
            $failed->failedRestores,
        );
        self::assertContains('src/A_First.php', $failedPaths, 'failedRestores must record write #1 (src/A_First.php).');

        // Confirm write #1 actually remained mutated on disk after its rollback restore failed.
        self::assertNotSame($this->initialHashes['src/A_First.php'], $store->sha256('src/A_First.php'));

        // A second commit() while recovery journal is pending MUST be refused with recoveryPending=true.
        $store->clearFaults();
        $refusedCommit = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_REFUSED, $refusedCommit->status);
        self::assertFalse($refusedCommit->applied);
        self::assertTrue($refusedCommit->recoveryPending);
        self::assertTrue($store->exists($failed->journalPath));

        // Inject a transient fault MID-RECOVERY on src/A_First.php -> journal stays intact for retry!
        $store->resetCounters();
        $store->failWriteOnPath('src/A_First.php', occurrence: 1, message: 'Transient disk error mid-recovery');
        $midRecovery = $tx->recover($failed->journalPath);
        self::assertNotSame(TransactionResult::STATUS_RECOVERED, $midRecovery->status);
        self::assertTrue($midRecovery->recoveryPending);
        self::assertTrue($store->exists($failed->journalPath), 'Journal must survive a failed recovery attempt.');
        self::assertContains($failed->journalPath, $tx->pendingJournals());

        // Clear faults and re-run recover() -> idempotent full restoration + journal deletion!
        $store->clearFaults();
        $recovered = $tx->recover($failed->journalPath);
        self::assertSame(TransactionResult::STATUS_RECOVERED, $recovered->status);
        self::assertFalse($recovered->applied);
        self::assertFalse($recovered->recoveryPending);
        self::assertFalse($store->exists($failed->journalPath), 'Journal must be deleted after successful recovery.');
        self::assertSame([], $tx->pendingJournals());
        $this->assertAllFilesMatchInitialState($store);
    }

    public function testConcurrentDiskModificationBetweenPlanAndCommitIsRefusedWithoutSideEffects(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->root);
        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();

        // Simulate concurrent external editor modifying src/B_Second.php after planning.
        $concurrentContent = "<?php\ndeclare(strict_types=1);\n// edited concurrently by user\n";
        file_put_contents($this->root.'/src/B_Second.php', $concurrentContent);
        $concurrentHash = hash('sha256', $concurrentContent);

        $result = $tx->commit($plan);

        self::assertSame(TransactionResult::STATUS_REFUSED, $result->status);
        self::assertFalse($result->applied);
        self::assertFalse($result->recoveryPending);
        self::assertSame([], $tx->pendingJournals());

        // Zero planned files modified; concurrent edit preserved untouched.
        self::assertSame($this->initialHashes['src/A_First.php'], $store->sha256('src/A_First.php'));
        self::assertSame($concurrentHash, $store->sha256('src/B_Second.php'));
        self::assertSame($this->initialHashes['src/C_Third.php'], $store->sha256('src/C_Third.php'));
        self::assertSame($this->initialHashes['templates/old.html.twig'], $store->sha256('templates/old.html.twig'));
        self::assertFalse($store->exists('templates/new.html.twig'));
    }

    public function testCleanCommitAndBlindSpotAcknowledgementGate(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->root);
        $tx = new PatchTransaction($store);

        // Plan with unacknowledged blind spots refuses commit.
        $planWithBlindSpot = new PatchPlan(
            intent: new EditIntent('rename-template', 'old.html.twig', 'new.html.twig'),
            writes: $this->buildThreeWriteOneMovePlan()->writes,
            moves: $this->buildThreeWriteOneMovePlan()->moves,
            conflicts: [],
            blindSpots: [
                new BlindSpot('php_ast', Plane::Disk, 'dynamic_reference', 'Dynamic render() expression.', 'src/A_First.php'),
            ],
            verifiedSyntax: true,
        );
        self::assertFalse($planWithBlindSpot->isClean());

        $refused = $tx->commit($planWithBlindSpot, acknowledgeBlindSpots: false);
        self::assertSame(TransactionResult::STATUS_REFUSED, $refused->status);
        self::assertFalse($refused->applied);
        $this->assertAllFilesMatchInitialState($store);

        // Acknowledging blind spots commits all writes and move cleanly with zero leftover journals.
        $committed = $tx->commit($planWithBlindSpot, acknowledgeBlindSpots: true);
        self::assertSame(TransactionResult::STATUS_COMMITTED, $committed->status);
        self::assertTrue($committed->applied);
        self::assertFalse($committed->recoveryPending);
        self::assertSame([], $tx->pendingJournals());
        self::assertStringContainsString('first updated', $store->read('src/A_First.php'));
        self::assertStringContainsString('second updated', $store->read('src/B_Second.php'));
        self::assertStringContainsString('third updated', $store->read('src/C_Third.php'));
        self::assertFalse($store->exists('templates/old.html.twig'));
        self::assertTrue($store->exists('templates/new.html.twig'));
        self::assertSame($this->initialContents['templates/old.html.twig'], $store->read('templates/new.html.twig'));
    }

    public function testPostCommitJournalRemovalFailureMarksJournalCommittedAndRecoverNeverUndoesCommittedWork(): void
    {
        $store = FaultInjectingFileStore::forRoot($this->root);
        $store->failRemoveOnCall(1, 'Simulated EACCES removing journal after commit');

        $tx = new PatchTransaction($store);
        $plan = $this->buildThreeWriteOneMovePlan();

        $result = $tx->commit($plan);

        self::assertSame(TransactionResult::STATUS_COMMITTED, $result->status);
        self::assertTrue($result->applied);
        self::assertFalse($result->recoveryPending);
        self::assertNotNull($result->journalPath);
        self::assertNotEmpty($result->errors);
        self::assertTrue($store->exists($result->journalPath));

        // The leftover journal MUST be marked committed with backups scrubbed.
        $journal = json_decode($store->read($result->journalPath), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('committed', $journal['state'] ?? null);
        self::assertSame([], $journal['writes'] ?? null);
        self::assertSame([], $journal['moves'] ?? null);

        // All committed edits and move are live on disk.
        self::assertStringContainsString('first updated', $store->read('src/A_First.php'));
        self::assertStringContainsString('second updated', $store->read('src/B_Second.php'));
        self::assertStringContainsString('third updated', $store->read('src/C_Third.php'));
        self::assertFalse($store->exists('templates/old.html.twig'));
        self::assertTrue($store->exists('templates/new.html.twig'));

        // Calling recover() on a committed journal MUST clean up ONLY and NEVER undo the commit!
        $store->clearFaults();
        $recovered = $tx->recover($result->journalPath);
        self::assertSame(TransactionResult::STATUS_RECOVERED, $recovered->status);
        self::assertFalse($recovered->recoveryPending);
        self::assertSame([], $recovered->rolledBack);
        self::assertFalse($store->exists($result->journalPath));
        self::assertSame([], $tx->pendingJournals());
        self::assertStringContainsString('first updated', $store->read('src/A_First.php'));
        self::assertStringContainsString('second updated', $store->read('src/B_Second.php'));
        self::assertStringContainsString('third updated', $store->read('src/C_Third.php'));
        self::assertFalse($store->exists('templates/old.html.twig'));
        self::assertTrue($store->exists('templates/new.html.twig'));

        // Verify a stale committed journal is also auto-cleaned on a subsequent commit().
        $store->resetCounters();
        $store->failRemoveOnCall(1, 'Second simulated EACCES removing journal');
        $followUp1 = new PatchPlan(
            intent: new EditIntent('rename-route', 'a', 'b'),
            writes: [
                new FileWrite(
                    path: 'src/A_First.php',
                    layer: 'php',
                    beforeSha256: $store->sha256('src/A_First.php'),
                    afterContent: "<?php\ndeclare(strict_types=1);\n// first follow-up 1\n",
                ),
            ],
            moves: [],
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );
        $r1 = $tx->commit($followUp1);
        self::assertSame(TransactionResult::STATUS_COMMITTED, $r1->status);
        self::assertNotNull($r1->journalPath);

        $store->clearFaults();
        $followUp2 = new PatchPlan(
            intent: new EditIntent('rename-route', 'b', 'c'),
            writes: [
                new FileWrite(
                    path: 'src/A_First.php',
                    layer: 'php',
                    beforeSha256: $store->sha256('src/A_First.php'),
                    afterContent: "<?php\ndeclare(strict_types=1);\n// first follow-up 2\n",
                ),
            ],
            moves: [],
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );
        $r2 = $tx->commit($followUp2);
        self::assertSame(TransactionResult::STATUS_COMMITTED, $r2->status);
        self::assertSame([], $tx->pendingJournals());
        self::assertStringContainsString('first follow-up 2', $store->read('src/A_First.php'));
    }

    private function buildThreeWriteOneMovePlan(): PatchPlan
    {
        return new PatchPlan(
            intent: new EditIntent('rename-template', 'old.html.twig', 'new.html.twig'),
            writes: [
                new FileWrite(
                    path: 'src/A_First.php',
                    layer: 'php',
                    beforeSha256: $this->initialHashes['src/A_First.php'],
                    afterContent: "<?php\ndeclare(strict_types=1);\n// first updated\n",
                ),
                new FileWrite(
                    path: 'src/B_Second.php',
                    layer: 'php',
                    beforeSha256: $this->initialHashes['src/B_Second.php'],
                    afterContent: "<?php\ndeclare(strict_types=1);\n// second updated\n",
                ),
                new FileWrite(
                    path: 'src/C_Third.php',
                    layer: 'php',
                    beforeSha256: $this->initialHashes['src/C_Third.php'],
                    afterContent: "<?php\ndeclare(strict_types=1);\n// third updated\n",
                ),
            ],
            moves: [
                new FileMove(
                    from: 'templates/old.html.twig',
                    to: 'templates/new.html.twig',
                    beforeSha256: $this->initialHashes['templates/old.html.twig'],
                ),
            ],
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );
    }

    private function assertAllFilesMatchInitialState(FaultInjectingFileStore $store): void
    {
        foreach ($this->initialContents as $rel => $bytes) {
            self::assertTrue($store->exists($rel), 'Expected file to exist after rollback/recovery: '.$rel);
            self::assertSame($bytes, $store->read($rel), 'File bytes diverged from pre-transaction state: '.$rel);
            self::assertSame($this->initialHashes[$rel], $store->sha256($rel), 'File SHA-256 diverged: '.$rel);
        }
        self::assertFalse($store->exists('templates/new.html.twig'), 'Uncommitted move target must not exist.');
    }
}
