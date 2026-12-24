<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/** Explicitly enabled by the root application. No setup or discovery hooks. */
interface WorkspaceExtension
{
    public const int API = 1;

    /** Return the literal contract version implemented by the extension. */
    public static function apiVersion(): int;

    public function configure(AdapterRegistry $adapters, WorkspaceContext $context): void;
}
