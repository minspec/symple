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
            foreach ([['', ''], ['1.2.3', $commit]] as [$version, $expected]) {
                $process = $this->runStep('resolve', $commit, $version, $expected);
                self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
                self::assertStringContainsString("version=1.2.3\n", $process->getOutput());
                self::assertStringContainsString("commit=$commit\n", $process->getOutput());
            }
            self::assertTrue($this->runStep('deploy', $commit, '1.2.3', $commit)->isSuccessful());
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

    private function runStep(string $job, string $tagged, string $version = '', string $commit = '', string $latest = '1.2.3'): Process
    {
        $steps = Yaml::parseFile(__DIR__.'/../.github/workflows/pages.yml')['jobs'][$job]['steps'];
        $step = array_column($steps, null, 'id')[$job === 'resolve' ? 'target' : 'verify'];
        // Exercise the actual workflow shell with the scalar results of gh api --jq.
        $fixture = <<<'BASH'
            gh() {
                case "$2" in
                    repos/example/project/releases/latest) echo "$LATEST" ;;
                    repos/example/project/commits/refs/tags/"$LATEST") echo "$TAGGED" ;;
                    repos/example/project/commits/main) echo "1111111111111111111111111111111111111111" ;;
                    *) return 1 ;;
                esac
            }
            BASH;
        $process = new Process(['bash', '-c', $fixture."\n".$step['run']], null, [
            'REPO' => 'example/project',
            'LATEST' => $latest,
            'TAGGED' => $tagged,
            'GITHUB_OUTPUT' => '/dev/stdout',
            'INPUT_RELEASE' => $version,
            'INPUT_COMMIT' => $commit,
            'VERSION' => $version,
            'COMMIT' => $commit,
        ]);
        $process->run();

        return $process;
    }
}
