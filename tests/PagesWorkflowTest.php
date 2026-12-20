<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

final class PagesWorkflowTest extends TestCase
{
    public function testOnlyANewPublicationCallsPages(): void
    {
        $pages = Yaml::parseFile(__DIR__.'/../.github/workflows/release.yml')['jobs']['pages'];

        self::assertSame("needs.release.outputs.published == 'true'", $pages['if']);
        self::assertSame('${{ needs.check.outputs.newest }}', $pages['with']['release']);
        self::assertSame('${{ needs.release.outputs.published_commit }}', $pages['with']['commit']);
    }

    public function testBothTriggersUseTheReleaseEvenWhenMainHasAdvanced(): void
    {
        foreach ([40, 64] as $length) {
            $commit = str_repeat('a', $length);
            foreach (['identical', 'behind'] as $compareStatus) {
                foreach ([['', ''], ['1.2.3', $commit]] as [$version, $expected]) {
                    $process = $this->runStep('resolve', $commit, $version, $expected, compareStatus: $compareStatus);
                    self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
                    self::assertStringContainsString("version=1.2.3\n", $process->getOutput());
                    self::assertStringContainsString("commit=$commit\n", $process->getOutput());
                }
                self::assertTrue($this->runStep('deploy', $commit, '1.2.3', $commit, compareStatus: $compareStatus)->isSuccessful());
            }
        }
    }

    public function testNoFallbackForMissingOrInvalidReleaseMetadata(): void
    {
        $commit = str_repeat('a', 40);
        foreach (['', 'main', '1.2.3-rc1'] as $version) {
            self::assertFalse($this->runStep('resolve', $commit, latest: $version)->isSuccessful());
        }
        self::assertFalse($this->runStep('resolve', 'bad-commit')->isSuccessful());
        self::assertFalse($this->runStep('resolve', str_repeat('a', 41))->isSuccessful());
    }

    public function testStaleReleaseOrRetagStopsBothSelectionAndDeployment(): void
    {
        $commit = str_repeat('a', 40);
        foreach (['resolve', 'deploy'] as $job) {
            self::assertFalse($this->runStep($job, $commit, '1.2.2', $commit)->isSuccessful());
            self::assertFalse($this->runStep($job, $commit, '1.2.3', str_repeat('b', 40))->isSuccessful());
        }
    }

    public function testOffMainReleaseCommitIsRefusedInResolveAndDeploy(): void
    {
        $commit = str_repeat('a', 40);
        foreach (['ahead', 'diverged', '', 'unknown'] as $compareStatus) {
            foreach (['resolve', 'deploy'] as $job) {
                $process = $this->runStep($job, $commit, '1.2.3', $commit, compareStatus: $compareStatus);
                self::assertFalse($process->isSuccessful(), "Expected $job to reject compare status '$compareStatus'.");
            }
            // Manual dispatch (empty caller inputs) must also reject off-main tags.
            $manual = $this->runStep('resolve', $commit, '', '', compareStatus: $compareStatus);
            self::assertFalse($manual->isSuccessful(), "Expected manual resolve to reject compare status '$compareStatus'.");
        }
    }

