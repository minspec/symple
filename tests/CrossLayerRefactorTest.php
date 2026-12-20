<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class CrossLayerRefactorTest extends TestCase
{
    private string $directory;
    private string $root;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-refactor-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
        $this->operations = Operations::create();
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/refactor'], JSON_THROW_ON_ERROR)."\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testRenameRoutePreviewAndTransactionalApplyAcrossPhpTwigYamlAndMarkdown(): void
    {
        $this->writeFiles([
            'src/Controller/OrderController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
final class OrderController extends AbstractController
{
    #[Route('/checkout', name: 'order_checkout')]
    public function checkout(): Response
    {
        $url = $this->generateUrl('order_checkout');
        return $this->redirectToRoute("order_checkout");
    }
}
PHP,
            'tests/OrderControllerTest.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Tests;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
final class OrderControllerTest
{
    public function run(UrlGeneratorInterface $router): string
    {
        return $router->generate('order_checkout');
    }
}
PHP,
            'src/Report/ReportGenerator.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Report;
final class ReportGenerator
{
    public function generate(string $reportKey): string
    {
        return $reportKey;
    }
}
PHP,
            'src/Report/BillingReport.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Report;
final class BillingReport
{
    public function renderReport(ReportGenerator $reports): string
    {
        return $reports->generate('order_checkout');
    }
}
PHP,
            'templates/order/nav.html.twig' => <<<'TWIG'
{# path('order_checkout') must never be rewritten inside comments #}
<a href="{{ path('order_checkout') }}">Checkout</a>
<a href="{{ url("order_checkout", {ref: 1}) }}">Full URL</a>
{% if label == 'order_checkout' %}{{ path('order_checkout') }}{% endif %}
TWIG,
            'config/routes.yaml' => <<<'YAML'
order_checkout:
    path: /legacy-checkout
    controller: App\Controller\OrderController::checkout
YAML,
            'README.md' => <<<'MD'
# Orders

Primary route `route:order_checkout` (also `order_checkout`) handles payment.
Plain prose mentioning order_checkout stays untouched.

```sh
# fenced block stays untouched
echo order_checkout
```
MD,
        ]);

        // 1. Dry-run preview leaves every file untouched.
        $beforeController = (string) file_get_contents($this->root.'/src/Controller/OrderController.php');
        $preview = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => false,
        ]);
        self::assertSame('completed', $preview['status']);
        self::assertFalse($preview['data']['applied']);
        self::assertTrue($preview['data']['preview']);
        self::assertTrue($preview['data']['verified_syntax']);
        self::assertSame([], $preview['changes']);
        self::assertSame(5, $preview['data']['files_affected']);
        self::assertSame(4, $preview['data']['edits_by_layer']['php']);
        self::assertSame(3, $preview['data']['edits_by_layer']['twig']);
        self::assertSame(1, $preview['data']['edits_by_layer']['yaml']);
        self::assertSame(2, $preview['data']['edits_by_layer']['markdown']);
        self::assertSame($beforeController, file_get_contents($this->root.'/src/Controller/OrderController.php'));

        // 2. Apply transactionally via CLI & verify Mate parity.
        $cli = new Application($this->operations);
        $tester = new CommandTester($cli->find('refactor'));
        $code = $tester->execute([
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            '--apply' => true,
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        self::assertSame(0, $code);
        $applied = json_decode($tester->getDisplay(), true, 64, JSON_THROW_ON_ERROR);
        self::assertTrue($applied['data']['applied']);
        self::assertCount(5, $applied['changes']);

        // Verify exact AST-preserving mutations across all 4 languages!
        $phpAfter = (string) file_get_contents($this->root.'/src/Controller/OrderController.php');
        self::assertStringContainsString("name: 'billing_checkout'", $phpAfter);
        self::assertStringContainsString("generateUrl('billing_checkout')", $phpAfter);
        self::assertStringContainsString('redirectToRoute("billing_checkout")', $phpAfter);

        $testAfter = (string) file_get_contents($this->root.'/tests/OrderControllerTest.php');
        self::assertStringContainsString("generate('billing_checkout')", $testAfter);

        $reportAfter = (string) file_get_contents($this->root.'/src/Report/BillingReport.php');
        self::assertStringContainsString("->generate('order_checkout')", $reportAfter);
        self::assertStringNotContainsString('billing_checkout', $reportAfter);

        $twigAfter = (string) file_get_contents($this->root.'/templates/order/nav.html.twig');
        self::assertStringContainsString("{# path('order_checkout') must never be rewritten inside comments #}", $twigAfter);
        self::assertStringContainsString("{{ path('billing_checkout') }}", $twigAfter);
        self::assertStringContainsString('{{ url("billing_checkout", {ref: 1}) }}', $twigAfter);
        self::assertStringContainsString("{% if label == 'order_checkout' %}{{ path('billing_checkout') }}{% endif %}", $twigAfter);

        $yamlAfter = (string) file_get_contents($this->root.'/config/routes.yaml');
        self::assertStringStartsWith("billing_checkout:\n", $yamlAfter);

        $mdAfter = (string) file_get_contents($this->root.'/README.md');
        self::assertStringContainsString('`route:billing_checkout`', $mdAfter);
        self::assertStringContainsString('`billing_checkout`', $mdAfter);
        self::assertStringContainsString('Plain prose mentioning order_checkout stays untouched.', $mdAfter);
        self::assertStringContainsString("echo order_checkout\n", $mdAfter);
    }

    public function testRenameRouteRespectsClassLevelRoutePrefixAndRefusesIncompatiblePrefix(): void
    {
        $this->writeFiles([
            'src/Controller/PrefixedController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Component\Routing\Attribute\Route;
#[Route('/orders', name: 'order_')]
final class PrefixedController
{
    #[Route('/create', name: 'create')]
    public function create(): void {}
}
PHP,
        ]);

        // Incompatible prefix fails closed with explicit conflict and zero mutations.
        $refused = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_create',
            'to' => 'billing_create',
            'apply' => true,
        ]);
        self::assertSame('incomplete', $refused['status']);
        self::assertNotEmpty($refused['data']['conflicts']);
        self::assertFalse($refused['data']['applied']);

        // Compatible prefix rewrites ONLY the suffix cleanly.
        $ok = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_create',
            'to' => 'order_submit',
            'apply' => true,
        ]);
        self::assertSame('completed', $ok['status']);
        self::assertTrue($ok['data']['applied']);
        $after = (string) file_get_contents($this->root.'/src/Controller/PrefixedController.php');
        self::assertStringContainsString("name: 'order_'", $after);
        self::assertStringContainsString("name: 'submit'", $after);
    }

    public function testRenameTemplateMovesFileAndUpdatesAllReferences(): void
    {
        $this->writeFiles([
            'src/Controller/ShowController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
final class ShowController extends AbstractController
{
    #[Template('order/show.html.twig')]
    public function show(): Response
    {
        return $this->render('order/show.html.twig');
    }
}
PHP,
            'templates/order/show.html.twig' => "{% extends 'base.html.twig' %}\n{% block body %}Order{% endblock %}\n",
            'templates/order/page.html.twig' => "{% include 'order/show.html.twig' %}\n{% form_theme form 'order/show.html.twig' %}\n",
            'config/packages/twig.yaml' => "twig:\n  form_themes:\n    - 'order/show.html.twig'\n",
            'README.md' => "Template `template:order/show.html.twig` lives at `templates/order/show.html.twig`.\n",
        ]);

        $res = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-template',
            'from' => 'order/show.html.twig',
            'to' => 'billing/order_show.html.twig',
            'apply' => true,
        ]);
        self::assertSame('completed', $res['status']);
        self::assertTrue($res['data']['applied']);
        self::assertFileDoesNotExist($this->root.'/templates/order/show.html.twig');
        self::assertFileExists($this->root.'/templates/billing/order_show.html.twig');

        self::assertStringContainsString("#[Template('billing/order_show.html.twig')]", (string) file_get_contents($this->root.'/src/Controller/ShowController.php'));
        self::assertStringContainsString("render('billing/order_show.html.twig')", (string) file_get_contents($this->root.'/src/Controller/ShowController.php'));
        self::assertStringContainsString("{% include 'billing/order_show.html.twig' %}", (string) file_get_contents($this->root.'/templates/order/page.html.twig'));
        self::assertStringContainsString("{% form_theme form 'billing/order_show.html.twig' %}", (string) file_get_contents($this->root.'/templates/order/page.html.twig'));
        self::assertStringContainsString("- 'billing/order_show.html.twig'", (string) file_get_contents($this->root.'/config/packages/twig.yaml'));
        self::assertStringContainsString('`template:billing/order_show.html.twig`', (string) file_get_contents($this->root.'/README.md'));
        self::assertStringContainsString('`templates/billing/order_show.html.twig`', (string) file_get_contents($this->root.'/README.md'));
    }

    public function testRenameParameterUpdatesPhpYamlAndMarkdownAndMateToolPreviewWorks(): void
    {
        $this->writeFiles([
            'src/Service/LimitService.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Service;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
final class LimitService
{
    public function __construct(
        #[Autowire(param: 'app.order_limit')]
        private readonly int $limit,
        #[Autowire('%app.order_limit%')]
        private readonly int $mirror,
    ) {}

    public function read(AbstractController $controller): mixed
    {
        return $controller->getParameter('app.order_limit');
    }
}
PHP,
            'config/services.yaml' => <<<'YAML'
parameters:
  app.order_limit: 50
services:
  App\Service\LimitService:
    arguments:
      $limit: '%app.order_limit%'
YAML,
            'README.md' => "Configure `%app.order_limit%` via `parameter:app.order_limit`.\n",
        ]);

        // Mate symple_refactor preview returns structured untrusted_data.
        $mate = new Capabilities($this->operations, $this->root);
        $decoded = ResponseEncoder::decode($mate->refactor('rename-parameter', 'app.order_limit', 'billing.order_limit', false));
        self::assertSame('completed', $decoded['untrusted_data']['status']);
        self::assertFalse($decoded['untrusted_data']['data']['applied']);
        self::assertSame(3, $decoded['untrusted_data']['data']['files_affected']);

        // Apply via Operations.
        $applied = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-parameter',
            'from' => 'app.order_limit',
            'to' => 'billing.order_limit',
            'apply' => true,
        ]);
        self::assertSame('completed', $applied['status']);
        self::assertTrue($applied['data']['applied']);

        $phpAfter = (string) file_get_contents($this->root.'/src/Service/LimitService.php');
        self::assertStringContainsString("param: 'billing.order_limit'", $phpAfter);
        self::assertStringContainsString("'%billing.order_limit%'", $phpAfter);
        self::assertStringContainsString("getParameter('billing.order_limit')", $phpAfter);

        $yamlAfter = (string) file_get_contents($this->root.'/config/services.yaml');
        self::assertStringContainsString("  billing.order_limit: 50", $yamlAfter);
        self::assertStringContainsString("'%billing.order_limit%'", $yamlAfter);

        $mdAfter = (string) file_get_contents($this->root.'/README.md');
        self::assertStringContainsString('`%billing.order_limit%`', $mdAfter);
        self::assertStringContainsString('`parameter:billing.order_limit`', $mdAfter);
    }

    public function testDynamicReferenceSafetyGateRefusesApplyUntilAcknowledged(): void
    {
        $this->writeFiles([
            'src/Controller/DynamicController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
final class DynamicController extends AbstractController
{
    #[Route('/checkout', name: 'order_checkout')]
    public function go(string $target): string
    {
        return $this->generateUrl($target);
    }
}
PHP,
        ]);

        // Preview surfaces the dynamic route warning.
        $preview = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => false,
        ]);
        self::assertSame('completed', $preview['status']);
        self::assertNotEmpty($preview['data']['dynamic_warnings']);

        // Apply without acknowledge_dynamic refuses and modifies nothing!
        $refused = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => true,
            'acknowledge_dynamic' => false,
        ]);
        self::assertSame('incomplete', $refused['status']);
        self::assertTrue($refused['data']['requires_dynamic_acknowledgement'] ?? false);
        self::assertFalse($refused['data']['applied']);
        self::assertStringContainsString("name: 'order_checkout'", (string) file_get_contents($this->root.'/src/Controller/DynamicController.php'));

        // Apply with acknowledge_dynamic=true succeeds!
        $applied = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => true,
            'acknowledge_dynamic' => true,
        ]);
        self::assertSame('completed', $applied['status']);
        self::assertTrue($applied['data']['applied']);
        self::assertStringContainsString("name: 'billing_checkout'", (string) file_get_contents($this->root.'/src/Controller/DynamicController.php'));
    }

    public function testMultilineTwigCallsAndScopedTagAndYamlFormThemeEdits(): void
    {
        $this->writeFiles([
            'templates/multiline.html.twig' => <<<'TWIG'
{#
  {{ path('order_checkout') }}
  {% include 'order/show.html.twig' %}
#}
{% verbatim %}
  {{ path('order_checkout') }}
{% endverbatim %}
<a href="{{ path(
    'order_checkout',
    {fallback: 'order_checkout'}
) }}">Checkout</a>
<a href="{{ url(
    "order_checkout"
) }}">Absolute</a>
{% include
    'order/show.html.twig'
    with {label: 'order/show.html.twig'}
%}
{% include ['fallback.html.twig', 'order/show.html.twig'] with {label: 'order/show.html.twig'} %}
{{ include(
    'order/show.html.twig',
    {label: 'order/show.html.twig'}
) }}
TWIG,
            'config/packages/twig.yaml' => <<<'YAML'
