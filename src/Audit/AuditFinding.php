<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use LLM\Skills\Validation\Severity;

/**
 * One observation an auditor made about a skill.
 *
 * @psalm-immutable
 */
final class AuditFinding
{
    /**
     * @param non-empty-string $code stable kebab-case identifier of the check
     * @param string|null $file path relative to the skill directory, forward slashes;
     *        `null` when the finding is about the skill as a whole
     * @param positive-int|null $line 1-based line in `$file`
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly Severity $severity,
        public readonly string $code,
        public readonly string $message,
        public readonly ?string $file = null,
        public readonly ?int $line = null,
    ) {}

    /**
     * @throws \InvalidArgumentException when `$data` is not a serialized finding
     *
     * @psalm-pure
     */
    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('a finding must be an object');
        }
        /** @var mixed $severity */
        $severity = $data['severity'] ?? null;
        $severity = \is_string($severity) ? Severity::tryFrom($severity) : null;
        /** @var mixed $code */
        $code = $data['code'] ?? null;
        /** @var mixed $message */
        $message = $data['message'] ?? null;
        /** @var mixed $file */
        $file = $data['file'] ?? null;
        /** @var mixed $line */
        $line = $data['line'] ?? null;
        if ($severity === null || !\is_string($code) || $code === '' || !\is_string($message)
            || ($file !== null && !\is_string($file)) || ($line !== null && (!\is_int($line) || $line < 1))) {
            throw new \InvalidArgumentException('a finding needs a severity, a code and a message');
        }

        return new self($severity, $code, $message, $file, $line);
    }

    /**
     * @return array{severity: string, code: string, message: string, file?: string, line?: int}
     *
     * @psalm-mutation-free
     */
    public function toArray(): array
    {
        $data = ['severity' => $this->severity->value, 'code' => $this->code, 'message' => $this->message];
        if ($this->file !== null) {
            $data['file'] = $this->file;
        }
        if ($this->line !== null) {
            $data['line'] = $this->line;
        }

        return $data;
    }

    /**
     * `file:line` where the finding points, or `null` for the whole skill.
     *
     * @psalm-mutation-free
     */
    public function location(): ?string
    {
        if ($this->file === null) {
            return null;
        }

        return $this->line === null ? $this->file : $this->file . ':' . $this->line;
    }
}
