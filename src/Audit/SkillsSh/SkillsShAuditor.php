<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\SkillsSh;

use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Audit\Auditor;
use LLM\Skills\Audit\AuditorResult;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\ProviderVerdict;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Discovery\Provider\Source\Http\HttpClient;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;
use LLM\Skills\Discovery\Provider\Source\Http\HttpResponse;
use LLM\Skills\Validation\Severity;

/**
 * The `skills-sh` step: the verdicts security partners of skills.sh (Gen Agent Trust Hub,
 * Socket, Snyk and others) published for a skill.
 *
 * skills.sh knows skills by GitHub `owner/repo` and the frontmatter `name`, and audits a
 * skill once someone installs it through its CLI, so a skill with no GitHub repository, a
 * private repository or no published audit gets `unknown`. A private repository is never
 * named to skills.sh. The published verdict is the latest audit of the skill, not of the
 * exact content being installed.
 *
 * The documented `/api/v1/skills/audit` endpoint is asked first; when it refuses an
 * anonymous request, the endpoint the official `skills` CLI uses answers instead, unless
 * `legacy-fallback` is off.
 *
 * @internal
 */
final class SkillsShAuditor implements Auditor
{
    /** Provider keys of the legacy endpoint, as slugs of the documented one. */
    private const LEGACY_PROVIDERS = ['ath' => 'agent-trust-hub', 'socket' => 'socket', 'snyk' => 'snyk'];

    /**
     * @param list<non-empty-string> $providers provider slugs to consider; empty means all
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly array $providers = [],
        private readonly bool $legacyFallback = true,
        private readonly HttpClient $http = new StreamHttpClient(),
        private readonly ?GithubVisibility $visibility = null,
        private readonly string $apiUrl = 'https://skills.sh',
        private readonly string $legacyUrl = 'https://www.skills.sh/tele/audit',
    ) {}

    #[\Override]
    public function fingerprint(): string
    {
        $providers = $this->providers;
        \sort($providers);

        return 'sha256:' . \hash('sha256', \json_encode(['skills-sh', $providers], \JSON_THROW_ON_ERROR));
    }

    #[\Override]
    public function version(): ?string
    {
        return null;
    }

    #[\Override]
    public function offline(): bool
    {
        return false;
    }

    #[\Override]
    public function audit(AuditSubject $subject): AuditorResult
    {
        $repository = $subject->repository;
        if ($repository === null) {
            return self::unknown('the donor is not published from a GitHub repository, so skills.sh has no audit of it');
        }
        $visibility = $this->visibility ?? new GithubVisibility($this->http);
        if ($subject->repositoryPublic !== true && !$visibility->isPublic($repository)) {
            return self::unknown(\sprintf('%s is not a public GitHub repository, so it was not looked up on skills.sh', $repository));
        }

        $slug = $subject->registryName();
        $response = $this->request(\sprintf(
            '%s/api/v1/skills/audit/%s/%s',
            \rtrim($this->apiUrl, '/'),
            \implode('/', \array_map('rawurlencode', \explode('/', $repository, 2))),
            \rawurlencode($slug),
        ));
        if ($response->statusCode === 404) {
            return self::unknown(\sprintf('skills.sh has no audit of %s/%s', $repository, $slug));
        }
        if (($response->statusCode === 401 || $response->statusCode === 403) && $this->legacyFallback) {
            return $this->legacy($repository, $slug);
        }
        $this->assertSuccess($response);

        $verdicts = [];
        /** @var mixed $data */
        $data = \json_decode($response->body, true);
        /** @var mixed $audits */
        $audits = \is_array($data) ? $data['audits'] ?? null : null;
        /** @var mixed $audit */
        foreach (\is_array($audits) ? $audits : [] as $audit) {
            if (!\is_array($audit)) {
                continue;
            }
            $provider = self::string($audit['slug'] ?? null);
            if ($provider === null) {
                continue;
            }
            $status = self::string($audit['status'] ?? null);
            $verdicts[] = new ProviderVerdict(
                $provider,
                ($status !== null ? VerdictStatus::tryFrom(\strtolower($status)) : null) ?? VerdictStatus::Unknown,
                self::string($audit['riskLevel'] ?? null),
                self::string($audit['summary'] ?? null),
                ProviderVerdict::strings($audit['categories'] ?? null),
                self::string($audit['auditedAt'] ?? null),
            );
        }

