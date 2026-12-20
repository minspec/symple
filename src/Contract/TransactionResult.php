<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Outcome of PatchTransaction::commit() or PatchTransaction::recover(), never hiding
 * partial rollbacks or pending recovery journals.
 */
final readonly class TransactionResult
{
    public const STATUS_COMMITTED = 'committed';
    public const STATUS_COMMIT_UNFINALIZED = 'commit_unfinalized';
    public const STATUS_PREVIEW = 'preview';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_ROLLED_BACK = 'rolled_back';
    public const STATUS_ROLLBACK_FAILED = 'rollback_failed';
    public const STATUS_RECOVERED = 'recovered';

    /**
     * @param list<string>               $changes
     * @param list<string>               $rolledBack
     * @param list<array<string, mixed>> $failedRestores
     * @param list<string>               $errors
     */
    public function __construct(
        public string $status,
        public bool $applied,
        public bool $recoveryPending = false,
        public ?string $journalPath = null,
        public array $changes = [],
        public array $rolledBack = [],
        public array $failedRestores = [],
        public array $errors = [],
        public ?PatchPlan $plan = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'applied' => $this->applied,
            'recovery_pending' => $this->recoveryPending,
            'journal_path' => $this->journalPath,
            'changes' => $this->changes,
            'rolled_back' => $this->rolledBack,
            'failed_restores' => $this->failedRestores,
            'errors' => $this->errors,
        ];
    }
}
