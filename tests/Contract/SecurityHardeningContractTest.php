<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\WiringIntegrityObserver;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\RuntimeBrowserFactSource;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Operations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SecurityHardeningContractTest extends TestCase
{
    private string $directory;
    private string $root;
    private string $outside;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-hardening-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        $this->outside = $this->directory.'/outside';
        mkdir($this->root, 0777, true);
        mkdir($this->outside, 0777, true);
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/hardening'], JSON_THROW_ON_ERROR)."\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testLocalFileSystemStoreRejectsSymlinkAncestorEscapesOnAllOperations(): void
    {
        $victim = $this->outside.'/victim.txt';
        file_put_contents($victim, "outside-secret\n");
        mkdir($this->root.'/src', 0777, true);
        symlink($this->outside, $this->root.'/src/link');

        $store = new LocalFileSystemStore($this->root);

        self::assertFalse($store->exists('src/link/victim.txt'));

        try {
            $store->remove('src/link/victim.txt');
            self::fail('remove() must reject symlink ancestor escape.');
        } catch (\RuntimeException) {
            self::assertFileExists($victim);
        }

        try {
            $store->rename('src/link/victim.txt', 'src/stolen.txt');
            self::fail('rename() must reject symlink ancestor escape.');
        } catch (\RuntimeException) {
            self::assertFileExists($victim);
            self::assertFileDoesNotExist($this->root.'/src/stolen.txt');
        }

        try {
            $store->writeAtomic('src/link/injected.txt', 'pwned');
            self::fail('writeAtomic() must reject symlink ancestor escape.');
        } catch (\RuntimeException) {
            self::assertFileDoesNotExist($this->outside.'/injected.txt');
        }
    }

    public function testTwigFactSourceCapturesAttributesAfterTwigExpressionInSameHtmlTag(): void
    {
        mkdir($this->root.'/templates/order', 0777, true);
        file_put_contents(
            $this->root.'/templates/order/delete.html.twig',
            "<form method=\"post\" action=\"{{ path('order_delete', {id: order.id}) }}\" data-turbo-confirm=\"Delete?\" data-controller=\"uxor-confirm-dialog\" style=\"color:red\">\n</form>\n",
        );

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        );
        $model = WorkspaceModel::compose($context, [new TwigFactSource()]);

        self::assertNotEmpty($model->effectiveFacts(subject: 'template:order/delete.html.twig', relation: 'uses_protocol', object: 'protocol:turbo-confirm'));
        self::assertNotEmpty($model->effectiveFacts(subject: 'template:order/delete.html.twig', relation: 'uses_stimulus', object: 'stimulus:uxor-confirm-dialog'));
        self::assertNotEmpty($model->nodeOnPlane('template:order/delete.html.twig', Plane::Disk)['csp_inline_styles'] ?? []);
    }

    public function testPatchTransactionRefusesMalformedJournalInsteadOfDeletingIt(): void
    {
        $store = new LocalFileSystemStore($this->root);
        $journalPath = '.symple/mago/.refactor-journal-corrupt.json';
        $store->writeAtomic($journalPath, "{}\n");

        $tx = new PatchTransaction($store);
        $result = $tx->recover($journalPath);

        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $result->status);
        self::assertTrue($result->recoveryPending);
        self::assertTrue($store->exists($journalPath), 'Malformed journal must never be deleted.');
    }

    public function testRuntimeBrowserFactSourceFlagsCorruptArtifactAsUnavailable(): void
    {
        mkdir($this->root.'/var/symple', 0777, true);
        file_put_contents($this->root.'/var/symple/browser-diagnostics.json', "{not-valid-json");

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        );
        $obs = (new RuntimeBrowserFactSource())->observe($context);

        self::assertSame(Completeness::Unavailable, $obs->completeness);
        self::assertNotEmpty($obs->blindSpots);
    }

    public function testRenameTemplateEnforcesReceiverTypingOnPhpRenderCalls(): void
    {
        mkdir($this->root.'/src/Report', 0777, true);
        mkdir($this->root.'/src/Helper', 0777, true);
        file_put_contents($this->root.'/src/Report/MarkdownRenderer.php', "<?php\nnamespace App\\Report;\nfinal class MarkdownRenderer { public function render(string \$tpl): string { return \$tpl; } }\n");
        file_put_contents($this->root.'/src/Report/InvoiceExport.php', "<?php\nnamespace App\\Report;\nfinal class InvoiceExport { public function go(MarkdownRenderer \$md): string { return \$md->render('order/show.html.twig'); } }\n");
        file_put_contents($this->root.'/src/Helper/UnknownRenderer.php', "<?php\nnamespace App\\Helper;\nfinal class UnknownRenderer { public function go(object \$renderer): string { return \$renderer->render('order/show.html.twig'); } }\n");

        $preview = Operations::create()->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-template',
            'from' => 'order/show.html.twig',
            'to' => 'billing/show.html.twig',
            'apply' => false,
        ]);

        self::assertSame('completed', $preview['status']);
        self::assertSame([], $preview['data']['files'], 'Neither MarkdownRenderer nor untyped object->render() may be rewritten.');
        self::assertNotEmpty($preview['data']['dynamic_warnings']);
        self::assertSame('ambiguous_receiver', $preview['data']['dynamic_warnings'][0]['kind']);
        self::assertSame('src/Helper/UnknownRenderer.php', $preview['data']['dynamic_warnings'][0]['file']);
    }

    public function testWiringIntegrityFlagsBrokenReferenceWhenSoleDiskRouteIsRemovedInBuffer(): void
    {
        mkdir($this->root.'/src/Controller', 0777, true);
        mkdir($this->root.'/templates', 0777, true);
        file_put_contents(
            $this->root.'/src/Controller/OnlyController.php',
            "<?php\nnamespace App\\Controller;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nfinal class OnlyController { #[Route('/only', name: 'only_route')] public function index(): void {} }\n",
        );
        file_put_contents(
            $this->root.'/templates/nav.html.twig',
            "<a href=\"{{ path('only_route') }}\">Only</a>\n",
        );

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 500),
            buffers: [
                'src/Controller/OnlyController.php' => "<?php\nnamespace App\\Controller;\nfinal class OnlyController { public function index(): void {} }\n",
            ],
        );
        $model = WorkspaceModel::compose($context, [new PhpAstFactSource(), new TwigFactSource()]);
        $assessment = (new WiringIntegrityObserver())->analyze($model, new Budget(maxSteps: 100));

        self::assertNotEmpty($assessment->findings);
        self::assertSame('broken_reference', $assessment->findings[0]->category);
    }

    public function testLocalFileSystemStorePreservesExistingFileModesAndRestrictsJournalPermissions(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX file mode assertions require a POSIX filesystem.');
        }

        mkdir($this->root.'/src', 0777, true);
        mkdir($this->root.'/bin', 0777, true);
        $secretFile = $this->root.'/src/Secret.php';
        $execFile = $this->root.'/bin/console-helper.php';
        file_put_contents($secretFile, "<?php\n// secret v1\n");
        file_put_contents($execFile, "#!/usr/bin/env php\n<?php\n// exec v1\n");
        chmod($secretFile, 0600);
        chmod($execFile, 0755);

        $store = new LocalFileSystemStore($this->root);
        $store->writeAtomic('src/Secret.php', "<?php\n// secret v2\n");
        $store->writeAtomic('bin/console-helper.php', "#!/usr/bin/env php\n<?php\n// exec v2\n");

        clearstatcache(true, $secretFile);
        clearstatcache(true, $execFile);
        self::assertSame(0600, fileperms($secretFile) & 0777, 'Existing 0600 file must keep owner-only permissions.');
        self::assertSame(0755, fileperms($execFile) & 0777, 'Existing 0755 executable must retain execute permissions.');

        // Trigger a double-fault in PatchTransaction so the recovery journal stays on disk for mode inspection.
        $faultStore = new FaultInjectingFileStore($store);
        $faultStore->failWriteOnPath('bin/console-helper.php', occurrence: 1, message: 'Primary write fault');
        $faultStore->failWriteOnPath('src/Secret.php', occurrence: 2, message: 'Rollback fault');
        $tx = new PatchTransaction($faultStore);
        $plan = new \Minspec\Symple\Contract\PatchPlan(
            intent: new \Minspec\Symple\Contract\EditIntent('rename-route', 'a', 'b'),
            writes: [
                new \Minspec\Symple\Contract\FileWrite('src/Secret.php', 'php', $store->sha256('src/Secret.php'), "<?php\n// secret v3\n"),
                new \Minspec\Symple\Contract\FileWrite('bin/console-helper.php', 'php', $store->sha256('bin/console-helper.php'), "#!/usr/bin/env php\n<?php\n// exec v3\n"),
            ],
            moves: [],
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );
        $res = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $res->status);
        self::assertNotNull($res->journalPath);

        $journalAbs = $this->root.'/'.$res->journalPath;
        $journalDirAbs = dirname($journalAbs);
        clearstatcache(true, $journalAbs);
        clearstatcache(true, $journalDirAbs);
        self::assertSame('.refactor-journals', basename($journalDirAbs));
        self::assertSame(0700, fileperms($journalDirAbs) & 0777, 'Journal directory must be 0700.');
        self::assertSame(0600, fileperms($journalAbs) & 0777, 'Journal file must be 0600.');

        // Recover and verify restored secret file STILL preserves 0600!
        $faultStore->clearFaults();
        $recovered = $tx->recover($res->journalPath);
        self::assertSame(TransactionResult::STATUS_RECOVERED, $recovered->status);
        clearstatcache(true, $secretFile);
        self::assertSame(0600, fileperms($secretFile) & 0777, 'Rolled-back 0600 file must preserve its mode.');

        // Also test recreating a DELETED 0600 target (and deleted 0755 move source) during recovery under umask 0022!
        $prevUmask = umask(0022);
        try {
            $faultStore->resetCounters();
            $faultStore->failWriteOnPath('bin/console-helper.php', occurrence: 1, message: 'Primary write fault #2');
            $faultStore->failWriteOnPath('src/Secret.php', occurrence: 2, message: 'Rollback fault #2');
            $plan2 = new \Minspec\Symple\Contract\PatchPlan(
                intent: new \Minspec\Symple\Contract\EditIntent('rename-route', 'a', 'b'),
                writes: [
                    new \Minspec\Symple\Contract\FileWrite('src/Secret.php', 'php', $store->sha256('src/Secret.php'), "<?php\n// secret v4\n"),
                    new \Minspec\Symple\Contract\FileWrite('bin/console-helper.php', 'php', $store->sha256('bin/console-helper.php'), "#!/usr/bin/env php\n<?php\n// exec v4\n"),
                ],
                moves: [],
                conflicts: [],
                blindSpots: [],
                verifiedSyntax: true,
            );
            $res2 = $tx->commit($plan2);
            self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $res2->status);
            self::assertNotNull($res2->journalPath);

            // Simulate deletion of the 0600 target file before recovery runs!
            unlink($secretFile);
            self::assertFileDoesNotExist($secretFile);

            $faultStore->clearFaults();
            $recreated = $tx->recover($res2->journalPath);
            self::assertSame(TransactionResult::STATUS_RECOVERED, $recreated->status);
            clearstatcache(true, $secretFile);
            self::assertFileExists($secretFile);
            self::assertSame(0600, fileperms($secretFile) & 0777, 'Recreated deleted 0600 recovery target must restore recorded 0600 mode (not 0644).');
        } finally {
            umask($prevUmask);
        }
    }

    public function testMultiLevelControllerInheritanceRewritesAndUnknownExternalBaseFailsClosed(): void
    {
        mkdir($this->root.'/src/Controller', 0777, true);
        file_put_contents($this->root.'/src/Controller/BaseController.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
abstract class BaseController extends AbstractController {}
PHP);
        file_put_contents($this->root.'/src/Controller/CheckoutController.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
final class CheckoutController extends BaseController
{
    #[Route('/checkout', name: 'order_checkout')]
    public function checkout(): Response
    {
        $url = $this->generateUrl('order_checkout');
        $limit = $this->getParameter('app.order_limit');
        return $this->render('order/show.html.twig', ['url' => $url, 'limit' => $limit]);
    }
}
PHP);

        // 1. PhpAstFactSource resolves CheckoutController -> BaseController -> AbstractController as Proven!
        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 500),
        );
        $model = WorkspaceModel::compose($context, [new PhpAstFactSource()]);
        self::assertNotEmpty($model->effectiveFacts(relation: 'references_route', object: 'route:order_checkout'));
        self::assertNotEmpty($model->effectiveFacts(relation: 'renders', object: 'template:order/show.html.twig'));

        // 2. CrossLayerRefactor rewrites route, template, and parameter through BaseController cleanly!
        $ops = Operations::create();
        $routeRes = $ops->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'order_checkout',
            'to' => 'billing_checkout',
            'apply' => true,
        ]);
        self::assertSame('completed', $routeRes['status']);
        self::assertTrue($routeRes['data']['applied']);

        $tplRes = $ops->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-template',
            'from' => 'order/show.html.twig',
            'to' => 'billing/show.html.twig',
            'apply' => true,
        ]);
        self::assertSame('completed', $tplRes['status']);
        self::assertTrue($tplRes['data']['applied']);

        $paramRes = $ops->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-parameter',
            'from' => 'app.order_limit',
            'to' => 'billing.order_limit',
            'apply' => true,
        ]);
        self::assertSame('completed', $paramRes['status']);
        self::assertTrue($paramRes['data']['applied']);

        $after = (string) file_get_contents($this->root.'/src/Controller/CheckoutController.php');
        self::assertStringContainsString("generateUrl('billing_checkout')", $after);
        self::assertStringContainsString("render('billing/show.html.twig'", $after);
        self::assertStringContainsString("getParameter('billing.order_limit')", $after);

        // 3. A controller extending an unknown external vendor base MUST emit ambiguous_receiver (never silently skip!).
        file_put_contents($this->root.'/src/Controller/ExternalChildController.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Vendor\UnknownBundle\VendorBaseController;
final class ExternalChildController extends VendorBaseController
{
    public function go(): string
    {
        return $this->generateUrl('billing_checkout');
    }
}
PHP);

        $extPreview = $ops->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'billing_checkout',
            'to' => 'final_checkout',
            'apply' => false,
        ]);
        self::assertSame('completed', $extPreview['status']);
        $ambiguous = array_values(array_filter(
            $extPreview['data']['dynamic_warnings'],
            static fn (array $w): bool => 'ambiguous_receiver' === ($w['kind'] ?? null)
                && 'src/Controller/ExternalChildController.php' === ($w['file'] ?? null),
        ));
        self::assertNotEmpty($ambiguous, 'Unknown external controller base must emit blocking ambiguous_receiver warning.');

        $extRefused = $ops->run('refactor', [
            'project_root' => $this->root,
            'action' => 'rename-route',
            'from' => 'billing_checkout',
            'to' => 'final_checkout',
            'apply' => true,
            'acknowledge_dynamic' => false,
        ]);
        self::assertSame('incomplete', $extRefused['status']);
        self::assertFalse($extRefused['data']['applied']);
    }
}
