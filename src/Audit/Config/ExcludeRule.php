<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Config;

use LLM\Skills\Audit\AuditSubject;

/**
 * Skills installed without an audit: a donor glob, optionally narrowed to skill names.
 * `*` matches any run of characters, everything else matches literally.
 *
 * @psalm-immutable
 */
final class ExcludeRule
{
    /**
     * @param non-empty-string $package glob over the donor name shown by the sync
     * @param non-empty-string|null $skill glob over the skill directory name; `null` matches all
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $package,
        public readonly ?string $skill = null,
    ) {}

    /**
     * @psalm-mutation-free
     */
    public function matches(AuditSubject $subject): bool
    {
        return self::globMatches($this->package, $subject->packageName)
            && ($this->skill === null || self::globMatches($this->skill, $subject->name));
    }

    /**
     * The rule as configured: a bare string, or an object when it names skills.
     *
     * @return non-empty-string|array{package: non-empty-string, skill: non-empty-string}
     *
     * @psalm-mutation-free
     */
    public function toConfig(): string|array
    {
        return $this->skill === null ? $this->package : ['package' => $this->package, 'skill' => $this->skill];
    }

    /**
     * @psalm-pure
     */
    private static function globMatches(string $pattern, string $subject): bool
    {
        $regex = '~^' . \str_replace('\*', '.*', \preg_quote($pattern, '~')) . '$~D';

        return \preg_match($regex, $subject) === 1;
    }
}
