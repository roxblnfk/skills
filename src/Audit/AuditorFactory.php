<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use LLM\Skills\Audit\Command\CommandAuditor;
use LLM\Skills\Audit\Config\AuditConfig;
use LLM\Skills\Audit\Config\AuditConfigMapper;
use LLM\Skills\Audit\Config\StepConfig;
use LLM\Skills\Audit\Rules\RulesAuditor;
use LLM\Skills\Audit\SkillsSh\GithubVisibility;
use LLM\Skills\Audit\SkillsSh\SkillsShAuditor;
use LLM\Skills\Audit\SkillsSh\StreamHttpClient;
use LLM\Skills\Discovery\Provider\Source\Http\HttpClient;

/**
 * Builds the auditor of every configured step.
 *
 * @internal
 */
final class AuditorFactory
{
    /**
     * @param GithubVisibility|null $visibility shared by every `skills-sh` step so a
     *        repository is looked up once per run; a new one per call to {@see self::steps()}
     *        when `null`
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly HttpClient $http = new StreamHttpClient(),
        private readonly ?GithubVisibility $visibility = null,
    ) {}

    /**
     * @return list<AuditStep>
     */
    public function steps(AuditConfig $config): array
    {
        $visibility = $this->visibility ?? new GithubVisibility($this->http);

        return \array_map(
            fn(StepConfig $step): AuditStep => new AuditStep($step, $this->create($step, $visibility)),
            $config->steps,
        );
    }

    public function create(StepConfig $step, ?GithubVisibility $visibility = null): Auditor
    {
        $field = 'audit step "' . $step->id . '"';

        switch ($step->type) {
            case 'rules':
                return new RulesAuditor(
                    ($step->options['builtin'] ?? true) === true,
                    AuditConfigMapper::rules($step->options, $field),
                );
            case 'command':
                [$argv, $prompt, $timeout] = AuditConfigMapper::command($step->options, $field);

                /** @var non-empty-list<string> $argv */
                return new CommandAuditor($argv, $prompt ?? CommandAuditor::DEFAULT_PROMPT, \max(1, $timeout));
            case 'skills-sh':
                [$providers, $fallback] = AuditConfigMapper::skillsSh($step->options, $field);

                return new SkillsShAuditor($providers, $fallback, $this->http, $visibility ?? $this->visibility);
            default:
                throw new \LogicException(\sprintf('unknown audit step type "%s"', $step->type));
        }
    }
}
