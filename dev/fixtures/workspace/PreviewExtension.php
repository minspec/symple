<?php

declare(strict_types=1);

namespace App;

use Minspec\Symple\Contract\AdapterRegistry;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Contract\WorkspaceExtension;

/** A Symfony service decorator swaps just the storefront source. */
final readonly class PreviewExtension implements WorkspaceExtension
{
    public function __construct(private WorkspaceExtension $inner)
    {
    }

    public static function apiVersion(): int
    {
        return 1;
    }

    public function configure(AdapterRegistry $adapters, WorkspaceContext $context): void
    {
        $this->inner->configure($adapters, $context);
        $adapters->replace('source:storefront', new StorefrontSource('preview'));
    }
}
