<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Discovery;

use LLM\Skills\Discovery\PackageOrigin;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(PackageOrigin::class)]
final class PackageOriginTest
{
    #[DataSet(['https://github.com/owner/repo.git', 'owner/repo'], name: 'https clone URL')]
    #[DataSet(['https://github.com/owner/repo', 'owner/repo'], name: 'https URL without .git')]
    #[DataSet(['https://github.com/owner/repo/', 'owner/repo'], name: 'https URL with trailing slash')]
    #[DataSet(['https://GitHub.com/Owner/my.repo-name.git', 'Owner/my.repo-name'], name: 'mixed case host and dotted name')]
    #[DataSet(['git@github.com:owner/repo.git', 'owner/repo'], name: 'scp-like SSH URL')]
    #[DataSet(['ssh://git@github.com/owner/repo.git', 'owner/repo'], name: 'ssh URL')]
    #[DataSet(['https://api.github.com/repos/owner/repo/zipball/abc123', 'owner/repo'], name: 'API zipball')]
    #[DataSet(['https://api.github.com/repos/owner/repo/tarball/v1.0.0', 'owner/repo'], name: 'API tarball')]
    #[DataSet(['https://codeload.github.com/owner/repo/legacy.zip/refs/tags/v1', 'owner/repo'], name: 'codeload URL')]
    #[DataSet(['https://gitlab.com/owner/repo.git', null], name: 'GitLab')]
    #[DataSet(['https://github.com.evil.example/owner/repo.git', null], name: 'look-alike host')]
    #[DataSet(['https://github.com/owner', null], name: 'owner only')]
    #[DataSet(['https://github.com/owner/repo/tree/main', null], name: 'web page below the repository')]
    #[DataSet(['', null], name: 'empty')]
    public function readsTheGithubRepository(string $url, ?string $expected): void
    {
        Assert::same(PackageOrigin::githubRepository($url), $expected);
    }

    public function sourceUrlWinsOverDist(): void
    {
        $origin = PackageOrigin::fromUrls(
            ['https://github.com/source/repo.git', 'https://api.github.com/repos/dist/repo/zipball/abc'],
            null,
        );

        Assert::same($origin->repository, 'source/repo');
        Assert::null($origin->public);
    }

    public function distIsUsedWhenTheSourceIsNotOnGithub(): void
    {
        $origin = PackageOrigin::fromUrls(
            [null, 'https://api.github.com/repos/dist/repo/zipball/abc'],
            null,
        );

        Assert::same($origin->repository, 'dist/repo');
    }

    public function noGithubUrlGivesNoRepository(): void
    {
        $origin = PackageOrigin::fromUrls(['https://gitlab.com/a/b.git', 'https://example.com/b.zip'], null);

        Assert::null($origin->repository);
    }

    #[DataSet(['https://packagist.org/downloads/', true], name: 'packagist.org')]
    #[DataSet(['https://repo.packagist.com/acme/downloads/', null], name: 'private packagist')]
    #[DataSet(['http://packagist.org/downloads/', null], name: 'plain http')]
    #[DataSet([null, null], name: 'no notification URL')]
    public function onlyPackagistOrgMarksThePackagePublic(?string $notificationUrl, ?bool $public): void
    {
        $origin = PackageOrigin::fromUrls(['https://github.com/owner/repo.git'], $notificationUrl);

        Assert::same($origin->public, $public);
    }
}
