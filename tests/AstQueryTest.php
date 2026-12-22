<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\AstQuery;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class AstQueryTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-ast', '');
        $this->workspace->writeJson('composer.json', ['name' => 'fixture/ast-app'])->writeFiles([
            'src/Controller/OrderController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use App\Message\OrderPlaced;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
// Fake comment: class Ghost implements SomeInterface { $em->flush(); new OrderPlaced(); }
#[IsGranted('ROLE_ADMIN')]
final class OrderController extends AbstractController
{
    #[Route('/orders', name: 'app_orders')]
    public function create(object $em): void
    {
        $em->flush();
        $msg = new OrderPlaced();
    }
}
PHP,
            'src/Broken.php' => "<?php final class Broken { public function ( }\n",
            'templates/order.html.twig' => "{# {% extends 'fake.html.twig' %} #}\n{% extends 'base.html.twig' %}\n{% form_theme form 'bootstrap_5_layout.html.twig' %}\n{% block body %}{{ component('OrderBadge') }}{{ path('app_orders') }}{{ title|upper }}{% endblock %}\n",
            'config/packages/messenger.yaml' => "framework:\n    messenger:\n        routing:\n            App\\Message\\OrderPlaced: async\n",
            'config/secrets/dev/dev.decrypt.private.yaml' => "secret_key: do_not_expose\n",
        ]);
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testPhpTwigAndYamlAstQueriesIgnoreCommentsExcludeSecretsAndRecordBrokenFiles(): void
    {
        $ast = new AstQuery();

        $classes = $ast->query($this->workspace->root, 'php', ['kind' => 'class', 'extends' => 'AbstractController']);
        self::assertFalse($classes['complete']);
        self::assertSame('src/Broken.php', $classes['incomplete_files'][0]['file']);
        self::assertSame('App\\Controller\\OrderController', $classes['matches'][0]['name']);

        self::assertSame('ROLE_ADMIN', $ast->query($this->workspace->root, 'php', ['kind' => 'attribute', 'attribute' => 'IsGranted'])['matches'][0]['arguments'][0]);
        self::assertSame('App\\Controller\\OrderController::create', $ast->query($this->workspace->root, 'php', ['calls' => 'flush'])['matches'][0]['owner']);
        self::assertSame('App\\Message\\OrderPlaced', $ast->query($this->workspace->root, 'php', ['instantiates' => 'OrderPlaced'])['matches'][0]['name']);

        self::assertSame(['base.html.twig'], array_column($ast->query($this->workspace->root, 'twig', ['kind' => 'extends'])['matches'], 'name'));
        self::assertSame(['OrderBadge'], array_column($ast->query($this->workspace->root, 'twig', ['kind' => 'component'])['matches'], 'name'));
        self::assertSame(['bootstrap_5_layout.html.twig'], array_column($ast->query($this->workspace->root, 'twig', ['kind' => 'form_theme'])['matches'], 'name'));
        self::assertSame(['upper'], array_column($ast->query($this->workspace->root, 'twig', ['kind' => 'filter'])['matches'], 'name'));

        $routing = $ast->query($this->workspace->root, 'yaml', ['key_path' => 'framework.*.routing']);
        self::assertTrue($routing['complete']);
        self::assertSame('config/packages/messenger.yaml', $routing['matches'][0]['file']);
        self::assertSame('framework.messenger.routing.App\\Message\\OrderPlaced', $ast->query($this->workspace->root, 'yaml', ['value' => 'async'])['matches'][0]['key_path']);
        self::assertSame(0, $ast->query($this->workspace->root, 'yaml', ['value' => 'do_not_expose'])['total']);
    }

    public function testAttributeQueriesResolveConstantPropertyAndEnumCaseTargets(): void
    {
        $this->workspace->write('src/Defaults.php', <<<'PHP'
<?php
namespace App;
use Override;
#[\Deprecated('Use NEW_KEY')]
const OLD_KEY = 'legacy';
interface Defaults { public const string KEY = 'old'; public const Pending = 0; }
enum State implements Defaults { #[Override] case Pending; }
class Base { public string $title; public string $subtitle; }
class Child extends Base implements Defaults
{
    #[Override] public const string KEY = 'new';
    #[Override] public string $title = '';
    public function __construct(#[Override] public final string $subtitle = '') {}
}
PHP);
        $ast = new AstQuery();
        $options = ['kind' => 'attribute', 'path' => 'src/Defaults.php'];
        $overrides = $ast->query($this->workspace->root, 'php', $options + ['attribute' => 'Override']);
        self::assertTrue($overrides['complete']);
        self::assertSame(
            ['App\\State::Pending', 'App\\Child::KEY', 'App\\Child::$title', 'App\\Child::$subtitle'],
            array_column($overrides['matches'], 'target'),
        );
        $deprecated = $ast->query($this->workspace->root, 'php', $options + ['attribute' => 'Deprecated']);
        self::assertSame('App\\OLD_KEY', $deprecated['matches'][0]['target']);
        self::assertSame(['Use NEW_KEY'], $deprecated['matches'][0]['arguments']);
    }

    public function testTwigQueriesFindContextVariablesAndNamedTemplateArguments(): void
    {
        $this->workspace->write('templates/banner.twig', "{{ include_only(variables: {label: title}, template: 'card.twig') }}");
        $ast = new AstQuery();
        $scope = ['path' => 'templates/banner.twig'];
        $variables = $ast->query($this->workspace->root, 'twig', $scope + ['kind' => 'variable']);
        self::assertSame(['title'], array_column($variables['matches'], 'name'));
        $calls = $ast->query($this->workspace->root, 'twig', $scope + ['kind' => 'function']);
        self::assertSame('card.twig', $calls['matches'][0]['first_arg']);
    }

    public function testYamlSearchKeepsUnquotedDatesAsWritten(): void
    {
        $this->workspace->write('config/dates.yaml', "parameters:\n    start: 2026-12-01\n    end: 2026-12-31T23:59:59+01:00\n    count: 12\n");
        $ast = new AstQuery();
        $dates = $ast->query($this->workspace->root, 'yaml', ['value' => '2026-12']);

        self::assertSame(['2026-12-31T23:59:59+01:00', '2026-12-01'], array_column($dates['matches'], 'preview'));
        self::assertSame(['string', 'string'], array_column($dates['matches'], 'value_type'));
        self::assertSame('int', $ast->query($this->workspace->root, 'yaml', ['key_path' => 'parameters.count'])['matches'][0]['value_type']);
    }

    public function testOperationsCliAndMateAstSurfaceValidatesLanguagePathEscapesAndLimit(): void
    {
        $res = $this->driver->assertCliMateParity(
            'ast',
            ['language' => 'yaml', '--value' => 'async'],
            'ast',
            ['language' => 'yaml', 'value' => 'async'],
            expectedExitCode: 0,
        )['cli'];
        self::assertSame(1, $res['data']['total']);

        foreach ([
            ['language' => 'ruby'],
            ['language' => 'yml'],
            ['language' => 'config'],
            ['language' => 'php', 'path' => '../outside'],
            ['language' => 'php', 'limit' => 0],
        ] as $invalid) {
            $failed = $this->driver->run('ast', $invalid);
            self::assertSame('failed', $failed['status'], json_encode($invalid));
            self::assertSame('invalid_input', $failed['error']['type'] ?? null);
        }
    }
}
