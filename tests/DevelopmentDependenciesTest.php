<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Composer\Package\Locker;
use Composer\Repository\PlatformRepository;
use Minspec\Symple\Config;
use Minspec\Symple\DevelopmentDependencies;
use Minspec\Symple\InstalledPackages;
use Minspec\Symple\Preparation\PreparationSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fast, pure in-memory unit tests for DevelopmentDependencies & InstalledPackages
 * (replaces 40+ slow full-disk `setup --apply` invocations).
 */
final class DevelopmentDependenciesTest extends TestCase
{
    public function testRequestedDependenciesMatchPackageComposerConstraints(): void
    {
        $rows = $this->evaluate([
            ['name' => 'symfony/maker-bundle', 'version' => 'v1.0.0'],
            ['name' => 'symfony/ai-monolog-mate-extension', 'version' => 'v1.1.0'],
        ]);
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $declared = array_filter($manifest['require'], static fn (string $n): bool => !PlatformRepository::isPlatformPackage($n), ARRAY_FILTER_USE_KEY);
        $reported = array_filter($rows, static fn (array $row): bool => $row['install_requested']);
        self::assertEqualsCanonicalizing(array_keys($declared), array_keys($reported));
        foreach ($declared as $name => $constraint) {
            self::assertSame($constraint, $reported[$name]['constraint'], $name);
        }
        self::assertFalse($rows['symfony/maker-bundle']['compatible']);
        self::assertTrue($rows['symfony/ai-monolog-mate-extension']['compatible']);
    }

    public static function symfonyVersions(): iterable
    {
        yield 'current development branch' => ['8.3.x-dev', true];
        yield 'release in the target minor' => ['v8.3.0', true];
        yield 'previous stable tag' => ['v8.2.0', false];
        yield 'previous development branch' => ['8.2.x-dev', false];
        yield 'next development branch' => ['8.4.x-dev', false];
    }

    #[DataProvider('symfonyVersions')]
    public function testDirectSymfonyComponentsOnlyAcceptTheSupportedMinor(string $version, bool $compatible): void
    {
        $components = ['symfony/console', 'symfony/framework-bundle', 'symfony/http-kernel', 'symfony/process', 'symfony/yaml'];
        $rows = $this->evaluate(array_map(static fn (string $name): array => ['name' => $name, 'version' => $version], $components));
        foreach ($components as $name) {
            self::assertSame($compatible, $rows[$name]['compatible'], $name);
        }
    }

    public static function debuggingPackages(): iterable
    {
        $profiler = ['symfony/web-profiler-bundle' => '8.3.x-dev', 'symfony/stopwatch' => '8.3.x-dev'];
        $debug = ['symfony/debug-bundle' => '8.3.x-dev', 'symfony/monolog-bundle' => 'v4.0.0'];

        yield 'fresh application' => [[], null, null];
        yield 'both named packs installed' => [['symfony/debug-pack' => 'v1.1.0', 'symfony/profiler-pack' => 'v1.0.6'] + $debug + $profiler, 'installed_package', 'installed_package'];
        yield 'fully unpacked nested packs' => [$debug + $profiler, 'installed_components', 'installed_components'];
        yield 'only outer pack unpacked' => [$debug + ['symfony/profiler-pack' => 'v1.0.6'] + $profiler, 'installed_components', 'installed_package'];
        yield 'profiler only' => [$profiler, null, 'installed_components'];
        yield 'debug bundles without profiler' => [$debug, null, null];
        yield 'missing Stopwatch' => [$debug + ['symfony/web-profiler-bundle' => '8.3.x-dev'], null, null];
        yield 'missing WebProfilerBundle' => [$debug + ['symfony/stopwatch' => '8.3.x-dev'], null, null];
        yield 'incompatible Monolog 2.x' => [['symfony/monolog-bundle' => 'v2.12.1'] + $debug + $profiler, null, 'installed_components'];
        yield 'supported Monolog 3.x' => [['symfony/monolog-bundle' => 'v3.11.1'] + $debug + $profiler, 'installed_components', 'installed_components'];
    }

    #[DataProvider('debuggingPackages')]
    public function testDistinguishesNamedPacksFromInstalledComponents(array $versions, ?string $debugSource, ?string $profilerSource): void
    {
        $packages = [];
        foreach ($versions as $name => $version) {
            $packages[] = ['name' => $name, 'version' => $version];
        }
        $rows = $this->evaluate($packages);

        foreach (['symfony/debug-pack' => $debugSource, 'symfony/profiler-pack' => $profilerSource] as $name => $source) {
            self::assertSame($versions[$name] ?? null, $rows[$name]['installed_version']);
            self::assertSame($source, $rows[$name]['satisfied_by']);
            self::assertSame(null !== $source, $rows[$name]['compatible']);
        }
        self::assertTrue($rows['symfony/debug-pack']['install_requested']);
        self::assertFalse($rows['symfony/profiler-pack']['install_requested']);

        $debugComponents = array_column($rows['symfony/debug-pack']['components'], null, 'package');
        $profilerComponents = array_column($rows['symfony/profiler-pack']['components'], null, 'package');
        self::assertEqualsCanonicalizing(['symfony/debug-bundle', 'symfony/monolog-bundle', 'symfony/profiler-pack'], array_keys($debugComponents));
        self::assertEqualsCanonicalizing(['symfony/web-profiler-bundle', 'symfony/stopwatch'], array_keys($profilerComponents));
        self::assertSame(null !== $profilerSource, $debugComponents['symfony/profiler-pack']['compatible']);
        self::assertSame(isset($versions['symfony/monolog-bundle']) && 'v2.12.1' !== $versions['symfony/monolog-bundle'], $debugComponents['symfony/monolog-bundle']['compatible']);
    }

