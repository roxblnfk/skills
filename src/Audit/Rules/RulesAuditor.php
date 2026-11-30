<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Rules;

use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Audit\Auditor;
use LLM\Skills\Audit\AuditorResult;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Filesystem\LinkGuard;
use LLM\Skills\Info;
use LLM\Skills\Validation\Severity;

/**
 * The `rules` step: the built-in pre-screen plus the project's own patterns and words.
 *
 * An error finding fails the skill and a warning warns; info findings leave it passing.
 *
 * @internal
 */
final class RulesAuditor implements Auditor
{
    private const SCAN_LIMIT = 16 * 1024 * 1024;

    /**
     * @param list<PatternRule> $rules
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $builtin = true,
        private readonly array $rules = [],
        private readonly BuiltinScanner $scanner = new BuiltinScanner(),
    ) {}

    /**
     * @param list<AuditFinding> $findings
     *
     * @psalm-pure
     */
    public static function verdictFor(array $findings): VerdictStatus
    {
        $status = VerdictStatus::Pass;
        foreach ($findings as $finding) {
            if ($finding->severity === Severity::Error) {
                return VerdictStatus::Fail;
            }
            if ($finding->severity === Severity::Warning) {
                $status = VerdictStatus::Warn;
            }
        }

        return $status;
    }

    #[\Override]
    public function fingerprint(): string
    {
        $rules = \array_map(
            static fn(PatternRule $r): array => [$r->regex, $r->severity->value, $r->code, $r->message],
            $this->rules,
        );

        return 'sha256:' . \hash('sha256', \json_encode(['rules', $this->builtin, $rules], \JSON_THROW_ON_ERROR));
    }

    #[\Override]
    public function version(): ?string
    {
        return $this->builtin ? Info::version() : null;
    }

    #[\Override]
    public function offline(): bool
    {
        return true;
    }

    #[\Override]
    public function audit(AuditSubject $subject): AuditorResult
    {
        $findings = $this->builtin ? $this->scanner->scan((string) $subject->directory) : [];
        if ($this->rules !== []) {
            $this->scanCustom((string) $subject->directory, '', $findings);
        }

        return new AuditorResult(self::verdictFor($findings), $findings);
    }

    /**
     * @param list<AuditFinding> $findings
     */
    private function scanCustom(string $dir, string $prefix, array &$findings): void
    {
        $entries = @\scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $entry;
            if (LinkGuard::isLink($path)) {
                continue;
            }
            if (\is_dir($path)) {
                $this->scanCustom($path, $prefix . $entry . '/', $findings);
                continue;
            }
            $content = @\file_get_contents($path, false, null, 0, self::SCAN_LIMIT);
            if ($content === false || \str_contains(\substr($content, 0, 8192), "\0")) {
                continue;
            }
            foreach (\preg_split('/\r\n|\n|\r/', $content) ?: [] as $i => $line) {
                foreach ($this->rules as $rule) {
                    $match = $rule->match($line);
                    if ($match !== null) {
                        $findings[] = new AuditFinding(
                            $rule->severity,
                            $rule->code,
                            \str_replace('{match}', $match, $rule->message),
                            $prefix . $entry,
                            $i + 1,
                        );
                    }
                }
            }
        }
    }
}
