<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Single authoritative PHP owner for PreparationSnapshot freshness, secret
 * exclusion, .env key-only tracking, provider pin alignment, and parity with
 * `resources/mago/serena/verify-preparation.php`.
 */
final class PreparationSnapshotTest extends TestCase
{
    private TempWorkspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-prep');
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testProviderRequirementsMatchComposerJsonExactPins(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(
            ['carthage-software/mago', 'byte-kitsune/mago-symfony-wiring'],
            array_keys(PreparationSnapshot::REQUIREMENTS),
        );
        foreach (PreparationSnapshot::REQUIREMENTS as $package => $version) {
            self::assertSame($manifest['require'][$package], $version, $package);
        }
    }

    public function testReadyPreparationRequiresTheGraphAndItsMatchingHash(): void
    {
        $root = $this->workspace->root;
        $fixture = new PreparedWorkspaceFixture($root);
        $fixture->writeBaseSkeleton()->publishPrepared();
        $snapshot = new PreparationSnapshot();
        $paths = PreparationSnapshot::pathsFor();
        $manifest = json_decode((string) file_get_contents($this->workspace->path($paths['manifest'])), true, flags: JSON_THROW_ON_ERROR);
        $generation = $snapshot->readiness($root)['generation'];
        self::assertIsString($generation);

        unset($manifest['graph_sha256']);
        $this->workspace->writeJson($paths['manifest'], $manifest);
        self::assertSame('stale', $snapshot->readiness($root)['state']);
        $this->assertVerifierStale();

        $fixture->refreshManifest();
        $this->workspace->write($paths['graph'], "{}\n");
        self::assertSame('stale', $snapshot->readiness($root)['state']);
        $this->assertVerifierStale();

        $fixture->publishPrepared(routes: ['checkout' => ['path' => '/checkout']]);
        $updated = $snapshot->readiness($root);
        self::assertTrue($updated['fresh']);
        self::assertNotSame($generation, $updated['generation']);
        unlink($this->workspace->path($paths['graph']));
        self::assertFalse($snapshot->readiness($root)['fresh']);
        $this->assertVerifierStale();
    }

    public function testFreshnessTracksAssetsTranslationsAndEnvKeysWhileExcludingSecretsAndValues(): void
    {
        $controllerJs = "import { Controller } from '@hotwired/stimulus';\nexport default class extends Controller {}\n";
        $translationsYaml = "checkout:\n  submit: Place order\n";
        $fixture = new PreparedWorkspaceFixture($this->workspace->root);
        $fixture->publishOrderOverlayApp(
            name: 'acme/prep-freshness',
            extraFiles: [
                'translations/messages.en.yaml' => $translationsYaml,
                'assets/controllers/checkout_controller.js' => $controllerJs,
                '.env' => "APP_ENV=dev\nSTRIPE_KEY=pk_test_initial\n",
                '.env.local' => "APP_SECRET=initial_local_secret\n",
                'config/secrets/dev/secret.txt' => "initial-dev-secret\n",
            ],
        );

        $snapshot = new PreparationSnapshot();
        self::assertTrue($snapshot->readiness($this->workspace->root)['fresh']);
        $this->assertVerifierFresh();

        // 1. Deleting a Stimulus controller marks BOTH PHP API and provider verifier stale.
        unlink($this->workspace->path('assets/controllers/checkout_controller.js'));
        self::assertSame('stale', $snapshot->readiness($this->workspace->root)['state']);
        $this->assertVerifierStale();

        // 2. Restoring controller -> fresh; editing translations -> stale.
        $this->workspace->write('assets/controllers/checkout_controller.js', $controllerJs);
        self::assertTrue($snapshot->readiness($this->workspace->root)['fresh']);
        $this->workspace->write('translations/messages.en.yaml', "checkout:\n  submit: Complete purchase\n");
        self::assertSame('stale', $snapshot->readiness($this->workspace->root)['state']);
        $this->assertVerifierStale();

        // 3. Re-prepare manifest, then edit .env values ONLY + .env.local + config/secrets -> MUST stay fresh!
        $fixture->refreshManifest();
        self::assertTrue($snapshot->readiness($this->workspace->root)['fresh']);
        $this->workspace->writeFiles([
            '.env' => "APP_ENV=dev\nSTRIPE_KEY=pk_test_rotated_value\n",
            '.env.local' => "APP_SECRET=rotated_secret\nSTRIPE_KEY=sk_live_never_tracked\n",
            'config/secrets/dev/secret.txt' => "rotated-dev-secret\n",
        ]);
        self::assertTrue($snapshot->readiness($this->workspace->root)['fresh'], 'Value-only .env and secret edits must keep preparation fresh.');
        $this->assertVerifierFresh();

        // 4. Adding or removing a key declaration in .env MUST mark BOTH stale.
        $this->workspace->write('.env', "APP_ENV=dev\nSTRIPE_KEY=pk_test_rotated_value\nNEW_WEBHOOK_KEY=placeholder\n");
        self::assertSame('stale', $snapshot->readiness($this->workspace->root)['state']);
        $this->assertVerifierStale();

        $this->workspace->write('.env', "APP_ENV=dev\n");
        self::assertSame('stale', $snapshot->readiness($this->workspace->root)['state']);
        $this->assertVerifierStale();
    }

    private function assertVerifierFresh(): void
    {
        $verifier = dirname(__DIR__).'/resources/mago/serena/verify-preparation.php';
        $proc = new Process([PHP_BINARY, '-n', $verifier, $this->workspace->root]);
        $proc->run();
        self::assertSame(0, $proc->getExitCode(), $proc->getErrorOutput());
        $decoded = json_decode($proc->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        self::assertTrue($decoded['enabled'] ?? false);
        self::assertTrue($decoded['fresh'] ?? false);
    }

    private function assertVerifierStale(): void
    {
        $verifier = dirname(__DIR__).'/resources/mago/serena/verify-preparation.php';
        $proc = new Process([PHP_BINARY, '-n', $verifier, $this->workspace->root]);
        $proc->run();
        if (0 === $proc->getExitCode()) {
            $decoded = json_decode($proc->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            self::assertFalse($decoded['fresh'] ?? true);
        } else {
            self::assertSame(3, $proc->getExitCode());
            self::assertStringContainsString('stale', strtolower($proc->getErrorOutput()));
        }
    }
}