        return $this->result($verdicts, $repository, $slug);
    }

    /**
     * @psalm-pure
     */
    private static function unknown(string $why): AuditorResult
    {
        return new AuditorResult(VerdictStatus::Unknown, [new AuditFinding(Severity::Info, 'skills-sh-unknown', $why)]);
    }

    /**
     * @return non-empty-string|null
     *
     * @psalm-pure
     */
    private static function string(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param non-empty-string $repository
     * @param non-empty-string $slug
     */
    private function legacy(string $repository, string $slug): AuditorResult
    {
        $response = $this->request($this->legacyUrl . '?' . \http_build_query(['source' => $repository, 'skills' => $slug]));
        $this->assertSuccess($response);

        /** @var mixed $data */
        $data = \json_decode($response->body, true);
        /** @var mixed $entry */
        $entry = \is_array($data) ? $data[$slug] ?? null : null;
        $verdicts = [];
        /** @var mixed $audit */
        foreach (\is_array($entry) ? $entry : [] as $key => $audit) {
            if (!\is_array($audit) || !\is_string($key) || $key === '') {
                continue;
            }
            $risk = \strtolower(self::string($audit['risk'] ?? null) ?? 'unknown');
            /** @var mixed $alerts */
            $alerts = $audit['alerts'] ?? null;
            $alerts = \is_int($alerts) ? $alerts : null;
            $verdicts[] = new ProviderVerdict(
                self::LEGACY_PROVIDERS[$key] ?? $key,
                match ($risk) {
                    'safe', 'low' => VerdictStatus::Pass,
                    'medium' => VerdictStatus::Warn,
                    'high', 'critical' => VerdictStatus::Fail,
                    default => VerdictStatus::Unknown,
                },
                \strtoupper($risk),
                $alerts !== null ? \sprintf('%d alert(s)', $alerts) : null,
                [],
                self::string($audit['analyzedAt'] ?? null),
            );
        }

        return $this->result($verdicts, $repository, $slug);
    }

    /**
     * @param list<ProviderVerdict> $verdicts
     */
    private function result(array $verdicts, string $repository, string $slug): AuditorResult
    {
        if ($this->providers !== []) {
            $verdicts = \array_values(\array_filter(
                $verdicts,
                fn(ProviderVerdict $v): bool => \in_array($v->provider, $this->providers, true),
            ));
        }
        if ($verdicts === []) {
            return self::unknown(\sprintf('skills.sh has no audit of %s/%s by the selected providers', $repository, $slug));
        }

        $findings = [];
        $latest = null;
        foreach ($verdicts as $verdict) {
            if ($verdict->auditedAt !== null && ($latest === null || \strcmp($verdict->auditedAt, $latest) > 0)) {
                $latest = $verdict->auditedAt;
            }
            if ($verdict->status === VerdictStatus::Pass) {
                continue;
            }
            $findings[] = new AuditFinding(
                match ($verdict->status) {
                    VerdictStatus::Fail => Severity::Error,
                    VerdictStatus::Warn => Severity::Warning,
                    default => Severity::Info,
                },
                'skills-sh-' . $verdict->provider,
                \sprintf(
                    '%s rates the skill %s%s; details: https://skills.sh/%s/%s/security/%s',
                    $verdict->provider,
                    $verdict->status->value,
                    $verdict->summary !== null ? ' (' . $verdict->summary . ')' : '',
                    $repository,
                    \rawurlencode($slug),
                    $verdict->provider,
                ),
            );
        }

        return new AuditorResult(
            VerdictStatus::worst(\array_map(static fn(ProviderVerdict $v): VerdictStatus => $v->status, $verdicts))
                ?? VerdictStatus::Unknown,
            $findings,
            $verdicts,
            $latest,
        );
    }

    /**
     * @param non-empty-string $url
     *
     * @throws AuditException
     */
    private function request(string $url): HttpResponse
    {
        try {
            return $this->http->get($url);
        } catch (HttpException $e) {
            throw new AuditException('skills.sh could not be reached: ' . $e->getMessage(), retryable: true, previous: $e);
        }
    }

    /**
     * @throws AuditException
     */
    private function assertSuccess(HttpResponse $response): void
    {
        if ($response->isSuccess()) {
            return;
        }
        $retryAfter = $response->header('retry-after');
        throw new AuditException(
            \sprintf('skills.sh answered %d', $response->statusCode),
            retryable: $response->statusCode >= 500 || $response->statusCode === 429,
            retryAfter: $retryAfter !== null && \ctype_digit($retryAfter) ? (int) $retryAfter : null,
        );
    }
}
