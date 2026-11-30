<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use Internal\Path;
use LLM\Skills\Filesystem\AtomicFileWriter;

/**
 * Verdicts kept between runs, keyed by skill content hash and step id, in a JSON file the
 * project may commit so the whole team shares one audit.
 *
 * An unreadable or malformed file is treated as empty and overwritten on the next save;
 * {@see self::$loadError} says why.
 *
 * @internal
 */
final class AuditCache
{
    private const FORMAT = 1;

    /** Why the file could not be used, `null` when it loaded or did not exist. */
    public ?string $loadError = null;

    /** @var array<non-empty-string, array<non-empty-string, AuditVerdict>> content hash => step id => verdict */
    private array $verdicts = [];

    private bool $dirty = false;

    private function __construct(
        private readonly ?Path $file,
    ) {}

    /**
     * @param bool $writable whether {@see self::save()} writes the file back
     */
    public static function load(Path $file, bool $writable = true): self
    {
        $cache = new self($writable ? $file : null);
        $path = (string) $file;
        if (!\is_file($path)) {
            return $cache;
        }
        $raw = @\file_get_contents($path);
        if ($raw === false) {
            $cache->loadError = 'cannot be read';

            return $cache;
        }
        try {
            /** @var mixed $data */
            $data = \json_decode($raw, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $cache->loadError = 'is not valid JSON: ' . $e->getMessage();

            return $cache;
        }
        if (!\is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !\is_array($data['verdicts'] ?? null)) {
            $cache->loadError = \sprintf('is not an audit cache of format %d', self::FORMAT);

            return $cache;
        }

        /** @var mixed $bySkill */
        foreach ($data['verdicts'] as $hash => $bySkill) {
            if (!\is_string($hash) || $hash === '' || !\is_array($bySkill)) {
                continue;
            }
            /** @var mixed $entry */
            foreach ($bySkill as $stepId => $entry) {
                try {
                    $verdict = AuditVerdict::fromArray($entry);
                } catch (\InvalidArgumentException) {
                    continue;
                }
                if ($verdict->contentHash === $hash && $verdict->auditor === $stepId) {
                    $cache->verdicts[$hash][$verdict->auditor] = $verdict;
                }
            }
        }

        return $cache;
    }

    /**
     * A cache that is never written, for runs that must not touch the project.
     */
    public static function inMemory(): self
    {
        return new self(null);
    }

    /**
     * The stored verdict when it is still valid for this skill content and step.
     *
     * @param non-empty-string $contentHash
     * @param non-empty-string $stepId
     * @param int<1, max>|null $ttl seconds
     */
    public function find(
        string $contentHash,
        string $stepId,
        string $fingerprint,
        ?string $version,
        ?int $ttl,
        \DateTimeImmutable $now,
    ): ?AuditVerdict {
        $verdict = $this->verdicts[$contentHash][$stepId] ?? null;
        if ($verdict === null || $verdict->fingerprint !== $fingerprint || $verdict->version !== $version) {
            return null;
        }
        if ($ttl !== null && $now->getTimestamp() - $verdict->auditedAt->getTimestamp() >= $ttl) {
            return null;
        }

        return $verdict;
    }

    public function store(AuditVerdict $verdict): void
    {
        $this->verdicts[$verdict->contentHash][$verdict->auditor] = $verdict;
        $this->dirty = true;
    }

    /**
     * Writes the file when a verdict was stored since loading.
     *
     * @throws \RuntimeException when the file cannot be written
     */
    public function save(): void
    {
        if ($this->file === null || !$this->dirty) {
            return;
        }
        \ksort($this->verdicts, \SORT_STRING);
        $verdicts = [];
        foreach ($this->verdicts as $hash => $bySkill) {
            \ksort($bySkill, \SORT_STRING);
            $verdicts[$hash] = \array_map(static fn(AuditVerdict $v): array => $v->toArray(), $bySkill);
        }
        $json = \json_encode(
            ['format' => self::FORMAT, 'verdicts' => $verdicts],
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
        );
        $directory = \dirname((string) $this->file);
        if (!\is_dir($directory) && !@\mkdir($directory, 0777, true) && !\is_dir($directory)) {
            throw new \RuntimeException(\sprintf('cannot create %s', $directory));
        }
        AtomicFileWriter::write((string) $this->file, $json . "\n");
        $this->dirty = false;
    }
}
