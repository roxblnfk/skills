<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use Internal\Path;
use LLM\Skills\Audit\AuditCache;
use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Audit\AuditVerdict;
use LLM\Skills\Audit\ProviderVerdict;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Tests\Testo\Filesystem;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(AuditCache::class)]
final class AuditCacheTest
{
    private const AT = '2026-05-01T12:00:00+00:00';

    private string $tmp;

    #[BeforeTest]
    public function setUpTmp(): void
    {
        $this->tmp = \sys_get_temp_dir() . '/llm-skills-audit-cache-' . \bin2hex(\random_bytes(6));
        \mkdir($this->tmp, 0o777, true);
    }

    #[AfterTest]
    public function tearDownTmp(): void
    {
        Filesystem::removeRecursive($this->tmp);
    }

    public function aMissingFileLoadsEmptyWithoutAnError(): void
    {
        $cache = AuditCache::load($this->file());

        Assert::null($cache->loadError);
        Assert::null($cache->find('h1', 'rules', 'fp', null, null, self::now()));
    }

    public function savedVerdictsLoadBackIntact(): void
    {
        $full = self::verdict('h1', 'skills-sh', version: '1.0.0', findings: [
            new AuditFinding(Severity::Warning, 'curl-pipe', 'pipes curl', 'run.sh', 3),
        ], providers: [
            new ProviderVerdict('snyk', VerdictStatus::Warn, 'medium', 'one issue', ['exec']),
        ]);
        $bare = self::verdict('h2', 'rules');
        $cache = AuditCache::load($this->file());
        $cache->store($full);
        $cache->store($bare);

        $cache->save();
        $loaded = AuditCache::load($this->file());

        Assert::null($loaded->loadError);
        Assert::equals($loaded->find('h1', 'skills-sh', 'fp', '1.0.0', null, self::now()), $full);
        Assert::equals($loaded->find('h2', 'rules', 'fp', null, null, self::now()), $bare);
    }

    public function theFileIsSortedAndVersioned(): void
    {
        $cache = AuditCache::load($this->file());
        $cache->store(self::verdict('h2', 'rules'));
        $cache->store(self::verdict('h1', 'skills-sh'));
        $cache->store(self::verdict('h1', 'command'));

        $cache->save();
        /** @var array{format: int, verdicts: array<string, array<string, mixed>>} $data */
        $data = \json_decode((string) \file_get_contents((string) $this->file()), true);

        Assert::same($data['format'], 1);
        Assert::same(\array_keys($data['verdicts']), ['h1', 'h2']);
        Assert::same(\array_keys($data['verdicts']['h1']), ['command', 'skills-sh']);
    }

    public function saveCreatesTheDirectory(): void
    {
        $file = Path::create($this->tmp . '/nested/dir/cache.json');
        $cache = AuditCache::load($file);
        $cache->store(self::verdict('h1', 'rules'));

        $cache->save();

        Assert::true(\is_file((string) $file));
    }

    public function findMissesOnAnotherFingerprint(): void
    {
        $cache = $this->cacheWith(self::verdict('h1', 'rules'));

        Assert::null($cache->find('h1', 'rules', 'other', null, null, self::now()));
    }

    public function findMissesOnAnotherVersion(): void
    {
        $cache = $this->cacheWith(self::verdict('h1', 'rules', version: '1.0.0'));

        Assert::null($cache->find('h1', 'rules', 'fp', '1.0.1', null, self::now()));
        Assert::null($cache->find('h1', 'rules', 'fp', null, null, self::now()));
        Assert::notNull($cache->find('h1', 'rules', 'fp', '1.0.0', null, self::now()));
    }

    public function findMissesOnAnotherContentHashOrStep(): void
    {
        $cache = $this->cacheWith(self::verdict('h1', 'rules'));

        Assert::null($cache->find('h2', 'rules', 'fp', null, null, self::now()));
        Assert::null($cache->find('h1', 'command', 'fp', null, null, self::now()));
    }

    public function findHonoursTheTtl(): void
    {
        $cache = $this->cacheWith(self::verdict('h1', 'rules'));

        Assert::notNull($cache->find('h1', 'rules', 'fp', null, 60, self::now()->modify('+59 seconds')));
        Assert::null($cache->find('h1', 'rules', 'fp', null, 60, self::now()->modify('+60 seconds')));
        Assert::notNull($cache->find('h1', 'rules', 'fp', null, null, self::now()->modify('+10 years')));
    }