    public static function monologProviders(): iterable
    {
        yield 'installed fork replacing 4.1' => ['replace', '4.1.0', 'self.version', true, true];
        yield 'incompatible fork major' => ['replace', '2.7.0', 'self.version', true, false];
        yield 'overlapping provide range' => ['provide', '1.0.0', '>=2.5 <3.1', true, true];
        yield 'disjoint provide range' => ['provide', '1.0.0', '>=5 <6', true, false];
        yield 'locked fork absent from installed' => ['replace', '4.1.0', 'self.version', false, false];
    }

    #[DataProvider('monologProviders')]
    public function testUsesInstalledComposerReplaceAndProvideLinks(string $link, string $version, string $constraint, bool $installed, bool $compatible): void
    {
        $provider = ['name' => 'example/monolog-bundle', 'version' => $version, $link => ['symfony/monolog-bundle' => $constraint]];
        $pkgs = [['name' => 'symfony/debug-bundle', 'version' => '8.3.x-dev'], ['name' => 'symfony/profiler-pack', 'version' => 'v1.0.6']];
        if ($installed) {
            $pkgs[] = $provider;
        }
        $rows = $this->evaluate($pkgs, ['packages' => [], 'packages-dev' => [$provider]]);
        $debug = $rows['symfony/debug-pack'];
        $monolog = array_column($debug['components'], null, 'package')['symfony/monolog-bundle'];
        self::assertSame($compatible, $monolog['compatible']);
        self::assertSame($compatible ? 'installed_components' : null, $debug['satisfied_by']);
        if ($compatible) {
            self::assertSame('provide' === $link ? 'installed_provider' : 'installed_replacement', $monolog['satisfied_by']);
            self::assertEquals(['package' => 'example/monolog-bundle', 'installed_version' => $version, 'link' => $link, 'constraint' => $constraint], $monolog['provider']);
        }
    }

    public function testForkAliasRootLinksAndAggregateReplacements(): void
    {
        // 1. Fork resolved via lock alias.
        $fork = ['name' => 'example/monolog-fork', 'version' => 'dev-main', 'replace' => ['symfony/monolog-bundle' => 'self.version']];
        $alias = ['package' => $fork['name'], 'version' => 'dev-main', 'alias' => '4.0.0', 'alias_normalized' => '4.0.0.0'];
        $rows = $this->evaluate(
            [['name' => 'symfony/debug-bundle', 'version' => '8.3.x-dev'], ['name' => 'symfony/profiler-pack', 'version' => 'v1.0.6'], $fork],
            ['packages' => [], 'packages-dev' => [$fork], 'aliases' => [$alias]],
        );
        $monolog = array_column($rows['symfony/debug-pack']['components'], null, 'package')['symfony/monolog-bundle'];
        self::assertSame('installed_replacement', $monolog['satisfied_by']);
        self::assertSame('4.0.0', $monolog['provider']['matched_alias']);

        // 2. Root application replace/provide requires synchronized lock content-hash.
        $baseManifest = ['name' => 'example/consumer', 'require' => ['php' => '>=8.4.1']];
        foreach (['replace' => '4.1.0', 'provide' => '^4.1'] as $link => $constraint) {
            $manifest = $baseManifest + [$link => ['symfony/monolog-bundle' => $constraint]];
            $encoded = json_encode($manifest, JSON_THROW_ON_ERROR);
            $staleEncoded = json_encode($baseManifest, JSON_THROW_ON_ERROR);
            $installed = [['name' => 'symfony/debug-bundle', 'version' => '8.3.x-dev'], ['name' => 'symfony/profiler-pack', 'version' => 'v1.0.6']];

            $synced = $this->evaluate($installed, ['content-hash' => Locker::getContentHash($encoded), 'packages' => [], 'packages-dev' => $installed], $manifest);
            self::assertTrue($synced['symfony/debug-pack']['compatible']);
            self::assertSame('application_root', array_column($synced['symfony/debug-pack']['components'], null, 'package')['symfony/monolog-bundle']['provider']['source']);

            $unsynced = $this->evaluate($installed, ['content-hash' => Locker::getContentHash($staleEncoded), 'packages' => [], 'packages-dev' => $installed], $manifest);
            self::assertFalse($unsynced['symfony/debug-pack']['compatible']);
        }

        // 3. Aggregate symfony/symfony replacement completes both packs without inventing individual installs.
        $components = ['symfony/debug-bundle', 'symfony/web-profiler-bundle', 'symfony/stopwatch'];
        $agg = $this->evaluate([
            ['name' => 'symfony/monolog-bundle', 'version' => 'v4.1.0'],
            ['name' => 'symfony/symfony', 'version' => '8.3.x-dev', 'replace' => array_fill_keys($components, 'self.version')],
        ]);
        self::assertSame('installed_components', $agg['symfony/debug-pack']['satisfied_by']);
        self::assertSame('installed_components', $agg['symfony/profiler-pack']['satisfied_by']);
    }

