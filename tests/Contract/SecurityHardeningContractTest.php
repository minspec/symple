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
}
