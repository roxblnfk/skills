<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Stub;

use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\Auditor;
use LLM\Skills\Audit\AuditorResult;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\VerdictStatus;

/**
 * Auditor that plays back a script: each call returns or throws the next item, and the last
 * item repeats once the script runs out. Counts its calls.
 */
final class ScriptedAuditor implements Auditor
{
    public int $calls = 0;

    /**
     * @param list<AuditorResult|AuditException> $script
     * @param non-empty-string $fingerprint
     * @param non-empty-string|null $version
     */
    public function __construct(
        private readonly array $script = [],
        private readonly string $fingerprint = 'fp',
        private readonly ?string $version = null,
        private readonly bool $offline = true,
    ) {}

    public static function returning(VerdictStatus $status, bool $offline = true): self
    {
        return new self([new AuditorResult($status)], offline: $offline);
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public function version(): ?string
    {
        return $this->version;
    }

    public function offline(): bool
    {
        return $this->offline;
    }

    public function audit(AuditSubject $subject): AuditorResult
    {
        $item = $this->script === []
            ? new AuditorResult(VerdictStatus::Pass)
            : $this->script[\min($this->calls, \count($this->script) - 1)];
        ++$this->calls;
        if ($item instanceof AuditException) {
            throw $item;
        }

        return $item;
    }
}
