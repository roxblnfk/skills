<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * Thrown by an {@see Auditor} that could not reach a verdict.
 */
final class AuditException extends \RuntimeException
{
    /**
     * @param bool $retryable whether trying again may succeed, as after a timeout or a 503
     * @param int|null $retryAfter seconds the remote side asked to wait before the next try
     */
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