    public function testBuildChecksOutProtectedMainAndRefusesForceMovedOrUnauthorizedTags(): void
    {
        $build = Yaml::parseFile(__DIR__.'/../.github/workflows/pages.yml')['jobs']['build'];
        $checkout = $build['steps'][0];
        self::assertSame('main', $checkout['with']['ref'] ?? null);
        self::assertSame(0, $checkout['with']['fetch-depth'] ?? null);
        self::assertTrue($checkout['with']['fetch-tags'] ?? false);

        $verifyStep = array_column($build['steps'], null, 'id')['verify'];

        foreach (['sha1', 'sha256'] as $objectFormat) {
            $repo = sys_get_temp_dir().'/symple-pages-test-'.bin2hex(random_bytes(6));
            mkdir($repo.'/scripts', 0777, true);
            try {
                copy(__DIR__.'/../scripts/release-plan.sh', $repo.'/scripts/release-plan.sh');
                chmod($repo.'/scripts/release-plan.sh', 0755);

                $this->git($repo, ['init', '-b', 'main', '--object-format='.$objectFormat]);
                $this->git($repo, ['config', 'user.name', 'Test Maintainer']);
                $this->git($repo, ['config', 'user.email', 'maintainer@example.invalid']);

                file_put_contents($repo.'/CHANGELOG.md', "# Changelog\n\n## [1.2.3] - 2026-12-15\n\n- Release note.\n");
                $this->git($repo, ['add', 'scripts/release-plan.sh', 'CHANGELOG.md']);
                $this->git($repo, ['commit', '-m', 'chore(release): prepare 1.2.3']);
                $releaseCommit = $this->git($repo, ['rev-parse', 'HEAD']);
                $this->git($repo, ['tag', '-a', '1.2.3', $releaseCommit, '-m', '1.2.3']);

                // Advance main with a subsequent non-release commit.
                file_put_contents($repo.'/README.md', "# Updated\n");
                $this->git($repo, ['add', 'README.md']);
                $this->git($repo, ['commit', '-m', 'docs: advance main']);
                $mainHead = $this->git($repo, ['rev-parse', 'HEAD']);

                // Create an unreviewed side-branch commit NOT on protected main.
                $this->git($repo, ['checkout', '-b', 'unreviewed', $releaseCommit]);
                file_put_contents($repo.'/README.md', "# Attacker payload\n");
                $this->git($repo, ['add', 'README.md']);
                $this->git($repo, ['commit', '-m', 'attacker commit']);
                $attackerCommit = $this->git($repo, ['rev-parse', 'HEAD']);

                // Return to protected main before exercising build verification.
                $this->git($repo, ['checkout', 'main']);

                // 1. Force-moved tag pointing off main MUST be refused without leaving main.
                $this->git($repo, ['tag', '-f', '1.2.3', $attackerCommit]);
                $offMain = $this->runBuildVerify($repo, $verifyStep['run'], '1.2.3', $attackerCommit);
                self::assertFalse($offMain->isSuccessful(), $offMain->getOutput().$offMain->getErrorOutput());
                self::assertSame($mainHead, $this->git($repo, ['rev-parse', 'HEAD']));

                // 2. Force-moved tag pointing to a different commit ON main MUST be refused by release-plan.sh.
                $this->git($repo, ['tag', '-f', '1.2.3', $mainHead]);
                $wrongMainCommit = $this->runBuildVerify($repo, $verifyStep['run'], '1.2.3', $mainHead);
                self::assertFalse($wrongMainCommit->isSuccessful(), $wrongMainCommit->getOutput().$wrongMainCommit->getErrorOutput());
                self::assertSame($mainHead, $this->git($repo, ['rev-parse', 'HEAD']));

                // 3. Forged version absent from main's CHANGELOG.md MUST be refused.
                $this->git($repo, ['tag', '-a', '9.9.9', $mainHead, '-m', 'forged']);
                $forgedVersion = $this->runBuildVerify($repo, $verifyStep['run'], '9.9.9', $mainHead);
                self::assertFalse($forgedVersion->isSuccessful(), $forgedVersion->getOutput().$forgedVersion->getErrorOutput());

                // 4. Legitimate tag at its exact CHANGELOG.md commit on main succeeds and detaches HEAD there.
                $this->git($repo, ['tag', '-f', '-a', '1.2.3', $releaseCommit, '-m', '1.2.3']);
                $valid = $this->runBuildVerify($repo, $verifyStep['run'], '1.2.3', $releaseCommit);
                self::assertSame(0, $valid->getExitCode(), $valid->getOutput().$valid->getErrorOutput());
                self::assertSame($releaseCommit, $this->git($repo, ['rev-parse', 'HEAD']));
            } finally {
                $this->removeTree($repo);
            }
        }
    }

    private function runStep(
        string $job,
        string $tagged,
        string $version = '',
        string $commit = '',
        string $latest = '1.2.3',
        string $compareStatus = 'behind',
    ): Process {
        $steps = Yaml::parseFile(__DIR__.'/../.github/workflows/pages.yml')['jobs'][$job]['steps'];
        $step = array_column($steps, null, 'id')[$job === 'resolve' ? 'target' : 'verify'];
        // Exercise the actual workflow shell with the scalar results of gh api --jq.
        $fixture = <<<'BASH'
            gh() {
                case "$2" in
                    repos/example/project/releases/latest) echo "$LATEST" ;;
                    repos/example/project/commits/refs/tags/"$LATEST") echo "$TAGGED" ;;
                    repos/example/project/compare/main...*) echo "$COMPARE_STATUS" ;;
                    *) return 1 ;;
                esac
            }
            BASH;
        $process = new Process(['bash', '-c', $fixture."\n".$step['run']], null, [
            'REPO' => 'example/project',
            'LATEST' => $latest,
            'TAGGED' => $tagged,
            'COMPARE_STATUS' => $compareStatus,
            'GITHUB_OUTPUT' => '/dev/stdout',
            'INPUT_RELEASE' => $version,
            'INPUT_COMMIT' => $commit,
            'VERSION' => $version,
            'COMMIT' => $commit,
        ]);
        $process->run();

        return $process;
    }

    private function runBuildVerify(string $repo, string $script, string $version, string $commit): Process
    {
        $process = new Process(['bash', '-c', $script], $repo, [
            'VERSION' => $version,
            'COMMIT' => $commit,
        ]);
        $process->run();

        return $process;
    }

    /** @param list<string> $args */
    private function git(string $cwd, array $args): string
    {
        $process = new Process(['git', ...$args], $cwd);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
