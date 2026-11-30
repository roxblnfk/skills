<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use Internal\Path;
use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\ContentHasher;
use LLM\Skills\Tests\Testo\Filesystem;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(ContentHasher::class)]
final class ContentHasherTest
{
    private string $tmp;

    public function hashHasTheSha256Format(): void
    {
        $this->skill('a');

        Assert::string($this->hash('a'))->matchesRegex('/^sha256:[0-9a-f]{64}$/');
    }

    public function sameContentInTwoDirectoriesHashesTheSame(): void
    {
        $this->skill('a');
        $this->skill('b');

        Assert::same($this->hash('a'), $this->hash('b'));
    }

    public function changingAFileChangesTheHash(): void
    {
        $this->skill('a');
        $this->skill('b');
        \file_put_contents($this->tmp . '/b/scripts/run.sh', "echo changed\n");

        Assert::notSame($this->hash('b'), $this->hash('a'));
    }

    public function renamingAFileChangesTheHash(): void
    {
        $this->skill('a');
        $this->skill('b');
        \rename($this->tmp . '/b/scripts/run.sh', $this->tmp . '/b/scripts/start.sh');

        Assert::notSame($this->hash('b'), $this->hash('a'));
    }

    public function movingAFileToAnotherDirectoryChangesTheHash(): void
    {
        $this->skill('a');
        $this->skill('b');
        \mkdir($this->tmp . '/b/bin');
        \rename($this->tmp . '/b/scripts/run.sh', $this->tmp . '/b/bin/run.sh');

        Assert::notSame($this->hash('b'), $this->hash('a'));
    }

    public function addingAnEmptyFileChangesTheHash(): void
    {
        $this->skill('a');
        $this->skill('b');
        \touch($this->tmp . '/b/empty.txt');

        Assert::notSame($this->hash('b'), $this->hash('a'));
    }

    public function emptyDirectoriesDoNotChangeTheHash(): void
    {
        $this->skill('a');
        $this->skill('b');
        \mkdir($this->tmp . '/b/assets');

        Assert::same($this->hash('b'), $this->hash('a'));
    }

    public function anUnreadableDirectoryIsAnAuditException(): never
    {
        Expect::exception(AuditException::class)->withMessageContaining('cannot read');

        (new ContentHasher())->hash(Path::create($this->tmp . '/missing'));
    }

    #[BeforeTest]
    public function setUp(): void
    {
        $this->tmp = \sys_get_temp_dir() . '/llm-skills-hasher-' . \bin2hex(\random_bytes(6));
        \mkdir($this->tmp, 0o777, true);
    }

    #[AfterTest]
    public function tearDown(): void
    {
        Filesystem::removeRecursive($this->tmp);
    }

    private function skill(string $name): void
    {
        $dir = $this->tmp . '/' . $name;
        \mkdir($dir . '/scripts', 0o777, true);
        \file_put_contents($dir . '/SKILL.md', "---\nname: demo\n---\n# Demo\n");
        \file_put_contents($dir . '/scripts/run.sh', "echo hi\n");
    }

    private function hash(string $name): string
    {
        return (new ContentHasher())->hash(Path::create($this->tmp . '/' . $name));
    }
}
