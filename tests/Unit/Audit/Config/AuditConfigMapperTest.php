<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\Config;

use LLM\Skills\Audit\Config\AuditConfig;
use LLM\Skills\Audit\Config\AuditConfigMapper;
use LLM\Skills\Audit\Config\ExcludeRule;
use LLM\Skills\Audit\Config\RetryPolicy;
use LLM\Skills\Audit\Config\StepConfig;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Config\Exception\MalformedProjectConfig;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AuditConfigMapper::class)]
final class AuditConfigMapperTest
{
    public function mapsAFullConfig(): void
    {
        $config = (new AuditConfigMapper())->map([
            'steps' => [
                [
                    'type' => 'rules',
                    'builtin' => false,
                    'patterns' => ['eval\(', ['regex' => 'rm -rf', 'severity' => 'warn', 'code' => 'rm-rf', 'message' => 'wipes', 'ignore-case' => true]],
                    'words' => ['bitcoin', ['word' => 'wallet', 'severity' => 'info']],
                ],
                [
                    'type' => 'command',
                    'id' => 'llm-review',
                    'required' => true,
                    'run' => ['claude', '-p'],
                    'prompt' => 'Review {dir}',
                    'timeout' => '2m',
                    'ttl' => '7d',
                ],
                [
                    'type' => 'skills-sh',
                    'providers' => ['snyk', 'agent-trust-hub'],
                    'legacy-fallback' => false,
                    'ttl' => 3600,
                    'retry' => ['attempts' => 5, 'delay' => '500ms', 'backoff' => 1.5, 'max-delay' => '10s'],
                ],
            ],
            'cache' => 'var/audit.json',
            'run-in-ci' => true,
            'exclude' => ['acme/*', ['package' => 'beta/*', 'skill' => 'debug-*'], ['skill' => 'scratch']],
            'fail-on' => 'warn',
        ]);

        Assert::same($config->cache, 'var/audit.json');
        Assert::true($config->runInCi);
        Assert::same($config->failOn, VerdictStatus::Warn);
        Assert::equals($config->exclude, [
            new ExcludeRule('acme/*'),
            new ExcludeRule('beta/*', 'debug-*'),
            new ExcludeRule('*', 'scratch'),
        ]);
        Assert::count($config->steps, 3);

        [$rules, $command, $skillsSh] = $config->steps;
        Assert::same($rules->type, 'rules');
        Assert::same($rules->id, 'rules');
        Assert::false($rules->required);
        Assert::null($rules->ttl);
        Assert::same(\array_keys($rules->options), ['builtin', 'patterns', 'words']);

        Assert::same($command->type, 'command');
        Assert::same($command->id, 'llm-review');
        Assert::true($command->required);
        Assert::same($command->ttl, 604800);
        Assert::same($command->options, ['run' => ['claude', '-p'], 'prompt' => 'Review {dir}', 'timeout' => '2m']);

        Assert::same($skillsSh->id, 'skills-sh');
        Assert::same($skillsSh->ttl, 3600);
        Assert::equals($skillsSh->retry, new RetryPolicy(5, 500, 1.5, 10000));
        Assert::same($skillsSh->options, ['providers' => ['snyk', 'agent-trust-hub'], 'legacy-fallback' => false]);
    }

    public function anEmptyBlockTakesTheDefaults(): void
    {
        $config = (new AuditConfigMapper())->map([]);

        Assert::equals($config, new AuditConfig([]));
        Assert::same($config->cache, 'skills-audit.cache.json');
        Assert::same($config->failOn, VerdictStatus::Fail);
        Assert::false($config->runInCi);
        Assert::same($config->exclude, []);
    }

    #[DataSet(['rules', null, 1], 'rules')]
    #[DataSet(['command', null, 1], 'command')]
    #[DataSet(['skills-sh', 86400, 3], 'skills-sh')]
    public function stepDefaultsDependOnTheType(string $type, ?int $ttl, int $attempts): void
    {
        $step = $this->onlyStep(self::minimalStep($type));

        Assert::same($step->id, $type);
        Assert::false($step->required);
        Assert::same($step->ttl, $ttl);
        Assert::equals($step->retry, new RetryPolicy($attempts));
    }