    public function malformedJsonStartsEmptyAndIsOverwritten(): void
    {
        \file_put_contents((string) $this->file(), '{ not json');

        $cache = AuditCache::load($this->file());
        $cache->store(self::verdict('h1', 'rules'));
        $cache->save();

        Assert::string((string) $cache->loadError)->startsWith('is not valid JSON');
        Assert::null(AuditCache::load($this->file())->loadError);
    }

    public function aWrongFormatStartsEmpty(): void
    {
        $this->writeRaw(['format' => 2, 'verdicts' => ['h1' => ['rules' => self::verdict('h1', 'rules')->toArray()]]]);

        $cache = AuditCache::load($this->file());

        Assert::same($cache->loadError, 'is not an audit cache of format 1');
        Assert::null($cache->find('h1', 'rules', 'fp', null, null, self::now()));
    }

    public function aFileWithoutVerdictsIsAWrongFormat(): void
    {
        $this->writeRaw(['format' => 1]);

        Assert::same(AuditCache::load($this->file())->loadError, 'is not an audit cache of format 1');
    }

    public function entriesFiledUnderTheWrongKeyAreDropped(): void
    {
        $this->writeRaw(['format' => 1, 'verdicts' => [
            'h1' => [
                'rules' => self::verdict('h1', 'rules')->toArray(),
                'command' => self::verdict('h1', 'skills-sh')->toArray(),
                'broken' => ['status' => 'nope'],
            ],
            'h2' => ['rules' => self::verdict('h3', 'rules')->toArray()],
            'h4' => 'not an object',
        ]]);

        $cache = AuditCache::load($this->file());

        Assert::null($cache->loadError);
        Assert::notNull($cache->find('h1', 'rules', 'fp', null, null, self::now()));
        Assert::null($cache->find('h1', 'command', 'fp', null, null, self::now()));
        Assert::null($cache->find('h1', 'skills-sh', 'fp', null, null, self::now()));
        Assert::null($cache->find('h2', 'rules', 'fp', null, null, self::now()));
        Assert::null($cache->find('h3', 'rules', 'fp', null, null, self::now()));
    }

    public function saveWithoutStoredVerdictsWritesNothing(): void
    {
        $raw = '{"format": 1, "verdicts": {}}';
        \file_put_contents((string) $this->file(), $raw);

        AuditCache::load($this->file())->save();
        AuditCache::load(Path::create($this->tmp . '/absent.json'))->save();

        Assert::same(\file_get_contents((string) $this->file()), $raw);
        Assert::false(\file_exists($this->tmp . '/absent.json'));
    }

    public function aReadOnlyCacheNeverWrites(): void
    {
        $cache = AuditCache::load($this->file(), writable: false);
        $cache->store(self::verdict('h1', 'rules'));

        $cache->save();

        Assert::false(\file_exists((string) $this->file()));
        Assert::notNull($cache->find('h1', 'rules', 'fp', null, null, self::now()));
    }

    public function aReadOnlyCacheStillReadsTheFile(): void
    {
        $this->cacheWith(self::verdict('h1', 'rules'));

        $cache = AuditCache::load($this->file(), writable: false);

        Assert::notNull($cache->find('h1', 'rules', 'fp', null, null, self::now()));
    }

    public function anInMemoryCacheKeepsVerdictsWithoutAFile(): void
    {
        $cache = AuditCache::inMemory();
        $cache->store(self::verdict('h1', 'rules'));

        $cache->save();

        Assert::notNull($cache->find('h1', 'rules', 'fp', null, null, self::now()));
        Assert::same(\scandir($this->tmp), ['.', '..']);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::AT);
    }

    /**
     * @param non-empty-string $hash
     * @param non-empty-string $step
     * @param non-empty-string|null $version
     * @param list<AuditFinding> $findings
     * @param list<ProviderVerdict> $providers
     */
    private static function verdict(
        string $hash,
        string $step,
        ?string $version = null,
        array $findings = [],
        array $providers = [],
    ): AuditVerdict {
        return new AuditVerdict(VerdictStatus::Pass, $step, 'fp', $version, $hash, self::now(), $findings, $providers);
    }

    private function cacheWith(AuditVerdict $verdict): AuditCache
    {
        $cache = AuditCache::load($this->file());
        $cache->store($verdict);
        $cache->save();

        return AuditCache::load($this->file());
    }

    private function file(): Path
    {
        return Path::create($this->tmp . '/skills-audit.cache.json');
    }

    private function writeRaw(array $data): void
    {
        \file_put_contents((string) $this->file(), \json_encode($data, \JSON_THROW_ON_ERROR));
    }
}