twig:
  globals:
    example_label: 'order/show.html.twig'
  form_themes:
    - 'order/show.html.twig'
    - order/show.html.twig # keep comment 'order/show.html.twig'
parameters:
  example_label: 'order/show.html.twig'
when@dev:
  twig:
    form_themes: ['order/show.html.twig', 'keep.html.twig']
YAML,
        ]);

        // 1. Multiline route calls update ONLY first arg and preserve comments/verbatim/second arg.
        $routeRes = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => true,
        ]);
        self::assertSame('completed', $routeRes['status']);
        self::assertTrue($routeRes['data']['applied']);

        $twigAfterRoute = (string) file_get_contents($this->root.'/templates/multiline.html.twig');
        self::assertStringContainsString("  {{ path('order_checkout') }}\n  {% include", $twigAfterRoute);
        self::assertStringContainsString("{% verbatim %}\n  {{ path('order_checkout') }}\n{% endverbatim %}", $twigAfterRoute);
        self::assertStringContainsString("path(\n    'billing_checkout',\n    {fallback: 'order_checkout'}\n)", $twigAfterRoute);
        self::assertStringContainsString("url(\n    \"billing_checkout\"\n)", $twigAfterRoute);

        // 2. Template rename rewrites ONLY template target expressions, NOT `with {label: ...}` or unrelated YAML keys.
        $tplRes = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-template',
            'from' => 'order/show.html.twig',
            'to' => 'billing/order_show.html.twig',
            'apply' => true,
        ]);
        self::assertSame('completed', $tplRes['status']);
        self::assertTrue($tplRes['data']['applied']);

        $twigAfterTpl = (string) file_get_contents($this->root.'/templates/multiline.html.twig');
        self::assertStringContainsString("{% include\n    'billing/order_show.html.twig'\n    with {label: 'order/show.html.twig'}\n%}", $twigAfterTpl);
        self::assertStringContainsString("{% include ['fallback.html.twig', 'billing/order_show.html.twig'] with {label: 'order/show.html.twig'} %}", $twigAfterTpl);
        self::assertStringContainsString("include(\n    'billing/order_show.html.twig',\n    {label: 'order/show.html.twig'}\n)", $twigAfterTpl);

        $yamlAfter = (string) file_get_contents($this->root.'/config/packages/twig.yaml');
        self::assertStringContainsString("  globals:\n    example_label: 'order/show.html.twig'", $yamlAfter);
        self::assertStringContainsString("  form_themes:\n    - 'billing/order_show.html.twig'\n    - billing/order_show.html.twig # keep comment 'order/show.html.twig'", $yamlAfter);
        self::assertStringContainsString("parameters:\n  example_label: 'order/show.html.twig'", $yamlAfter);
        self::assertStringContainsString("    form_themes: ['billing/order_show.html.twig', 'keep.html.twig']", $yamlAfter);
    }

    public function testRenameTemplateRefusesSymlinkedAncestorOutsideProjectRoot(): void
    {
        $outside = $this->directory.'/outside';
        mkdir($outside, 0777, true);
        file_put_contents($outside.'/secret.html.twig', "secret\n");
        mkdir($this->root.'/templates', 0777, true);
        symlink($outside, $this->root.'/templates/link');

        // Refuses moving FROM a symlinked ancestor directory.
        $fromLink = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-template',
            'from' => 'link/secret.html.twig',
            'to' => 'stolen.html.twig',
            'apply' => true,
        ]);
        self::assertSame('incomplete', $fromLink['status']);
        self::assertFalse($fromLink['data']['applied']);
        self::assertNotEmpty($fromLink['data']['conflicts']);
        self::assertFileExists($outside.'/secret.html.twig');
        self::assertFileDoesNotExist($this->root.'/templates/stolen.html.twig');

        // Refuses moving TO a symlinked ancestor directory.
        file_put_contents($this->root.'/templates/local.html.twig', "local\n");
        $toLink = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-template',
            'from' => 'local.html.twig',
            'to' => 'link/escaped.html.twig',
            'apply' => true,
        ]);
        self::assertSame('incomplete', $toLink['status']);
        self::assertFalse($toLink['data']['applied']);
        self::assertNotEmpty($toLink['data']['conflicts']);
        self::assertFileExists($this->root.'/templates/local.html.twig');
        self::assertFileDoesNotExist($outside.'/escaped.html.twig');
    }

    public function testAmbiguousUntypedObjectReceiverIsFlaggedAndRefusedInsteadOfSilentlyRewritten(): void
    {
        $this->writeFiles([
            'src/Controller/OrderController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Component\Routing\Attribute\Route;
final class OrderController
{
    #[Route('/checkout', name: 'order_checkout')]
    public function checkout(): void {}
}
PHP,
            'src/Helper/MysteryHelper.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Helper;
final class MysteryHelper
{
    public function link(object $mystery): string
    {
        return $mystery->generate('order_checkout');
    }
}
PHP,
        ]);

        // Preview MUST NOT plan a silent rewrite of MysteryHelper and MUST flag the ambiguous receiver!
        $preview = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => false,
        ]);
        self::assertSame('completed', $preview['status']);
        $plannedPaths = array_column($preview['data']['files'], 'path');
        self::assertContains('src/Controller/OrderController.php', $plannedPaths);
        self::assertNotContains('src/Helper/MysteryHelper.php', $plannedPaths);

        $warningsAndConflicts = array_merge(
            (array) ($preview['data']['dynamic_warnings'] ?? []),
            (array) ($preview['data']['conflicts'] ?? []),
            (array) ($preview['data']['blind_spots'] ?? []),
        );
        self::assertNotEmpty($warningsAndConflicts, 'Untyped object $mystery->generate() must be surfaced as an ambiguous receiver warning/conflict.');
        $serialized = strtolower(json_encode($warningsAndConflicts, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('mysteryhelper.php', $serialized);
        self::assertTrue(
            str_contains($serialized, 'ambiguous') || str_contains($serialized, 'receiver'),
            'Ambiguous untyped receiver must be explicitly explained rather than silently ignored.',
        );

        // Unacknowledged apply MUST refuse and leave every file untouched!
        $refused = $this->operations->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => true,
            'acknowledge_dynamic' => false,
        ]);
        self::assertSame('incomplete', $refused['status']);
        self::assertFalse($refused['data']['applied']);
        self::assertStringContainsString("name: 'order_checkout'", (string) file_get_contents($this->root.'/src/Controller/OrderController.php'));
        self::assertStringContainsString("->generate('order_checkout')", (string) file_get_contents($this->root.'/src/Helper/MysteryHelper.php'));
    }

    /** @param array<string, string> $files */
    private function writeFiles(array $files): void
    {
        foreach ($files as $rel => $content) {
            $abs = $this->root.'/'.$rel;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $content);
        }
    }
}