    public function anEmptyRetryObjectKeepsTheTypeAttempts(): void
    {
        $step = $this->onlyStep([...self::minimalStep('skills-sh'), 'retry' => []]);

        Assert::equals($step->retry, new RetryPolicy(3, 1000, 2.0, 30000));
    }

    public function aNullTtlKeepsTheVerdictForever(): void
    {
        $step = $this->onlyStep([...self::minimalStep('skills-sh'), 'ttl' => null]);

        Assert::null($step->ttl);
    }

    public function inheritItemsAreSkipped(): void
    {
        $config = (new AuditConfigMapper())->map([
            'steps' => ['...', ['type' => 'rules'], '...'],
            'exclude' => ['...', 'acme/*'],
        ]);

        Assert::count($config->steps, 1);
        Assert::equals($config->exclude, [new ExcludeRule('acme/*')]);
    }

    public function stepsWithDistinctIdsMayShareAType(): void
    {
        $config = (new AuditConfigMapper())->map(['steps' => [
            ['type' => 'rules'],
            ['type' => 'rules', 'id' => 'strict.rules_2'],
        ]]);

        Assert::same(\array_map(static fn(StepConfig $s): string => $s->id, $config->steps), ['rules', 'strict.rules_2']);
    }

    #[DataSet([0, false, 0], 'zero')]
    #[DataSet([45, false, 45], 'plain seconds')]
    #[DataSet([45, true, 45000], 'plain seconds as ms')]
    #[DataSet(['500ms', true, 500], 'ms suffix')]
    #[DataSet(['1500ms', false, 1], 'ms rounded down to seconds')]
    #[DataSet(['30s', false, 30], 's suffix')]
    #[DataSet(['15m', false, 900], 'm suffix')]
    #[DataSet(['12h', false, 43200], 'h suffix')]
    #[DataSet(['7d', false, 604800], 'd suffix')]
    #[DataSet(['2s', true, 2000], 's suffix as ms')]
    public function parsesDurations(mixed $raw, bool $ms, int $expected): void
    {
        Assert::same(AuditConfigMapper::duration($raw, $ms), $expected);
    }

    #[DataSet([-1], 'negative')]
    #[DataSet([1.5], 'float')]
    #[DataSet(['10'], 'numeric string without unit')]
    #[DataSet(['1.5s'], 'fractional')]
    #[DataSet(['5w'], 'unknown unit')]
    #[DataSet(['-5s'], 'negative with unit')]
    #[DataSet([' 5s'], 'whitespace')]
    #[DataSet([null], 'null')]
    public function rejectsInvalidDurations(mixed $raw): never
    {
        Expect::exception(\InvalidArgumentException::class);

        AuditConfigMapper::duration($raw);
    }