    public static function monologAliases(): iterable
    {
        $installed = ['name' => 'symfony/monolog-bundle', 'version' => 'dev-main', 'version_normalized' => 'dev-main'];
        $alias = ['package' => 'symfony/monolog-bundle', 'version' => 'dev-main', 'alias' => '4.0.0', 'alias_normalized' => '4.0.0.0'];

        yield 'matching lock alias' => [$installed, [$alias], '4.0.0'];
        yield 'unrelated invalid lock alias ignored' => [$installed, [['package' => 'example/absent', 'version' => 'bad'] + $alias, $alias], '4.0.0'];
        yield 'alias for another branch' => [$installed, [['version' => 'dev-older'] + $alias], null];
        yield 'incompatible major alias' => [$installed, [['alias' => '2.0.0', 'alias_normalized' => '2.0.0.0'] + $alias], null];
        yield 'absent package' => [null, [$alias], null];
        yield 'package branch-alias' => [$installed + ['extra' => ['branch-alias' => ['dev-main' => '4.x-dev']]], [], '4.x-dev'];
        yield 'branch-alias for other branch' => [$installed + ['extra' => ['branch-alias' => ['dev-older' => '4.x-dev']]], [], null];
        yield 'comparable branch cannot alias other major' => [['name' => 'symfony/monolog-bundle', 'version' => '2.x-dev', 'extra' => ['branch-alias' => ['2.x-dev' => '4.x-dev']]], [], null];
    }

    #[DataProvider('monologAliases')]
    public function testUsesOnlyAliasesOfInstalledMonologBundle(?array $monolog, array $aliases, ?string $expectedAlias): void
    {
        $pkgs = [['name' => 'symfony/debug-bundle', 'version' => '8.3.x-dev'], ['name' => 'symfony/profiler-pack', 'version' => 'v1.0.6']];
        if (null !== $monolog) {
            $pkgs[] = $monolog;
        }
        $rows = $this->evaluate($pkgs, ['packages' => [], 'packages-dev' => [], 'aliases' => $aliases]);
        $component = array_column($rows['symfony/debug-pack']['components'], null, 'package')['symfony/monolog-bundle'];
        self::assertSame($expectedAlias, $component['matched_alias'] ?? null);
        self::assertSame(null !== $expectedAlias, $component['compatible']);
    }

    public function testExactNativeToolPinsRejectNormalizedStringsAliasesAndProviders(): void
    {
        $pins = PreparationSnapshot::REQUIREMENTS;
        $wiringVersion = $pins['byte-kitsune/mago-symfony-wiring'];
        $alias = ['package' => 'byte-kitsune/mago-symfony-wiring', 'version' => 'dev-main', 'alias' => $wiringVersion, 'alias_normalized' => $wiringVersion.'.0'];
        $rows = $this->evaluate(
            [['name' => 'carthage-software/mago', 'version' => $pins['carthage-software/mago'].'.0'], ['name' => 'byte-kitsune/mago-symfony-wiring', 'version' => 'dev-main']],
            ['packages' => [], 'packages-dev' => [], 'aliases' => [$alias]],
        );
        self::assertFalse($rows['carthage-software/mago']['compatible']);
        self::assertFalse($rows['byte-kitsune/mago-symfony-wiring']['compatible']);

        $provided = $this->evaluate([[
            'name' => 'example/dev-tools',
            'version' => '1.0.0',
            'provide' => $pins,
        ]]);
        self::assertFalse($provided['carthage-software/mago']['compatible']);
        self::assertFalse($provided['byte-kitsune/mago-symfony-wiring']['compatible']);
    }

    /**
     * @param list<array<string, mixed>> $installed
     * @param array<string, mixed>       $lock
     * @param array<string, mixed>|null  $rootComposer
     *
     * @return array<string, array<string, mixed>>
     */
    private function evaluate(array $installed, array $lock = [], ?array $rootComposer = null): array
    {
        $rows = DevelopmentDependencies::evaluate(
            new Config(),
            new InstalledPackages($installed, static fn (): array => $lock, $rootComposer),
        );

        return array_column($rows, null, 'package');
    }
}
