<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Config;

use LLM\Skills\Audit\Rules\PatternRule;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Config\Exception\MalformedProjectConfig;
use LLM\Skills\Validation\Severity;

/**
 * Validates the `audit` block of `skills.json` into an {@see AuditConfig}.
 *
 * Strict like the rest of the file: an unknown key, a wrong type or a regular expression
 * that does not compile is fatal.
 *
 * @internal
 */
final class AuditConfigMapper
{
    public const KEYS = ['steps', 'cache', 'run-in-ci', 'exclude', 'fail-on'];

    /**
     * Item of `steps` or `exclude` in `skills.local.json` that stands for the list of the
     * layer below, so a local list extends the shared one instead of replacing it.
     */
    public const INHERIT = '...';

    /** Keys whose lists understand {@see self::INHERIT}. */
    public const SPLICED_LISTS = ['steps', 'exclude'];

    private const COMMON_STEP_KEYS = ['type', 'id', 'required', 'ttl', 'retry'];
    private const STEP_KEYS = [
        'rules' => ['builtin', 'patterns', 'words'],
        'command' => ['run', 'prompt', 'timeout'],
        'skills-sh' => ['providers', 'legacy-fallback'],
    ];

    /** TTL of a cached verdict when the step sets none; `null` keeps it until the inputs change. */
    private const DEFAULT_TTL = ['rules' => null, 'command' => null, 'skills-sh' => 86400];

    private const DEFAULT_ATTEMPTS = ['rules' => 1, 'command' => 1, 'skills-sh' => 3];
    private const RETRY_KEYS = ['attempts', 'delay', 'backoff', 'max-delay'];

    /**
     * Seconds in a duration: a non-negative integer of seconds, or a number with an `ms`,
     * `s`, `m`, `h` or `d` suffix. Returns milliseconds when `$ms` is set.
     *
     * @return int<0, max>
     *
     * @throws \InvalidArgumentException
     *
     * @psalm-pure
     */
    public static function duration(mixed $raw, bool $ms = false): int
    {
        if (\is_int($raw) && $raw >= 0) {
            return $ms ? \max(0, $raw * 1000) : $raw;
        }
        if (!\is_string($raw) || \preg_match('/^(\d+)(ms|s|m|h|d)$/', $raw, $m) !== 1) {
            throw new \InvalidArgumentException('must be a number of seconds or a duration such as "500ms", "30s", "15m", "12h", "7d"');
        }
        $millis = (int) $m[1] * match ($m[2]) {
            'ms' => 1,
            's' => 1000,
            'm' => 60000,
            'h' => 3600000,
            'd' => 86400000,
        };

        return \max(0, $ms ? $millis : \intdiv($millis, 1000));
    }

    /**
     * Compiled rules of a `rules` step.
     *
     * @return list<PatternRule>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    public static function rules(array $options, string $field): array
    {
        if (\array_key_exists('builtin', $options) && !\is_bool($options['builtin'])) {
            throw new MalformedProjectConfig($field . '.builtin must be a boolean');
        }

        $rules = [];
        /** @var mixed $raw */
        foreach (self::list($options['patterns'] ?? [], $field . '.patterns') as $i => $raw) {
            $at = \sprintf('%s.patterns[%d]', $field, $i);
            $entry = \is_string($raw) ? ['regex' => $raw] : self::object($raw, $at);
            self::assertKeys($entry, ['regex', 'severity', 'message', 'code', 'ignore-case'], $at);
            $regex = $entry['regex'] ?? null;
            if (!\is_string($regex) || $regex === '') {
                throw new MalformedProjectConfig($at . '.regex must be a non-empty string');
            }
            $message = $entry['message'] ?? null;
            $code = $entry['code'] ?? null;
            $ignoreCase = $entry['ignore-case'] ?? false;
            if (($message !== null && (!\is_string($message) || $message === ''))
                || ($code !== null && (!\is_string($code) || \preg_match('/^[a-z0-9][a-z0-9-]*$/', $code) !== 1))
                || !\is_bool($ignoreCase)) {
                throw new MalformedProjectConfig($at . ': "message" must be a non-empty string, "code" kebab-case, "ignore-case" a boolean');
            }
            try {
                $rules[] = PatternRule::fromRegex($regex, self::severity($entry['severity'] ?? null, $at), $message, $code, $ignoreCase);
            } catch (\InvalidArgumentException $e) {
                throw new MalformedProjectConfig($at . ': ' . $e->getMessage());
            }
        }
        /** @var mixed $raw */
        foreach (self::list($options['words'] ?? [], $field . '.words') as $i => $raw) {
            $at = \sprintf('%s.words[%d]', $field, $i);
            $entry = \is_string($raw) ? ['word' => $raw] : self::object($raw, $at);
            self::assertKeys($entry, ['word', 'severity'], $at);
            $word = $entry['word'] ?? null;
            if (!\is_string($word) || $word === '' || \trim($word) === '') {
                throw new MalformedProjectConfig($at . '.word must be a non-empty string');
            }
            $rules[] = PatternRule::fromWord($word, self::severity($entry['severity'] ?? null, $at));
        }