    #[DataSet(['nope', 'skills.json "audit" must be an object'], 'block is a string')]
    #[DataSet([['x', 'y'], 'skills.json "audit" must be an object'], 'block is a list')]
    #[DataSet([['stepz' => []], 'skills.json "audit": unknown key "stepz"'], 'unknown block key')]
    #[DataSet([['cache' => ''], '.cache must be a non-empty path'], 'empty cache')]
    #[DataSet([['cache' => '  '], '.cache must be a non-empty path'], 'blank cache')]
    #[DataSet([['cache' => 5], '.cache must be a non-empty path'], 'cache not a string')]
    #[DataSet([['run-in-ci' => 'yes'], '.run-in-ci must be a boolean'], 'run-in-ci not a bool')]
    #[DataSet([['fail-on' => 'pass'], '.fail-on must be one of "unknown", "warn", "fail"'], 'fail-on pass')]
    #[DataSet([['fail-on' => 'severe'], '.fail-on must be one of'], 'fail-on unknown')]
    #[DataSet([['fail-on' => 3], '.fail-on must be one of'], 'fail-on not a string')]
    #[DataSet([['steps' => ['type' => 'rules']], '.steps must be a list'], 'steps as object')]
    #[DataSet([['steps' => 'rules'], '.steps must be a list'], 'steps as string')]
    #[DataSet([['steps' => ['rules']], '.steps[0] must be an object'], 'step as string')]
    #[DataSet([['steps' => [['id' => 'x']]], '.steps[0].type must be one of "rules", "command", "skills-sh"'], 'step without type')]
    #[DataSet([['steps' => [['type' => 'llm']]], '.steps[0].type must be one of'], 'unknown step type')]
    #[DataSet([['steps' => [['type' => 'rules', 'run' => ['x']]]], '.steps[0]: unknown key "run"'], 'key of another step type')]
    #[DataSet([['steps' => [['type' => 'rules', 'timeout' => 5]]], '.steps[0]: unknown key "timeout"'], 'unknown step key')]
    #[DataSet([['steps' => [['type' => 'rules', 'id' => '-x']]], '.steps[0].id must be'], 'id starting with a dash')]
    #[DataSet([['steps' => [['type' => 'rules', 'id' => 'a b']]], '.steps[0].id must be'], 'id with a space')]
    #[DataSet([['steps' => [['type' => 'rules', 'id' => '']]], '.steps[0].id must be'], 'empty id')]
    #[DataSet([['steps' => [['type' => 'rules'], ['type' => 'rules']]], '.steps[1]: a step with id "rules" already exists'], 'duplicate default id')]
    #[DataSet([['steps' => [['type' => 'rules', 'id' => 'a'], ['type' => 'skills-sh', 'id' => 'a']]], 'a step with id "a" already exists'], 'duplicate explicit id')]
    #[DataSet([['steps' => [['type' => 'rules', 'required' => 'yes']]], '.steps[0].required must be a boolean'], 'required not a bool')]
    #[DataSet([['steps' => [['type' => 'rules', 'ttl' => 0]]], '.steps[0].ttl must be at least one second'], 'ttl zero')]
    #[DataSet([['steps' => [['type' => 'rules', 'ttl' => '500ms']]], '.steps[0].ttl must be at least one second'], 'ttl under a second')]
    #[DataSet([['steps' => [['type' => 'rules', 'ttl' => 'soon']]], '.steps[0].ttl must be a number of seconds'], 'ttl not a duration')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => 3]]], '.steps[0].retry must be an object'], 'retry not an object')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['tries' => 3]]]], '.steps[0].retry: unknown key "tries"'], 'unknown retry key')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['attempts' => 0]]]], '.retry.attempts must be an integer from 1 to 10'], 'attempts zero')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['attempts' => 11]]]], '.retry.attempts must be an integer from 1 to 10'], 'attempts eleven')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['attempts' => '3']]]], '.retry.attempts must be an integer from 1 to 10'], 'attempts as string')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['backoff' => 0.5]]]], '.retry.backoff must be a number of at least 1'], 'backoff below one')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['backoff' => '2']]]], '.retry.backoff must be a number of at least 1'], 'backoff as string')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['delay' => 'later']]]], '.retry: delay must be a number of seconds'], 'invalid delay')]
    #[DataSet([['steps' => [['type' => 'rules', 'retry' => ['max-delay' => -1]]]], '.retry: delay must be a number of seconds'], 'invalid max delay')]
    #[DataSet([['steps' => [['type' => 'rules', 'builtin' => 'yes']]], '.steps[0].builtin must be a boolean'], 'builtin not a bool')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => 'eval']]], '.steps[0].patterns must be a list'], 'patterns as string')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [['regex' => 'x', 'flags' => 'i']]]]], '.steps[0].patterns[0]: unknown key "flags"'], 'unknown pattern key')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [5]]]], '.steps[0].patterns[0] must be an object'], 'pattern as number')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => ['']]]], '.steps[0].patterns[0].regex must be a non-empty string'], 'empty regex')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [['severity' => 'warn']]]]], '.steps[0].patterns[0].regex must be a non-empty string'], 'pattern without regex')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => ['(unclosed']]]], '.steps[0].patterns[0]: '], 'invalid regex')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [['regex' => 'x', 'severity' => 'fatal']]]]], '.steps[0].patterns[0].severity must be "error", "warn" or "info"'], 'unknown severity')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [['regex' => 'x', 'code' => 'Bad Code']]]]], '"code" kebab-case'], 'code not kebab-case')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [['regex' => 'x', 'message' => '']]]]], '"message" must be a non-empty string'], 'empty message')]
    #[DataSet([['steps' => [['type' => 'rules', 'patterns' => [['regex' => 'x', 'ignore-case' => 'yes']]]]], '"ignore-case" a boolean'], 'ignore-case not a bool')]
    #[DataSet([['steps' => [['type' => 'rules', 'words' => ['  ']]]], '.steps[0].words[0].word must be a non-empty string'], 'blank word')]
    #[DataSet([['steps' => [['type' => 'rules', 'words' => [['word' => 'x', 'regex' => 'y']]]]], '.steps[0].words[0]: unknown key "regex"'], 'unknown word key')]
    #[DataSet([['steps' => [['type' => 'rules', 'words' => [['word' => 'x', 'severity' => 'loud']]]]], '.steps[0].words[0].severity must be'], 'unknown word severity')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => 'claude -p']]], '.steps[0].run must be a list of the program and its arguments, not a shell string'], 'run as shell string')]
    #[DataSet([['steps' => [['type' => 'command']]], '.steps[0].run must be a non-empty list of strings'], 'run missing')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => []]]], '.steps[0].run must be a non-empty list of strings'], 'run empty')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => ['claude', 5]]]], '.steps[0].run must be a non-empty list of strings'], 'run with a number')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => ['', '-p']]]], '.steps[0].run must be a non-empty list of strings'], 'run with an empty program')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => ['bin' => 'claude']]]], '.steps[0].run must be a list'], 'run as object')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => ['x'], 'prompt' => ' ']]], '.steps[0].prompt must be a non-empty string'], 'blank prompt')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => ['x'], 'timeout' => 0]]], '.steps[0].timeout must be at least one second'], 'timeout zero')]
    #[DataSet([['steps' => [['type' => 'command', 'run' => ['x'], 'timeout' => 'long']]], '.steps[0].timeout must be a number of seconds'], 'timeout not a duration')]
    #[DataSet([['steps' => [['type' => 'skills-sh', 'providers' => ['Snyk!']]]], '.steps[0].providers must list provider slugs'], 'bad provider slug')]
    #[DataSet([['steps' => [['type' => 'skills-sh', 'providers' => 'snyk']]], '.steps[0].providers must be a list'], 'providers as string')]
    #[DataSet([['steps' => [['type' => 'skills-sh', 'legacy-fallback' => 'no']]], '.steps[0].legacy-fallback must be a boolean'], 'legacy-fallback not a bool')]
    #[DataSet([['exclude' => 'acme/*'], '.exclude must be a list'], 'exclude as string')]
    #[DataSet([['exclude' => [5]], '.exclude[0] must be an object'], 'exclude item as number')]
    #[DataSet([['exclude' => ['']], '.exclude[0] must be an object'], 'empty exclude string')]
    #[DataSet([['exclude' => [['package' => 'a/*', 'name' => 'x']]], '.exclude[0]: unknown key "name"'], 'unknown exclude key')]
    #[DataSet([['exclude' => [['package' => '']]], '.exclude[0] must be a donor pattern'], 'empty exclude package')]
    #[DataSet([['exclude' => [['package' => 'a/*', 'skill' => '']]], '.exclude[0] must be a donor pattern'], 'empty exclude skill')]
    #[DataSet([['exclude' => [['skill' => 5]]], '.exclude[0] must be a donor pattern'], 'exclude skill not a string')]
    public function rejectsMalformedConfig(mixed $raw, string $message): never
    {
        Expect::exception(MalformedProjectConfig::class)->withMessageContaining($message);

        (new AuditConfigMapper())->map($raw);
    }

    public function errorsUseTheGivenFieldName(): never
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: audit.run-in-ci must be a boolean');

        (new AuditConfigMapper())->map(['run-in-ci' => 1], 'skills.local.json: audit');
    }

    /**
     * @return array<string, mixed>
     */
    private static function minimalStep(string $type): array
    {
        return $type === 'command' ? ['type' => $type, 'run' => ['x']] : ['type' => $type];
    }

    /**
     * @param array<string, mixed> $step
     */
    private function onlyStep(array $step): StepConfig
    {
        $steps = (new AuditConfigMapper())->map(['steps' => [$step]])->steps;
        Assert::count($steps, 1);

        return $steps[0];
    }
}
