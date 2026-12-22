<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\AstQuery;
use PHPUnit\Framework\TestCase;

final class AstQueryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symple-ast-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/src/Controller', 0777, true);
        mkdir($this->root.'/templates', 0777, true);
        mkdir($this->root.'/config/packages', 0777, true);
        mkdir($this->root.'/config/secrets/dev', 0777, true);

        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'fixture/ast-app'], JSON_THROW_ON_ERROR));

        file_put_contents($this->root.'/src/Controller/OrderController.php', <<<'PHP'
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
PHP);

        file_put_contents($this->root.'/src/Broken.php', "<?php final class Broken { public function ( }\n");

        file_put_contents($this->root.'/templates/order.html.twig', <<<'TWIG'
{# {% extends 'fake_comment.html.twig' %} {{ fake_fn() }} #}
{% extends 'base.html.twig' %}
{% form_theme form 'bootstrap_5_layout.html.twig' %}
{% block body %}
    {{ component('OrderBadge') }}
    {# <twig:Ignored /> #}
    <twig:Panel {{ ...attributes }}><twig:block name="body">Text</twig:block></twig:Panel>
    {% component 'Item:Badge' %}Example{% endcomponent %}
    {{ path('app_orders') }}
    {{ title|upper }}
{% endblock %}
TWIG);

        file_put_contents($this->root.'/config/packages/messenger.yaml', <<<'YAML'
framework:
    messenger:
        routing:
            App\Message\OrderPlaced: async
YAML);

        file_put_contents($this->root.'/config/secrets/dev/dev.decrypt.private.yaml', "secret_key: do_not_expose\n");
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testPhpAstQueriesIgnoreCommentsAndRecordIncompleteFiles(): void
    {
        $ast = new AstQuery();

        $classes = $ast->query($this->root, 'php', ['kind' => 'class', 'extends' => 'AbstractController']);
        self::assertFalse($classes['complete']);
        self::assertCount(1, $classes['incomplete_files']);
        self::assertSame('src/Broken.php', $classes['incomplete_files'][0]['file']);
        self::assertSame(1, $classes['total']);
        self::assertSame('App\\Controller\\OrderController', $classes['matches'][0]['name']);

        $attrs = $ast->query($this->root, 'php', ['kind' => 'attribute', 'attribute' => 'IsGranted']);
        self::assertSame(1, $attrs['total']);
        self::assertSame('ROLE_ADMIN', $attrs['matches'][0]['arguments'][0]);

        $calls = $ast->query($this->root, 'php', ['calls' => 'flush']);
        self::assertSame(1, $calls['total']);
        self::assertSame('App\\Controller\\OrderController::create', $calls['matches'][0]['owner']);

        $news = $ast->query($this->root, 'php', ['instantiates' => 'OrderPlaced']);
        self::assertSame(1, $news['total']);
        self::assertSame('App\\Message\\OrderPlaced', $news['matches'][0]['name']);
    }

    public function testTwigAstQueriesIgnoreCommentsAndExtractComponentsAndFormThemes(): void
    {
        $ast = new AstQuery();

        $extends = $ast->query($this->root, 'twig', ['kind' => 'extends']);
        self::assertTrue($extends['complete']);
        self::assertSame(['base.html.twig'], array_column($extends['matches'], 'name'));

        $components = $ast->query($this->root, 'twig', ['kind' => 'component']);
        self::assertSame(['OrderBadge', 'Panel', 'Item:Badge'], array_column($components['matches'], 'name'));
        self::assertSame(['body'], $components['matches'][1]['slots']);

        $themes = $ast->query($this->root, 'twig', ['kind' => 'form_theme']);
        self::assertSame(['bootstrap_5_layout.html.twig'], array_column($themes['matches'], 'name'));

        $filters = $ast->query($this->root, 'twig', ['kind' => 'filter']);
        self::assertSame(['upper'], array_column($filters['matches'], 'name'));
    }

    public function testScopedTwigQueriesFindComponentUsagesAndDeclaredProps(): void
    {
        $ast = new AstQuery();
        $path = 'templates/table.html.twig';
        file_put_contents($this->root.'/'.$path, <<<'TWIG'
{% props rows,
    label = 'default title' %}
{% if rows is readable_by_user %}
    <twig:DataTable {{ ...attrs }}><twig:block name="cell_edit">Edit</twig:block></twig:DataTable>
{% endif %}
TWIG);

        $components = $ast->query($this->root, 'twig', ['kind' => 'component', 'path' => $path]);
        self::assertTrue($components['complete']);
        self::assertSame(['DataTable'], array_column($components['matches'], 'name'));
        self::assertSame(4, $components['matches'][0]['line']);
        self::assertSame(['cell_edit'], $components['matches'][0]['slots']);
        $props = $ast->query($this->root, 'twig', ['kind' => 'prop', 'path' => $path]);
        self::assertTrue($props['complete']);
        self::assertSame([
            ['file' => $path, 'line' => 1, 'kind' => 'prop', 'name' => 'rows'],
            ['file' => $path, 'line' => 2, 'kind' => 'prop', 'name' => 'label'],
        ], $props['matches']);
    }

    public function testYamlAstQueriesSupportWildcardDotPathsAndExcludeSecrets(): void
    {
        $ast = new AstQuery();

        $routing = $ast->query($this->root, 'yaml', ['key_path' => 'framework.*.routing']);
        self::assertTrue($routing['complete']);
        self::assertSame(1, $routing['files_scanned']);
        self::assertGreaterThanOrEqual(1, $routing['total']);
        self::assertSame('config/packages/messenger.yaml', $routing['matches'][0]['file']);

        $byVal = $ast->query($this->root, 'yaml', ['value' => 'async']);
        self::assertSame(1, $byVal['total']);
        self::assertSame('framework.messenger.routing.App\\Message\\OrderPlaced', $byVal['matches'][0]['key_path']);

        $secrets = $ast->query($this->root, 'yaml', ['value' => 'do_not_expose']);
        self::assertSame(0, $secrets['total']);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
