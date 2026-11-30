<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Rules;

use LLM\Skills\Validation\Severity;

/**
 * A project-defined check: a regular expression matched against every line of every text
 * file of a skill.
 *
 * @psalm-immutable
 */
final class PatternRule
{
    /**
     * @param non-empty-string $regex complete PCRE pattern, delimiters and flags included
     * @param non-empty-string $code finding code
     * @param non-empty-string $message finding message; `{match}` is replaced with the matched text
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $regex,
        public readonly Severity $severity,
        public readonly string $code,
        public readonly string $message,
    ) {}

    /**
     * A rule from a bare regular expression, as written in `skills.json`: no delimiters,
     * matched case-sensitively as UTF-8.
     *
     * @param non-empty-string $pattern
     * @param non-empty-string|null $message
     *
     * @throws \InvalidArgumentException when the pattern does not compile
     *
     * @psalm-pure
     */
    public static function fromRegex(string $pattern, Severity $severity, ?string $message = null, ?string $code = null, bool $caseInsensitive = false): self
    {
        // A `~` the user already escaped stays as it is; only a bare one needs escaping.
        $body = (string) \preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $pattern);
        $regex = '~' . $body . '~u' . ($caseInsensitive ? 'i' : '');
        self::assertCompiles($regex, $pattern);

        return new self(
            $regex,
            $severity,
            $code !== null && $code !== '' ? $code : 'custom-pattern',
            $message ?? \sprintf('matches the project rule /%s/: "{match}"', $pattern),
        );
    }

    /**
     * A rule that finds a word or phrase, case-insensitively and on word boundaries.
     *
     * @param non-empty-string $word
     *
     * @psalm-pure
     */
    public static function fromWord(string $word, Severity $severity): self
    {
        $regex = '~(?<![\p{L}\p{N}_])' . \preg_quote($word, '~') . '(?![\p{L}\p{N}_])~ui';

        return new self($regex, $severity, 'custom-word', \sprintf('contains the word "%s" the project audits for', $word));
    }

    /**
     * The matched text of `$line`, or `null` when the rule does not match.
     *
     * @psalm-mutation-free
     */
    public function match(string $line): ?string
    {
        return @\preg_match($this->regex, $line, $m) === 1 ? $m[0] : null;
    }

    /**
     * @param non-empty-string $regex
     *
     * @throws \InvalidArgumentException
     *
     * @psalm-pure
     */
    private static function assertCompiles(string $regex, string $pattern): void
    {
        /** @psalm-suppress ImpureFunctionCall compiling a pattern has no lasting effect */
        if (@\preg_match($regex, '') === false) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a valid regular expression', $pattern));
        }
    }
}
