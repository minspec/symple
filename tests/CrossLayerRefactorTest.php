<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class CrossLayerRefactorTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-refactor');
        $this->workspace->writeJson('composer.json', ['name' => 'acme/refactor']);
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testPartialApplicationsExposeAndRewriteOnlyBoundSymfonyArguments(): void
    {
        $file = 'src/Controller/OrderController.php';
        $this->workspace->write($file, <<<'PHP'
<?php
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
final class OrderController extends AbstractController
{
    public function prepare(array $values): void
    {
        $url = $values |> $this->generateUrl('order_show', ?);
        $redirect = $this->redirectToRoute(parameters: ?, route: 'order_show');
        $other = $this->generateUrl(?, ['label' => 'order_show']);
        $render = $this->render('order.html.twig', ...);
        $generate = $this->generateUrl(...);
        $unpacked = $this->generateUrl(...$values);
    }
}
PHP);
        $model = WorkspaceModel::compose(
            new WorkspaceContext($this->workspace->root, '.symple', new LocalFileSystemStore($this->workspace->root), new Budget(maxSteps: 500)),
            [new PhpAstFactSource()],
        );
        self::assertNotEmpty($model->effectiveFacts(relation: 'references_route', object: 'route:order_show'));
        self::assertNotEmpty($model->effectiveFacts(relation: 'renders', object: 'template:order.html.twig'));

        $rename = ['action' => 'rename-route', 'from' => 'order_show', 'to' => 'order_view', 'apply' => true];
        $blocked = $this->driver->run('refactor', $rename);
        self::assertSame('cross_layer_ast', $blocked['data']['planner']);
        self::assertFalse($blocked['data']['applied']);
        self::assertSame(['references_route'], array_column($blocked['data']['dynamic_warnings'], 'kind'));
        $result = $this->driver->run('refactor', $rename + ['acknowledge_dynamic' => true]);
        self::assertTrue($result['data']['applied']);
        $after = (string) file_get_contents($this->workspace->path($file));
        self::assertStringContainsString("generateUrl('order_view', ?)", $after);
        self::assertStringContainsString("redirectToRoute(parameters: ?, route: 'order_view')", $after);
        self::assertStringContainsString("generateUrl(?, ['label' => 'order_show'])", $after);
        self::assertStringContainsString('generateUrl(...)', $after);
    }

    public function testRenameRoutePreviewAndTransactionalApplyAcrossPhpTwigYamlAndMarkdown(): void
    {
        $this->workspace->writeFiles([
            'src/Controller/OrderController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\nuse Symfony\\Component\\HttpFoundation\\Response;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nfinal class OrderController extends AbstractController { #[Route('/checkout', name: 'order_checkout')] public function checkout(): Response { \$url = \$this->generateUrl('order_checkout'); return \$this->redirectToRoute(\"order_checkout\"); } }\n",
            'tests/OrderControllerTest.php' => "<?php\nnamespace App\\Tests;\nuse Symfony\\Component\\Routing\\Generator\\UrlGeneratorInterface;\nfinal class OrderControllerTest { public function run(UrlGeneratorInterface \$r): string { return \$r->generate('order_checkout'); } }\n",
            'src/Controller/OldRoute.php' => "<?php\nuse Symfony\\Component\\Routing\\Annotation\\Route;\n#[Route('/old', name: 'order_checkout')] final class OldRoute {}\n",
            'src/Report/ReportGenerator.php' => "<?php\nnamespace App\\Report;\nfinal class ReportGenerator { public function generate(string \$k): string { return \$k; } }\n",
            'src/Report/BillingReport.php' => "<?php\nnamespace App\\Report;\nfinal class BillingReport { public function renderReport(ReportGenerator \$r): string { return \$r->generate('order_checkout'); } }\n",
            'templates/order/nav.html.twig' => "{# path('order_checkout') must never be rewritten inside comments #}\n<a href=\"{{ path('order_checkout') }}\">Checkout</a>\n<a href=\"{{ url(\"order_checkout\", {ref: 1}) }}\">Full URL</a>\n{% if label is available_to_user and label == 'order_checkout' %}{{ path('order_checkout') }}{% endif %}\n",
            'config/routes.yaml' => "order_checkout:\n    path: /legacy-checkout\n    controller: App\\Controller\\OrderController::checkout\n",
            'README.md' => "# Orders\n\nPrimary route `route:order_checkout` (also `order_checkout`) handles payment.\nPlain prose mentioning order_checkout stays untouched.\n\n```sh\necho order_checkout\n```\n",
        ]);

        $before = $this->workspace->snapshot($this->workspace->root);
        $preview = $this->driver->run('refactor', ['action' => 'rename-route', 'from' => 'order_checkout', 'to' => 'billing_checkout', 'apply' => false]);
        self::assertSame('completed', $preview['status']);
        self::assertFalse($preview['data']['applied']);
        self::assertTrue($preview['data']['verified_syntax']);
        self::assertSame(5, $preview['data']['files_affected']);
        self::assertSame(['php' => 4, 'twig' => 3, 'yaml' => 1, 'markdown' => 2], $preview['data']['edits_by_layer']);
        self::assertSame($before, $this->workspace->snapshot($this->workspace->root));

        [$code, $applied] = $this->driver->cli('refactor', ['action' => 'rename-route', 'from' => 'order_checkout', 'to' => 'billing_checkout', '--apply' => true]);
        self::assertSame(0, $code);
        self::assertTrue($applied['data']['applied']);
        self::assertCount(5, $applied['changes']);

        $phpAfter = (string) file_get_contents($this->workspace->path('src/Controller/OrderController.php'));
        self::assertStringContainsString("name: 'billing_checkout'", $phpAfter);
        self::assertStringContainsString("generateUrl('billing_checkout')", $phpAfter);
        self::assertStringContainsString('redirectToRoute("billing_checkout")', $phpAfter);
        self::assertStringContainsString("generate('billing_checkout')", (string) file_get_contents($this->workspace->path('tests/OrderControllerTest.php')));
        self::assertStringNotContainsString('billing_checkout', (string) file_get_contents($this->workspace->path('src/Report/BillingReport.php')));

        self::assertStringNotContainsString('billing_checkout', (string) file_get_contents($this->workspace->path('src/Controller/OldRoute.php')));

        $twigAfter = (string) file_get_contents($this->workspace->path('templates/order/nav.html.twig'));
        self::assertStringContainsString("{# path('order_checkout')", $twigAfter);
        self::assertStringContainsString("{{ path('billing_checkout') }}", $twigAfter);
        self::assertStringContainsString("{% if label is available_to_user and label == 'order_checkout' %}{{ path('billing_checkout') }}{% endif %}", $twigAfter);
        self::assertStringStartsWith("billing_checkout:\n", (string) file_get_contents($this->workspace->path('config/routes.yaml')));

        $mdAfter = (string) file_get_contents($this->workspace->path('README.md'));
        self::assertStringContainsString('`route:billing_checkout`', $mdAfter);
        self::assertStringContainsString('Plain prose mentioning order_checkout stays untouched.', $mdAfter);
        self::assertStringContainsString("echo order_checkout\n", $mdAfter);
    }

    public function testTwigRenamesFollowByteOffsetsAndSkipDynamicOrUnrelatedArguments(): void
    {
        $file = 'templates/banner.html.twig';
        $before = <<<'TWIG'
Résumé {# {{ path('order') }} #}
{{ path(parameters: {label: 'order'}, name: "ord\x65r") }}
{{ url('order' ~ suffix) }}
{{ url("order#{suffix}") }}
{{ object?.path('order') }} {{ object.path('order') }}
{% verbatim %}{{ path('order') }}{% endverbatim %}
TWIG;
        $before = str_replace("\n", "\r\n", $before);
        $this->workspace->write($file, $before);
        $rename = ['action' => 'rename-route', 'from' => 'order', 'to' => 'view_order', 'apply' => true];
        $preview = $this->driver->run('refactor', $rename);
        self::assertFalse($preview['data']['applied']);
        self::assertCount(2, $preview['data']['dynamic_warnings']);
        $applied = $this->driver->run('refactor', $rename + ['acknowledge_dynamic' => true]);
        self::assertTrue($applied['data']['applied'], $applied['summary']);
        self::assertSame(str_replace('"ord\x65r"', '"view_order"', $before), file_get_contents($this->workspace->path($file)));
    }

    public function testTwigTemplateRenamesSkipPartsOfComputedTagTargets(): void
    {
        $file = 'templates/layout.html.twig';
        $before = <<<'TWIG'
{% include 'card.twig' ~ suffix %}
{% include prefix ~ 'card.twig' %}
{% include "prefix#{'card.twig'}" %}
{% include "card.twig#{suffix}" %}
{% include 'card.twig'|lower %}
{% include active == 'card.twig' ? 'card.twig' : 'other.twig' %}
TWIG;
        $this->workspace->writeFiles([$file => $before, 'templates/card.twig' => 'A card']);
        $rename = ['action' => 'rename-template', 'from' => 'card.twig', 'to' => 'panel.twig', 'apply' => true];
        $preview = $this->driver->run('refactor', $rename);
        self::assertFalse($preview['data']['applied']);
        self::assertCount(5, $preview['data']['dynamic_warnings']);
        $applied = $this->driver->run('refactor', $rename + ['acknowledge_dynamic' => true]);
        self::assertTrue($applied['data']['applied'], $applied['summary']);
        self::assertSame(str_replace("? 'card.twig'", "? 'panel.twig'", $before), file_get_contents($this->workspace->path($file)));
    }

    public function testTwigTemplateRenamesFollowIsolatedAndSandboxedCalls(): void
    {
        $file = 'templates/layout.html.twig';
        $before = <<<'TWIG'
{{ include_only(variables: {title: 'card.twig'}, template: 'card.twig') }}
{{ render_sandboxed(context: {id: 'card.twig'}, name: 'card.twig', output_strategy: 'html') }}
{{ source('card.twig') }}
TWIG;
        $this->workspace->writeFiles([$file => $before, 'templates/card.twig' => 'A card']);
        $result = $this->driver->run('refactor', ['action' => 'rename-template', 'from' => 'card.twig', 'to' => 'panel.twig', 'apply' => true]);
        self::assertTrue($result['data']['applied'], $result['summary']);
        self::assertSame(<<<'TWIG'
{{ include_only(variables: {title: 'card.twig'}, template: 'panel.twig') }}
{{ render_sandboxed(context: {id: 'card.twig'}, name: 'panel.twig', output_strategy: 'html') }}
{{ source('panel.twig') }}
TWIG, file_get_contents($this->workspace->path($file)));
    }

    public function testRenameRouteRespectsClassLevelRoutePrefixAndRefusesIncompatiblePrefix(): void
    {
        $this->workspace->write('src/Controller/PrefixedController.php', "<?php\nnamespace App\\Controller;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n#[Route('/orders', name: 'order_')]\nfinal class PrefixedController { #[Route('/create', name: 'create')] public function create(): void {} }\n");

        $refused = $this->driver->run('refactor', ['action' => 'rename-route', 'from' => 'order_create', 'to' => 'billing_create', 'apply' => true]);
        self::assertSame('incomplete', $refused['status']);
        self::assertFalse($refused['data']['applied']);

        $ok = $this->driver->run('refactor', ['action' => 'rename-route', 'from' => 'order_create', 'to' => 'order_submit', 'apply' => true]);
        self::assertSame('completed', $ok['status']);
        $after = (string) file_get_contents($this->workspace->path('src/Controller/PrefixedController.php'));
        self::assertStringContainsString("name: 'order_'", $after);
        self::assertStringContainsString("name: 'submit'", $after);
    }

    public function testRenameTemplateMovesFileEnforcesReceiverTypingAndRefusesSymlinkEscapes(): void
    {
        $this->workspace->writeFiles([
            'src/Controller/ShowController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Bridge\\Twig\\Attribute\\Template;\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\nuse Symfony\\Component\\HttpFoundation\\Response;\nfinal class ShowController extends AbstractController { #[Template('order/show.html.twig')] public function show(): Response { return \$this->render('order/show.html.twig'); } }\n",
            'src/Report/MarkdownRenderer.php' => "<?php\nnamespace App\\Report;\nfinal class MarkdownRenderer { public function render(string \$t): string { return \$t; } }\n",
            'src/Report/InvoiceExport.php' => "<?php\nnamespace App\\Report;\nfinal class InvoiceExport { public function go(MarkdownRenderer \$md): string { return \$md->render('order/show.html.twig'); } }\n",
            'src/Helper/UnknownRenderer.php' => "<?php\nnamespace App\\Helper;\nfinal class UnknownRenderer { public function go(object \$r): string { return \$r->render('order/show.html.twig'); } }\n",
            'templates/order/show.html.twig' => "{% extends 'base.html.twig' %}\n{% block body %}Order{% endblock %}\n",
            'templates/order/page.html.twig' => "{% include 'order/show.html.twig' %}\n{% form_theme form 'order/show.html.twig' %}\n",
            'config/packages/twig.yaml' => "twig:\n  form_themes:\n    - 'order/show.html.twig'\n",
            'README.md' => "Template `template:order/show.html.twig` lives at `templates/order/show.html.twig`.\n",
        ]);

        // UnknownRenderer blocks unacknowledged apply while MarkdownRenderer is never rewritten.
        $preview = $this->driver->run('refactor', ['action' => 'rename-template', 'from' => 'order/show.html.twig', 'to' => 'billing/order_show.html.twig', 'apply' => false]);
        $plannedPaths = array_column($preview['data']['files'], 'path');
        self::assertNotContains('src/Report/InvoiceExport.php', $plannedPaths);
        self::assertNotContains('src/Helper/UnknownRenderer.php', $plannedPaths);
        self::assertSame('ambiguous_receiver', $preview['data']['dynamic_warnings'][0]['kind'] ?? null);

        $applied = $this->driver->run('refactor', ['action' => 'rename-template', 'from' => 'order/show.html.twig', 'to' => 'billing/order_show.html.twig', 'apply' => true, 'acknowledge_dynamic' => true]);
        self::assertSame('completed', $applied['status']);
        self::assertFileDoesNotExist($this->workspace->path('templates/order/show.html.twig'));
        self::assertFileExists($this->workspace->path('templates/billing/order_show.html.twig'));
        self::assertStringContainsString("render('billing/order_show.html.twig')", (string) file_get_contents($this->workspace->path('src/Controller/ShowController.php')));
        self::assertStringContainsString("render('order/show.html.twig')", (string) file_get_contents($this->workspace->path('src/Report/InvoiceExport.php')));
        self::assertStringContainsString("- 'billing/order_show.html.twig'", (string) file_get_contents($this->workspace->path('config/packages/twig.yaml')));
        self::assertStringContainsString('`templates/billing/order_show.html.twig`', (string) file_get_contents($this->workspace->path('README.md')));

        // Symlinked template ancestors (from or to) fail closed without touching files outside root.
        $outside = $this->workspace->base.'/outside';
        mkdir($outside, 0777, true);
        file_put_contents($outside.'/secret.html.twig', "secret\n");
        symlink($outside, $this->workspace->path('templates/link'));
        self::assertSame('incomplete', $this->driver->run('refactor', ['action' => 'rename-template', 'from' => 'link/secret.html.twig', 'to' => 'stolen.html.twig', 'apply' => true])['status']);
        self::assertSame('incomplete', $this->driver->run('refactor', ['action' => 'rename-template', 'from' => 'billing/order_show.html.twig', 'to' => 'link/escaped.html.twig', 'apply' => true])['status']);
        self::assertFileExists($outside.'/secret.html.twig');
        self::assertFileDoesNotExist($outside.'/escaped.html.twig');
    }

    public function testRenameParameterUpdatesAllLayersAndMatchesMatePreview(): void
    {
        $this->workspace->writeFiles([
            'src/Service/LimitService.php' => "<?php\nnamespace App\\Service;\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\nuse Symfony\\Component\\DependencyInjection\\Attribute\\Autowire;\nfinal class LimitService { public function __construct(#[Autowire(param: 'app.order_limit')] private readonly int \$l, #[Autowire('%app.order_limit%')] private readonly int \$m) {} public function read(AbstractController \$c): mixed { return \$c->getParameter('app.order_limit'); } }\n",
            'config/services.yaml' => "parameters:\n  app.order_limit: 50\nservices:\n  App\\Service\\LimitService:\n    arguments:\n      \$limit: '%app.order_limit%'\n",
            'README.md' => "Configure `%app.order_limit%` via `parameter:app.order_limit`.\n",
        ]);

        $mate = $this->driver->mate('refactor', ['rename-parameter', 'app.order_limit', 'billing.order_limit', false]);
        self::assertSame('completed', $mate['status']);
        self::assertSame(3, $mate['data']['files_affected']);

        $applied = $this->driver->run('refactor', ['action' => 'rename-parameter', 'from' => 'app.order_limit', 'to' => 'billing.order_limit', 'apply' => true]);
        self::assertTrue($applied['data']['applied']);
        self::assertStringContainsString("getParameter('billing.order_limit')", (string) file_get_contents($this->workspace->path('src/Service/LimitService.php')));
        self::assertStringContainsString('  billing.order_limit: 50', (string) file_get_contents($this->workspace->path('config/services.yaml')));
        self::assertStringContainsString('`parameter:billing.order_limit`', (string) file_get_contents($this->workspace->path('README.md')));
    }

    public function testDynamicSafetyGateMultilineTwigAndMultiLevelControllerInheritance(): void
    {
        $this->workspace->writeFiles([
            'src/Controller/BaseController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\nabstract class BaseController extends AbstractController {}\n",
            'src/Controller/CheckoutController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Component\\HttpFoundation\\Response;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nfinal class CheckoutController extends BaseController { #[Route('/checkout', name: 'order_checkout')] public function go(string \$dyn): Response { \$this->generateUrl('order_checkout'); \$this->generateUrl(\$dyn); \$this->getParameter('app.order_limit'); return \$this->render('order/show.html.twig'); } }\n",
            'templates/multiline.html.twig' => "{# {{ path('order_checkout') }} #}\n{% verbatim %}{{ path('order_checkout') }}{% endverbatim %}\n<a href=\"{{ path(\n    'order_checkout',\n    {fallback: 'order_checkout'}\n) }}\">Go</a>\n{% include ['fallback.html.twig', 'order/show.html.twig'] with {label: 'order/show.html.twig'} %}\n",
            'config/packages/twig.yaml' => "twig:\n  globals:\n    example_label: 'order/show.html.twig'\n  form_themes:\n    - 'order/show.html.twig'\nwhen@dev:\n  twig:\n    form_themes: ['order/show.html.twig', 'keep.html.twig']\n",
        ]);

        // PhpAstFactSource resolves multi-level BaseController -> AbstractController as Proven.
        $model = WorkspaceModel::compose(
            new WorkspaceContext($this->workspace->root, '.symple', new LocalFileSystemStore($this->workspace->root), new Budget(maxSteps: 500)),
            [new PhpAstFactSource()],
        );
        self::assertNotEmpty($model->effectiveFacts(relation: 'references_route', object: 'route:order_checkout'));
        self::assertNotEmpty($model->effectiveFacts(relation: 'renders', object: 'template:order/show.html.twig'));

        // Unacknowledged dynamic generateUrl($dyn) refuses apply; acknowledged apply rewrites all layers cleanly.
        $refused = $this->driver->run('refactor', ['action' => 'rename-route', 'from' => 'order_checkout', 'to' => 'billing_checkout', 'apply' => true, 'acknowledge_dynamic' => false]);
        self::assertSame('incomplete', $refused['status']);
        self::assertTrue($refused['data']['requires_dynamic_acknowledgement'] ?? false);

        self::assertTrue($this->driver->run('refactor', ['action' => 'rename-route', 'from' => 'order_checkout', 'to' => 'billing_checkout', 'apply' => true, 'acknowledge_dynamic' => true])['data']['applied']);
        self::assertTrue($this->driver->run('refactor', ['action' => 'rename-template', 'from' => 'order/show.html.twig', 'to' => 'billing/show.html.twig', 'apply' => true])['data']['applied']);
        self::assertTrue($this->driver->run('refactor', ['action' => 'rename-parameter', 'from' => 'app.order_limit', 'to' => 'billing.order_limit', 'apply' => true])['data']['applied']);

        $ctrlAfter = (string) file_get_contents($this->workspace->path('src/Controller/CheckoutController.php'));
        self::assertStringContainsString("generateUrl('billing_checkout')", $ctrlAfter);
        self::assertStringContainsString("render('billing/show.html.twig')", $ctrlAfter);
        self::assertStringContainsString("getParameter('billing.order_limit')", $ctrlAfter);

        $twigAfter = (string) file_get_contents($this->workspace->path('templates/multiline.html.twig'));
        self::assertStringContainsString("{# {{ path('order_checkout') }} #}", $twigAfter);
        self::assertStringContainsString("{% verbatim %}{{ path('order_checkout') }}{% endverbatim %}", $twigAfter);
        self::assertStringContainsString("path(\n    'billing_checkout',\n    {fallback: 'order_checkout'}\n)", $twigAfter);
        self::assertStringContainsString("{% include ['fallback.html.twig', 'billing/show.html.twig'] with {label: 'order/show.html.twig'} %}", $twigAfter);

        $yamlAfter = (string) file_get_contents($this->workspace->path('config/packages/twig.yaml'));
        self::assertStringContainsString("example_label: 'order/show.html.twig'", $yamlAfter);
        self::assertStringContainsString("form_themes: ['billing/show.html.twig', 'keep.html.twig']", $yamlAfter);

        // Unknown external vendor base class emits blocking ambiguous_receiver warning.
        $this->workspace->write('src/Controller/ExternalChildController.php', "<?php\nnamespace App\\Controller;\nuse Vendor\\UnknownBundle\\VendorBaseController;\nfinal class ExternalChildController extends VendorBaseController { public function go(): string { return \$this->generateUrl('billing_checkout'); } }\n");
        $extRefused = $this->driver->run('refactor', ['action' => 'rename-route', 'from' => 'billing_checkout', 'to' => 'final_checkout', 'apply' => true, 'acknowledge_dynamic' => false]);
        self::assertSame('incomplete', $extRefused['status']);
        self::assertNotEmpty(array_filter(
            $extRefused['data']['dynamic_warnings'],
            static fn (array $w): bool => 'ambiguous_receiver' === ($w['kind'] ?? null) && 'src/Controller/ExternalChildController.php' === ($w['file'] ?? null),
        ));
    }
}