        return $rules;
    }

    /**
     * @return array{list<string>, string|null, int}
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    public static function command(array $options, string $field): array
    {
        /** @var mixed $run */
        $run = $options['run'] ?? null;
        if (\is_string($run)) {
            throw new MalformedProjectConfig($field . '.run must be a list of the program and its arguments, not a shell string');
        }
        $argv = self::list($run ?? [], $field . '.run');
        if ($argv === [] || \array_filter($argv, static fn(mixed $a): bool => !\is_string($a)) !== [] || $argv[0] === '') {
            throw new MalformedProjectConfig($field . '.run must be a non-empty list of strings, the program first');
        }
        $prompt = $options['prompt'] ?? null;
        if ($prompt !== null && (!\is_string($prompt) || \trim($prompt) === '')) {
            throw new MalformedProjectConfig($field . '.prompt must be a non-empty string');
        }
        $timeout = \array_key_exists('timeout', $options) ? self::positiveDuration($options['timeout'], $field . '.timeout') : 300;

        /** @var list<string> $argv */
        return [$argv, $prompt, $timeout];
    }

    /**
     * @return array{list<non-empty-string>, bool}
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    public static function skillsSh(array $options, string $field): array
    {
        $providers = self::list($options['providers'] ?? [], $field . '.providers');
        foreach ($providers as $provider) {
            if (!\is_string($provider) || \preg_match('/^[a-z0-9][a-z0-9-]*$/', $provider) !== 1) {
                throw new MalformedProjectConfig($field . '.providers must list provider slugs such as "snyk", "socket", "agent-trust-hub"');
            }
        }
        $fallback = $options['legacy-fallback'] ?? true;
        if (!\is_bool($fallback)) {
            throw new MalformedProjectConfig($field . '.legacy-fallback must be a boolean');
        }

        /** @var list<non-empty-string> $providers */
        return [$providers, $fallback];
    }

    /**
     * @param non-empty-string $field how the block is named in error messages
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    public function map(mixed $raw, string $field = 'skills.json "audit"'): AuditConfig
    {
        $block = self::object($raw, $field);
        self::assertKeys($block, self::KEYS, $field);

        $cache = $block['cache'] ?? AuditConfig::DEFAULT_CACHE;
        if (!\is_string($cache) || $cache === '' || \trim($cache) === '') {
            throw new MalformedProjectConfig($field . '.cache must be a non-empty path');
        }

        $runInCi = $block['run-in-ci'] ?? false;
        if (!\is_bool($runInCi)) {
            throw new MalformedProjectConfig($field . '.run-in-ci must be a boolean');
        }

        /** @var mixed $failOnRaw */

        $failOnRaw = $block['fail-on'] ?? VerdictStatus::Fail->value;
        $failOn = \is_string($failOnRaw) ? VerdictStatus::tryFrom($failOnRaw) : null;
        if ($failOn === null || $failOn === VerdictStatus::Pass) {
            throw new MalformedProjectConfig($field . '.fail-on must be one of "unknown", "warn", "fail"');
        }

        $steps = [];
        $ids = [];
        /** @var mixed $rawStep */
        foreach (self::list($block['steps'] ?? [], $field . '.steps') as $i => $rawStep) {
            if ($rawStep === self::INHERIT) {
                continue;
            }
            $step = $this->step($rawStep, \sprintf('%s.steps[%d]', $field, $i));
            if (isset($ids[$step->id])) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s.steps[%d]: a step with id "%s" already exists; give the step a distinct "id"',
                    $field,
                    $i,
                    $step->id,
                ));
            }
            $ids[$step->id] = true;
            $steps[] = $step;
        }

        $exclude = [];
        /** @var mixed $rule */
        foreach (self::list($block['exclude'] ?? [], $field . '.exclude') as $i => $rule) {
            if ($rule === self::INHERIT) {
                continue;
            }
            $exclude[] = self::excludeRule($rule, \sprintf('%s.exclude[%d]', $field, $i));
        }

        return new AuditConfig($steps, $cache, $runInCi, $exclude, $failOn);
    }

    /**
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function retry(mixed $raw, int $attempts, string $field): RetryPolicy
    {
        if ($raw === null) {
            return new RetryPolicy(\max(1, $attempts));
        }
        $retry = self::object($raw, $field);
        self::assertKeys($retry, self::RETRY_KEYS, $field);
        /** @var mixed $attempts */
        $attempts = $retry['attempts'] ?? $attempts;
        if (!\is_int($attempts) || $attempts < 1 || $attempts > 10) {
            throw new MalformedProjectConfig($field . '.attempts must be an integer from 1 to 10');
        }
        $backoff = $retry['backoff'] ?? 2;
        if ((!\is_int($backoff) && !\is_float($backoff)) || $backoff < 1) {
            throw new MalformedProjectConfig($field . '.backoff must be a number of at least 1');
        }
        try {
            $delay = self::duration($retry['delay'] ?? '1s', true);
            $max = self::duration($retry['max-delay'] ?? '30s', true);
        } catch (\InvalidArgumentException $e) {
            throw new MalformedProjectConfig($field . ': delay ' . $e->getMessage());
        }

        return new RetryPolicy($attempts, $delay, (float) $backoff, $max);
    }

    /**
     * @return positive-int seconds
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function positiveDuration(mixed $raw, string $field): int
    {
        try {
            $seconds = self::duration($raw);
        } catch (\InvalidArgumentException $e) {
            throw new MalformedProjectConfig($field . ' ' . $e->getMessage());
        }
        if ($seconds < 1) {
            throw new MalformedProjectConfig($field . ' must be at least one second');
        }

        return $seconds;
    }

    /**
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function severity(mixed $raw, string $field): Severity
    {
        if ($raw === null) {
            return Severity::Error;
        }
        $severity = \is_string($raw) ? match (\strtolower($raw)) {
            'error' => Severity::Error,
            'warn', 'warning' => Severity::Warning,
            'info' => Severity::Info,
            default => null,
        } : null;
        if ($severity === null) {
            throw new MalformedProjectConfig($field . '.severity must be "error", "warn" or "info"');
        }

        return $severity;
    }

    /**
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function excludeRule(mixed $raw, string $field): ExcludeRule
    {
        if (\is_string($raw) && $raw !== '') {
            return new ExcludeRule($raw);
        }
        $rule = self::object($raw, $field);
        self::assertKeys($rule, ['package', 'skill'], $field);
        $package = $rule['package'] ?? '*';
        $skill = $rule['skill'] ?? null;
        if (!\is_string($package) || $package === '' || ($skill !== null && (!\is_string($skill) || $skill === ''))) {
            throw new MalformedProjectConfig($field . ' must be a donor pattern, or an object with "package" and "skill" patterns');
        }

        return new ExcludeRule($package, $skill);
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function object(mixed $raw, string $field): array
    {
        if (!\is_array($raw) || ($raw !== [] && \array_is_list($raw))) {
            throw new MalformedProjectConfig($field . ' must be an object');
        }

        return $raw;
    }

    /**
     * @return list<mixed>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function list(mixed $raw, string $field): array
    {
        if (!\is_array($raw) || !\array_is_list($raw)) {
            throw new MalformedProjectConfig($field . ' must be a list');
        }

        return $raw;
    }

    /**
     * @param list<string> $allowed
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function assertKeys(array $object, array $allowed, string $field): void
    {
        foreach (\array_keys($object) as $key) {
            if (!\in_array($key, $allowed, true)) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s: unknown key "%s"; allowed: %s',
                    $field,
                    $key,
                    \implode(', ', $allowed),
                ));
            }
        }
    }

    /**
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function step(mixed $raw, string $field): StepConfig
    {
        $step = self::object($raw, $field);
        $type = $step['type'] ?? null;
        if (!\is_string($type) || !\array_key_exists($type, self::STEP_KEYS)) {
            throw new MalformedProjectConfig(\sprintf(
                '%s.type must be one of "%s"',
                $field,
                \implode('", "', \array_keys(self::STEP_KEYS)),
            ));
        }
        self::assertKeys($step, [...self::COMMON_STEP_KEYS, ...self::STEP_KEYS[$type]], $field);

        $id = $step['id'] ?? $type;
        if (!\is_string($id) || $id === '' || \preg_match('/^[a-z0-9][a-z0-9._-]*$/i', $id) !== 1) {
            throw new MalformedProjectConfig($field . '.id must be letters, digits, ".", "_" or "-"');
        }

        $required = $step['required'] ?? false;
        if (!\is_bool($required)) {
            throw new MalformedProjectConfig($field . '.required must be a boolean');
        }

        $ttl = self::DEFAULT_TTL[$type];
        if (\array_key_exists('ttl', $step)) {
            $ttl = $step['ttl'] === null ? null : self::positiveDuration($step['ttl'], $field . '.ttl');
        }

        $options = $step;
        unset($options['type'], $options['id'], $options['required'], $options['ttl'], $options['retry']);
        match ($type) {
            'rules' => self::rules($options, $field),
            'command' => self::command($options, $field),
            'skills-sh' => self::skillsSh($options, $field),
        };

        /** @var array<non-empty-string, mixed> $options */
        return new StepConfig(
            $type,
            $id,
            $required,
            $ttl,
            self::retry($step['retry'] ?? null, self::DEFAULT_ATTEMPTS[$type], $field . '.retry'),
            $options,
        );
    }
}
