<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use Internal\Path;
use LLM\Skills\Audit\Config\AuditConfig;
use LLM\Skills\Discovery\PackageOrigin;
use LLM\Skills\Discovery\Skill;
use LLM\Skills\Info;

/**
 * Sends the skills a sync is about to write through the audit pipeline and keeps the ones
 * that may be installed.
 *
 * Only new and changed skills are audited: a skill whose installed copy already has the
 * same content passes untouched. Skills of llm/skills itself pass too, since the plugin
 * already runs with the user's privileges.
 *
 * @internal
 */
final class AuditGate
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly AuditorFactory $factory = new AuditorFactory(),
        private readonly ContentHasher $hasher = new ContentHasher(),
    ) {}

    /**
     * @param list<Skill> $skills
     * @param array<string, PackageOrigin> $origins by package name
     * @param bool $ci whether the run happens in a CI job
     * @param bool $persist whether new verdicts are written to the cache file
     * @param bool $all audit unchanged skills too, instead of passing them untouched
     * @param (\Closure(AuditSubject): void)|null $onAudit called before each skill is audited
     * @param bool $readCache when `false`, cached verdicts are ignored and replaced by fresh ones
     */
    public function filter(
        AuditConfig $config,
        Path $projectRoot,
        Path $target,
        array $skills,
        array $origins,
        bool $ci,
        bool $persist,
        bool $all = false,
        ?\Closure $onAudit = null,
        bool $readCache = true,
    ): AuditGateResult {
        $warnings = [];
        $cacheFile = Path::create($config->cache);
        $cacheFile = $cacheFile->isAbsolute() ? $cacheFile : $projectRoot->join($cacheFile);
        // A cache that cannot be read is still loaded, so the verdicts it does hold get
        // reused for the run; a dry run keeps new verdicts in memory only.
        $cache = AuditCache::load($cacheFile, writable: $persist);
        if ($cache->loadError !== null) {
            $warnings[] = \sprintf('%s %s; it is rebuilt from this run', $config->cache, $cache->loadError);
        }
        $pipeline = new AuditPipeline($config, $this->factory->steps($config), $cache, $ci, readCache: $readCache);

        $allowed = [];
        $outcomes = [];
        $unchanged = 0;
        foreach ($skills as $skill) {
            if ($skill->packageName === Info::PACKAGE_NAME) {
                $allowed[] = $skill;
                continue;
            }
            try {
                $hash = $this->hasher->hash($skill->sourceDir);
                $installed = $target->join($skill->name);
                if (!$all && \is_dir((string) $installed) && $this->hasher->hash($installed) === $hash) {
                    $allowed[] = $skill;
                    ++$unchanged;
                    continue;
                }
            } catch (AuditException $e) {
                $subject = new AuditSubject($skill->name, $skill->packageName, $skill->sourceDir, 'sha256:unknown');
                $outcomes[] = new AuditOutcome($subject, OutcomeStatus::Blocked, blockReasons: [$e->getMessage()]);
                continue;
            }

            $origin = $origins[$skill->packageName] ?? null;
            $subject = new AuditSubject(
                $skill->name,
                $skill->packageName,
                $skill->sourceDir,
                $hash,
                $skill->canonicalName,
                $origin?->repository,
                $origin?->public,
            );
            if ($onAudit !== null) {
                $onAudit($subject);
            }
            $outcome = $pipeline->audit($subject);
            $outcomes[] = $outcome;
            if ($outcome->status->allowsInstall()) {
                $allowed[] = $skill;
            }
        }

        try {
            $cache->save();
        } catch (\RuntimeException $e) {
            $warnings[] = \sprintf('audit cache not saved: %s', $e->getMessage());
        }

        return new AuditGateResult($allowed, $outcomes, $unchanged, $warnings);
    }
}
